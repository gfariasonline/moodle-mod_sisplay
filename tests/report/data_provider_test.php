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
     * The status is derived per row from percent and completion.
     */
    public function test_status_is_derived_per_row(): void {
        [$course, $activity, $cm] = $this->prepare_course_with_completion();
        $this->setAdminUser();
        $none = $this->enrol($course->id, 'student');
        $some = $this->enrol($course->id, 'student');
        $done = $this->enrol($course->id, 'student');
        $this->add_progress($activity, $none, 0);
        $this->add_progress($activity, $some, 40);
        $this->add_progress($activity, $done, 100);
        $this->mark_completed($cm, $done);

        $rows = [];
        foreach (data_provider::get_page($cm, 0, 0, 100)['rows'] as $row) {
            $rows[$row['userid']] = $row['status'];
        }

        $this->assertSame('notstarted', $rows[(int) $none->id]);
        $this->assertSame('inprogress', $rows[(int) $some->id]);
        $this->assertSame('completed', $rows[(int) $done->id]);
    }

    /**
     * Without completion the status never reads completed.
     */
    public function test_status_without_completion_never_completed(): void {
        $this->assertSame('inprogress', data_provider::resolve_status(false, 40.0, true));
        $this->assertSame('notstarted', data_provider::resolve_status(false, 0.0, false));
        $this->assertSame('completed', data_provider::resolve_status(true, 0.0, true));
        $this->assertFalse(data_provider::completion_enabled($this->prepare_course()[2]));
        $this->assertTrue(data_provider::completion_enabled($this->prepare_course_with_completion()[2]));
    }

    /**
     * The status filter is applied before counting and paging.
     */
    public function test_status_filter_applies_before_paging(): void {
        [$course, $activity, $cm] = $this->prepare_course_with_completion();
        $this->setAdminUser();
        $completed = [];
        for ($i = 0; $i < 5; $i++) {
            $student = $this->enrol($course->id, 'student');
            $this->add_progress($activity, $student, $i < 2 ? 100 : 10);
            if ($i < 2) {
                $this->mark_completed($cm, $student);
                $completed[] = (int) $student->id;
            }
        }

        $first = data_provider::get_page($cm, 0, 0, 1, 'completed');
        $second = data_provider::get_page($cm, 0, 1, 1, 'completed');

        $this->assertSame(2, $first['total']);
        $this->assertCount(1, $first['rows']);
        $this->assertCount(1, $second['rows']);
        $ids = [$first['rows'][0]['userid'], $second['rows'][0]['userid']];
        sort($ids);
        sort($completed);
        $this->assertSame($completed, $ids);
        $this->assertSame(3, data_provider::get_page($cm, 0, 0, 100, 'inprogress')['total']);
    }

    /**
     * A completed filter is rejected when completion is not enabled, and so is an unknown status.
     */
    public function test_completed_filter_rejected_without_completion(): void {
        [, , $cm] = $this->prepare_course();
        $this->setAdminUser();

        try {
            data_provider::get_page($cm, 0, 0, 10, 'completed');
            $this->fail('Expected invalid_parameter_exception');
        } catch (\invalid_parameter_exception $e) {
            $this->assertInstanceOf(\invalid_parameter_exception::class, $e);
        }
        $this->expectException(\invalid_parameter_exception::class);
        data_provider::get_page($cm, 0, 0, 10, 'bogus');
    }

    /**
     * The learner ids follow the group rules and leave suspended enrolments out.
     */
    public function test_learner_ids_follow_group_rules(): void {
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

        $nogroup = $this->enrol($course->id, 'student');
        $this->assertSame([], data_provider::learner_ids($cm, (int) $b->id));
        $this->assertSame(0, data_provider::get_page($cm, (int) $b->id, 0, 10)['total']);
        $own = data_provider::learner_ids($cm, 0);
        $this->assertNotContains((int) $nogroup->id, $own);
        $this->assertContains((int) $s1->id, $own);
        $this->assertNotContains((int) $s2->id, $own);
    }

    /**
     * A teacher who is in no group sees nobody in separate groups, not the learners without a group.
     */
    public function test_separate_groups_teacher_without_group_sees_nobody(): void {
        [, , $cm] = $this->prepare_course(['groupmode' => SEPARATEGROUPS]);
        $course = get_course($cm->course);
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $teacher = $this->enrol($course->id, 'teacher');
        $withgroup = $this->enrol($course->id, 'student');
        $nogroup = $this->enrol($course->id, 'student');
        groups_add_member($group, $withgroup);
        $this->setUser($teacher);

        $this->assertSame([], data_provider::learner_ids($cm, 0));
        $page = data_provider::get_page($cm, 0, 0, 10);
        $this->assertSame(0, $page['total']);
        $this->assertSame([], $page['rows']);
        $this->assertNotContains((int) $nogroup->id, data_provider::learner_ids($cm, 0));
    }

    /**
     * The learner detail is only available for a learner the caller may see.
     */
    public function test_user_detail_is_limited_to_visible_learners(): void {
        [$course, , $cm] = $this->prepare_course(['groupmode' => SEPARATEGROUPS, 'durationms' => 100000]);
        $a = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $b = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $teacher = $this->enrol($course->id, 'teacher');
        $own = $this->enrol($course->id, 'student');
        $foreign = $this->enrol($course->id, 'student');
        $suspended = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($suspended->id, $course->id, 'student', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $stranger = $this->getDataGenerator()->create_user();
        groups_add_member($a, $teacher);
        groups_add_member($a, $own);
        groups_add_member($b, $foreign);
        groups_add_member($a, $suspended);
        $this->setUser($teacher);

        $this->assertNotNull(data_provider::get_user_detail($cm, (int) $own->id));
        $this->assertNull(data_provider::get_user_detail($cm, (int) $foreign->id));
        $this->assertNull(data_provider::get_user_detail($cm, (int) $suspended->id));
        $this->assertNull(data_provider::get_user_detail($cm, (int) $stranger->id));
        $this->assertNull(data_provider::get_user_detail($cm, 999999));
    }

    /**
     * A learner who passed the grade requirement counts as completed.
     */
    public function test_complete_with_pass_counts_as_completed(): void {
        global $DB;
        [$course, $activity, $cm] = $this->prepare_course_with_completion();
        $this->setAdminUser();
        $student = $this->enrol($course->id, 'student');
        $this->add_progress($activity, $student, 90);
        $this->mark_completed($cm, $student);
        $DB->set_field('course_modules_completion', 'completionstate', COMPLETION_COMPLETE_PASS, [
            'coursemoduleid' => $cm->id,
            'userid' => $student->id,
        ]);

        $rows = data_provider::get_page($cm, 0, 0, 10)['rows'];

        $this->assertSame('completed', $rows[0]['status']);
        $this->assertSame(1, $rows[0]['completed']);
    }

    /**
     * A suspended enrolment is excluded.
     */
    public function test_suspended_learner_is_excluded(): void {
        [$course, $activity, $cm] = $this->prepare_course();
        $this->setAdminUser();
        $active = $this->enrol($course->id, 'student');
        $suspended = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($suspended->id, $course->id, 'student', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $this->add_progress($activity, $suspended, 80);

        $ids = array_column(data_provider::get_page($cm, 0, 0, 100)['rows'], 'userid');

        $this->assertContains((int) $active->id, $ids);
        $this->assertNotContains((int) $suspended->id, $ids);
        $this->assertNotContains((int) $suspended->id, data_provider::learner_ids($cm, 0));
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
     * Creates a course with completion enabled and a sisplay activity with manual completion.
     *
     * @return array{0: \stdClass, 1: \stdClass, 2: cm_info}
     */
    private function prepare_course_with_completion(): array {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $activity = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);

        return [$course, $activity, get_fast_modinfo($course)->get_cm($activity->cmid)];
    }

    /**
     * Stores a progress row.
     *
     * @param \stdClass $activity The activity record.
     * @param \stdClass $user The learner.
     * @param float $percent The watched percentage.
     */
    private function add_progress(\stdClass $activity, \stdClass $user, float $percent): void {
        global $DB;
        $now = time();
        $DB->insert_record('sisplay_progress', (object) [
            'sisplayid' => $activity->id,
            'userid' => $user->id,
            'intervals' => '[]',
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

    /**
     * Marks the activity as completed for a learner.
     *
     * @param cm_info $cm The activity.
     * @param \stdClass $user The learner.
     */
    private function mark_completed(cm_info $cm, \stdClass $user): void {
        global $DB;
        $DB->insert_record('course_modules_completion', (object) [
            'coursemoduleid' => $cm->id,
            'userid' => $user->id,
            'completionstate' => COMPLETION_COMPLETE,
            'viewed' => 0,
            'overrideby' => null,
            'timemodified' => time(),
        ]);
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
