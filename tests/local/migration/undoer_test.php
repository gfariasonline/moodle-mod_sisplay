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

namespace mod_sisplay\local\migration;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once(__DIR__ . '/../../fixtures/supervideo_schema.php');
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->libdir . '/completionlib.php');

/**
 * Tests for the undo of a migration.
 *
 * No students are enrolled in these tests: they never write grades or completion. Progress rows are inserted directly.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\local\migration\undoer
 * @covers     \mod_sisplay\local\migration\ledger
 */
final class undoer_test extends \advanced_testcase {
    /**
     * Turns off the rollback reset: on PostgreSQL the test runs inside a transaction, but these tests need real
     * transactions (rollback of a failure, queueing refused inside a transaction, caches cleared on commit).
     */
    protected function setUp(): void {
        parent::setUp();
        $this->preventResetByRollback();
    }

    /**
     * Drops the supervideo tables created by the test, before the data reset.
     */
    protected function tearDown(): void {
        activity_migrator::$aftercreatehook = null;
        repointer::$beforecommithook = null;
        undoer::$afterrestorehook = null;
        undoer::$beforedeletehook = null;
        try {
            supervideo_schema::uninstall();
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Creates a course with an original activity and runs the creation and the repointing, leaving the state "done".
     *
     * @return array The course, the original cm record, the ledger row, the old grade item id.
     */
    private function setup_migration(): array {
        global $DB;
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1, 'numsections' => 3]);
        $orig = supervideo_schema::add_activity($course, ['grade_approval' => 1, 'idnumber' => 'ORIG1']);
        $oldgi = supervideo_schema::add_grade_item($orig, 'VID');
        $row = $this->migrate($course, $orig);

        return [$course, $orig, $row, $oldgi];
    }

    /**
     * Runs the creation of the new activity and the repointing of an original activity.
     *
     * @param \stdClass $course The course.
     * @param \stdClass $orig The original course module.
     * @return \stdClass The ledger row after the migration.
     */
    private function migrate(\stdClass $course, \stdClass $orig): \stdClass {
        global $DB;
        $candidate = null;
        foreach (detector::list_candidates($course->id) as $item) {
            if ($item->cm->id == $orig->id) {
                $candidate = $item;
            }
        }
        $row = ledger::plan($course->id, $orig->id);
        activity_migrator::create_activity($candidate, $row->id);
        $row = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
        $existing = $DB->record_exists('grade_items', [
            'courseid' => $course->id, 'itemmodule' => 'sisplay', 'iteminstance' => $row->newinstance, 'itemnumber' => 0,
        ]);
        if (!$existing) {
            $DB->insert_record('grade_items', (object) [
                'courseid' => $course->id,
                'categoryid' => \grade_category::fetch_course_category($course->id)->id,
                'itemtype' => 'mod',
                'itemmodule' => 'sisplay',
                'iteminstance' => $row->newinstance,
                'itemnumber' => 0,
                'itemname' => 'New video',
                'gradetype' => GRADE_TYPE_VALUE,
                'grademax' => 100,
                'grademin' => 0,
                'timecreated' => time(),
                'timemodified' => time(),
            ]);
        }
        (new repointer())->snapshot_and_repoint($row);
        ledger::set_state($row->id, ledger::DONE);

        return $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
    }

    /**
     * Inserts a progress row of the new activity.
     *
     * @param \stdClass $row The ledger row.
     * @param string $origin tracked or migrated.
     * @param int $watchedms The watched time.
     * @param int|null $timemodified The last change; by default the moment the migration finished.
     * @return int The user id.
     */
    private function add_progress(\stdClass $row, string $origin, int $watchedms, ?int $timemodified = null): int {
        global $DB;
        $timemodified ??= (int) $DB->get_field('sisplay_migration', 'timemodified', ['id' => $row->id]);
        $user = $this->getDataGenerator()->create_user();
        $DB->insert_record('sisplay_progress', (object) [
            'sisplayid' => $row->newinstance,
            'userid' => $user->id,
            'intervals' => $watchedms ? '[[0,' . $watchedms . ']]' : '[]',
            'watchedms' => $watchedms,
            'percent' => 10,
            'origin' => $origin,
            'timecreated' => $timemodified,
            'timemodified' => $timemodified,
        ]);

        return (int) $user->id;
    }

    /**
     * Sets the availability JSON of a course module and refreshes the course cache.
     *
     * @param int $cmid The module.
     * @param string $json The availability JSON.
     * @param int $courseid The course.
     */
    private function set_cm_availability(int $cmid, string $json, int $courseid): void {
        global $DB;
        $DB->set_field('course_modules', 'availability', $json, ['id' => $cmid]);
        rebuild_course_cache($courseid, true);
    }

    /**
     * Creates a page that requires the completion of a course module, and repoints it as the migration would.
     *
     * Must be called before the migration: the page is part of the state that the undo restores.
     *
     * @param \stdClass $course The course.
     * @param int $cmid The required course module.
     * @return array The page cm id and the JSON written.
     */
    private function add_restricted_page(\stdClass $course, int $cmid): array {
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        // Spaces and key order are kept as written: the restore must be byte for byte.
        $json = '{"op":"&","c":[{"type":"completion","e":1,"cm":' . $cmid . '}],"showc":[true]}';
        $this->set_cm_availability($page->cmid, $json, $course->id);

        return [(int) $page->cmid, $json];
    }

    /**
     * The original JSON of a restriction comes back byte for byte.
     */
    public function test_undo_restores_snapshot_exactly(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1, 'numsections' => 3]);
        $orig = supervideo_schema::add_activity($course, ['grade_approval' => 1, 'idnumber' => 'ORIG1']);
        supervideo_schema::add_grade_item($orig, 'VID');
        [$pagecmid, $json] = $this->add_restricted_page($course, $orig->id);
        $row = $this->migrate($course, $orig);
        $this->assertNotSame($json, $DB->get_field('course_modules', 'availability', ['id' => $pagecmid]));

        $this->assertSame('undone', (new undoer())->undo($row->id, false));

        $this->assertSame($json, $DB->get_field('course_modules', 'availability', ['id' => $pagecmid]));
        $this->assertSame([], ledger::get_report($row->id)['conflicts'] ?? []);
    }

    /**
     * Progress that exists only in the new activity needs a confirmation, and nothing is written without it.
     */
    public function test_undo_requires_confirmation_when_progress_exists_only_in_new(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row] = $this->setup_migration();
        $userid = $this->add_progress($row, 'tracked', 5000);
        $this->add_progress($row, 'migrated', 0);
        $before = $DB->get_record('sisplay_migration', ['id' => $row->id]);
        $availability = $DB->get_records_menu('course_modules', ['course' => $course->id], 'id', 'id, availability');

        $info = (new undoer())->inspect($row->id);
        $this->assertTrue($info->hasonlynewprogress);
        $this->assertSame(1, $info->affectedusers);

        $this->assertSame('needsconfirmation', (new undoer())->undo($row->id, false));

        $this->assertEquals($before, $DB->get_record('sisplay_migration', ['id' => $row->id]));
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $row->newcmid]));
        $this->assertEquals(0, $DB->get_field('course_modules', 'visible', ['id' => $orig->id]));
        $this->assertEquals(
            $availability,
            $DB->get_records_menu('course_modules', ['course' => $course->id], 'id', 'id, availability')
        );

        $this->assertSame('undone', (new undoer())->undo($row->id, true));
        $undone = ledger::get_report($row->id)['undone'];
        $this->assertSame([$userid], $undone[0]['lostusers']);
        $this->assertFalse($DB->record_exists('sisplay_progress', ['sisplayid' => $row->newinstance, 'userid' => $userid]));
    }

    /**
     * Only migrated progress means nothing is lost: no confirmation.
     */
    public function test_undo_without_new_progress_needs_no_confirmation(): void {
        $this->resetAfterTest();
        [, , $row] = $this->setup_migration();
        $this->add_progress($row, 'migrated', 3000);
        $this->add_progress($row, 'tracked', 0);

        $info = (new undoer())->inspect($row->id);
        $this->assertFalse($info->hasonlynewprogress);
        $this->assertSame(0, $info->affectedusers);

        $this->assertSame('undone', (new undoer())->undo($row->id, false));
    }

    /**
     * The original is visible again with its idnumbers; the new module is gone; the ledger keeps the history.
     */
    public function test_undo_unhides_original_and_returns_idnumber(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row, $oldgi] = $this->setup_migration();
        $this->assertEquals(0, $DB->get_field('course_modules', 'visible', ['id' => $orig->id]));
        $this->assertSame('', $DB->get_field('course_modules', 'idnumber', ['id' => $orig->id]));
        $this->assertSame('ORIG1', $DB->get_field('course_modules', 'idnumber', ['id' => $row->newcmid]));

        $this->assertSame('undone', (new undoer())->undo($row->id, false));

        $cm = $DB->get_record('course_modules', ['id' => $orig->id], '*', MUST_EXIST);
        $this->assertEquals(1, $cm->visible);
        $this->assertEquals(1, $cm->visibleold);
        $this->assertSame('ORIG1', $cm->idnumber);
        $this->assertSame('VID', $DB->get_field('grade_items', 'idnumber', ['id' => $oldgi]));
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $row->newcmid, 'deletioninprogress' => 0]));
        $this->assertFalse($DB->record_exists('sisplay', ['id' => $row->newinstance]));
        $after = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
        $this->assertSame('undone', $after->state);
        $this->assertEquals(0, $after->newcmid);
        $this->assertEquals(0, $after->newinstance);
        $this->assertEquals($row->oldcmid, $after->oldcmid);
        $this->assertNotEmpty(ledger::get_report($row->id)['undone']);
        $this->assertSame([], ledger::get_snapshot($row->id));
    }

    /**
     * The new activity deleted by hand before the undo: the undo still restores the original, which is why the
     * ledger row keeps newcmid and newinstance when the activity is deleted (see sisplay_delete_instance).
     */
    public function test_undo_restores_the_original_after_the_new_activity_was_deleted_by_hand(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row] = $this->setup_migration();
        if (method_exists(\core_courseformat\local\cmactions::class, 'delete')) {
            \core_courseformat\formatactions::cm($row->courseid)->delete($row->newcmid, false);
        } else {
            course_delete_module($row->newcmid, false);
        }
        $this->assertFalse($DB->record_exists('sisplay', ['id' => $row->newinstance]));
        $this->assertEquals($row->newcmid, $DB->get_field('sisplay_migration', 'newcmid', ['id' => $row->id]));

        $this->assertSame('undone', (new undoer())->undo($row->id, false));

        $cm = $DB->get_record('course_modules', ['id' => $orig->id], '*', MUST_EXIST);
        $this->assertEquals(1, $cm->visible);
        $this->assertSame('ORIG1', $cm->idnumber);
        $this->assertSame('undone', $DB->get_field('sisplay_migration', 'state', ['id' => $row->id]));
    }

    /**
     * A restriction edited by hand after the migration is not overwritten and is listed as a conflict.
     */
    public function test_undo_keeps_manual_edit_made_after_migration_and_reports_it(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1, 'numsections' => 3]);
        $orig = supervideo_schema::add_activity($course, ['grade_approval' => 1, 'idnumber' => 'ORIG1']);
        supervideo_schema::add_grade_item($orig, 'VID');
        [$editedcmid] = $this->add_restricted_page($course, $orig->id);
        [$untouchedcmid, $untouchedjson] = $this->add_restricted_page($course, $orig->id);
        $row = $this->migrate($course, $orig);
        $edited = '{"op":"&","c":[{"type":"date","d":">=","t":1800000000}],"showc":[true]}';
        $this->set_cm_availability($editedcmid, $edited, $course->id);

        $this->assertSame('undone', (new undoer())->undo($row->id, false));

        $this->assertSame($edited, $DB->get_field('course_modules', 'availability', ['id' => $editedcmid]));
        $this->assertSame($untouchedjson, $DB->get_field('course_modules', 'availability', ['id' => $untouchedcmid]));
        $conflicts = ledger::get_report($row->id)['conflicts'];
        $this->assertCount(1, $conflicts);
        $this->assertSame('cm', $conflicts[0]['type']);
        $this->assertEquals($editedcmid, $conflicts[0]['id']);
        $this->assertSame('undone', $DB->get_field('sisplay_migration', 'state', ['id' => $row->id]));
    }

    /**
     * Undoing twice changes nothing the second time.
     */
    public function test_undo_twice_is_harmless(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row] = $this->setup_migration();
        $undoer = new undoer();
        $this->assertSame('undone', $undoer->undo($row->id, false));
        $ledger = $DB->get_record('sisplay_migration', ['id' => $row->id]);
        $cm = $DB->get_record('course_modules', ['id' => $orig->id]);
        $modules = $DB->count_records('course_modules');

        $this->assertSame('undone', $undoer->undo($row->id, false));

        $this->assertEquals($ledger, $DB->get_record('sisplay_migration', ['id' => $row->id]));
        $this->assertEquals($cm, $DB->get_record('course_modules', ['id' => $orig->id]));
        $this->assertEquals($modules, $DB->count_records('course_modules'));
        $this->assertCount(1, ledger::get_report($row->id)['undone']);
    }

    /**
     * After an undo, a new migration repoints again (the repointed marker was cleared).
     */
    public function test_repointing_again_after_undo_is_not_a_noop(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1, 'numsections' => 3]);
        $orig = supervideo_schema::add_activity($course, ['grade_approval' => 1, 'idnumber' => 'ORIG1']);
        supervideo_schema::add_grade_item($orig, 'VID');
        [$pagecmid, $json] = $this->add_restricted_page($course, $orig->id);
        $row = $this->migrate($course, $orig);
        $this->assertSame('undone', (new undoer())->undo($row->id, false));
        $this->assertSame($json, $DB->get_field('course_modules', 'availability', ['id' => $pagecmid]));

        $again = $this->migrate($course, $orig);

        $this->assertNotEquals(0, $again->newcmid);
        $this->assertNotEquals($row->newcmid, $again->newcmid);
        $availability = json_decode($DB->get_field('course_modules', 'availability', ['id' => $pagecmid]));
        $this->assertEquals($again->newcmid, $availability->c[0]->cm);
        $this->assertSame('ORIG1', $DB->get_field('course_modules', 'idnumber', ['id' => $again->newcmid]));
    }

    /**
     * The undo changes nothing of the original but visibility and idnumber, which return to the initial values.
     */
    public function test_undo_does_not_alter_the_original_beyond_visible_and_idnumber(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1, 'numsections' => 3]);
        $orig = supervideo_schema::add_activity($course, ['grade_approval' => 1, 'idnumber' => 'ORIG1', 'completion' => 2]);
        $oldgi = supervideo_schema::add_grade_item($orig, 'VID');
        $cmbefore = $DB->get_record('course_modules', ['id' => $orig->id]);
        $instancebefore = $DB->get_record('supervideo', ['id' => $orig->instanceid]);
        $itembefore = $DB->get_record('grade_items', ['id' => $oldgi]);
        $viewid = $DB->insert_record('supervideo_view', (object) [
            'cm_id' => $orig->id, 'user_id' => 99, 'currenttime' => 5, 'duration' => 10, 'percent' => 50, 'map' => '{}',
        ]);
        $viewbefore = $DB->get_record('supervideo_view', ['id' => $viewid]);
        $row = $this->migrate($course, $orig);

        $this->assertSame('undone', (new undoer())->undo($row->id, false));

        $this->assertEquals($cmbefore, $DB->get_record('course_modules', ['id' => $orig->id]));
        // The core stamps the module instance when the visibility changes (it already did when the migration hid it).
        $instanceafter = $DB->get_record('supervideo', ['id' => $orig->instanceid]);
        $instancebefore->timemodified = $instanceafter->timemodified;
        $this->assertEquals($instancebefore, $instanceafter);
        $this->assertEquals($viewbefore, $DB->get_record('supervideo_view', ['id' => $viewid]));
        $itemafter = $DB->get_record('grade_items', ['id' => $oldgi]);
        $fields = ['idnumber', 'categoryid', 'aggregationcoef', 'weightoverride', 'hidden', 'itemname'];
        foreach ($fields as $field) {
            $this->assertEquals($itembefore->$field, $itemafter->$field, $field);
        }
    }

    /**
     * A lock held by another process stops the undo before it writes anything.
     */
    public function test_undo_does_not_run_while_the_migration_lock_is_held(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $CFG->lock_factory = '\\core\\lock\\db_record_lock_factory';
        [, $orig, $row] = $this->setup_migration();
        $before = $DB->get_record('sisplay_migration', ['id' => $row->id]);

        $lock = \core\lock\lock_config::get_lock_factory(engine::LOCK_TYPE)->get_lock(engine::lock_resource($row->id), 1);
        $this->assertNotFalse($lock);
        try {
            $result = (new undoer())->undo($row->id, true);
        } finally {
            $lock->release();
        }

        $this->assertSame('locked', $result);
        $this->assertEquals($before, $DB->get_record('sisplay_migration', ['id' => $row->id]));
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $row->newcmid]));
        $this->assertEquals(0, $DB->get_field('course_modules', 'visible', ['id' => $orig->id]));
        $this->assertSame('undone', (new undoer())->undo($row->id, true));
    }

    /**
     * A row that never created the new module cannot be undone.
     */
    public function test_undo_of_a_row_without_new_module_fails(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $row = ledger::plan($course->id, 12345);

        $this->assertSame('notundoable', (new undoer())->undo($row->id, true));
        $this->assertFalse((new undoer())->inspect($row->id)->hasonlynewprogress);
    }

    /**
     * A teacher who changes the idnumber of the original after the undo keeps the new value in the next migration.
     */
    public function test_idnumber_edited_after_undo_is_the_one_moved_by_the_next_migration(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row] = $this->setup_migration();
        $this->assertSame('undone', (new undoer())->undo($row->id, false));
        $DB->set_field('course_modules', 'idnumber', 'NEW2', ['id' => $orig->id]);

        $again = $this->migrate($course, $orig);

        $this->assertSame('NEW2', $DB->get_field('course_modules', 'idnumber', ['id' => $again->newcmid]));
        $this->assertSame('', $DB->get_field('course_modules', 'idnumber', ['id' => $orig->id]));
        $this->assertSame('NEW2', ledger::get_snapshot($again->id)['idnumber']);
    }

    /**
     * An original hidden by the teacher after the undo makes the next new activity hidden too.
     */
    public function test_visibility_changed_after_undo_is_captured_by_the_next_migration(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row] = $this->setup_migration();
        $this->assertSame('undone', (new undoer())->undo($row->id, false));
        set_coursemodule_visible($orig->id, 0);

        $again = $this->migrate($course, $orig);

        $this->assertEquals(0, $DB->get_field('course_modules', 'visible', ['id' => $again->newcmid]));
        $this->assertEquals(0, ledger::get_snapshot($again->id)['visible']);
    }

    /**
     * An idnumber conflict found by the undo does not leak into the next migration.
     */
    public function test_idnumber_conflict_does_not_propagate_to_the_next_migration(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row] = $this->setup_migration();
        // The teacher gave the freed idnumber to the original by hand: the undo cannot give it back.
        $DB->set_field('course_modules', 'idnumber', 'MANUAL', ['id' => $orig->id]);

        $this->assertSame('undone', (new undoer())->undo($row->id, false));
        $conflicts = ledger::get_report($row->id)['conflicts'];
        $this->assertSame('idnumber', $conflicts[0]['type']);
        $this->assertSame('MANUAL', $DB->get_field('course_modules', 'idnumber', ['id' => $orig->id]));

        $again = $this->migrate($course, $orig);

        $this->assertSame('MANUAL', $DB->get_field('course_modules', 'idnumber', ['id' => $again->newcmid]));
        $this->assertNotSame('ORIG1', ledger::get_snapshot($again->id)['idnumber']);
    }

    /**
     * A migrated learner who kept watching in the new activity counts as progress only in the new one.
     */
    public function test_migrated_learner_who_watched_more_after_migration_needs_confirmation(): void {
        global $DB;
        $this->resetAfterTest();
        [, , $row] = $this->setup_migration();
        $untouched = $this->add_progress($row, 'migrated', 3000);
        $this->assertFalse((new undoer())->inspect($row->id)->hasonlynewprogress);
        $later = $this->add_progress($row, 'migrated', 9000, (int) $row->timemodified + 100);

        $info = (new undoer())->inspect($row->id);
        $this->assertTrue($info->hasonlynewprogress);
        $this->assertSame(1, $info->affectedusers);
        $this->assertSame('needsconfirmation', (new undoer())->undo($row->id, false));
        $this->assertSame('done', $DB->get_field('sisplay_migration', 'state', ['id' => $row->id]));

        $this->assertSame('undone', (new undoer())->undo($row->id, true));
        $this->assertSame([$later], ledger::get_report($row->id)['undone'][0]['lostusers']);
        $this->assertNotContains($untouched, ledger::get_report($row->id)['undone'][0]['lostusers']);
    }

    /**
     * An error in the middle rolls everything back, keeps the state and is recorded in the report.
     */
    public function test_failure_in_the_middle_rolls_back_everything(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1, 'numsections' => 3]);
        $orig = supervideo_schema::add_activity($course, ['grade_approval' => 1, 'idnumber' => 'ORIG1']);
        supervideo_schema::add_grade_item($orig, 'VID');
        [$pagecmid] = $this->add_restricted_page($course, $orig->id);
        $row = $this->migrate($course, $orig);
        $repointed = $DB->get_field('course_modules', 'availability', ['id' => $pagecmid]);
        $snapshot = $DB->get_field('sisplay_migration', 'snapshot', ['id' => $row->id]);
        $report = $DB->get_field('sisplay_migration', 'report', ['id' => $row->id]);
        // The references were restored inside the transaction when the hook runs.
        undoer::$afterrestorehook = function () use ($DB, $pagecmid, $repointed): void {
            $this->assertNotSame($repointed, $DB->get_field('course_modules', 'availability', ['id' => $pagecmid]));
            throw new \RuntimeException('boom');
        };

        $this->assertSame('failed', (new undoer())->undo($row->id, false));

        $this->assertSame($repointed, $DB->get_field('course_modules', 'availability', ['id' => $pagecmid]));
        $after = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
        $this->assertSame('done', $after->state);
        $this->assertEquals($row->newcmid, $after->newcmid);
        $this->assertSame($snapshot, $after->snapshot);
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $row->newcmid, 'deletioninprogress' => 0]));
        $this->assertEquals(0, $DB->get_field('course_modules', 'visible', ['id' => $orig->id]));
        $this->assertSame('', $DB->get_field('course_modules', 'idnumber', ['id' => $orig->id]));
        // No pending orphan points to the new module, which is still live.
        $this->assertArrayNotHasKey('orphans', ledger::get_report($row->id));
        // The reason is written after the rollback, in the report only.
        $this->assertNotSame($report, $after->report);
        $errors = ledger::get_report($row->id)['errors'];
        $this->assertSame('undofailed', $errors[0]['reason']);
        $this->assertStringContainsString('boom', $errors[0]['message']);
        $this->assertDebuggingCalledCount(1);

        undoer::$afterrestorehook = null;
        $this->assertSame('undone', (new undoer())->undo($row->id, false));
    }

    /**
     * The removal of the new module comes after the commit: when it fails the undo is recorded, nothing else is lost.
     */
    public function test_failure_of_the_removal_of_the_new_module_is_recorded(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1, 'numsections' => 3]);
        $orig = supervideo_schema::add_activity($course, ['grade_approval' => 1, 'idnumber' => 'ORIG1']);
        $oldgi = supervideo_schema::add_grade_item($orig, 'VID');
        [$pagecmid, $json] = $this->add_restricted_page($course, $orig->id);
        $row = $this->migrate($course, $orig);
        undoer::$beforedeletehook = function (): void {
            throw new \RuntimeException('late boom');
        };

        $this->assertSame('partial', (new undoer())->undo($row->id, false));

        // The part that is transactional was committed as a whole.
        $this->assertSame($json, $DB->get_field('course_modules', 'availability', ['id' => $pagecmid]));
        $this->assertSame('undone', $DB->get_field('sisplay_migration', 'state', ['id' => $row->id]));
        $this->assertSame('ORIG1', $DB->get_field('course_modules', 'idnumber', ['id' => $orig->id]));
        $this->assertSame('VID', $DB->get_field('grade_items', 'idnumber', ['id' => $oldgi]));
        $this->assertEquals(1, $DB->get_field('course_modules', 'visible', ['id' => $orig->id]));
        // The new module is still there, but hidden and without idnumber, and the report says which one.
        $left = $DB->get_record('course_modules', ['id' => $row->newcmid], '*', MUST_EXIST);
        $this->assertEquals(0, $left->visible);
        $this->assertSame('', $left->idnumber);
        $orphans = ledger::get_report($row->id)['orphans'];
        $this->assertCount(1, $orphans);
        $this->assertSame('deletefailed', $orphans[0]['reason']);
        $this->assertEquals($row->newcmid, $orphans[0]['cmid']);
        $this->assertStringContainsString('late boom', $orphans[0]['message']);
        $this->assertDebuggingCalledCount(1);
    }

    /**
     * The removal works with the course recycle bin enabled, which backs the module up as it is removed.
     */
    public function test_undo_works_with_the_recycle_bin_enabled(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('coursebinenable', 1, 'tool_recyclebin');
        [, $orig, $row] = $this->setup_migration();

        $this->assertSame('undone', (new undoer())->undo($row->id, false));

        $this->assertFalse($DB->record_exists('course_modules', ['id' => $row->newcmid]));
        $this->assertSame('ORIG1', $DB->get_field('course_modules', 'idnumber', ['id' => $orig->id]));
        $this->assertTrue($DB->record_exists('tool_recyclebin_course', []));
    }

    /**
     * Creates a migration whose new module could not be removed.
     *
     * @return array The ledger row and the original course module.
     */
    private function setup_partial_undo(): array {
        [, $orig, $row] = $this->setup_migration();
        undoer::$beforedeletehook = function (): void {
            throw new \RuntimeException('first boom');
        };
        $this->assertSame('partial', (new undoer())->undo($row->id, false));
        $this->assertDebuggingCalledCount(1);

        return [$row, $orig];
    }

    /**
     * Another undo removes the module left behind and clears the error.
     */
    public function test_undo_again_removes_the_orphan_module_and_clears_the_error(): void {
        global $DB;
        $this->resetAfterTest();
        [$row] = $this->setup_partial_undo();
        undoer::$beforedeletehook = null;

        $this->assertSame('undone', (new undoer())->undo($row->id, false));

        $this->assertFalse($DB->record_exists('course_modules', ['id' => $row->newcmid]));
        $this->assertFalse($DB->record_exists('sisplay', ['id' => $row->newinstance]));
        $this->assertArrayNotHasKey('orphans', ledger::get_report($row->id));
        $this->assertSame('undone', $DB->get_field('sisplay_migration', 'state', ['id' => $row->id]));
        $this->assertCount(1, ledger::get_report($row->id)['undone']);
    }

    /**
     * Another undo that fails again is still partial and keeps one error entry for the module.
     */
    public function test_undo_again_is_partial_when_the_removal_fails_again(): void {
        global $DB;
        $this->resetAfterTest();
        [$row] = $this->setup_partial_undo();
        undoer::$beforedeletehook = function (): void {
            throw new \RuntimeException('second boom');
        };

        $this->assertSame('partial', (new undoer())->undo($row->id, false));

        $this->assertTrue($DB->record_exists('course_modules', ['id' => $row->newcmid]));
        $orphans = ledger::get_report($row->id)['orphans'];
        $this->assertCount(1, $orphans);
        $this->assertSame('deletefailed', $orphans[0]['reason']);
        $this->assertEquals($row->newcmid, $orphans[0]['cmid']);
        $this->assertStringContainsString('second boom', $orphans[0]['message']);
        $this->assertDebuggingCalledCount(1);
        $this->assertSame('undone', $DB->get_field('sisplay_migration', 'state', ['id' => $row->id]));
    }

    /**
     * An undone row without an orphan module does nothing, not even a removal attempt.
     */
    public function test_undo_again_without_orphan_does_nothing(): void {
        global $DB;
        $this->resetAfterTest();
        [, , $row] = $this->setup_migration();
        $this->assertSame('undone', (new undoer())->undo($row->id, false));
        $before = $DB->get_record('sisplay_migration', ['id' => $row->id]);
        undoer::$beforedeletehook = function (): void {
            throw new \RuntimeException('must not be called');
        };

        $this->assertSame('undone', (new undoer())->undo($row->id, false));

        $this->assertEquals($before, $DB->get_record('sisplay_migration', ['id' => $row->id]));
    }

    /**
     * An error entry whose module is already gone (removed by hand) is cleared.
     */
    public function test_undo_again_clears_the_error_of_a_module_removed_by_hand(): void {
        $this->resetAfterTest();
        [$row] = $this->setup_partial_undo();
        undoer::$beforedeletehook = null;
        if (method_exists(\core_courseformat\local\cmactions::class, 'delete')) {
            \core_courseformat\formatactions::cm($row->courseid)->delete($row->newcmid);
        } else {
            course_delete_module($row->newcmid);
        }

        $this->assertSame('undone', (new undoer())->undo($row->id, false));
        $this->assertArrayNotHasKey('orphans', ledger::get_report($row->id));
    }

    /**
     * The pending removal is recorded before the commit, so a process that dies between the commit and the removal
     * leaves an orphan that the next undo removes.
     */
    public function test_removal_interrupted_after_the_commit_is_retried_by_the_next_undo(): void {
        global $DB;
        $this->resetAfterTest();
        [, , $row] = $this->setup_migration();
        // What a crash right after the commit would leave in the database (asserted after the undo returns, since
        // the undo catches what the hook throws).
        $seen = null;
        undoer::$beforedeletehook = function () use ($DB, $row, &$seen): void {
            $seen = [
                'intransaction' => $DB->is_transaction_started(),
                'state' => $DB->get_field('sisplay_migration', 'state', ['id' => $row->id]),
                'orphans' => ledger::get_report($row->id)['orphans'] ?? [],
            ];
            throw new \RuntimeException('process died');
        };
        (new undoer())->undo($row->id, false);
        $this->assertDebuggingCalledCount(1);

        $this->assertFalse($seen['intransaction']);
        $this->assertSame('undone', $seen['state']);
        $this->assertCount(1, $seen['orphans']);
        $this->assertEquals($row->newcmid, $seen['orphans'][0]['cmid']);
        $this->assertSame('deletefailed', $seen['orphans'][0]['reason']);
        $this->assertSame('pending', $seen['orphans'][0]['message']);

        undoer::$beforedeletehook = null;
        $this->assertSame('undone', (new undoer())->undo($row->id, false));
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $row->newcmid]));
        $this->assertArrayNotHasKey('orphans', ledger::get_report($row->id));
    }

    /**
     * A new migration of the row does not lose the orphan of the earlier undo, and a later undo removes both modules.
     */
    public function test_orphan_survives_a_new_migration_and_is_removed_by_the_next_undo(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        [$row, $orig] = $this->setup_partial_undo();
        undoer::$beforedeletehook = null;

        engine::queue((int) $row->courseid, [(int) $orig->id], (int) $USER->id);
        ob_start();
        (new engine())->run_activity((int) $row->id);
        ob_end_clean();
        $again = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
        $this->assertSame(ledger::DONE, $again->state);
        $this->assertNotEquals($row->newcmid, $again->newcmid);
        $this->assertEquals($row->newcmid, ledger::get_report($row->id)['orphans'][0]['cmid']);
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $row->newcmid]));

        $this->assertSame('undone', (new undoer())->undo($row->id, true));

        $this->assertFalse($DB->record_exists('course_modules', ['id' => $row->newcmid]));
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $again->newcmid]));
        $this->assertArrayNotHasKey('orphans', ledger::get_report($row->id));
    }

    /**
     * The end of the migration is a stable stamp: a failed undo, which changes the row, does not move it, so a
     * migrated learner who watched between the end of the migration and the failure still needs a confirmation.
     */
    public function test_failed_undo_does_not_move_the_end_of_the_migration(): void {
        global $DB;
        $this->resetAfterTest();
        [, , $row] = $this->setup_migration();
        $finished = time() - 1000;
        ledger::set_report($row->id, 'timedone', [['time' => $finished]]);
        $DB->set_field('sisplay_migration', 'timemodified', $finished, ['id' => $row->id]);
        $this->add_progress($row, 'migrated', 9000, time() - 500);
        $this->assertTrue((new undoer())->inspect($row->id)->hasonlynewprogress);

        undoer::$afterrestorehook = function (): void {
            throw new \RuntimeException('boom');
        };
        $this->assertSame('failed', (new undoer())->undo($row->id, true));
        $this->assertDebuggingCalledCount(1);
        undoer::$afterrestorehook = null;

        $this->assertTrue((new undoer())->inspect($row->id)->hasonlynewprogress);
        $this->assertSame('needsconfirmation', (new undoer())->undo($row->id, false));
        $this->assertSame('done', $DB->get_field('sisplay_migration', 'state', ['id' => $row->id]));
    }

    /**
     * The state "done" stores the moment the migration finished, which later changes of the row do not move.
     */
    public function test_done_stores_a_stable_end_of_the_migration(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $row = ledger::plan($course->id, 54321);
        $before = time();

        ledger::set_state($row->id, ledger::DONE);

        $time = ledger::get_report($row->id)['timedone'][0]['time'];
        $this->assertGreaterThanOrEqual($before, $time);
        ledger::add_report($row->id, 'errors', [['reason' => 'x']]);
        $this->assertSame($time, ledger::get_report($row->id)['timedone'][0]['time']);
    }

    /**
     * A row that cannot be undone (here skipped by a new run) still gets the orphans of an earlier undo removed.
     */
    public function test_orphan_of_a_row_that_is_not_undoable_is_removed(): void {
        global $DB;
        $this->resetAfterTest();
        [$row] = $this->setup_partial_undo();
        undoer::$beforedeletehook = null;
        ledger::set_state($row->id, ledger::SKIPPED, 'nofile');

        $this->assertSame('notundoable', (new undoer())->undo($row->id, false));

        $this->assertFalse($DB->record_exists('course_modules', ['id' => $row->newcmid]));
        $this->assertArrayNotHasKey('orphans', ledger::get_report($row->id));
        $this->assertSame(ledger::SKIPPED, $DB->get_field('sisplay_migration', 'state', ['id' => $row->id]));
    }

    /**
     * Runs a migration through the engine that fails in the repointing, after the new module and the learners.
     *
     * @param \stdClass $course The course.
     * @param \stdClass $orig The original course module.
     * @return \stdClass The ledger row, "failed" with a new module.
     */
    private function run_failing_migration(\stdClass $course, \stdClass $orig): \stdClass {
        global $DB, $USER;
        engine::queue((int) $course->id, [(int) $orig->id], (int) $USER->id);
        $id = (int) $DB->get_field('sisplay_migration', 'id', ['oldcmid' => $orig->id], MUST_EXIST);
        repointer::$beforecommithook = function (): void {
            throw new \RuntimeException('repoint boom');
        };
        ob_start();
        try {
            (new engine())->run_activity($id);
        } finally {
            ob_end_clean();
            repointer::$beforecommithook = null;
        }
        $row = $DB->get_record('sisplay_migration', ['id' => $id], '*', MUST_EXIST);
        $this->assertSame(ledger::FAILED, $row->state);
        $this->assertNotEquals(0, $row->newcmid);

        return $row;
    }

    /**
     * A first migration that failed after the learners has a stable end too: a failed undo does not move it.
     */
    public function test_failed_migration_keeps_its_end_after_a_failed_undo(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1, 'numsections' => 3]);
        $orig = supervideo_schema::add_activity($course, ['grade_approval' => 1, 'idnumber' => 'ORIG1']);
        supervideo_schema::add_grade_item($orig, 'VID');
        $row = $this->run_failing_migration($course, $orig);
        // Backdate the end of the migration (the stamp, when there is one, and the last change of the row).
        $finished = time() - 1000;
        if (isset(ledger::get_report($row->id)['timedone'])) {
            ledger::set_report($row->id, 'timedone', [['time' => $finished]]);
        }
        $DB->set_field('sisplay_migration', 'timemodified', $finished, ['id' => $row->id]);
        $this->add_progress($row, 'migrated', 9000, time() - 500);
        $this->assertTrue((new undoer())->inspect($row->id)->hasonlynewprogress);

        undoer::$afterrestorehook = function (): void {
            throw new \RuntimeException('boom');
        };
        $this->assertSame('failed', (new undoer())->undo($row->id, true));
        $this->assertDebuggingCalledCount(1);
        undoer::$afterrestorehook = null;

        $this->assertTrue((new undoer())->inspect($row->id)->hasonlynewprogress);
        $this->assertSame('needsconfirmation', (new undoer())->undo($row->id, false));
        $this->assertSame('undone', (new undoer())->undo($row->id, true));
    }

    /**
     * A new migration after an undo gets its own end: the stamp of the first one is not used for it.
     */
    public function test_migration_failed_after_undo_has_its_own_end(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row] = $this->setup_migration();
        $finished = time() - 1000;
        ledger::set_report($row->id, 'timedone', [['time' => $finished]]);
        $DB->set_field('sisplay_migration', 'timemodified', $finished, ['id' => $row->id]);
        $this->assertSame('undone', (new undoer())->undo($row->id, false));

        $start = time();
        $again = $this->run_failing_migration($course, $orig);
        // A learner migrated by the new run, untouched since.
        $this->add_progress($again, 'migrated', 3000, $start);

        $this->assertFalse((new undoer())->inspect($again->id)->hasonlynewprogress);
        $this->assertSame('undone', (new undoer())->undo($again->id, false));
        $this->assertArrayNotHasKey('timedone', ledger::get_report($again->id));
    }

    /**
     * An orphan entry that points to the current new module of the row is discarded and the module is kept.
     */
    public function test_orphan_that_is_the_current_new_module_is_discarded(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1, 'numsections' => 3]);
        $orig = supervideo_schema::add_activity($course, ['grade_approval' => 1, 'idnumber' => 'ORIG1']);
        $row = $this->run_failing_migration($course, $orig);
        // Queued again: "planned", still linked to its new module, so not undoable.
        engine::queue((int) $course->id, [(int) $orig->id], (int) $USER->id);
        $this->assertSame(ledger::PLANNED, $DB->get_field('sisplay_migration', 'state', ['id' => $row->id]));
        ledger::set_report($row->id, 'orphans', [
            ['reason' => 'deletefailed', 'message' => 'pending', 'time' => time(), 'cmid' => (int) $row->newcmid],
        ]);

        $this->assertSame('notundoable', (new undoer())->undo($row->id, false));

        $this->assertTrue($DB->record_exists('course_modules', ['id' => $row->newcmid]));
        $report = ledger::get_report($row->id);
        $this->assertArrayNotHasKey('orphans', $report);
        $invalid = array_values(array_filter($report['errors'] ?? [], fn($e) => $e['reason'] === 'orphaninvalid'));
        $this->assertEquals([(int) $row->newcmid], array_column($invalid, 'cmid'));
    }

    /**
     * An orphan entry that points to a module of another course or of another type is discarded, nothing is removed.
     */
    public function test_orphan_that_is_not_a_module_of_this_migration_is_discarded(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, , $row] = $this->setup_migration();
        $this->assertSame('undone', (new undoer())->undo($row->id, false));
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $othercourse = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_module('sisplay', ['course' => $othercourse->id]);
        ledger::set_report($row->id, 'orphans', [
            ['reason' => 'deletefailed', 'message' => 'pending', 'time' => time(), 'cmid' => (int) $page->cmid],
            ['reason' => 'deletefailed', 'message' => 'pending', 'time' => time(), 'cmid' => (int) $other->cmid],
        ]);
        $called = false;
        undoer::$beforedeletehook = function () use (&$called): void {
            $called = true;
        };

        $this->assertSame('undone', (new undoer())->undo($row->id, false));

        $this->assertFalse($called);
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $page->cmid]));
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $other->cmid]));
        $report = ledger::get_report($row->id);
        $this->assertArrayNotHasKey('orphans', $report);
        $invalid = array_values(array_filter($report['errors'] ?? [], fn($e) => $e['reason'] === 'orphaninvalid'));
        $this->assertEqualsCanonicalizing([(int) $page->cmid, (int) $other->cmid], array_column($invalid, 'cmid'));
    }

    /**
     * An orphan whose instance is already gone cannot be removed by the core: it is left for manual cleanup and no
     * removal is attempted again.
     */
    public function test_orphan_without_instance_is_left_for_manual_cleanup(): void {
        global $DB;
        $this->resetAfterTest();
        [$row] = $this->setup_partial_undo();
        $DB->delete_records('sisplay', ['id' => $row->newinstance]);
        $called = false;
        undoer::$beforedeletehook = function () use (&$called): void {
            $called = true;
        };

        $this->assertSame('partial', (new undoer())->undo($row->id, false));
        $this->assertSame('partial', (new undoer())->undo($row->id, false));

        $this->assertFalse($called);
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $row->newcmid]));
        $orphans = ledger::get_report($row->id)['orphans'];
        $this->assertCount(1, $orphans);
        $this->assertEquals($row->newcmid, $orphans[0]['cmid']);
        $this->assertSame('manualcleanup', $orphans[0]['reason']);
    }
}
