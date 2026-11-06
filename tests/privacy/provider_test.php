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
use core_privacy\local\request\transform;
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
     * Every column holding user data or data derived from it is declared, and the external hosts are described.
     */
    public function test_metadata_declares_all_user_columns_and_generic_hosts(): void {
        global $DB;
        $collection = provider::get_metadata(new collection('mod_sisplay'));
        $tables = [];
        $locations = [];
        foreach ($collection->get_collection() as $item) {
            if ($item instanceof database_table) {
                $tables[$item->get_name()] = array_keys($item->get_privacy_fields());
            } else if ($item instanceof external_location) {
                $locations[$item->get_name()] = array_keys($item->get_privacy_fields());
            }
        }

        $columns = static fn(string $table): array => array_keys($DB->get_columns($table));
        $this->assertEqualsCanonicalizing(
            array_diff($columns('sisplay_progress'), ['id', 'sisplayid']),
            $tables['sisplay_progress']
        );
        $this->assertEqualsCanonicalizing(array_diff($columns('sisplay_migration'), ['id']), $tables['sisplay_migration']);

        $this->assertContains('referrer', $locations['thirdpartyvideohosts']);
        $this->assertContains('ip', $locations['thirdpartyvideohosts']);
        $this->assertContains('referrer', $locations['youtube.com']);

        // Every declared string exists, including the one that mentions the iframe API script.
        $stringmanager = get_string_manager();
        foreach ($collection->get_collection() as $item) {
            $this->assertTrue($stringmanager->string_exists($item->get_summary(), 'mod_sisplay'), $item->get_summary());
            foreach ($item->get_privacy_fields() as $stringid) {
                $this->assertTrue($stringmanager->string_exists($stringid, 'mod_sisplay'), $stringid);
            }
        }
        $this->assertStringContainsString('iframe API', get_string('privacy:metadata:external:youtube', 'mod_sisplay'));
    }

    /**
     * Exporting returns the progress of the user for the activity context.
     */
    public function test_export_returns_progress_for_user(): void {
        global $DB;
        $this->resetAfterTest();
        [$context, $activity, $student] = $this->prepare();
        $this->insert_progress((int) $activity->id, (int) $student->id, 50.0);
        $DB->update_record('sisplay_progress', (object) [
            'id' => $DB->get_field('sisplay_progress', 'id', ['sisplayid' => $activity->id, 'userid' => $student->id]),
            'timecreated' => 1700000000,
            'timemodified' => 1700000500,
            'legacycompleted' => 1,
            'batchids' => json_encode(['b1', 'b2']),
        ]);

        $contextlist = provider::get_contexts_for_userid((int) $student->id);
        $this->assertEquals([$context->id], $contextlist->get_contextids());

        $approved = new approved_contextlist($student, 'mod_sisplay', [$context->id]);
        provider::export_user_data($approved);

        $data = writer::with_context($context)->get_data([]);
        $this->assertEquals(50.0, $data->percent);
        $this->assertEquals(50000, $data->watchedms);
        $this->assertSame(transform::datetime(1700000000), $data->timecreated);
        $this->assertSame(transform::datetime(1700000500), $data->timemodified);
        $this->assertSame(transform::yesno(true), $data->legacycompleted);
        $this->assertSame(['b1', 'b2'], $data->batchids);
    }

    /**
     * The inherited grade is declared, exported and deleted with the progress.
     */
    public function test_legacygrade_is_exported_and_deleted(): void {
        global $DB;
        $this->resetAfterTest();
        [$context, $activity, $student] = $this->prepare();
        $this->insert_progress((int) $activity->id, (int) $student->id, 40.0);
        $DB->set_field('sisplay_progress', 'legacygrade', 75.5, ['sisplayid' => $activity->id, 'userid' => $student->id]);

        $columns = [];
        foreach (provider::get_metadata(new collection('mod_sisplay'))->get_collection() as $item) {
            if ($item instanceof database_table && $item->get_name() === 'sisplay_progress') {
                $columns = $item->get_privacy_fields();
            }
        }
        $this->assertArrayHasKey('legacygrade', $columns);

        provider::export_user_data(new approved_contextlist($student, 'mod_sisplay', [$context->id]));
        $data = writer::with_context($context)->get_data([]);
        $this->assertEquals(75.5, $data->legacygrade);

        provider::delete_data_for_user(new approved_contextlist($student, 'mod_sisplay', [$context->id]));
        $this->assertFalse($DB->record_exists('sisplay_progress', ['sisplayid' => $activity->id, 'userid' => $student->id]));
    }

    /**
     * The migration ledger user is declared, exported and cleared (not deleted) on erasure.
     */
    public function test_migration_executor_is_declared_exported_and_cleared(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $other = $this->getDataGenerator()->create_user();
        $coursecontext = \context_course::instance($course->id);
        $now = time();
        $row = ['courseid' => $course->id, 'oldinstance' => 7, 'newcmid' => 0, 'newinstance' => 9,
            'snapshot' => json_encode(['visible' => 1]), 'state' => 'done', 'timecreated' => $now, 'timemodified' => $now];
        $mine = $DB->insert_record('sisplay_migration', (object) ($row + ['oldcmid' => 11, 'userid' => $teacher->id]));
        $theirs = $DB->insert_record('sisplay_migration', (object) ($row + ['oldcmid' => 12, 'userid' => $other->id]));

        $declared = false;
        foreach (provider::get_metadata(new collection('mod_sisplay'))->get_collection() as $item) {
            if ($item instanceof database_table && $item->get_name() === 'sisplay_migration') {
                $declared = array_key_exists('userid', $item->get_privacy_fields());
            }
        }
        $this->assertTrue($declared);

        $contextlist = provider::get_contexts_for_userid((int) $teacher->id);
        $this->assertContains((int) $coursecontext->id, array_map('intval', $contextlist->get_contextids()));

        $userlist = new \core_privacy\local\request\userlist($coursecontext, 'mod_sisplay');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing([(int) $teacher->id, (int) $other->id], array_map('intval', $userlist->get_userids()));

        $approved = new approved_contextlist($teacher, 'mod_sisplay', [$coursecontext->id]);
        provider::export_user_data($approved);
        $data = writer::with_context($coursecontext)->get_data(['sisplay_migration']);
        $this->assertCount(1, (array) $data->migrations);
        $exported = reset($data->migrations);
        $this->assertSame(7, $exported->oldinstance);
        $this->assertSame(9, $exported->newinstance);
        $this->assertSame(['visible' => 1], $exported->snapshot);
        $this->assertSame(transform::datetime($now), $exported->timecreated);

        provider::delete_data_for_user($approved);
        $this->assertEquals(0, $DB->get_field('sisplay_migration', 'userid', ['id' => $mine]));
        $this->assertEquals($other->id, $DB->get_field('sisplay_migration', 'userid', ['id' => $theirs]));

        $DB->set_field('sisplay_migration', 'userid', $other->id, ['id' => $mine]);
        provider::delete_data_for_users(new approved_userlist($coursecontext, 'mod_sisplay', [$other->id]));
        $this->assertEquals(0, $DB->get_field('sisplay_migration', 'userid', ['id' => $mine]));
        $this->assertEquals(2, $DB->count_records('sisplay_migration'));
    }

    /**
     * Learner ids in the ledger report are removed when the learner or the activity data is erased.
     */
    public function test_learner_entries_in_migration_report_are_scrubbed_on_erasure(): void {
        global $DB;
        $this->resetAfterTest();
        [$context, $activity, $s1] = $this->prepare();
        $cm = get_coursemodule_from_instance('sisplay', $activity->id);
        $s2 = $this->getDataGenerator()->create_and_enrol(get_course($cm->course), 'student');
        $now = time();
        $id = $DB->insert_record('sisplay_migration', (object) [
            'courseid' => $cm->course, 'oldcmid' => 99, 'oldinstance' => 0, 'newcmid' => $cm->id,
            'newinstance' => $activity->id, 'state' => 'done', 'userid' => 0, 'timecreated' => $now, 'timemodified' => $now,
            'report' => json_encode([
                'review' => [['userid' => (int) $s1->id, 'reason' => 'x'], ['userid' => (int) $s2->id, 'reason' => 'y']],
                'failed' => [['userid' => (int) $s1->id, 'reason' => 'z']],
                'migratedcount' => [['count' => 2]],
            ]),
        ]);
        $declared = false;
        foreach (provider::get_metadata(new collection('mod_sisplay'))->get_collection() as $item) {
            if ($item instanceof database_table && $item->get_name() === 'sisplay_migration') {
                $declared = array_key_exists('report', $item->get_privacy_fields());
            }
        }
        $this->assertTrue($declared);

        provider::delete_data_for_user(new approved_contextlist($s1, 'mod_sisplay', [$context->id]));
        $report = \mod_sisplay\local\migration\ledger::get_report($id);
        $this->assertCount(1, $report['review']);
        $this->assertSame((int) $s2->id, $report['review'][0]['userid']);
        $this->assertArrayNotHasKey('failed', $report);
        $this->assertSame(2, $report['migratedcount'][0]['count']);

        provider::delete_data_for_users(new approved_userlist($context, 'mod_sisplay', [$s2->id]));
        $this->assertArrayNotHasKey('review', \mod_sisplay\local\migration\ledger::get_report($id));

        $DB->set_field('sisplay_migration', 'report', json_encode(['review' => [['userid' => (int) $s1->id]]]), ['id' => $id]);
        provider::delete_data_for_all_users_in_context($context);
        $this->assertArrayNotHasKey('review', \mod_sisplay\local\migration\ledger::get_report($id));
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
            'legacygrade' => null,
            'origin' => 'tracked',
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }
}
