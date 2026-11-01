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

use mod_sisplay\task\migrate_course;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../fixtures/supervideo_schema.php');

/**
 * Tests for the migration engine and its ad hoc task.
 *
 * Learners are not enrolled: the rows of the original activity are inserted directly.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\local\migration\engine
 * @covers     \mod_sisplay\task\migrate_course
 */
final class engine_test extends \advanced_testcase {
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
        try {
            supervideo_schema::uninstall();
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Installs the supervideo tables and creates a course.
     *
     * @return \stdClass The course.
     */
    private function setup_course(): \stdClass {
        $this->setAdminUser();
        supervideo_schema::install();

        return $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
    }

    /**
     * Runs an activity, discarding the progress lines the engine prints.
     *
     * @param int $migrationid The ledger row id.
     * @param engine|null $engine The engine to use.
     */
    private function run_quietly(int $migrationid, ?engine $engine = null): void {
        ob_start();
        try {
            ($engine ?? new engine())->run_activity($migrationid);
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Inserts a supervideo_view row.
     *
     * @param \stdClass $cm The original course module.
     * @param int $userid The user.
     * @param int $buckets Number of buckets set, from 1.
     * @param int $percent The native percent.
     * @param int $duration The duration in seconds.
     */
    private function add_view(\stdClass $cm, int $userid, int $buckets, int $percent, int $duration = 100): void {
        global $DB;
        $DB->insert_record('supervideo_view', (object) [
            'cm_id' => $cm->id,
            'user_id' => $userid,
            'currenttime' => $buckets,
            'duration' => $duration,
            'percent' => $percent,
            // The real format: a JSON list whose index is the bucket, index 0 padded.
            'map' => json_encode(array_merge([0], array_fill(0, $buckets, 1))),
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Creating the planned rows enqueues one ad hoc task per course, and queueing again adds none.
     */
    public function test_queue_creates_one_adhoc_task_per_course(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $course = $this->setup_course();
        $other = $this->getDataGenerator()->create_course();
        $cm1 = supervideo_schema::add_activity($course);
        $cm2 = supervideo_schema::add_activity($course);
        $cm3 = supervideo_schema::add_activity($other);

        engine::queue($course->id, [$cm1->id, $cm2->id], $USER->id);
        engine::queue($course->id, [$cm1->id], $USER->id);
        engine::queue($other->id, [$cm3->id], $USER->id);

        $this->assertEquals(2, $DB->count_records('sisplay_migration', ['courseid' => $course->id, 'state' => ledger::PLANNED]));
        $this->assertEquals(1, $DB->count_records('sisplay_migration', ['courseid' => $other->id]));
        $tasks = \core\task\manager::get_adhoc_tasks(migrate_course::class);
        $this->assertCount(2, $tasks);
        $courseids = array_map(static fn($task) => (int) $task->get_custom_data()->courseid, $tasks);
        $this->assertEqualsCanonicalizing([(int) $course->id, (int) $other->id], $courseids);
        foreach ($tasks as $task) {
            $this->assertEquals($USER->id, $task->get_userid());
        }
    }

    /**
     * An original that does not belong to the course is refused and nothing is planned.
     */
    public function test_queue_refuses_a_module_of_another_course(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $course = $this->setup_course();
        $other = $this->getDataGenerator()->create_course();
        $cm = supervideo_schema::add_activity($other);

        try {
            engine::queue($course->id, [$cm->id], $USER->id);
            $this->fail('Expected an exception');
        } catch (\invalid_parameter_exception $e) {
            $this->assertEquals(0, $DB->count_records('sisplay_migration'));
        }
    }

    /**
     * The new module comes first, then the learners, then the repointing, then the state "done"; each step is
     * checked by its effects, not only by its label.
     */
    public function test_run_activity_follows_the_fixed_order(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->setup_course();
        $cm = supervideo_schema::add_activity($course);
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($cm, $user->id, 50, 50);
        $row = ledger::plan($course->id, $cm->id);

        $steps = [];
        $engine = new engine(function (string $step, int $migrationid) use (&$steps, $DB, $cm, $user): void {
            $row = $DB->get_record('sisplay_migration', ['id' => $migrationid], '*', MUST_EXIST);
            $effects = [
                'state' => $row->state,
                'newcm' => (bool) $row->newcmid,
                'progress' => $row->newinstance &&
                    $DB->record_exists('sisplay_progress', ['sisplayid' => $row->newinstance, 'userid' => $user->id]),
                'hidden' => !$DB->get_field('course_modules', 'visible', ['id' => $cm->id]),
                'repointed' => isset(ledger::get_snapshot($migrationid)['repointed']),
            ];
            $steps[$step] = $effects;
            $steps['order'][] = $step;
        });
        $this->run_quietly($row->id, $engine);

        $this->assertSame(['activity', 'user', 'repoint', 'done'], $steps['order']);
        $this->assertSame(
            ['state' => 'running', 'newcm' => true, 'progress' => false, 'hidden' => true, 'repointed' => false],
            $steps['activity']
        );
        $this->assertSame(
            ['state' => 'running', 'newcm' => true, 'progress' => true, 'hidden' => true, 'repointed' => false],
            $steps['user']
        );
        $this->assertSame(
            ['state' => 'running', 'newcm' => true, 'progress' => true, 'hidden' => true, 'repointed' => true],
            $steps['repoint']
        );
        $this->assertSame('done', $steps['done']['state']);
    }

    /**
     * Uses the lock factory of the database records, whose locks are not reentrant inside one connection (the
     * MySQL one is), so that a lock held by the test blocks the engine as another process would.
     */
    private function use_non_reentrant_locks(): void {
        global $CFG;
        $CFG->lock_factory = '\\core\\lock\\db_record_lock_factory';
    }

    /**
     * A migration whose lock is held elsewhere is not run and not changed.
     */
    public function test_locked_migration_is_skipped_untouched(): void {
        global $DB;
        $this->resetAfterTest();
        $this->use_non_reentrant_locks();
        $course = $this->setup_course();
        $cm = supervideo_schema::add_activity($course);
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($cm, $user->id, 50, 50);
        $row = ledger::plan($course->id, $cm->id);
        $modules = $DB->count_records('course_modules');
        $before = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);

        $lock = \core\lock\lock_config::get_lock_factory('mod_sisplay_migration')
            ->get_lock(engine::lock_resource($row->id), 1);
        $this->assertNotFalse($lock);
        try {
            $this->run_quietly($row->id);
        } finally {
            $lock->release();
        }

        $this->assertEquals($before, $DB->get_record('sisplay_migration', ['id' => $row->id]));
        $this->assertEquals($modules, $DB->count_records('course_modules'));
        $this->assertFalse($DB->record_exists('sisplay_progress', []));
    }

    /**
     * A second run of the same migration started while the first one is working does nothing.
     */
    public function test_concurrent_run_does_not_duplicate(): void {
        global $DB;
        $this->resetAfterTest();
        $this->use_non_reentrant_locks();
        $course = $this->setup_course();
        $cm = supervideo_schema::add_activity($course);
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($cm, $user->id, 50, 50);
        $row = ledger::plan($course->id, $cm->id);
        $modules = $DB->count_records('course_modules');

        $engine = new engine(function (string $step, int $migrationid): void {
            if ($step === engine::STEP_ACTIVITY) {
                // Another process picks the same row while this one holds it.
                $this->run_quietly($migrationid);
            }
        });
        $this->run_quietly($row->id, $engine);

        $done = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
        $this->assertSame(ledger::DONE, $done->state);
        $this->assertEquals($modules + 1, $DB->count_records('course_modules'));
        $this->assertEquals(1, $DB->count_records('sisplay_progress', ['sisplayid' => $done->newinstance]));
        $this->assertSame(1, engine::report($row->id)['migrated']);
    }

    /**
     * Queueing inside a transaction is refused.
     */
    public function test_queue_inside_a_transaction_is_refused(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $course = $this->setup_course();
        $cm = supervideo_schema::add_activity($course);

        $transaction = $DB->start_delegated_transaction();
        try {
            engine::queue($course->id, [$cm->id], $USER->id);
            $this->fail('Expected an exception');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('transaction', $e->getMessage());
        }
        $transaction->allow_commit();
        $this->assertEquals(0, $DB->count_records('sisplay_migration'));
    }

    /**
     * Queueing for a course that does not exist is refused.
     */
    public function test_queue_refuses_a_missing_course(): void {
        global $USER;
        $this->resetAfterTest();
        $this->setup_course();

        $this->expectException(\invalid_parameter_exception::class);
        engine::queue(999999, [], $USER->id);
    }

    /**
     * The task finishes rows left "running" (a process that died) and "failed" ones, and never "done" ones.
     */
    public function test_task_resumes_running_and_failed_but_not_done(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->setup_course();
        $running = ledger::plan($course->id, supervideo_schema::add_activity($course)->id);
        $failed = ledger::plan($course->id, supervideo_schema::add_activity($course)->id);
        $done = ledger::plan($course->id, supervideo_schema::add_activity($course)->id);
        ledger::set_state($running->id, ledger::RUNNING);
        ledger::set_state($failed->id, ledger::FAILED, 'createfailed');
        ledger::set_state($done->id, ledger::DONE);
        $modules = $DB->count_records('course_modules');

        $task = new migrate_course();
        $task->set_custom_data(['courseid' => $course->id]);
        ob_start();
        $task->execute();
        ob_end_clean();

        $this->assertSame(ledger::DONE, $DB->get_field('sisplay_migration', 'state', ['id' => $running->id]));
        $this->assertSame(ledger::DONE, $DB->get_field('sisplay_migration', 'state', ['id' => $failed->id]));
        $this->assertEquals(0, $DB->get_field('sisplay_migration', 'newcmid', ['id' => $done->id]));
        $this->assertEquals($modules + 2, $DB->count_records('course_modules'));
    }

    /**
     * The new module and the learner progress exist after a run, and the state is "done".
     */
    public function test_run_activity_migrates_everything(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->setup_course();
        $cm = supervideo_schema::add_activity($course, ['autoplay' => 1]);
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($cm, $user->id, 50, 50);
        $row = ledger::plan($course->id, $cm->id);

        $this->run_quietly($row->id);

        $row = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
        $this->assertSame(ledger::DONE, $row->state);
        $this->assertNotEmpty($row->newcmid);
        $this->assertTrue($DB->record_exists('sisplay_progress', ['sisplayid' => $row->newinstance, 'userid' => $user->id]));
        $report = engine::report($row->id);
        $this->assertSame(1, $report['migrated']);
        $this->assertSame('autoplaydiscarded', $report['warnings'][0]['code']);
    }

    /**
     * Undoing and migrating again starts a new report: the counters of the previous run are not added up.
     */
    public function test_migrating_again_after_undo_restarts_the_run_report(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $course = $this->setup_course();
        $cm = supervideo_schema::add_activity($course, ['autoplay' => 1]);
        $users = [$this->getDataGenerator()->create_user(), $this->getDataGenerator()->create_user()];
        foreach ($users as $user) {
            $this->add_view($cm, $user->id, 50, 50);
        }
        $row = ledger::plan($course->id, $cm->id);
        $this->run_quietly($row->id);
        $this->assertSame(2, engine::report($row->id)['migrated']);
        // Leftovers of the first run in the sections that belong to a run.
        ledger::set_report($row->id, 'failed', [['userid' => $users[0]->id, 'reason' => 'old']]);
        ledger::set_report($row->id, 'review', [['userid' => $users[1]->id, 'reasons' => ['old']]]);

        $this->assertSame('undone', (new undoer())->undo($row->id, true));
        engine::queue($course->id, [$cm->id], $USER->id);
        $this->run_quietly($row->id);

        $this->assertSame(ledger::DONE, $DB->get_field('sisplay_migration', 'state', ['id' => $row->id]));
        $report = engine::report($row->id);
        $this->assertSame(2, $report['migrated']);
        $this->assertSame([], $report['failedusers']);
        $this->assertSame([], $report['review']);
        $this->assertCount(1, $report['warnings']);
        $this->assertSame('autoplaydiscarded', $report['warnings'][0]['code']);
        // The history of the undo is kept.
        $this->assertNotEmpty(ledger::get_report($row->id)['undone']);

        // Rerunning without an undo (resuming) does not add up either.
        ledger::set_state($row->id, ledger::FAILED, 'x');
        $this->run_quietly($row->id);
        $this->assertSame(2, engine::report($row->id)['migrated']);
    }

    /**
     * A learner that cannot be migrated is reported and the others are migrated.
     */
    public function test_one_failing_user_does_not_stop_the_batch(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->setup_course();
        $cm = supervideo_schema::add_activity($course);
        $first = $this->getDataGenerator()->create_user();
        $broken = $this->getDataGenerator()->create_user();
        $last = $this->getDataGenerator()->create_user();
        foreach ([$first, $broken, $last] as $user) {
            $this->add_view($cm, $user->id, 50, 50);
        }
        $DB->set_field('user', 'deleted', 1, ['id' => $broken->id]);
        $row = ledger::plan($course->id, $cm->id);

        $this->run_quietly($row->id);

        $row = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
        $this->assertSame(ledger::DONE, $row->state);
        $this->assertTrue($DB->record_exists('sisplay_progress', ['sisplayid' => $row->newinstance, 'userid' => $first->id]));
        $this->assertTrue($DB->record_exists('sisplay_progress', ['sisplayid' => $row->newinstance, 'userid' => $last->id]));
        $this->assertFalse($DB->record_exists('sisplay_progress', ['sisplayid' => $row->newinstance, 'userid' => $broken->id]));
        $report = engine::report($row->id);
        $this->assertSame(2, $report['migrated']);
        $this->assertCount(1, $report['failedusers']);
        $this->assertEquals($broken->id, $report['failedusers'][0]['userid']);
    }

    /**
     * A run that failed creating the module can be run again and leaves one module and one progress row.
     */
    public function test_failed_run_can_be_rerun_without_duplicates(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->setup_course();
        $cm = supervideo_schema::add_activity($course);
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($cm, $user->id, 50, 50);
        $row = ledger::plan($course->id, $cm->id);
        $modules = $DB->count_records('course_modules');

        activity_migrator::$aftercreatehook = static function (): void {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', 'boom');
        };
        $this->run_quietly($row->id);
        $failed = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
        $this->assertSame(ledger::FAILED, $failed->state);
        $this->assertSame('createfailed', $failed->reason);
        $this->assertEquals($modules, $DB->count_records('course_modules'));

        activity_migrator::$aftercreatehook = null;
        $this->run_quietly($row->id);
        $this->run_quietly($row->id);

        $done = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
        $this->assertSame(ledger::DONE, $done->state);
        $this->assertNull($done->reason);
        $this->assertEquals($modules + 1, $DB->count_records('course_modules'));
        $this->assertEquals(1, $DB->count_records('sisplay_progress', ['sisplayid' => $done->newinstance]));
        $this->assertSame(1, engine::report($row->id)['migrated']);
    }

    /**
     * A failure while repointing marks the migration as failed and a rerun finishes it.
     */
    public function test_repoint_failure_marks_failed_and_can_be_rerun(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->setup_course();
        $cm = supervideo_schema::add_activity($course);
        $row = ledger::plan($course->id, $cm->id);

        repointer::$beforecommithook = static function (): void {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', 'boom');
        };
        $this->run_quietly($row->id);
        $this->assertSame('repointfailed', $DB->get_field('sisplay_migration', 'reason', ['id' => $row->id]));
        $this->assertSame(ledger::FAILED, $DB->get_field('sisplay_migration', 'state', ['id' => $row->id]));

        repointer::$beforecommithook = null;
        $this->run_quietly($row->id);
        $this->assertSame(ledger::DONE, $DB->get_field('sisplay_migration', 'state', ['id' => $row->id]));
    }

    /**
     * Each section of the report is filled, with a reason where one applies.
     */
    public function test_report_lists_each_section_with_reasons(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->setup_course();
        $cm = supervideo_schema::add_activity($course);
        // The old grade item without a new one makes the repointing warn.
        supervideo_schema::add_grade_item($cm, 'VID');
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'content' => '<a href="/mod/supervideo/view.php?id=' . $cm->id . '">watch</a>',
        ]);
        $role = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
        assign_capability('moodle/course:view', CAP_PROHIBIT, $role->id, \context_module::instance($cm->id)->id, true);
        $migrated = $this->getDataGenerator()->create_user();
        $review = $this->getDataGenerator()->create_user();
        $failing = $this->getDataGenerator()->create_user();
        $this->add_view($cm, $migrated->id, 50, 50);
        $this->add_view($cm, $review->id, 100, 20, 200);
        $this->add_view($cm, $failing->id, 50, 50);
        $DB->set_field('user', 'deleted', 1, ['id' => $failing->id]);
        $row = ledger::plan($course->id, $cm->id);

        $this->run_quietly($row->id);
        $report = engine::report($row->id);

        $this->assertEqualsCanonicalizing(
            ['migrated', 'review', 'notmigratable', 'warnings', 'links', 'roleoverrides', 'failedusers', 'errors',
                'orphans'],
            array_keys($report)
        );
        $this->assertSame(1, $report['migrated']);
        $this->assertCount(1, $report['review']);
        $this->assertEquals($review->id, $report['review'][0]['userid']);
        $this->assertNotEmpty($report['review'][0]['reasons']);
        $this->assertCount(1, $report['failedusers']);
        $this->assertEquals($failing->id, $report['failedusers'][0]['userid']);
        $this->assertNotEmpty($report['failedusers'][0]['reason']);
        $this->assertSame('single_gradeitem', $report['warnings'][0]['code']);
        $this->assertEquals($page->cmid, $report['links'][0]['cmid']);
        $this->assertSame('moodle/course:view', $report['roleoverrides'][0]['capability']);
        $this->assertSame([], $report['notmigratable']);
        $this->assertSame([], $report['errors']);
        $this->assertSame([], $report['orphans']);
    }

    /**
     * The report shows the errors and the modules left behind by an undo (orphans).
     */
    public function test_report_lists_errors_and_orphans(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $row = ledger::plan($course->id, 777);
        $orphan = ['reason' => 'manualcleanup', 'message' => 'm', 'time' => 1, 'cmid' => 5];
        $error = ['reason' => 'undofailed', 'message' => 'e', 'time' => 1, 'cmid' => 0];
        ledger::set_report($row->id, 'orphans', [$orphan]);
        ledger::set_report($row->id, 'errors', [$error]);

        $report = engine::report($row->id);

        $this->assertSame([$orphan], $report['orphans']);
        $this->assertSame([$error], $report['errors']);
    }

    /**
     * An activity that cannot be migrated is skipped with a reason and never touched.
     */
    public function test_notmigratable_activity_is_never_touched(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->setup_course();
        // An uploaded video whose file does not exist.
        $cm = supervideo_schema::add_activity($course, ['origem' => 'upload', 'videourl' => '', 'idnumber' => 'KEEP']);
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($cm, $user->id, 50, 50);
        $row = ledger::plan($course->id, $cm->id);
        $before = $DB->get_record('course_modules', ['id' => $cm->id], '*', MUST_EXIST);
        $modules = $DB->count_records('course_modules');

        $this->run_quietly($row->id);

        $row = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
        $this->assertSame(ledger::SKIPPED, $row->state);
        $this->assertSame('missingfile', $row->reason);
        $this->assertEquals(0, $row->newcmid);
        $this->assertEquals($before, $DB->get_record('course_modules', ['id' => $cm->id]));
        $this->assertEquals($modules, $DB->count_records('course_modules'));
        $this->assertFalse($DB->record_exists('sisplay_progress', []));
        $report = engine::report($row->id);
        $this->assertSame([['cmid' => (int) $cm->id, 'reason' => 'missingfile']], $report['notmigratable']);
        $this->assertSame(0, $report['migrated']);
    }

    /**
     * After the run the original stays hidden and is marked, its record otherwise unchanged.
     */
    public function test_original_stays_hidden_and_marked_after_done(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->setup_course();
        $cm = supervideo_schema::add_activity($course, ['idnumber' => 'VID1']);
        $row = ledger::plan($course->id, $cm->id);

        $this->run_quietly($row->id);
        $this->run_quietly($row->id);

        $row = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
        $old = $DB->get_record('course_modules', ['id' => $cm->id], '*', MUST_EXIST);
        $this->assertEquals(0, $old->visible);
        $this->assertSame('', (string) $old->idnumber);
        $this->assertSame('VID1', $DB->get_field('course_modules', 'idnumber', ['id' => $row->newcmid]));
        $this->assertTrue($DB->record_exists('supervideo', ['id' => $old->instance]));
        $this->assertSame(1, ledger::get_snapshot($row->id)['visible']);
        $this->assertSame(ledger::DONE, $row->state);
    }

    /**
     * A graded original without any learner: the engine gives the new grade item the place of the old one. The new
     * item exists, is visible as the original item was before the hiding, has the idnumber of the old one, and the
     * old one leaves the course total (Natural), with no "single_gradeitem" warning.
     */
    public function test_graded_original_without_learners_hands_over_its_grade_item(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->setup_course();
        $cm = supervideo_schema::add_activity($course, ['grade_approval' => 1, 'idnumber' => 'VID1']);
        $oldgi = supervideo_schema::add_grade_item($cm, 'VID1', ['gradepass' => 70]);
        $row = ledger::plan($course->id, $cm->id);

        $this->run_quietly($row->id);

        $row = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
        $this->assertSame(ledger::DONE, $row->state);
        $codes = array_column(engine::report($row->id)['warnings'], 'code');
        $this->assertNotContains('single_gradeitem', $codes);
        $new = $DB->get_record('grade_items', ['itemmodule' => 'sisplay', 'iteminstance' => $row->newinstance, 'itemnumber' => 0]);
        $this->assertNotFalse($new);
        $this->assertSame('VID1', $new->idnumber);
        $this->assertEquals(0, $new->hidden);
        $this->assertEquals(70, $new->gradepass);
        $old = $DB->get_record('grade_items', ['id' => $oldgi], '*', MUST_EXIST);
        $this->assertNull($old->idnumber);
        $this->assertNotEquals(0, $old->hidden);
        // Natural: the old item is kept but weighs nothing in the course total.
        $this->assertEquals(1, $old->weightoverride);
        $this->assertEquals(0, $old->aggregationcoef2);
    }

    /**
     * Done and undone migrations are not run again; queueing resets only the ones that can be rerun.
     */
    public function test_done_and_undone_are_not_rerun_and_queue_replans_undone(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $course = $this->setup_course();
        $cm1 = supervideo_schema::add_activity($course);
        $cm2 = supervideo_schema::add_activity($course);
        $done = ledger::plan($course->id, $cm1->id);
        $undone = ledger::plan($course->id, $cm2->id);
        ledger::set_state($done->id, ledger::DONE);
        ledger::set_state($undone->id, ledger::UNDONE);
        $modules = $DB->count_records('course_modules');

        $this->run_quietly($done->id);
        $this->run_quietly($undone->id);
        $this->assertEquals($modules, $DB->count_records('course_modules'));
        $this->assertSame(ledger::UNDONE, $DB->get_field('sisplay_migration', 'state', ['id' => $undone->id]));

        engine::queue($course->id, [$cm1->id, $cm2->id], $USER->id);
        $this->assertSame(ledger::DONE, $DB->get_field('sisplay_migration', 'state', ['id' => $done->id]));
        $this->assertSame(ledger::PLANNED, $DB->get_field('sisplay_migration', 'state', ['id' => $undone->id]));
    }

    /**
     * Without the tables of the original plugin the migration fails with a reason and no exception.
     */
    public function test_missing_supervideo_is_a_state_error(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->setup_course();
        $cm = supervideo_schema::add_activity($course);
        $row = ledger::plan($course->id, $cm->id);
        $DB->get_manager()->drop_table(new \xmldb_table('supervideo_view'));

        $this->run_quietly($row->id);

        $row = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
        $this->assertSame(ledger::FAILED, $row->state);
        $this->assertSame('supervideomissing', $row->reason);
        $this->assertEquals(0, $row->newcmid);
        $this->assertEquals(0, engine::report($row->id)['migrated']);
    }

    /**
     * The task processes the planned migrations of its course only, and reports the progress.
     */
    public function test_task_processes_the_planned_migrations_of_its_course(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $course = $this->setup_course();
        $other = $this->getDataGenerator()->create_course();
        $cm1 = supervideo_schema::add_activity($course);
        $cm2 = supervideo_schema::add_activity($course);
        $cm3 = supervideo_schema::add_activity($other);
        engine::queue($course->id, [$cm1->id, $cm2->id], $USER->id);
        $otherrow = ledger::plan($other->id, $cm3->id);

        $tasks = \core\task\manager::get_adhoc_tasks(migrate_course::class);
        $this->assertCount(1, $tasks);
        $task = reset($tasks);
        $this->assertNotEmpty($task->get_name());
        ob_start();
        $task->execute();
        $output = ob_get_clean();

        $this->assertEquals(2, $DB->count_records('sisplay_migration', ['courseid' => $course->id, 'state' => ledger::DONE]));
        $this->assertSame(ledger::PLANNED, $DB->get_field('sisplay_migration', 'state', ['id' => $otherrow->id]));
        $this->assertStringContainsString((string) $cm1->id, $output);
    }

    /**
     * The sanity check of the lock tests: the factory in use is the non reentrant one. The change of $CFG is
     * undone by resetAfterTest, which the test cases call before changing it.
     */
    public function test_lock_tests_use_the_database_record_factory(): void {
        $this->resetAfterTest();
        $this->use_non_reentrant_locks();

        $this->assertSame('\\core\\lock\\db_record_lock_factory', \core\lock\lock_config::get_lock_factory_class());
        $factory = \core\lock\lock_config::get_lock_factory(engine::LOCK_TYPE);
        $first = $factory->get_lock('sanity', 0);
        $this->assertNotFalse($first);
        $this->assertFalse($factory->get_lock('sanity', 0));
        $first->release();
    }

    /**
     * An unexpected failure is recorded only while holding the lock of the row.
     */
    public function test_unexpected_failure_is_not_recorded_when_the_row_is_locked(): void {
        global $DB;
        $this->resetAfterTest();
        $this->use_non_reentrant_locks();
        $course = $this->setup_course();
        $row = ledger::plan($course->id, supervideo_schema::add_activity($course)->id);
        ledger::set_state($row->id, ledger::RUNNING);
        $before = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
        $error = new \RuntimeException('boom');

        $lock = \core\lock\lock_config::get_lock_factory(engine::LOCK_TYPE)->get_lock(engine::lock_resource($row->id), 1);
        $this->assertNotFalse($lock);
        try {
            ob_start();
            (new engine())->record_unexpected_failure($row->id, $error);
            ob_end_clean();
        } finally {
            $lock->release();
        }
        $this->assertEquals($before, $DB->get_record('sisplay_migration', ['id' => $row->id]));

        ob_start();
        (new engine())->record_unexpected_failure($row->id, $error);
        ob_end_clean();
        $after = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
        $this->assertSame(ledger::FAILED, $after->state);
        $this->assertSame('unexpected', $after->reason);
    }

    /**
     * A finished row is not marked as failed by a late unexpected error.
     */
    public function test_unexpected_failure_does_not_touch_a_done_row(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->setup_course();
        $row = ledger::plan($course->id, supervideo_schema::add_activity($course)->id);
        ledger::set_state($row->id, ledger::DONE);

        ob_start();
        (new engine())->record_unexpected_failure($row->id, new \RuntimeException('late'));
        ob_end_clean();

        $this->assertSame(ledger::DONE, $DB->get_field('sisplay_migration', 'state', ['id' => $row->id]));
    }

    /**
     * Steps where the process can die after the new module exists.
     *
     * @return array[]
     */
    public static function crash_step_provider(): array {
        return [
            'after the module is created' => [engine::STEP_ACTIVITY],
            'after a learner is migrated' => [engine::STEP_USER],
        ];
    }

    /**
     * A run that dies halfway leaves the row "running"; the task resumes it with one module and one progress row.
     *
     * @dataProvider crash_step_provider
     * @param string $step The step where the observer throws.
     */
    public function test_crash_leaves_running_and_task_resumes_without_duplicates(string $step): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->setup_course();
        $cm = supervideo_schema::add_activity($course);
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($cm, $user->id, 50, 50);
        $row = ledger::plan($course->id, $cm->id);

        $crashing = new engine(static function (string $current) use ($step): void {
            if ($current === $step) {
                throw new \RuntimeException('process died');
            }
        });
        try {
            $this->run_quietly($row->id, $crashing);
            $this->fail('Expected the crash');
        } catch (\RuntimeException $e) {
            $this->assertSame('process died', $e->getMessage());
        }
        $this->assertSame(ledger::RUNNING, $DB->get_field('sisplay_migration', 'state', ['id' => $row->id]));
        $this->assertNotEmpty($DB->get_field('sisplay_migration', 'newcmid', ['id' => $row->id]));

        $task = new migrate_course();
        $task->set_custom_data(['courseid' => $course->id]);
        ob_start();
        $task->execute();
        ob_end_clean();

        $done = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
        $this->assertSame(ledger::DONE, $done->state);
        $this->assertEquals(1, $DB->count_records_sql(
            "SELECT COUNT(1) FROM {course_modules} cm JOIN {modules} m ON m.id = cm.module
              WHERE m.name = 'sisplay' AND cm.course = ?",
            [$course->id]
        ));
        $this->assertEquals(1, $DB->count_records('sisplay', ['course' => $course->id]));
        $this->assertEquals(1, $DB->count_records('sisplay_progress', ['sisplayid' => $done->newinstance]));
        $this->assertSame(1, engine::report($row->id)['migrated']);
    }

    /**
     * An exception that escapes the engine inside the task marks the row failed, and the next task run finishes it.
     *
     * @dataProvider crash_step_provider
     * @param string $step The step where the observer throws.
     */
    public function test_task_records_unexpected_error_and_next_run_finishes(string $step): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->setup_course();
        $cm = supervideo_schema::add_activity($course);
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($cm, $user->id, 50, 50);
        $row = ledger::plan($course->id, $cm->id);

        $crashing = new engine(static function (string $current) use ($step): void {
            if ($current === $step) {
                throw new \RuntimeException('unexpected');
            }
        });
        $task = new class ($crashing) extends migrate_course {
            /** @var engine The engine to use. */
            private engine $engine;

            /**
             * Creates the task with a given engine.
             *
             * @param engine $engine The engine.
             */
            public function __construct(engine $engine) {
                $this->engine = $engine;
            }

            #[\Override]
            protected function create_engine(): engine {
                return $this->engine;
            }
        };
        $task->set_custom_data(['courseid' => $course->id]);
        ob_start();
        $task->execute();
        ob_end_clean();
        $failed = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
        $this->assertSame(ledger::FAILED, $failed->state);
        $this->assertSame('unexpected', $failed->reason);

        $next = new migrate_course();
        $next->set_custom_data(['courseid' => $course->id]);
        ob_start();
        $next->execute();
        ob_end_clean();

        $done = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
        $this->assertSame(ledger::DONE, $done->state);
        $this->assertEquals(1, $DB->count_records('sisplay', ['course' => $course->id]));
        $this->assertEquals(1, $DB->count_records('sisplay_progress', ['sisplayid' => $done->newinstance]));
    }
}
