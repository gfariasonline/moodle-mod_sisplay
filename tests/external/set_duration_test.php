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
use mod_sisplay\local\duration;
use mod_sisplay\local\tracking\progress_service;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/sisplay/lib.php');

/**
 * Tests for the set_duration web service.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\external\set_duration
 */
final class set_duration_test extends advanced_testcase {
    /**
     * Only someone who can edit the activity may set the duration.
     */
    public function test_set_duration_requires_edit_capability(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->create_activity($course->id);
        $cm = get_coursemodule_from_instance('sisplay', $activity->id);

        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);
        try {
            set_duration::execute($cm->id, 100000);
            $this->fail('Expected a capability exception for a student.');
        } catch (\required_capability_exception $e) {
            $this->assertTrue(true);
        }

        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->setUser($teacher);
        $result = set_duration::execute($cm->id, 100000);
        $this->assertSame(duration::VERIFIED, $result['durationstate']);
        $this->assertSame(100000, $result['durationms']);
    }

    /**
     * The permission to add activities is not enough; editing activities is what counts.
     */
    public function test_set_duration_uses_manageactivities_not_addinstance(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->create_activity($course->id);
        $cm = get_coursemodule_from_instance('sisplay', $activity->id);
        $context = \context_module::instance($cm->id);

        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course->id, 'student');
        $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('mod/sisplay:addinstance', CAP_ALLOW, $studentrole, $context->id, true);
        $this->setUser($user);
        $this->assertTrue(has_capability('mod/sisplay:addinstance', $context));
        try {
            set_duration::execute($cm->id, 100000);
            $this->fail('Expected a capability exception.');
        } catch (\required_capability_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }

        assign_capability('moodle/course:manageactivities', CAP_ALLOW, $studentrole, $context->id, true);
        $result = set_duration::execute($cm->id, 100000);
        $this->assertSame(duration::VERIFIED, $result['durationstate']);
    }

    /**
     * Durations outside the accepted range are rejected.
     *
     * @param int $durationms The rejected duration.
     * @dataProvider out_of_range_provider
     */
    public function test_set_duration_rejects_out_of_range(int $durationms): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->create_activity($course->id);
        $cm = get_coursemodule_from_instance('sisplay', $activity->id);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->setUser($teacher);

        $this->expectException(\invalid_parameter_exception::class);
        set_duration::execute($cm->id, $durationms);
    }

    /**
     * Durations that must be rejected.
     *
     * @return array[]
     */
    public static function out_of_range_provider(): array {
        return [
            'zero' => [0],
            'negative' => [-5],
            'too big' => [86400001],
        ];
    }

    /**
     * Setting the duration recomputes the percentage of progress recorded while it was unknown.
     */
    public function test_set_duration_recomputes_existing_progress(): void {
        $this->resetAfterTest();
        $this->mock_clock_with_frozen(1700000000);
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->create_activity($course->id, [
            'durationms' => 0,
            'durationstate' => duration::UNKNOWN,
        ]);
        $cm = get_coursemodule_from_instance('sisplay', $activity->id);

        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        progress_service::record_batch($activity, $student->id, 'batch-1', [['start' => 0, 'end' => 10000]], 10000);
        $before = progress_service::get_state($activity, $student->id);
        $this->assertEquals(0.0, (float) $before->percent);

        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->setUser($teacher);
        set_duration::execute($cm->id, 100000);

        $after = progress_service::get_state($activity, $student->id);
        $this->assertEquals(10.0, (float) $after->percent);
    }

    /**
     * Learners who already watched enough complete the activity once the duration is known.
     */
    public function test_set_duration_updates_completion_of_existing_progress(): void {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        $this->resetAfterTest();
        $this->mock_clock_with_frozen(1700000000);
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $activity = $this->create_activity($course->id, [
            'durationms' => 0,
            'durationstate' => duration::UNKNOWN,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionpercent' => 50,
            'completionpercentenabled' => 1,
        ]);
        $cm = get_coursemodule_from_instance('sisplay', $activity->id);

        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        progress_service::record_batch($activity, $student->id, 'batch-1', [['start' => 0, 'end' => 60000]], 60000);

        $completion = new \completion_info($course);
        $this->assertNotEquals(COMPLETION_COMPLETE, $completion->get_data($cm, false, $student->id)->completionstate);

        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->setUser($teacher);
        set_duration::execute($cm->id, 100000);

        $this->assertEquals(COMPLETION_COMPLETE, $completion->get_data($cm, false, $student->id)->completionstate);
    }

    /**
     * Creates a sisplay activity.
     *
     * @param int $courseid The course id.
     * @param array $overrides Extra generator values.
     * @return \stdClass The activity record.
     */
    private function create_activity(int $courseid, array $overrides = []): \stdClass {
        return $this->getDataGenerator()->create_module('sisplay', array_merge([
            'course' => $courseid,
            'durationms' => 100000,
            'durationstate' => duration::VERIFIED,
        ], $overrides));
    }
}
