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

namespace mod_sisplay\privacy;

use context_module;
use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\database_table;
use core_privacy\local\metadata\types\external_location;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/sisplay/lib.php');

/**
 * Privacy tests for the SIS Play module.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\privacy\provider
 */
final class provider_test extends provider_testcase {

    /**
     * The metadata lists the progress table and the external providers.
     */
    public function test_metadata_lists_progress_table_and_external_locations(): void {
        $collection = provider::get_metadata(new collection('mod_sisplay'));

        $hastable = false;
        $hasyoutube = false;
        $hasvimeo = false;
        foreach ($collection->get_collection() as $item) {
            if ($item instanceof database_table && $item->get_name() === 'sisplay_progress') {
                $hastable = true;
            }
            if ($item instanceof external_location) {
                $hasyoutube = $hasyoutube || str_contains($item->get_name(), 'youtube');
                $hasvimeo = $hasvimeo || str_contains($item->get_name(), 'vimeo');
            }
        }

        $this->assertTrue($hastable);
        $this->assertTrue($hasyoutube);
        $this->assertTrue($hasvimeo);
    }

    /**
     * Exporting returns the progress of the user for the activity context.
     */
    public function test_export_returns_progress_for_user(): void {
        global $DB;
        $this->resetAfterTest();
        [$context, $activity, $student] = $this->prepare();
        $this->insert_progress((int) $activity->id, (int) $student->id, 50.0);

        $contextlist = provider::get_contexts_for_userid((int) $student->id);
        $this->assertEquals([$context->id], $contextlist->get_contextids());

        $approved = new approved_contextlist($student, 'mod_sisplay', [$context->id]);
        provider::export_user_data($approved);

        $data = writer::with_context($context)->get_data([]);
        $this->assertEquals(50.0, $data->percent);
        $this->assertEquals(50000, $data->watchedms);
    }

    /**
     * Deleting works per user, per user set and per context.
     */
    public function test_delete_for_user_and_for_users_and_for_context(): void {
        global $DB;
        $this->resetAfterTest();
        [$context, $activity, $s1] = $this->prepare();
        $s2 = $this->getDataGenerator()->create_user();
        $this->insert_progress((int) $activity->id, (int) $s1->id, 40.0);
        $this->insert_progress((int) $activity->id, (int) $s2->id, 60.0);
        $this->assertEquals(2, $DB->count_records('sisplay_progress', ['sisplayid' => $activity->id]));

        provider::delete_data_for_user(new approved_contextlist($s1, 'mod_sisplay', [$context->id]));
        $this->assertFalse($DB->record_exists('sisplay_progress', ['sisplayid' => $activity->id, 'userid' => $s1->id]));
        $this->assertTrue($DB->record_exists('sisplay_progress', ['sisplayid' => $activity->id, 'userid' => $s2->id]));

        provider::delete_data_for_users(new approved_userlist($context, 'mod_sisplay', [(int) $s2->id]));
        $this->assertFalse($DB->record_exists('sisplay_progress', ['sisplayid' => $activity->id, 'userid' => $s2->id]));

        $this->insert_progress((int) $activity->id, (int) $s2->id, 10.0);
        provider::delete_data_for_all_users_in_context($context);
        $this->assertEquals(0, $DB->count_records('sisplay_progress', ['sisplayid' => $activity->id]));
    }

    /**
     * Creates a course, an activity, its module context and an enrolled learner.
     *
     * @return array{0: context_module, 1: \stdClass, 2: \stdClass} context, activity, student.
     */
    private function prepare(): array {
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'durationms' => 100000,
            'durationstate' => 'verified',
        ]);
        $cm = get_coursemodule_from_instance('sisplay', $activity->id);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        return [context_module::instance($cm->id), $activity, $student];
    }

    /**
     * Inserts a progress row.
     *
     * @param int $sisplayid The activity id.
     * @param int $userid The learner.
     * @param float $percent The watched percentage.
     */
    private function insert_progress(int $sisplayid, int $userid, float $percent): void {
        global $DB;
        $now = time();
        $DB->insert_record('sisplay_progress', (object) [
            'sisplayid' => $sisplayid,
            'userid' => $userid,
            'intervals' => '[[0,50000]]',
            'watchedms' => 50000,
            'percent' => $percent,
            'lastpositionms' => 50000,
            'lastbeat' => $now * 1000,
            'batchids' => '[]',
            'legacycompleted' => 0,
            'origin' => 'tracked',
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }
}
