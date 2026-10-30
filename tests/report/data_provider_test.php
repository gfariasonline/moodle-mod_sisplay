<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace mod_sisplay\report;

use advanced_testcase;
use cm_info;
use mod_sisplay\local\duration;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/sisplay/lib.php');
require_once($CFG->dirroot . '/lib/grouplib.php');

/**
 * Tests for the teacher report data provider.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\report\data_provider
 */
final class data_provider_test extends advanced_testcase {

    /**
     * Only enrolled users who can view the activity are listed.
     */
    public function test_only_enrolled_users_with_view_capability_are_listed(): void {
        [$course, , $cm] = $this->prepare_course();
        $teacher = $this->enrol($course->id, 'editingteacher');
        $s1 = $this->enrol($course->id, 'student');
        $s2 = $this->enrol($course->id, 'student');
        $stranger = $this->getDataGenerator()->create_user();
        $this->setUser($teacher);

        $page = data_provider::get_page($cm, 0, 0, 100);
        $ids = array_column($page['rows'], 'userid');

        $this->assertContains((int) $s1->id, $ids);
        $this->assertContains((int) $s2->id, $ids);
        $this->assertContains((int) $teacher->id, $ids);
        $this->assertNotContains((int) $stranger->id, $ids);
        $this->assertSame(3, $page['total']);
    }

    /**
     * A group filter limits the rows to that group.
     */
    public function test_group_filter_limits_rows(): void {
        [$course, , $cm] = $this->prepare_course();
        $this->setAdminUser();
        $a = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $b = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $s1 = $this->enrol($course->id, 'student');
        $s2 = $this->enrol($course->id, 'student');
        groups_add_member($a, $s1);
        groups_add_member($b, $s2);

        $page = data_provider::get_page($cm, $a->id, 0, 100);
        $ids = array_column($page['rows'], 'userid');

        $this->assertContains((int) $s1->id, $ids);
        $this->assertNotContains((int) $s2->id, $ids);
        $this->assertSame(1, $page['total']);
    }

    /**
     * Pagination returns the requested page and the full total.
     */
    public function test_pagination_returns_requested_page_and_total(): void {
        [$course, , $cm] = $this->prepare_course();
        $this->setAdminUser();
        for ($i = 0; $i < 25; $i++) {
            $this->enrol($course->id, 'student');
        }

        $page = data_provider::get_page($cm, 0, 1, 10);

        $this->assertCount(10, $page['rows']);
        $this->assertSame(25, $page['total']);
    }

    /**
     * A teacher without the report capability is denied.
     */
    public function test_teacher_without_viewreports_is_denied(): void {
        global $DB;
        [$course, , $cm] = $this->prepare_course();
        $teacher = $this->enrol($course->id, 'teacher');
        $context = \context_module::instance($cm->id);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        assign_capability('mod/sisplay:viewreports', CAP_PROHIBIT, $roleid, $context);
        $this->setUser($teacher);

        $this->expectException(\required_capability_exception::class);
        data_provider::get_page($cm, 0, 0, 10);
    }

    /**
     * In separate groups a teacher without access-all-groups sees only their own group.
     */
    public function test_separate_groups_teacher_sees_only_own_group(): void {
        [, , $cm] = $this->prepare_course(['groupmode' => SEPARATEGROUPS]);
        $course = get_course($cm->course);
        $a = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $b = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $teacher = $this->enrol($course->id, 'teacher');
        $s1 = $this->enrol($course->id, 'student');
        $s2 = $this->enrol($course->id, 'student');
        groups_add_member($a, $teacher);
        groups_add_member($a, $s1);
        groups_add_member($b, $s2);
        $this->setUser($teacher);

        $page = data_provider::get_page($cm, 0, 0, 100);
        $ids = array_column($page['rows'], 'userid');

        $this->assertContains((int) $s1->id, $ids);
        $this->assertNotContains((int) $s2->id, $ids);
    }

    /**
     * The per-user detail returns the intervals and the duration for the map.
     */
    public function test_user_detail_returns_intervals_for_map(): void {
        global $DB;
        [$course, $activity, $cm] = $this->prepare_course(['durationms' => 100000, 'durationstate' => duration::VERIFIED]);
        $this->setAdminUser();
        $student = $this->enrol($course->id, 'student');
        $now = time();
        $DB->insert_record('sisplay_progress', (object) [
            'sisplayid' => $activity->id,
            'userid' => $student->id,
            'intervals' => '[[0,10000],[50000,60000]]',
            'watchedms' => 20000,
            'percent' => 20,
            'lastpositionms' => 60000,
            'lastbeat' => $now * 1000,
            'batchids' => '[]',
            'legacycompleted' => 0,
            'origin' => 'tracked',
            'timecreated' => $now,
            'timemodified' => $now,
        ]);

        $detail = data_provider::get_user_detail($cm, (int) $student->id);

        $this->assertNotNull($detail);
        $this->assertSame(100000, $detail['durationms']);
        $this->assertSame([['start' => 0, 'end' => 10000], ['start' => 50000, 'end' => 60000]], $detail['intervals']);
    }

    /**
     * Creates a course with a sisplay activity and returns course, record and cm_info.
     *
     * @param array $overrides Activity generator overrides.
     * @return array{0: \stdClass, 1: \stdClass, 2: cm_info}
     */
    private function prepare_course(array $overrides = []): array {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('sisplay', array_merge([
            'course' => $course->id,
        ], $overrides));
        $cm = get_fast_modinfo($course)->get_cm($activity->cmid);

        return [$course, $activity, $cm];
    }

    /**
     * Creates and enrols a user.
     *
     * @param int $courseid The course id (0 uses the current test course is not tracked; pass explicitly).
     * @param string $role The role shortname.
     * @return \stdClass The user.
     */
    private function enrol(int $courseid, string $role): \stdClass {
        $user = $this->getDataGenerator()->create_user();
        if ($courseid) {
            $this->getDataGenerator()->enrol_user($user->id, $courseid, $role);
        }
        return $user;
    }
}
