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

use stdClass;

/**
 * Runs the migration of the original supervideo activities of a course, one activity at a time.
 *
 * The order for each activity is fixed: new course module, then the learners, then the repointing, then the
 * state "done". The state is "running" meanwhile. It becomes "failed" only when the creation of the new
 * module or the repointing fails; a learner that fails is listed in the report and the batch goes on.
 * A state "done" or "undone" is never run again: "undone" goes back to "planned" only by a new call of
 * {@see self::queue()}. A "failed" or an interrupted ("running") activity is run again by the task, and
 * every step is idempotent, so nothing is duplicated.
 *
 * Each activity is run under a lock named after its ledger row, so two tasks never work on the same row.
 * A row left "running" is only resumed when the lock can be taken, which means that the process that was
 * running it is gone.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class engine {
    /** @var string Observer step: the new course module exists. */
    public const STEP_ACTIVITY = 'activity';

    /** @var string Observer step: one learner was processed. */
    public const STEP_USER = 'user';

    /** @var string Observer step: the references were repointed. */
    public const STEP_REPOINT = 'repoint';

    /** @var string Observer step: the state was set to "done". */
    public const STEP_DONE = 'done';

    /** @var string The lock type of the migrations. */
    public const LOCK_TYPE = 'mod_sisplay_migration';

    /** @var int Seconds to wait for the lock of a migration before skipping it. */
    private const LOCK_TIMEOUT = 2;

    /** @var int Progress is printed every this many learners. */
    private const PROGRESS_EVERY = 50;

    /** @var string[] Messages of the warnings that come from the mapping of the original activity. */
    private const MAPPING_WARNINGS = [
        'autoplaydiscarded' => 'Autoplay is not supported by SIS Play and was discarded.',
        'markersdiscarded' => 'Markers are not supported by SIS Play and were discarded.',
    ];

    /** @var \Closure|null Called after each step with the step name and the ledger row id. */
    private ?\Closure $observer;

    /**
     * Creates the engine.
     *
     * @param callable|null $observer Optional, called as (string $step, int $migrationid) after each step of an activity.
     */
    public function __construct(?callable $observer = null) {
        $this->observer = $observer === null ? null : \Closure::fromCallable($observer);
    }

    /**
     * Plans the migration of the given original modules and queues the task of the course.
     *
     * It must not be called inside a transaction: a failed insert aborts a PostgreSQL transaction.
     * Rows that are "failed", "undone" or "skipped" go back to "planned"; "done" ones are left alone. Only one
     * pending task exists per course.
     *
     * No capability is checked here: the caller (the migration page and its action) must require
     * mod/sisplay:migrate in the course context before calling it.
     *
     * @param int $courseid The course id.
     * @param int[] $oldcmids The original course modules.
     * @param int $userid The user who asked for the migration.
     */
    public static function queue(int $courseid, array $oldcmids, int $userid): void {
        global $DB;

        if ($DB->is_transaction_started()) {
            throw new \coding_exception('The migration cannot be queued inside a transaction');
        }
        if (!$DB->record_exists('course', ['id' => $courseid])) {
            throw new \invalid_parameter_exception('The course does not exist');
        }
        $oldcmids = array_values(array_unique(array_map('intval', $oldcmids)));
        foreach ($oldcmids as $oldcmid) {
            $ok = $DB->record_exists_sql(
                "SELECT 1
                   FROM {course_modules} cm
                   JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  WHERE cm.id = :cmid AND cm.course = :courseid",
                ['modname' => 'supervideo', 'cmid' => $oldcmid, 'courseid' => $courseid]
            );
            if (!$ok) {
                throw new \invalid_parameter_exception('The module ' . $oldcmid . ' is not a supervideo activity of the course');
            }
        }

        $pending = false;
        foreach ($oldcmids as $oldcmid) {
            $row = ledger::plan($courseid, $oldcmid);
            if (in_array($row->state, [ledger::FAILED, ledger::UNDONE, ledger::SKIPPED], true)) {
                ledger::set_state($row->id, ledger::PLANNED);
                ledger::set_report($row->id, 'notmigratable', []);
                $row->state = ledger::PLANNED;
            }
            if ($row->state === ledger::PLANNED) {
                // The row records who asked for the migration, not the user of this request.
                $DB->set_field('sisplay_migration', 'userid', $userid, ['id' => $row->id]);
                $pending = true;
            }
        }
        if ($pending) {
            self::queue_task($courseid, $userid);
        }
    }

    /**
     * Queues the task of the course unless a task that did not start yet exists for it.
     *
     * @param int $courseid The course id.
     * @param int $userid The user the task runs as.
     */
    private static function queue_task(int $courseid, int $userid): void {
        foreach (\core\task\manager::get_adhoc_tasks(\mod_sisplay\task\migrate_course::class, false, true) as $task) {
            $data = $task->get_custom_data();
            if ($data && (int) ($data->courseid ?? 0) === $courseid) {
                return;
            }
        }
        $task = new \mod_sisplay\task\migrate_course();
        $task->set_custom_data(['courseid' => $courseid]);
        $task->set_userid($userid);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * The name of the lock of a migration.
     *
     * @param int $migrationid The ledger row id.
     * @return string
     */
    public static function lock_resource(int $migrationid): string {
        return 'migration_' . $migrationid;
    }

    /**
     * Migrates one original activity: new module, learners, repointing, state "done".
     *
     * Does nothing when another process holds the migration.
     *
     * @param int $migrationid The ledger row id.
     */
    public function run_activity(int $migrationid): void {
        \core_php_time_limit::raise();
        $lock = \core\lock\lock_config::get_lock_factory(self::LOCK_TYPE)
            ->get_lock(self::lock_resource($migrationid), self::LOCK_TIMEOUT);
        if (!$lock) {
            mtrace('  migration ' . $migrationid . ' is being run by another process, skipped.');
            return;
        }
        try {
            $this->run_locked($migrationid);
        } finally {
            $lock->release();
        }
    }

    /**
     * Records an unexpected error that escaped {@see self::run_activity()} as the state of the row.
     *
     * The state is written only while holding the lock of the row and only if the row still is runnable, so it
     * never overwrites the state of a process that is running the row or of a row that is finished. When the
     * lock cannot be taken nothing is written.
     *
     * @param int $migrationid The ledger row id.
     * @param \Throwable $e The error.
     */
    public function record_unexpected_failure(int $migrationid, \Throwable $e): void {
        global $DB;

        $message = \core_text::substr(get_class($e) . ': ' . $e->getMessage(), 0, 255);
        try {
            $lock = \core\lock\lock_config::get_lock_factory(self::LOCK_TYPE)
                ->get_lock(self::lock_resource($migrationid), self::LOCK_TIMEOUT);
        } catch (\Throwable $lockerror) {
            mtrace('  migration ' . $migrationid . ': unexpected error (' . $message . '), state not recorded: '
                . $lockerror->getMessage());
            return;
        }
        if (!$lock) {
            mtrace('  migration ' . $migrationid . ': unexpected error (' . $message . '), held by another process.');
            return;
        }
        try {
            $state = $DB->get_field('sisplay_migration', 'state', ['id' => $migrationid]);
            if (in_array($state, [ledger::PLANNED, ledger::FAILED, ledger::RUNNING], true)) {
                $this->fail($migrationid, 'unexpected', $e);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Does the work of {@see self::run_activity()} while the lock is held.
     *
     * @param int $migrationid The ledger row id.
     */
    private function run_locked(int $migrationid): void {
        global $DB;

        // Read again under the lock: another process may have finished the row meanwhile.
        $row = $DB->get_record('sisplay_migration', ['id' => $migrationid], '*', MUST_EXIST);
        if (!in_array($row->state, [ledger::PLANNED, ledger::FAILED, ledger::RUNNING], true)) {
            return;
        }
        if (!detector::is_available()) {
            ledger::set_state($migrationid, ledger::FAILED, 'supervideomissing');
            return;
        }
        $candidate = $this->build_candidate($row);
        if (!$candidate) {
            ledger::set_state($migrationid, ledger::FAILED, 'originalmissing');
            return;
        }
        if (empty($candidate->mapping->migratable)) {
            // The original is never touched.
            ledger::set_report($migrationid, 'notmigratable', [[
                'cmid' => (int) $row->oldcmid,
                'reason' => (string) $candidate->mapping->reason,
            ]]);
            ledger::set_state($migrationid, ledger::SKIPPED, (string) $candidate->mapping->reason);
            return;
        }

        ledger::set_state($migrationid, ledger::RUNNING);
        ledger::set_report($migrationid, 'errors', []);
        try {
            activity_migrator::create_activity($candidate, $migrationid);
        } catch (\Throwable $e) {
            $this->fail($migrationid, 'createfailed', $e);
            return;
        }
        $this->notify(self::STEP_ACTIVITY, $migrationid);
        $row = $DB->get_record('sisplay_migration', ['id' => $migrationid], '*', MUST_EXIST);

        $count = 0;
        $users = $this->find_users($row);
        foreach ($users as $record) {
            $userid = (int) $record->userid;
            try {
                $outcome = user_migrator::migrate_user($candidate, $row, $userid);
            } catch (\Throwable $e) {
                $outcome = user_migrator::FAILED;
                $this->record_failed_user($migrationid, $userid, $e);
            }
            if ($outcome === user_migrator::FAILED) {
                mtrace('  user ' . $userid . ': failed');
            }
            if (++$count % self::PROGRESS_EVERY === 0) {
                mtrace('  ' . $count . ' learners processed');
            }
            $this->notify(self::STEP_USER, $migrationid);
        }
        $users->close();
        mtrace('  ' . $count . ' learners processed');

        try {
            (new repointer())->snapshot_and_repoint($row);
        } catch (\Throwable $e) {
            $this->fail($migrationid, 'repointfailed', $e);
            return;
        }
        $this->add_mapping_warnings($migrationid, $candidate->mapping->warnings ?? []);
        $this->notify(self::STEP_REPOINT, $migrationid);

        ledger::set_state($migrationid, ledger::DONE);
        $this->notify(self::STEP_DONE, $migrationid);
    }

    /**
     * Builds the candidate of one ledger row, without listing the whole course.
     *
     * @param stdClass $row The ledger row.
     * @return stdClass|null The candidate (cm, supervideo, mapping, state), or null when the original is gone.
     */
    private function build_candidate(stdClass $row): ?stdClass {
        global $DB;

        $cm = $DB->get_record('course_modules', ['id' => $row->oldcmid, 'deletioninprogress' => 0]);
        $supervideo = $cm ? $DB->get_record('supervideo', ['id' => $cm->instance]) : false;
        if (!$cm || !$supervideo) {
            return null;
        }

        return (object) [
            'cm' => $cm,
            'supervideo' => $supervideo,
            'mapping' => source_mapper::map($supervideo, detector::has_file($cm, $supervideo)),
            'state' => $row->state,
        ];
    }

    /**
     * Returns the report of a migration in sections.
     *
     * @param int $migrationid The ledger row id.
     * @return array With migrated (count of learners), review, notmigratable, warnings, links, roleoverrides,
     *               failedusers, errors (failures of the run or of an undo) and orphans (modules an undo could not
     *               remove yet, see {@see undoer}) (lists).
     */
    public static function report(int $migrationid): array {
        $report = ledger::get_report($migrationid);

        return [
            'migrated' => (int) ($report['migratedcount'][0]['count'] ?? 0),
            'review' => $report['review'] ?? [],
            'notmigratable' => $report['notmigratable'] ?? [],
            'warnings' => $report['warnings'] ?? [],
            'links' => $report['links'] ?? [],
            'roleoverrides' => $report['roleoverrides'] ?? [],
            'failedusers' => $report['failed'] ?? [],
            'errors' => $report['errors'] ?? [],
            'orphans' => $report['orphans'] ?? [],
        ];
    }

    /**
     * Calls the observer, if any.
     *
     * @param string $step One of the STEP constants.
     * @param int $migrationid The ledger row id.
     */
    private function notify(string $step, int $migrationid): void {
        if ($this->observer !== null) {
            ($this->observer)($step, $migrationid);
        }
    }

    /**
     * Marks a migration as failed, keeping the error for the administrator.
     *
     * @param int $migrationid The ledger row id.
     * @param string $reason The short reason code.
     * @param \Throwable $e The error.
     */
    private function fail(int $migrationid, string $reason, \Throwable $e): void {
        $message = \core_text::substr(get_class($e) . ': ' . $e->getMessage(), 0, 255);
        ledger::set_report($migrationid, 'errors', [['reason' => $reason, 'message' => $message]]);
        ledger::set_state($migrationid, ledger::FAILED, $reason);
        mtrace('  ' . $reason . ': ' . $message);
    }

    /**
     * Records a learner that failed with an exception that user_migrator did not catch.
     *
     * @param int $migrationid The ledger row id.
     * @param int $userid The learner.
     * @param \Throwable $e The error.
     */
    private function record_failed_user(int $migrationid, int $userid, \Throwable $e): void {
        $failed = array_values(array_filter(
            ledger::get_report($migrationid)['failed'] ?? [],
            static fn($item) => (int) ($item['userid'] ?? 0) !== $userid
        ));
        $failed[] = ['userid' => $userid, 'reason' => \core_text::substr(get_class($e) . ': ' . $e->getMessage(), 0, 255)];
        ledger::set_report($migrationid, 'failed', $failed);
    }

    /**
     * Adds the warnings of the mapping to the report, once each.
     *
     * @param int $migrationid The ledger row id.
     * @param string[] $codes The warning codes.
     */
    private function add_mapping_warnings(int $migrationid, array $codes): void {
        $known = array_column(ledger::get_report($migrationid)['warnings'] ?? [], 'code');
        $new = [];
        foreach ($codes as $code) {
            if (!in_array($code, $known, true)) {
                $new[] = ['code' => $code, 'message' => self::MAPPING_WARNINGS[$code] ?? $code];
            }
        }
        if ($new) {
            ledger::add_report($migrationid, 'warnings', $new);
        }
    }

    /**
     * Finds the learners that have data in the original activity.
     *
     * @param stdClass $row The ledger row.
     * @return \moodle_recordset Records with the property userid; the caller closes it.
     */
    private function find_users(stdClass $row): \moodle_recordset {
        global $DB;

        $sql = "SELECT user_id AS userid FROM {supervideo_view} WHERE cm_id = :cm1
                 UNION
                SELECT userid FROM {course_modules_completion} WHERE coursemoduleid = :cm2
                 UNION
                SELECT userid FROM {course_modules_viewed} WHERE coursemoduleid = :cm3";
        $params = ['cm1' => $row->oldcmid, 'cm2' => $row->oldcmid, 'cm3' => $row->oldcmid];
        $gradeitemid = (int) (ledger::get_snapshot((int) $row->id)['gradeitemid'] ?? 0);
        if ($gradeitemid) {
            $sql .= " UNION SELECT userid FROM {grade_grades} WHERE itemid = :gi AND finalgrade IS NOT NULL";
            $params['gi'] = $gradeitemid;
        }

        return $DB->get_recordset_sql($sql, $params);
    }
}
