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

use core\output\notification;
use mod_sisplay\output\migration_page;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../fixtures/supervideo_schema.php');

/**
 * Tests for the migration screen: the page data and the actions behind the buttons.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\output\migration_page
 * @covers     \mod_sisplay\local\migration\controller
 */
final class migrate_page_test extends \advanced_testcase {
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
        unset($_POST['sesskey']);
        try {
            supervideo_schema::uninstall();
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Prepares the supervideo tables and a course with an editing teacher as the current user.
     *
     * @return \stdClass The course.
     */
    private function prepare(): \stdClass {
        $this->resetAfterTest();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->setUser($teacher);

        return $course;
    }

    /**
     * Exports the data of the page.
     *
     * @param \stdClass $course The course.
     * @return \stdClass
     */
    private function export(\stdClass $course): \stdClass {
        global $PAGE;

        $PAGE->set_url('/mod/sisplay/migrate.php', ['id' => $course->id]);

        return (new migration_page($course))->export_for_template($PAGE->get_renderer('core'));
    }

    /**
     * Without a valid session key no action does anything.
     */
    public function test_migrate_page_rejects_missing_sesskey(): void {
        global $DB;

        $course = $this->prepare();
        $cm = supervideo_schema::add_activity($course);
        $controller = new controller($course);
        try {
            $controller->handle(controller::ACTION_MIGRATE, [$cm->id], 0, true);
            $this->fail('A request without sesskey must be rejected');
        } catch (\moodle_exception $e) {
            $this->assertSame('missingparam', $e->errorcode);
        }
        $_POST['sesskey'] = 'wrong';
        try {
            $controller->handle(controller::ACTION_UNDO, [], 1, true);
            $this->fail('A request with a wrong sesskey must be rejected');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidsesskey', $e->errorcode);
        }
        $this->assertSame(0, $DB->count_records('sisplay_migration'));
    }

    /**
     * Users without the capability cannot act.
     */
    public function test_actions_require_the_capability(): void {
        global $DB;

        $course = $this->prepare();
        $cm = supervideo_schema::add_activity($course);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'teacher');
        $this->setUser($teacher);
        $_POST['sesskey'] = sesskey();
        $this->expectException(\required_capability_exception::class);
        try {
            (new controller($course))->handle(controller::ACTION_MIGRATE, [$cm->id], 0, true);
        } finally {
            $this->assertSame(0, $DB->count_records('sisplay_migration'));
        }
    }

    /**
     * The migration is only queued after the confirmation, and only for migratable activities of the course.
     */
    public function test_migrate_queues_only_confirmed_migratable_activities(): void {
        global $DB;

        $course = $this->prepare();
        $good = supervideo_schema::add_activity($course);
        $bad = supervideo_schema::add_activity($course, ['origem' => 'link', 'videourl' => 'http://example.com/a.mp4']);
        $othercourse = $this->getDataGenerator()->create_course();
        $foreign = supervideo_schema::add_activity($othercourse);
        $_POST['sesskey'] = sesskey();
        $controller = new controller($course);

        $this->assertSame(
            controller::RESULT_NOT_CONFIRMED,
            $controller->handle(controller::ACTION_MIGRATE, [$good->id], 0, false)
        );
        $this->assertSame(0, $DB->count_records('sisplay_migration'));

        $this->assertSame(
            controller::RESULT_NOTHING_SELECTED,
            $controller->handle(controller::ACTION_MIGRATE, [$bad->id, $foreign->id], 0, true)
        );
        $this->assertSame(0, $DB->count_records('sisplay_migration'));

        $this->assertSame(
            controller::RESULT_QUEUED,
            $controller->handle(controller::ACTION_MIGRATE, [$good->id, $bad->id, $foreign->id], 0, true)
        );
        $rows = $DB->get_records('sisplay_migration');
        $this->assertCount(1, $rows);
        $this->assertSame((int) $good->id, (int) reset($rows)->oldcmid);
    }

    /**
     * An undo only reaches migrations of the course and returns the result of the undoer.
     */
    public function test_undo_is_limited_to_the_course_and_returns_the_undoer_result(): void {
        $course = $this->prepare();
        $cm = supervideo_schema::add_activity($course);
        $row = ledger::plan((int) $course->id, (int) $cm->id);
        $othercourse = $this->getDataGenerator()->create_course();
        $foreign = supervideo_schema::add_activity($othercourse);
        $foreignrow = ledger::plan((int) $othercourse->id, (int) $foreign->id);
        $_POST['sesskey'] = sesskey();
        $controller = new controller($course);

        // Planned and never migrated: nothing to undo.
        $this->assertSame(
            undoer::RESULT_NOT_UNDOABLE,
            $controller->handle(controller::ACTION_UNDO, [], (int) $row->id, true)
        );
        $this->expectException(\invalid_parameter_exception::class);
        $controller->handle(controller::ACTION_UNDO, [], (int) $foreignrow->id, true);
    }

    /**
     * Unknown actions are rejected.
     */
    public function test_unknown_action_is_rejected(): void {
        $course = $this->prepare();
        $_POST['sesskey'] = sesskey();
        $this->expectException(\invalid_parameter_exception::class);
        (new controller($course))->handle('drop', [], 0, true);
    }

    /**
     * Every activity that cannot be migrated is listed with its own reason, and the others are selectable.
     */
    public function test_migrate_page_lists_reason_for_each_non_migratable(): void {
        $course = $this->prepare();
        $cases = [
            'driveunsupported' => ['origem' => 'drive', 'videourl' => 'x'],
            'pandaunsupported' => ['origem' => 'pandavideo', 'videourl' => 'x'],
            'ottflixunsupported' => ['origem' => 'ottflix', 'videourl' => 'x'],
            'missingfile' => ['origem' => 'upload', 'videourl' => ''],
            'insecureurl' => ['origem' => 'embed', 'videourl' => 'http://example.com/e'],
            'invalidsource' => ['origem' => 'youtube', 'videourl' => 'not a video'],
            'unknownorigin' => ['origem' => 'weird', 'videourl' => 'x'],
        ];
        $cmids = [];
        foreach ($cases as $code => $fields) {
            $cmids[supervideo_schema::add_activity($course, $fields)->id] = $code;
        }
        $good = supervideo_schema::add_activity($course, ['autoplay' => 1, 'markers' => '[{"a":1}]', 'name' => '<b>Bold</b> name']);

        $data = $this->export($course);
        $this->assertFalse($data->unavailable);
        $byid = [];
        foreach ($data->candidates as $candidate) {
            $byid[$candidate->cmid] = $candidate;
        }
        foreach ($cmids as $cmid => $code) {
            $this->assertFalse($byid[$cmid]->migratable, $code);
            $this->assertFalse($byid[$cmid]->selectable, $code);
            $this->assertSame(get_string('migratereason_' . $code, 'mod_sisplay'), $byid[$cmid]->reasontext, $code);
        }
        $this->assertTrue($byid[$good->id]->selectable);
        $this->assertSame('Bold name', $byid[$good->id]->name);
        $warnings = array_column($byid[$good->id]->warnings, 'text');
        $this->assertContains(get_string('migratewarning_autoplaydiscarded', 'mod_sisplay'), $warnings);
        $this->assertContains(get_string('migratewarning_markersdiscarded', 'mod_sisplay'), $warnings);
    }

    /**
     * The "what happens" column follows the state of the migration: no future tense once it happened.
     */
    public function test_what_happens_follows_the_migration_state(): void {
        $course = $this->prepare();
        $cases = [
            'none' => [null, 'migratewillmigrate', 'migratewarning_'],
            'planned' => [ledger::PLANNED, 'migratewillmigrate', 'migratewarning_'],
            'undone' => [ledger::UNDONE, 'migratewillmigrate', 'migratewarning_'],
            'running' => [ledger::RUNNING, 'migratebeing', 'migratewarning_'],
            'failed' => [ledger::FAILED, 'migratefailedlabel', 'migratewarning_'],
            'done' => [ledger::DONE, 'migratealready', 'migratedwarning_'],
        ];
        $cmids = [];
        foreach ($cases as $name => [$state]) {
            $cm = supervideo_schema::add_activity($course, ['autoplay' => 1, 'markers' => '[{"a":1}]', 'name' => $name]);
            $cmids[$name] = (int) $cm->id;
            if ($state !== null) {
                $row = ledger::plan((int) $course->id, (int) $cm->id);
                if ($state !== ledger::PLANNED) {
                    ledger::set_state($row->id, $state);
                }
            }
        }

        $byid = [];
        foreach ($this->export($course)->candidates as $candidate) {
            $byid[$candidate->cmid] = $candidate;
        }
        foreach ($cases as $name => [$state, $label, $prefix]) {
            $candidate = $byid[$cmids[$name]];
            $this->assertSame(get_string($label, 'mod_sisplay'), $candidate->whatlabel, $name);
            $this->assertSame(
                [get_string($prefix . 'autoplaydiscarded', 'mod_sisplay'), get_string($prefix . 'markersdiscarded', 'mod_sisplay')],
                array_column($candidate->warnings, 'text'),
                $name
            );
        }
        $this->assertStringNotContainsString('will', get_string('migratedwarning_autoplaydiscarded', 'mod_sisplay'));
        $this->assertStringNotContainsString('will', get_string('migratedwarning_markersdiscarded', 'mod_sisplay'));
    }

    /**
     * Without the original plugin the page explains it instead of listing.
     */
    public function test_page_explains_when_the_original_plugin_is_missing(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $data = $this->export($course);
        $this->assertTrue($data->unavailable);
        $this->assertSame([], $data->candidates);
    }

    /**
     * The report sections of the engine reach the page, escaped when rendered.
     */
    public function test_report_sections_are_shown_and_escaped(): void {
        global $PAGE;

        $course = $this->prepare();
        $cm = supervideo_schema::add_activity($course);
        $row = ledger::plan((int) $course->id, (int) $cm->id);
        ledger::set_state($row->id, ledger::FAILED, 'createfailed');
        ledger::set_report($row->id, 'errors', [['reason' => 'createfailed', 'message' => '<script>alert(1)</script>']]);
        ledger::set_report($row->id, 'orphans', [['reason' => 'deletefailed', 'message' => 'x', 'time' => 1, 'cmid' => 99]]);
        ledger::set_report($row->id, 'failed', [['userid' => 7, 'reason' => 'boom']]);
        ledger::set_report($row->id, 'review', [['userid' => 8, 'reasons' => ['divergent']]]);

        $data = $this->export($course);
        $candidate = $data->candidates[0];
        $this->assertTrue($candidate->hasreport);
        $this->assertCount(1, $candidate->report->errors);
        $this->assertCount(1, $candidate->report->orphans);
        $this->assertCount(1, $candidate->report->failedusers);
        $this->assertCount(1, $candidate->report->review);
        $this->assertSame(get_string('migrationstate_failed', 'mod_sisplay'), $candidate->statelabel);

        $html = $PAGE->get_renderer('core')->render_from_template('mod_sisplay/migration_report', $data);
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)', $html);
    }

    /**
     * A done migration offers the undo; a planned one does not.
     */
    public function test_undo_is_offered_only_when_there_is_something_to_undo(): void {
        $course = $this->prepare();
        $planned = supervideo_schema::add_activity($course);
        $done = supervideo_schema::add_activity($course);
        ledger::plan((int) $course->id, (int) $planned->id);
        $row = ledger::plan((int) $course->id, (int) $done->id);
        ledger::set_state($row->id, ledger::DONE);

        $byid = [];
        foreach ($this->export($course)->candidates as $candidate) {
            $byid[$candidate->cmid] = $candidate;
        }
        $this->assertFalse($byid[$planned->id]->canundo);
        $this->assertTrue($byid[$done->id]->canundo);
        $this->assertSame((int) $row->id, $byid[$done->id]->migrationid);
        $this->assertFalse($byid[$done->id]->selectable);
    }

    /**
     * Runs a whole migration of one original activity through the engine, leaving it "done".
     *
     * @param \stdClass $course The course.
     * @return \stdClass The ledger row.
     */
    private function run_migration(\stdClass $course): \stdClass {
        global $DB;

        $cm = supervideo_schema::add_activity($course);
        $row = ledger::plan((int) $course->id, (int) $cm->id);
        ob_start();
        try {
            (new engine())->run_activity((int) $row->id);
        } finally {
            ob_end_clean();
        }

        return $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
    }

    /**
     * The undo review only sends the confirmation when it showed a loss; a loss that appears after the review is
     * caught by the undoer, nothing is undone, and the review shown again carries the confirmation.
     */
    public function test_undo_confirms_only_the_loss_shown_and_a_later_loss_needs_a_new_review(): void {
        global $DB;

        $course = $this->prepare();
        $row = $this->run_migration($course);
        $this->assertSame(ledger::DONE, $row->state);
        $_POST['sesskey'] = sesskey();
        $controller = new controller($course);

        // The review shows no loss: the button does not confirm any.
        $review = $controller->undo_review((int) $row->id);
        $this->assertSame(0, $review->params['confirmed']);
        $this->assertSame(controller::ACTION_UNDO, $review->params['action']);
        $this->assertSame((int) $row->id, $review->params['migrationid']);
        $this->assertSame(get_string('migrateundoconfirm', 'mod_sisplay'), $review->message);

        // A learner watches the new activity after the review.
        $learner = $this->getDataGenerator()->create_user();
        $DB->insert_record('sisplay_progress', (object) [
            'sisplayid' => $row->newinstance, 'userid' => $learner->id, 'intervals' => '[[0,5000]]', 'watchedms' => 5000,
            'percent' => 5, 'origin' => 'tracked', 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $this->assertSame(
            undoer::RESULT_NEEDS_CONFIRMATION,
            $controller->handle(controller::ACTION_UNDO, [], (int) $row->id, (bool) $review->params['confirmed'])
        );
        $this->assertSame(ledger::DONE, $DB->get_field('sisplay_migration', 'state', ['id' => $row->id]));
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $row->newcmid]));

        // The new review shows the loss and confirms it.
        $review = $controller->undo_review((int) $row->id);
        $this->assertSame(1, $review->params['confirmed']);
        $this->assertSame(get_string('migrateundoloss', 'mod_sisplay', 1), $review->message);
        $this->assertSame(
            undoer::RESULT_UNDONE,
            $controller->handle(controller::ACTION_UNDO, [], (int) $row->id, (bool) $review->params['confirmed'])
        );
    }

    /**
     * The undo review only reaches migrations of the course.
     */
    public function test_undo_review_is_limited_to_the_course(): void {
        $course = $this->prepare();
        $othercourse = $this->getDataGenerator()->create_course();
        $foreign = supervideo_schema::add_activity($othercourse);
        $row = ledger::plan((int) $othercourse->id, (int) $foreign->id);
        $this->expectException(\invalid_parameter_exception::class);
        (new controller($course))->undo_review((int) $row->id);
    }

    /**
     * Without the capability to manage activities nobody can migrate or undo, even with mod/sisplay:migrate.
     */
    public function test_actions_also_require_managing_activities(): void {
        global $DB;

        $course = $this->prepare();
        $cm = supervideo_schema::add_activity($course);
        $role = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('moodle/course:manageactivities', CAP_PROHIBIT, $role, \context_course::instance($course->id)->id);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertTrue(has_capability('mod/sisplay:migrate', \context_course::instance($course->id)));
        $_POST['sesskey'] = sesskey();
        $this->expectException(\required_capability_exception::class);
        try {
            (new controller($course))->handle(controller::ACTION_MIGRATE, [$cm->id], 0, true);
        } finally {
            $this->assertSame(0, $DB->count_records('sisplay_migration'));
        }
    }

    /**
     * The site course has no migration.
     */
    public function test_actions_reject_the_site_course(): void {
        global $DB;

        $this->prepare();
        $this->setAdminUser();
        $_POST['sesskey'] = sesskey();
        $site = get_course(SITEID);
        try {
            (new controller($site))->handle(controller::ACTION_MIGRATE, [1], 0, true);
            $this->fail('The site course must be rejected');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame(0, $DB->count_records('sisplay_migration'));
        }
    }

    /**
     * Every result code has a message and a notification type; unknown ones fall back to an error.
     */
    public function test_every_result_maps_to_a_message(): void {
        $this->resetAfterTest();
        $expected = [
            controller::RESULT_QUEUED => notification::NOTIFY_SUCCESS,
            controller::RESULT_NOT_CONFIRMED => notification::NOTIFY_WARNING,
            controller::RESULT_NOTHING_SELECTED => notification::NOTIFY_WARNING,
            undoer::RESULT_UNDONE => notification::NOTIFY_SUCCESS,
            undoer::RESULT_NEEDS_CONFIRMATION => notification::NOTIFY_WARNING,
            undoer::RESULT_FAILED => notification::NOTIFY_ERROR,
            undoer::RESULT_PARTIAL => notification::NOTIFY_WARNING,
            undoer::RESULT_LOCKED => notification::NOTIFY_WARNING,
            undoer::RESULT_NOT_UNDOABLE => notification::NOTIFY_INFO,
        ];
        foreach ($expected as $result => $type) {
            [$string, $actual] = controller::notification_for($result);
            $this->assertTrue(get_string_manager()->string_exists($string, 'mod_sisplay'), $result);
            $this->assertSame($type, $actual, $result);
        }
        [$string, $type] = controller::notification_for('somethingelse');
        $this->assertTrue(get_string_manager()->string_exists($string, 'mod_sisplay'));
        $this->assertSame(notification::NOTIFY_ERROR, $type);
    }

    /**
     * Names, source labels and report texts are escaped exactly once.
     */
    public function test_name_source_and_reasons_are_escaped_once(): void {
        global $PAGE;

        $course = $this->prepare();
        $cm = supervideo_schema::add_activity($course, [
            'name' => 'A & B',
            'origem' => '<b>x</b>',
            'videourl' => 'x',
        ]);
        $row = ledger::plan((int) $course->id, (int) $cm->id);
        ledger::set_state($row->id, ledger::SKIPPED);
        ledger::set_report($row->id, 'notmigratable', [['cmid' => $cm->id, 'reason' => '<b>weird</b>']]);

        $data = $this->export($course);
        $this->assertSame('A & B', $data->candidates[0]->name);
        $html = $PAGE->get_renderer('core')->render_from_template('mod_sisplay/migration_report', $data);
        $this->assertStringContainsString('A &amp; B', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);
        $this->assertStringNotContainsString('<b>x</b>', $html);
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>weird', $html);
        $this->assertStringContainsString('&lt;b&gt;weird', $html);
    }

    /**
     * The checkboxes are in the rows of the list, each labelled, and the undo buttons name their activity.
     */
    public function test_rows_have_checkboxes_and_labelled_buttons(): void {
        global $PAGE;

        $course = $this->prepare();
        $one = supervideo_schema::add_activity($course, ['name' => 'First video']);
        $two = supervideo_schema::add_activity($course, ['name' => 'Second video']);
        $row = ledger::plan((int) $course->id, (int) $two->id);
        ledger::set_state($row->id, ledger::DONE);

        $data = $this->export($course);
        $this->assertTrue($data->hasselectable);
        $html = $PAGE->get_renderer('core')->render_from_template('mod_sisplay/migration_report', $data);
        $this->assertSame(1, substr_count($html, 'name="cmids[]"'));
        $this->assertStringContainsString('value="' . $one->id . '"', $html);
        $this->assertSame(1, preg_match('/<label[^>]*for="mod_sisplay-cm-' . $one->id . '"[^>]*>[^<]*First video/', $html));
        $pattern = '/name="undo"[^>]*value="' . $row->id . '"[^>]*>.*?visually-hidden[^>]*>\s*Second video/s';
        $this->assertSame(1, preg_match($pattern, $html));
        $this->assertSame(1, substr_count($html, '<form '));
    }

    /**
     * The undo is offered for a failed migration that created a module and for an undone one with orphans.
     */
    public function test_undo_offered_for_failed_with_new_module_and_undone_with_orphans(): void {
        global $DB;

        $course = $this->prepare();
        $failednew = supervideo_schema::add_activity($course);
        $failednone = supervideo_schema::add_activity($course);
        $undoneorphan = supervideo_schema::add_activity($course);
        $undoneclean = supervideo_schema::add_activity($course);

        $row = ledger::plan((int) $course->id, (int) $failednew->id);
        ledger::set_state($row->id, ledger::FAILED, 'x');
        $DB->set_field('sisplay_migration', 'newcmid', 4242, ['id' => $row->id]);
        $row = ledger::plan((int) $course->id, (int) $failednone->id);
        ledger::set_state($row->id, ledger::FAILED, 'x');
        $row = ledger::plan((int) $course->id, (int) $undoneorphan->id);
        ledger::set_state($row->id, ledger::UNDONE);
        ledger::set_report($row->id, 'orphans', [['reason' => 'deletefailed', 'message' => 'x', 'time' => 1, 'cmid' => 9]]);
        $row = ledger::plan((int) $course->id, (int) $undoneclean->id);
        ledger::set_state($row->id, ledger::UNDONE);

        $byid = [];
        foreach ($this->export($course)->candidates as $candidate) {
            $byid[$candidate->cmid] = $candidate;
        }
        $this->assertTrue($byid[$failednew->id]->canundo);
        $this->assertFalse($byid[$failednone->id]->canundo);
        $this->assertTrue($byid[$undoneorphan->id]->canundo);
        $this->assertFalse($byid[$undoneclean->id]->canundo);
        $this->assertTrue($byid[$undoneorphan->id]->report->hasorphans);
    }
}
