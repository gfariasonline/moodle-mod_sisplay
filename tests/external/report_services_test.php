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

namespace mod_sisplay\external;

use advanced_testcase;
use core_external\external_api;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/sisplay/lib.php');
require_once($CFG->dirroot . '/lib/grouplib.php');

/**
 * Tests for the report web service functions.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\external\get_report_summary
 * @covers     \mod_sisplay\external\get_report_learners
 * @covers     \mod_sisplay\external\get_report_retention
 * @covers     \mod_sisplay\external\report_access
 */
final class report_services_test extends advanced_testcase {
    /**
     * The summary returns the figures the page shows.
     */
    public function test_summary_returns_figures_for_teacher(): void {
        [$course, $activity, $cm] = $this->prepare(['durationms' => 100000]);
        $teacher = $this->enrol($course, 'editingteacher');
        $student = $this->enrol($course, 'student');
        $this->progress($activity, $student, 50, '[[0,50000]]');
        $this->setUser($teacher);

        $result = external_api::clean_returnvalue(
            get_report_summary::execute_returns(),
            get_report_summary::execute($cm->id)
        );

        $this->assertSame(2, $result['enrolled']);
        $this->assertSame(1, $result['opened']);
        $this->assertSame(25.0, $result['averagepercent']);
        $this->assertFalse($result['completionenabled']);
        $this->assertNull($result['completed'] ?? null);
    }

    /**
     * The learners function filters, paginates and clamps the page size, and its structure is the declared one.
     */
    public function test_learners_filter_pagination_and_clamp(): void {
        [$course, $activity, $cm] = $this->prepare(['completion' => COMPLETION_TRACKING_MANUAL], true);
        $teacher = $this->enrol($course, 'editingteacher');
        for ($i = 0; $i < 3; $i++) {
            $this->progress($activity, $this->enrol($course, 'student'), 10, '[]');
        }
        $this->enrol($course, 'student');
        $this->setUser($teacher);

        $page = external_api::clean_returnvalue(
            get_report_learners::execute_returns(),
            get_report_learners::execute($cm->id, 0, 'inprogress', 1, 2)
        );
        $clamped = get_report_learners::execute($cm->id, 0, 'all', 0, 500);

        $this->assertSame(3, $page['total']);
        $this->assertCount(1, $page['learners']);
        $this->assertSame('inprogress', $page['learners'][0]['status']);
        $this->assertTrue($page['completionenabled']);
        $this->assertArrayHasKey('completed', $page['learners'][0]);
        $this->assertSame(100, $clamped['perpage']);
        $this->assertSame(
            ['userid', 'fullname', 'percent', 'watchedms', 'lastpositionms', 'completed', 'origin', 'lastbeat', 'status'],
            array_keys($page['learners'][0])
        );
    }

    /**
     * Without completion tracking the completed field is absent and the completed filter is rejected.
     */
    public function test_completed_rejected_and_field_absent_without_completion(): void {
        [$course, , $cm] = $this->prepare();
        $teacher = $this->enrol($course, 'editingteacher');
        $this->setUser($teacher);

        $result = get_report_learners::execute($cm->id);

        $this->assertFalse($result['completionenabled']);
        $this->assertArrayNotHasKey('completed', $result['learners'][0]);
        $this->expectException(\invalid_parameter_exception::class);
        get_report_learners::execute($cm->id, 0, 'completed');
    }

    /**
     * The retention curve is returned with its declared structure.
     */
    public function test_retention_returns_values(): void {
        [$course, $activity, $cm] = $this->prepare(['durationms' => 100000]);
        $teacher = $this->enrol($course, 'editingteacher');
        $this->progress($activity, $this->enrol($course, 'student'), 100, '[[0,100000]]');
        $this->setUser($teacher);

        $result = external_api::clean_returnvalue(
            get_report_retention::execute_returns(),
            get_report_retention::execute($cm->id)
        );

        $this->assertSame(50, $result['buckets']);
        $this->assertSame(2, $result['learners']);
        $this->assertSame(1, $result['values'][0]);
    }

    /**
     * A student cannot call any of the functions.
     */
    public function test_student_is_denied(): void {
        [$course, , $cm] = $this->prepare();
        $this->setUser($this->enrol($course, 'student'));

        foreach (['get_report_summary', 'get_report_learners', 'get_report_retention'] as $function) {
            try {
                ('mod_sisplay\\external\\' . $function)::execute($cm->id);
                $this->fail($function . ' should deny a student');
            } catch (\required_capability_exception $e) {
                $this->assertInstanceOf(\required_capability_exception::class, $e);
            }
        }
    }

    /**
     * In separate groups a teacher without access-all-groups gets nothing for another group.
     */
    public function test_foreign_group_in_separate_groups_returns_nothing(): void {
        [$course, , $cm] = $this->prepare(['groupmode' => SEPARATEGROUPS]);
        $a = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $b = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $teacher = $this->enrol($course, 'teacher');
        $own = $this->enrol($course, 'student');
        $foreign = $this->enrol($course, 'student');
        groups_add_member($a, $teacher);
        groups_add_member($a, $own);
        groups_add_member($b, $foreign);
        $this->setUser($teacher);

        $learners = get_report_learners::execute($cm->id, (int) $b->id);
        $summary = get_report_summary::execute($cm->id, (int) $b->id);
        $retention = get_report_retention::execute($cm->id, (int) $b->id);
        $nogroup = $this->enrol($course, 'student');
        $all = get_report_learners::execute($cm->id);
        $learnersforb = get_report_learners::execute($cm->id, (int) $b->id);

        $this->assertSame(0, $learnersforb['total']);
        $this->assertNotContains((int) $nogroup->id, $this->sorted(array_column($all['learners'], 'userid')));
        $this->assertSame(0, $learners['total']);
        $this->assertSame(0, $summary['enrolled']);
        $this->assertSame(0, $retention['learners']);
        $this->assertSame(
            $this->sorted([$teacher->id, $own->id]),
            $this->sorted(array_column($all['learners'], 'userid'))
        );
    }

    /**
     * A group of another course is rejected.
     */
    public function test_group_of_another_course_is_rejected(): void {
        [$course, , $cm] = $this->prepare();
        $other = $this->getDataGenerator()->create_course();
        $group = $this->getDataGenerator()->create_group(['courseid' => $other->id]);
        $this->setUser($this->enrol($course, 'editingteacher'));

        $this->expectException(\invalid_parameter_exception::class);
        get_report_summary::execute($cm->id, (int) $group->id);
    }

    /**
     * A course module of another module type is rejected.
     */
    public function test_wrong_module_cmid_is_rejected(): void {
        [$course] = $this->prepare();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $this->setUser($this->enrol($course, 'editingteacher'));

        $this->expectException(\moodle_exception::class);
        get_report_summary::execute($page->cmid);
    }

    /**
     * Sorts the ids as integers.
     *
     * @param array $ids The ids.
     * @return int[]
     */
    private function sorted(array $ids): array {
        $ids = array_map('intval', $ids);
        sort($ids);

        return $ids;
    }

    /**
     * Creates a course with an activity.
     *
     * @param array $overrides Activity generator overrides.
     * @param bool $completion Whether the course has completion enabled.
     * @return array{0: \stdClass, 1: \stdClass, 2: \cm_info}
     */
    private function prepare(array $overrides = [], bool $completion = false): array {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => $completion ? 1 : 0]);
        $activity = $this->getDataGenerator()->create_module('sisplay', array_merge(['course' => $course->id], $overrides));

        return [$course, $activity, get_fast_modinfo($course)->get_cm($activity->cmid)];
    }

    /**
     * Creates and enrols a user.
     *
     * @param \stdClass $course The course.
     * @param string $role The role shortname.
     * @return \stdClass
     */
    private function enrol(\stdClass $course, string $role): \stdClass {
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course->id, $role);

        return $user;
    }

    /**
     * Stores a progress row.
     *
     * @param \stdClass $activity The activity record.
     * @param \stdClass $user The learner.
     * @param float $percent The watched percentage.
     * @param string $intervals The stored intervals JSON.
     */
    private function progress(\stdClass $activity, \stdClass $user, float $percent, string $intervals): void {
        global $DB;
        $now = time();
        $DB->insert_record('sisplay_progress', (object) [
            'sisplayid' => $activity->id,
            'userid' => $user->id,
            'intervals' => $intervals,
            'watchedms' => (int) ($percent * 1000),
            'percent' => $percent,
            'lastpositionms' => 0,
            'lastbeat' => $now * 1000,
            'batchids' => '[]',
            'legacycompleted' => 0,
            'origin' => 'tracked',
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }
}
