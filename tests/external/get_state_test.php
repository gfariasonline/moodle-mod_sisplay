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
 * Tests for the get_state web service.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\external\get_state
 */
final class get_state_test extends advanced_testcase {

    /**
     * The service returns only the progress of the current learner.
     */
    public function test_get_state_returns_only_current_user_progress(): void {
        $this->resetAfterTest();
        $this->mock_clock_with_frozen(1700000000);
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'durationms' => 100000,
            'durationstate' => duration::VERIFIED,
        ]);
        $cm = get_coursemodule_from_instance('sisplay', $activity->id);

        $alice = $this->getDataGenerator()->create_user();
        $bob = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($alice->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($bob->id, $course->id, 'student');

        progress_service::record_batch($activity, $alice->id, 'a1', [['start' => 0, 'end' => 20000]], 20000);
        progress_service::record_batch($activity, $bob->id, 'b1', [['start' => 0, 'end' => 60000]], 60000);

        $this->setUser($alice);
        $state = get_state::execute($cm->id);

        $this->assertEquals(20.0, $state['percent']);
        $this->assertSame(20000, $state['positionms']);
        $this->assertSame(100000, $state['durationms']);
        $this->assertSame(duration::VERIFIED, $state['durationstate']);
        $this->assertCount(1, $state['intervals']);
        $this->assertSame(0, $state['intervals'][0]['start']);
        $this->assertSame(20000, $state['intervals'][0]['end']);
    }

    /**
     * Without progress the state is empty but the duration is still reported.
     */
    public function test_get_state_without_progress(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'durationms' => 100000,
            'durationstate' => duration::VERIFIED,
        ]);
        $cm = get_coursemodule_from_instance('sisplay', $activity->id);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);

        $state = get_state::execute($cm->id);

        $this->assertSame([], $state['intervals']);
        $this->assertEquals(0.0, $state['percent']);
        $this->assertSame(0, $state['positionms']);
        $this->assertSame(100000, $state['durationms']);
    }
}
