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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/sisplay/lib.php');

/**
 * Tests for the save_progress web service.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\external\save_progress
 */
final class save_progress_test extends advanced_testcase {

    /**
     * An enrolled student has the batch recorded and the percentage returned.
     */
    public function test_save_progress_records_for_enrolled_student(): void {
        global $DB;
        [$cm, $user] = $this->prepare_student();
        $this->setUser($user);

        $result = save_progress::execute($cm->id, 'batch-1', [['start' => 0, 'end' => 10000]], 10000);

        $this->assertTrue($result['accepted']);
        $this->assertEquals(10.0, $result['percent']);
        $this->assertSame(10000, $result['positionms']);
        $this->assertFalse($result['completed']);
        $this->assertSame(1, $DB->count_records('sisplay_progress', ['userid' => $user->id]));
    }

    /**
     * A cmid from a course the learner is not enrolled in is rejected and records nothing.
     */
    public function test_save_progress_rejects_cmid_from_course_without_enrolment(): void {
        global $DB;
        $this->resetAfterTest();
        $this->mock_clock_with_frozen(1700000000);
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->create_activity($course->id);
        $cm = get_coursemodule_from_instance('sisplay', $activity->id);
        $stranger = $this->getDataGenerator()->create_user();
        $this->setUser($stranger);

        try {
            save_progress::execute($cm->id, 'batch-1', [['start' => 0, 'end' => 10000]], 10000);
            $this->fail('Expected an exception for a learner without enrolment.');
        } catch (\moodle_exception $e) {
            $this->assertInstanceOf(\require_login_exception::class, $e);
        }
        $this->assertSame(0, $DB->count_records('sisplay_progress'));
    }

    /**
     * A hidden activity is rejected for a student.
     */
    public function test_save_progress_rejects_hidden_activity_for_student(): void {
        $this->resetAfterTest();
        $this->mock_clock_with_frozen(1700000000);
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->create_activity($course->id, ['visible' => 0]);
        $cm = get_coursemodule_from_instance('sisplay', $activity->id);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);

        $this->expectException(\require_login_exception::class);
        save_progress::execute($cm->id, 'batch-1', [['start' => 0, 'end' => 10000]], 10000);
    }

    /**
     * A batch id with characters outside the allowed set is rejected.
     */
    public function test_save_progress_rejects_invalid_batchid(): void {
        [$cm, $user] = $this->prepare_student();
        $this->setUser($user);

        $this->expectException(\invalid_parameter_exception::class);
        save_progress::execute($cm->id, 'a b', [['start' => 0, 'end' => 10000]], 10000);
    }

    /**
     * A batch id longer than the limit is rejected.
     */
    public function test_save_progress_rejects_overlong_batchid(): void {
        [$cm, $user] = $this->prepare_student();
        $this->setUser($user);

        $this->expectException(\invalid_parameter_exception::class);
        save_progress::execute($cm->id, str_repeat('a', 37), [['start' => 0, 'end' => 10000]], 10000);
    }

    /**
     * The service never accepts a userid or a duration from the client.
     */
    public function test_save_progress_accepts_neither_userid_nor_duration(): void {
        $keys = array_keys(save_progress::execute_parameters()->keys);

        $this->assertNotContains('userid', $keys);
        $this->assertNotContains('duration', $keys);
        $this->assertNotContains('durationms', $keys);
    }

    /**
     * Creates a student enrolled in a course with a graded-off, verified sisplay activity.
     *
     * @return array{0: \stdClass, 1: \stdClass} The course module and the student.
     */
    private function prepare_student(): array {
        $this->resetAfterTest();
        $this->mock_clock_with_frozen(1700000000);
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->create_activity($course->id);
        $cm = get_coursemodule_from_instance('sisplay', $activity->id);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        return [$cm, $student];
    }

    /**
     * Creates a sisplay activity with a verified hundred-second video.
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
