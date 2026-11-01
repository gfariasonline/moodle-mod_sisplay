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
 * Undoes the migration of one original activity.
 *
 * The original activity was never deleted, so the undo shows it again with its idnumbers, puts back the references
 * that the repointing changed (through {@see repointer::restore()}, which does not overwrite what was edited by hand
 * since then) and removes the new activity. The ledger row becomes "undone", loses the link to the new module and keeps
 * the history in the report: section "undone" (one entry per undo) and section "conflicts" (what was left as it was).
 *
 * Learners that have progress only in the new activity (origin "tracked" with watched time, or "migrated" and changed
 * after the migration finished) would lose it, so the undo asks for a confirmation first and writes nothing without it.
 *
 * The references and the original are restored in one transaction while holding the lock of the migration (the same
 * one of the engine), so an undo never runs together with a migration of the same row and an error in that part
 * leaves nothing half undone: it is rolled back and written to the section "errors" of the report afterwards. In the
 * same transaction the new module is hidden and loses its idnumbers, the ledger becomes "undone" and the module is
 * written to the report section "orphans" as a pending removal (reason "deletefailed", message "pending", cmid).
 *
 * The new module is removed AFTER the commit, synchronously (the asynchronous removal would leave the module behind
 * for a while). It cannot be inside the transaction: with the course recycle bin (tool_recyclebin) enabled the core
 * backs the module up as it is removed, and that backup ends the open transaction on MariaDB/MySQL, so a later
 * rollback would undo nothing (verified with a test). It also moves the content of the deleted files to the trash of
 * the file directory at once, which no rollback brings back.
 *
 * Orphans: the removal goes through the entries of the section "orphans" (one code path), and an entry is cleared only
 * when its module is gone. So a process that dies between the commit and the removal leaves the entry "pending", and
 * a failed removal leaves it with the message of the error; the module stays hidden and without idnumber, and the
 * result is "partial" although the ledger row is "undone". Every later undo() of the row, in any state (the engine
 * never touches the section; a row that is not undoable still returns "notundoable"), retries the removal. Before
 * removing, the entry is checked: a module that is not a SIS Play module of the course of the migration (a reused
 * cmid) is never removed; the entry is dropped and written to "errors" with reason "orphaninvalid".
 *
 * Known permanent failure: when a removal was interrupted after sisplay_delete_instance() (the instance row is gone
 * but the course module is not), the core cannot remove the module any more: course_delete_module() fails on the
 * missing instance at every attempt, and no core API removes a course module without its instance. Such an orphan is
 * not retried: its entry gets the reason "manualcleanup" (the result stays "partial") and an administrator must remove
 * the course module by hand.
 *
 * Recycle bin: when it is enabled the removed new module is kept in the course bin, from where a teacher can restore
 * it later (as an old sisplay module, not linked to the ledger). The undo does not empty the bin.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class undoer {
    /** @var string The result of an undo that was done (or was already done). */
    public const RESULT_UNDONE = 'undone';

    /** @var string The result of an undo that waits for the confirmation of a loss. */
    public const RESULT_NEEDS_CONFIRMATION = 'needsconfirmation';

    /** @var string The result of an undo that failed unexpectedly and was rolled back. */
    public const RESULT_FAILED = 'failed';

    /** @var string The result when the undo is done in the ledger but an orphan module could not be removed. */
    public const RESULT_PARTIAL = 'partial';

    /** @var string The result when another process holds the migration: try again later. */
    public const RESULT_LOCKED = 'locked';

    /** @var string The result when the row cannot be undone (no new module, or a state that has nothing to undo). */
    public const RESULT_NOT_UNDOABLE = 'notundoable';

    /**
     * Internal test hook, called after the transaction committed and before the new module is removed.
     *
     * @var \Closure|null
     */
    public static ?\Closure $beforedeletehook = null;

    /**
     * Internal test hook, called inside the transaction after the references were restored and before the new module
     * is removed (phpcs rejects the internal tag on a property).
     *
     * @var \Closure|null
     */
    public static ?\Closure $afterrestorehook = null;

    /** @var int Seconds to wait for the lock of the migration. */
    private const LOCK_TIMEOUT = 2;

    /**
     * Tells what would be lost by the undo.
     *
     * Learners count when their row in the new activity has watched time and is "tracked", or is "migrated" but was
     * changed after the migration finished: that time exists only there.
     *
     * @param int $migrationid The ledger row id.
     * @return stdClass hasonlynewprogress (bool) and affectedusers (int).
     */
    public function inspect(int $migrationid): stdClass {
        $users = $this->find_only_new_users($migrationid);

        return (object) ['hasonlynewprogress' => $users !== [], 'affectedusers' => count($users)];
    }

    /**
     * Undoes the migration.
     *
     * @param int $migrationid The ledger row id.
     * @param bool $confirmed Whether the loss of the progress that exists only in the new activity was confirmed.
     * @return string One of the RESULT constants: "undone" (also when it was undone before), "needsconfirmation",
     *                "locked" (try again), "notundoable", "partial" (done in the ledger, but the new module or an
     *                orphan of an earlier undo is still there: call again, see the section "orphans") or "failed"
     *                (unexpected error, recorded in the "errors" section of the report with reason "undofailed":
     *                before the commit everything is rolled back; after the commit nothing is undone, the row stays
     *                "undone" and the committed part stays as it is).
     */
    public function undo(int $migrationid, bool $confirmed): string {
        \core_php_time_limit::raise();
        $lock = \core\lock\lock_config::get_lock_factory(engine::LOCK_TYPE)
            ->get_lock(engine::lock_resource($migrationid), self::LOCK_TIMEOUT);
        if (!$lock) {
            return self::RESULT_LOCKED;
        }
        try {
            return $this->undo_locked($migrationid, $confirmed);
        } catch (\Throwable $e) {
            // The transaction is already rolled back here: the reason is written outside of it.
            $this->record_failure($migrationid, $e);
            return self::RESULT_FAILED;
        } finally {
            $lock->release();
        }
    }

    /**
     * Does the work of {@see self::undo()} while the lock is held.
     *
     * @param int $migrationid The ledger row id.
     * @param bool $confirmed Whether the loss was confirmed.
     * @return string The result.
     */
    private function undo_locked(int $migrationid, bool $confirmed): string {
        global $DB;

        // Read under the lock: another process may have changed the row meanwhile.
        $row = $DB->get_record('sisplay_migration', ['id' => $migrationid]);
        if (!$row) {
            return self::RESULT_NOT_UNDOABLE;
        }
        if ($row->state === ledger::UNDONE) {
            return $this->remove_orphans($row) ? self::RESULT_PARTIAL : self::RESULT_UNDONE;
        }
        // Orphans of an earlier undo are removed after the commit below, never before a confirmation (without it
        // nothing is removed). A row that is not undoable (skipped, or failed before a new module existed) never
        // reaches that point, so its orphans are removed here; the lock is held, so no migration runs meanwhile.
        $undoable = $row->state === ledger::DONE || $row->state === ledger::FAILED;
        if (!$undoable || empty($row->newcmid)) {
            $this->remove_orphans($row);
            return self::RESULT_NOT_UNDOABLE;
        }
        $lost = $this->find_only_new_users($migrationid);
        if ($lost && !$confirmed) {
            return self::RESULT_NEEDS_CONFIRMATION;
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            $this->undo_in_transaction($row, $lost);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        } finally {
            repointer::clear_caches((int) $row->courseid);
        }

        // Outside of the transaction, see the class documentation. The ledger already says "undone" and lists the new
        // module (and any orphan of an earlier undo) in the section "orphans".
        $row = $DB->get_record('sisplay_migration', ['id' => $migrationid], '*', MUST_EXIST);

        return $this->remove_orphans($row) ? self::RESULT_PARTIAL : self::RESULT_UNDONE;
    }

    /**
     * Removes the modules listed in the section "orphans" of the report.
     *
     * An entry whose module is gone is cleared. A module that is not a SIS Play module of the course of the migration,
     * or that is the current new module of the row, is not removed: the entry is dropped and written to "errors"
     * (reason "orphaninvalid"). A module whose instance is gone is not retried (reason "manualcleanup", see the class
     * documentation). A removal that fails keeps the entry once, with the new message. Without orphans nothing is
     * written.
     *
     * @param stdClass $row The ledger row.
     * @return bool Whether orphans remain.
     */
    private function remove_orphans(stdClass $row): bool {
        global $DB;

        $id = (int) $row->id;
        $orphans = ledger::get_report($id)['orphans'] ?? [];
        if (!$orphans) {
            return false;
        }
        $kept = [];
        $invalid = [];
        $changed = false;
        foreach ($orphans as $orphan) {
            $cmid = (int) ($orphan['cmid'] ?? 0);
            $cm = $cmid ? $DB->get_record_sql(
                "SELECT cm.id, cm.course, cm.instance, m.name AS modname
                   FROM {course_modules} cm
                   JOIN {modules} m ON m.id = cm.module
                  WHERE cm.id = :id",
                ['id' => $cmid]
            ) : false;
            if (!$cm) {
                // Removed (by this code or by hand).
                $changed = true;
                continue;
            }
            $ours = (int) $cm->course === (int) $row->courseid && $cm->modname === 'sisplay'
                && $cmid !== (int) $row->newcmid;
            if (!$ours) {
                $invalid[] = ['reason' => 'orphaninvalid', 'message' => 'Not a module left by an undo of this migration.',
                    'time' => time(), 'cmid' => $cmid];
                $changed = true;
                continue;
            }
            if (!$DB->record_exists('sisplay', ['id' => $cm->instance])) {
                if (($orphan['reason'] ?? '') === 'manualcleanup') {
                    $kept[] = $orphan;
                } else {
                    $kept[] = ['reason' => 'manualcleanup', 'time' => time(), 'cmid' => $cmid,
                        'message' => 'The activity instance is gone: the course module must be removed by hand.'];
                    $changed = true;
                }
                continue;
            }
            $changed = true;
            try {
                $this->try_delete((int) $row->courseid, $cmid);
            } catch (\Throwable $e) {
                $message = \core_text::substr(get_class($e) . ': ' . $e->getMessage(), 0, 255);
                debugging('The removal of module ' . $cmid . ' failed: ' . $message, DEBUG_DEVELOPER);
                $kept[] = ['reason' => 'deletefailed', 'message' => $message, 'time' => time(), 'cmid' => $cmid];
            }
        }
        if ($changed) {
            ledger::set_report($id, 'orphans', $kept);
            if ($invalid) {
                ledger::add_report($id, 'errors', $invalid);
            }
            repointer::clear_caches((int) $row->courseid);
        }

        return $kept !== [];
    }

    /**
     * Removes the new module after the commit (the test hook runs just before).
     *
     * @param int $courseid The course.
     * @param int $cmid The new course module.
     */
    private function try_delete(int $courseid, int $cmid): void {
        if (self::$beforedeletehook !== null) {
            (self::$beforedeletehook)();
        }
        $this->delete_new_module($courseid, $cmid);
    }

    /**
     * Restores the references and the original, frees the new module and records the result.
     *
     * @param stdClass $row The ledger row.
     * @param int[] $lost The learners whose progress exists only in the new activity.
     */
    private function undo_in_transaction(stdClass $row, array $lost): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->libdir . '/gradelib.php');

        $id = (int) $row->id;
        $snapshot = ledger::get_snapshot($id);
        $conflicts = (new repointer())->restore($row)['conflicts'];
        if (self::$afterrestorehook !== null) {
            (self::$afterrestorehook)();
        }

        // The new module is hidden and gives up its idnumbers here; it is removed after the commit. It is recorded as
        // a pending orphan first, so that a process that dies before the removal leaves a trace that undo() retries.
        if ($this->neutralize_new_module($row)) {
            ledger::add_report($id, 'orphans', [
                ['reason' => 'deletefailed', 'message' => 'pending', 'time' => time(), 'cmid' => (int) $row->newcmid],
            ]);
        }
        $conflicts = array_merge($conflicts, $this->restore_original($row, $snapshot));

        if ($conflicts) {
            ledger::add_report($id, 'conflicts', $conflicts);
        }
        ledger::add_report($id, 'undone', [[
            'time' => time(),
            'userid' => (int) ($USER->id ?? 0),
            'newcmid' => (int) $row->newcmid,
            'lostusers' => array_values($lost),
        ]]);
        ledger::clear_snapshot_keys($id, array_keys(ledger::get_snapshot($id)));
        // The end of this migration means nothing for the next one.
        ledger::set_report($id, 'timedone', []);
        // What belongs to the run that was undone must not add up with the next run: it counts from zero. The history
        // of the undo itself (undone, conflicts, orphans) is kept.
        foreach (['migratedcount', 'review', 'failed', 'warnings', 'links', 'roleoverrides'] as $section) {
            ledger::set_report($id, $section, []);
        }
        $DB->update_record('sisplay_migration', (object) [
            'id' => $id,
            'newcmid' => 0,
            'newinstance' => 0,
            'state' => ledger::UNDONE,
            'reason' => null,
            'userid' => (int) ($USER->id ?? 0),
            'timemodified' => time(),
        ]);
    }

    /**
     * Writes the reason of an unexpected failure in the report, outside of the (rolled back) transaction.
     *
     * @param int $migrationid The ledger row id.
     * @param \Throwable $e The error.
     */
    private function record_failure(int $migrationid, \Throwable $e): void {
        global $DB;

        $message = \core_text::substr(get_class($e) . ': ' . $e->getMessage(), 0, 255);
        debugging('The undo of migration ' . $migrationid . ' failed: ' . $message, DEBUG_DEVELOPER);
        try {
            if ($DB->record_exists('sisplay_migration', ['id' => $migrationid])) {
                ledger::add_report($migrationid, 'errors', [
                    ['reason' => 'undofailed', 'message' => $message, 'time' => time(), 'cmid' => 0],
                ]);
            }
        } catch (\Throwable $ignored) {
            // The report is a courtesy: the failure itself is returned to the caller.
            debugging('The undo failure could not be recorded: ' . $ignored->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Hides the new module and takes away its idnumber and the idnumber of its grade item, so that the original can
     * get them back and nobody sees the module if its removal fails afterwards.
     *
     * @param stdClass $row The ledger row.
     * @return bool Whether the new module exists.
     */
    private function neutralize_new_module(stdClass $row): bool {
        global $DB;

        if (!$DB->record_exists('course_modules', ['id' => $row->newcmid])) {
            return false;
        }
        set_coursemodule_visible((int) $row->newcmid, 0);
        set_coursemodule_idnumber((int) $row->newcmid, '');
        $item = \grade_item::fetch([
            'courseid' => $row->courseid, 'itemtype' => 'mod', 'itemmodule' => 'sisplay',
            'iteminstance' => $row->newinstance, 'itemnumber' => 0,
        ]);
        if ($item && (string) $item->idnumber !== '') {
            $item->idnumber = null;
            $item->update('mod_sisplay');
        }

        return true;
    }

    /**
     * Removes the new course module and its instance, synchronously. A module already gone is not an error.
     *
     * @param int $courseid The course.
     * @param int $cmid The new course module.
     */
    private function delete_new_module(int $courseid, int $cmid): void {
        global $DB;

        if (!$DB->record_exists('course_modules', ['id' => $cmid])) {
            return;
        }
        if (method_exists(\core_courseformat\local\cmactions::class, 'delete')) {
            // Moodle 5.2 and later, where course_delete_module() is deprecated.
            \core_courseformat\formatactions::cm($courseid)->delete($cmid, false);
        } else {
            course_delete_module($cmid, false);
        }
    }

    /**
     * Shows the original activity again and gives back its idnumbers, unless someone changed or took them meanwhile.
     *
     * @param stdClass $row The ledger row.
     * @param array $snapshot The snapshot read before the restore.
     * @return array The conflicts (type, id and reason).
     */
    private function restore_original(stdClass $row, array $snapshot): array {
        global $DB;

        $conflicts = [];
        $old = $DB->get_record('course_modules', ['id' => $row->oldcmid]);
        if (!$old) {
            return [['type' => 'cm', 'id' => (int) $row->oldcmid, 'reason' => 'missing']];
        }
        if (array_key_exists('visible', $snapshot)) {
            set_coursemodule_visible($old->id, (int) $snapshot['visible'], (int) ($snapshot['visibleoncoursepage'] ?? 1));
            if (isset($snapshot['visibleold'])) {
                $DB->set_field('course_modules', 'visibleold', (int) $snapshot['visibleold'], ['id' => $old->id]);
            }
        }

        $idnumber = (string) ($snapshot['idnumber'] ?? '');
        if ($idnumber !== '' && (string) $old->idnumber !== $idnumber) {
            if ((string) $old->idnumber !== '' || $this->idnumber_taken($old, $idnumber)) {
                $conflicts[] = ['type' => 'idnumber', 'id' => (int) $old->id, 'reason' => 'edited'];
            } else {
                set_coursemodule_idnumber($old->id, $idnumber);
            }
        }

        $itemid = (int) ($snapshot['gradeitemid'] ?? 0);
        $itemidnumber = $snapshot['gradeitemidnumber'] ?? null;
        $item = $itemid ? $DB->get_record('grade_items', ['id' => $itemid], 'id, courseid, idnumber') : false;
        if ($item && $itemidnumber !== null && (string) $item->idnumber !== (string) $itemidnumber) {
            $taken = $DB->record_exists_select(
                'grade_items',
                'courseid = :courseid AND idnumber = :idnumber AND id <> :id',
                ['courseid' => $item->courseid, 'idnumber' => $itemidnumber, 'id' => $item->id]
            );
            if ((string) $item->idnumber !== '' || $taken) {
                $conflicts[] = ['type' => 'gradeitemidnumber', 'id' => $itemid, 'reason' => 'edited'];
            } else {
                $gradeitem = \grade_item::fetch(['id' => $itemid]);
                $gradeitem->idnumber = $itemidnumber;
                $gradeitem->update('mod_sisplay');
            }
        }

        return $conflicts;
    }

    /**
     * Whether another module of the course already has the idnumber.
     *
     * @param stdClass $cm The course module that wants it.
     * @param string $idnumber The idnumber.
     * @return bool
     */
    private function idnumber_taken(stdClass $cm, string $idnumber): bool {
        global $DB;

        return $DB->record_exists_select(
            'course_modules',
            'course = :course AND idnumber = :idnumber AND id <> :id',
            ['course' => $cm->course, 'idnumber' => $idnumber, 'id' => $cm->id]
        );
    }

    /**
     * The learners that would lose watched time: rows of the new activity with time watched that is "tracked", or that
     * is "migrated" but was changed after the migration finished (the learner went on watching in the new activity,
     * and progress_service keeps the origin "migrated" in that case).
     *
     * @param int $migrationid The ledger row id.
     * @return int[] The user ids.
     */
    private function find_only_new_users(int $migrationid): array {
        global $DB;

        $instance = (int) $DB->get_field('sisplay_migration', 'newinstance', ['id' => $migrationid], MUST_EXIST);
        if (!$instance) {
            return [];
        }
        // The stable stamp written with the state "done" (later writes, such as a failed undo, move timemodified).
        // The migrated value of the watched time is not stored, so a migrated row changed after that moment counts.
        $finished = ledger::get_time_done($migrationid);
        $userids = $DB->get_fieldset_select(
            'sisplay_progress',
            'userid',
            'sisplayid = :id AND watchedms > 0 AND (origin = :tracked OR (origin = :migrated AND timemodified > :finished))',
            ['id' => $instance, 'tracked' => 'tracked', 'migrated' => 'migrated', 'finished' => $finished]
        );

        return array_map('intval', $userids);
    }
}
