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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/sisplay/lib.php');

/**
 * Tests for the view_sisplay web service.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\external\view_sisplay
 */
final class view_sisplay_test extends advanced_testcase {

    /**
     * Viewing the activity triggers the course module viewed event.
     */
    public function test_view_sisplay_triggers_viewed_event(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('sisplay', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('sisplay', $activity->id);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);

        $sink = $this->redirectEvents();
        $result = view_sisplay::execute($cm->id);
        $events = $sink->get_events();
        $sink->close();

        $this->assertTrue($result['status']);
        $viewed = array_values(array_filter(
            $events,
            static fn($event): bool => $event instanceof \mod_sisplay\event\course_module_viewed
        ));
        $this->assertCount(1, $viewed);
        $this->assertEquals($activity->id, $viewed[0]->objectid);
        $this->assertEquals($student->id, $viewed[0]->userid);
    }
}
