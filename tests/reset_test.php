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

namespace mod_sisplay;

use advanced_testcase;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/sisplay/lib.php');

/**
 * Course reset and instance deletion tests for the SIS Play module.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     ::sisplay_reset_userdata
 * @covers     ::sisplay_delete_instance
 */
final class reset_test extends advanced_testcase {
    /**
     * Resetting the user data deletes the progress but keeps the activity.
     */
    public function test_reset_userdata_deletes_progress_but_keeps_activity(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('sisplay', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();
        $this->insert_progress((int) $activity->id, (int) $user->id);
        $this->assertEquals(1, $DB->count_records('sisplay_progress'));

        $status = sisplay_reset_userdata((object) ['courseid' => $course->id, 'reset_sisplay_progress' => 1]);

        $this->assertEquals(0, $DB->count_records('sisplay_progress'));
        $this->assertTrue($DB->record_exists('sisplay', ['id' => $activity->id]));
        $this->assertNotEmpty($status);
    }

    /**
     * Without the flag the progress is kept.
     */
    public function test_reset_userdata_without_flag_keeps_progress(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('sisplay', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();
        $this->insert_progress((int) $activity->id, (int) $user->id);

        $status = sisplay_reset_userdata((object) ['courseid' => $course->id]);

        $this->assertEquals(1, $DB->count_records('sisplay_progress'));
        $this->assertEmpty($status);
    }

    /**
     * Deleting the instance removes every progress row.
     */
    public function test_delete_instance_leaves_no_rows(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('sisplay', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();
        $this->insert_progress((int) $activity->id, (int) $user->id);
        $this->assertEquals(1, $DB->count_records('sisplay_progress'));

        $this->assertTrue(sisplay_delete_instance((int) $activity->id));

        $this->assertEquals(0, $DB->count_records('sisplay_progress'));
        $this->assertEquals(0, $DB->count_records('sisplay', ['id' => $activity->id]));
    }

    /**
     * Inserts a progress row.
     *
     * @param int $sisplayid The activity id.
     * @param int $userid The learner.
     */
    private function insert_progress(int $sisplayid, int $userid): void {
        global $DB;
        $now = time();
        $DB->insert_record('sisplay_progress', (object) [
            'sisplayid' => $sisplayid,
            'userid' => $userid,
            'intervals' => '[[0,10000]]',
            'watchedms' => 10000,
            'percent' => 10,
            'lastpositionms' => 10000,
            'lastbeat' => $now * 1000,
            'batchids' => '[]',
            'legacycompleted' => 0,
            'origin' => 'tracked',
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }
}
