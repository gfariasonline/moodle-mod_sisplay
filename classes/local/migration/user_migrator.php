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

use mod_sisplay\local\duration;
use mod_sisplay\local\tracking\intervals;
use stdClass;

/**
 * Migrates the progress, grade and completion of one learner from the original activity to the new one.
 *
 * Everything for a learner happens in one delegated transaction, in this order: progress row, grade,
 * completion. The progress row is written directly (never through the tracking service, which would apply
 * the wall-clock budget). A failure rolls the learner back and is recorded in the ledger report.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class user_migrator {
    /** @var string The learner was migrated. */
    public const DONE = 'done';

    /** @var string The learner was migrated but the map needs a human review; no credit was granted for it. */
    public const REVIEW = 'review';

    /** @var string The learner could not be migrated; nothing was written for them. */
    public const FAILED = 'failed';

    /** @var int Rank of each completion state when two states compete; the higher rank wins. */
    private const STATE_RANK = [
        COMPLETION_INCOMPLETE => 0,
        COMPLETION_COMPLETE_FAIL => 1,
        COMPLETION_COMPLETE => 2,
        COMPLETION_COMPLETE_PASS => 3,
    ];

    /** @var int The credit window of a first batch, in milliseconds, as given by the tracking service. */
    private const FIRST_BATCH_WINDOW_MS = 15000;

    /**
     * Migrates one learner.
     *
     * @param stdClass $candidate An item of {@see detector::list_candidates()} (cm and supervideo are the originals).
     * @param stdClass $migration The ledger row, with newcmid and newinstance.
     * @param int $userid The learner.
     * @return string One of the DONE, REVIEW or FAILED constants.
     */
    public static function migrate_user(stdClass $candidate, stdClass $migration, int $userid): string {
        global $DB;

        try {
            $tx = $DB->start_delegated_transaction();
            try {
                [$analysis, $first] = self::migrate_in_transaction($candidate, $migration, $userid);
                $tx->allow_commit();
            } catch (\Throwable $e) {
                $tx->rollback($e);
            }
        } catch (\Throwable $e) {
            self::record_outcome($migration->id, $userid, self::FAILED, [
                'userid' => $userid,
                'reason' => \core_text::substr(get_class($e) . ': ' . $e->getMessage(), 0, 255),
            ], false);
            return self::FAILED;
        }

        self::clear_caches((int) $candidate->cm->course, $userid);
        if ($analysis->needsreview) {
            self::record_outcome($migration->id, $userid, self::REVIEW, [
                'userid' => $userid,
                'reasons' => $analysis->reasons,
            ], $first);
            return self::REVIEW;
        }
        self::record_outcome($migration->id, $userid, self::DONE, null, $first);

        return self::DONE;
    }

    /**
     * Updates the ledger report: one entry per learner in review or failed, and the count of migrated learners.
     *
     * @param int $migrationid The ledger row id.
     * @param int $userid The learner.
     * @param string $outcome One of the outcome constants.
     * @param array|null $entry The entry for the review or failed section.
     * @param bool $first Whether the learner had not been migrated before this call.
     */
    private static function record_outcome(int $migrationid, int $userid, string $outcome, ?array $entry, bool $first): void {
        $report = ledger::get_report($migrationid);
        $wasreview = false;
        foreach ([self::REVIEW, self::FAILED] as $section) {
            $old = $report[$section] ?? [];
            $kept = array_values(array_filter($old, static fn($item) => (int) ($item['userid'] ?? 0) !== $userid));
            if ($section === self::REVIEW) {
                $wasreview = count($kept) !== count($old);
            }
            if ($outcome === $section) {
                $kept[] = $entry;
            }
            if ($kept !== $old) {
                ledger::set_report($migrationid, $section, $kept);
            }
        }
        if ($outcome === self::DONE && ($first || $wasreview)) {
            $count = (int) ($report['migratedcount'][0]['count'] ?? 0) + 1;
            ledger::set_report($migrationid, 'migratedcount', [['count' => $count]]);
        }
    }

    /**
     * Writes progress, grade and completion of a learner.
     *
     * @param stdClass $candidate The candidate.
     * @param stdClass $migration The ledger row.
     * @param int $userid The learner.
     * @return array The analysis of the map and whether the learner is migrated for the first time.
     */
    private static function migrate_in_transaction(stdClass $candidate, stdClass $migration, int $userid): array {
        global $DB;

        if (!$DB->record_exists('user', ['id' => $userid, 'deleted' => 0])) {
            throw new \invalid_parameter_exception('The user does not exist or is deleted');
        }
        $sisplay = $DB->get_record('sisplay', ['id' => $migration->newinstance], '*', MUST_EXIST);
        $rows = array_values($DB->get_records(
            'supervideo_view',
            ['cm_id' => $candidate->cm->id, 'user_id' => $userid],
            'id'
        ));
        $analysis = map_converter::analyse($rows);
        $original = $DB->get_record(
            'course_modules_completion',
            ['coursemoduleid' => $candidate->cm->id, 'userid' => $userid]
        );
        $viewed = $DB->get_record('course_modules_viewed', ['coursemoduleid' => $candidate->cm->id, 'userid' => $userid]);
        $approval = (int) ($candidate->supervideo->grade_approval ?? 0) === 1;
        $official = $approval ? self::official_grade($candidate, $userid) : null;

        if (!$rows && !$original && !$viewed && $official === null) {
            return [$analysis, false];
        }

        $legacycompleted = $original && in_array(
            (int) $original->completionstate,
            [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS],
            true
        );
        $legacygrade = null;
        if ($approval) {
            $percents = [];
            if ($rows && !$analysis->needsreview) {
                $percents[] = (float) max(array_map(static fn($row) => (float) $row->percent, $rows));
            }
            if ($official !== null) {
                $percents[] = $official;
            }
            $legacygrade = $percents ? min(100.0, max($percents)) : null;
        }
        if ($legacycompleted) {
            $legacygrade = self::grade_for_rule($migration, $sisplay, $legacygrade);
        }

        $already = self::write_progress($sisplay, $userid, $analysis, $legacycompleted, $legacygrade);
        self::write_grade($sisplay, $userid, $legacygrade);
        self::write_completion($migration, $userid, $original ?: null, $viewed ?: null);

        return [$analysis, !$already];
    }

    /**
     * The official final grade of the learner in the original grade item, as a percentage.
     *
     * @param stdClass $candidate The candidate.
     * @param int $userid The learner.
     * @return float|null Null when the original has no grade item or the learner has no grade.
     */
    private static function official_grade(stdClass $candidate, int $userid): ?float {
        global $DB;

        $item = $DB->get_record('grade_items', [
            'itemtype' => 'mod',
            'itemmodule' => 'supervideo',
            'iteminstance' => $candidate->supervideo->id,
            'itemnumber' => 0,
        ]);
        if (!$item || (float) $item->grademax <= 0) {
            return null;
        }
        $final = $DB->get_field('grade_grades', 'finalgrade', ['itemid' => $item->id, 'userid' => $userid]);
        if ($final === false || $final === null) {
            return null;
        }

        return max(0.0, min(100.0, (float) $final * 100 / (float) $item->grademax));
    }

    /**
     * Raises the inherited grade of a learner who completed the original so that the grade rule of the new
     * activity, if it has one, is also met. The core ANDs that rule with the custom one, and only the custom
     * rule honours legacycompleted, so without a passing grade the next recalculation would revoke the completion.
     *
     * @param stdClass $migration The ledger row.
     * @param stdClass $sisplay The new activity.
     * @param float|null $legacygrade The inherited percentage so far.
     * @return float|null The percentage to store.
     */
    private static function grade_for_rule(stdClass $migration, stdClass $sisplay, ?float $legacygrade): ?float {
        global $DB;

        $cm = $DB->get_record('course_modules', ['id' => $migration->newcmid], 'id, completiongradeitemnumber');
        if (!$cm || $cm->completiongradeitemnumber === null || empty($sisplay->grade) || $sisplay->grade <= 0) {
            return $legacygrade;
        }
        $item = $DB->get_record('grade_items', [
            'itemtype' => 'mod', 'itemmodule' => 'sisplay', 'iteminstance' => $sisplay->id, 'itemnumber' => 0,
        ]);
        $pass = 0.0;
        if ($item && (float) $item->grademax > 0 && (float) $item->gradepass > 0) {
            $pass = min(100.0, (float) $item->gradepass * 100 / (float) $item->grademax);
        }

        return max($legacygrade ?? 0.0, $pass);
    }

    /**
     * Inserts or updates the progress row, directly.
     *
     * @param stdClass $sisplay The new activity.
     * @param int $userid The learner.
     * @param stdClass $analysis The converted map.
     * @param bool $legacycompleted Whether the learner had completed the original.
     * @param float|null $legacygrade The inherited percentage, or null.
     * @return bool Whether the learner had already been migrated.
     */
    private static function write_progress(
        stdClass $sisplay,
        int $userid,
        stdClass $analysis,
        bool $legacycompleted,
        ?float $legacygrade
    ): bool {
        global $DB;

        $now = time();
        $existing = $DB->get_record('sisplay_progress', ['sisplayid' => $sisplay->id, 'userid' => $userid]);
        $merged = $analysis->intervals;
        if ($existing) {
            $merged = intervals::add(self::decode($existing->intervals), $analysis->intervals);
        }
        $durationms = ($sisplay->durationstate ?? duration::UNKNOWN) === duration::UNKNOWN ? 0 : max(0, (int) $sisplay->durationms);
        $window = $now * 1000 - self::FIRST_BATCH_WINDOW_MS;

        $row = (object) [
            'sisplayid' => $sisplay->id,
            'userid' => $userid,
            'intervals' => json_encode(array_values($merged)),
            'watchedms' => intervals::total($merged),
            'percent' => intervals::percent($merged, $durationms),
            'lastpositionms' => $analysis->lastpositionms,
            'legacycompleted' => $legacycompleted ? 1 : 0,
            'legacygrade' => $legacygrade,
            'origin' => 'migrated',
            'timemodified' => $now,
        ];
        if (!$existing) {
            $row->lastbeat = $window;
            $row->batchids = '[]';
            $row->timecreated = $now;
            $DB->insert_record('sisplay_progress', $row);
            return false;
        }

        // A rerun, or a learner who already watched the new activity: never lower anything.
        $row->id = $existing->id;
        $row->legacycompleted = max((int) $existing->legacycompleted, $row->legacycompleted);
        if ($existing->legacygrade !== null) {
            $row->legacygrade = max((float) $existing->legacygrade, (float) $legacygrade);
        }
        if ((int) $existing->lastpositionms > 0) {
            $row->lastpositionms = (int) $existing->lastpositionms;
        }
        if ($existing->origin === 'tracked' && (int) $existing->watchedms > 0) {
            $row->origin = 'tracked';
        }
        if ((int) $existing->lastbeat === 0) {
            // A zero clock would give the next batch an unbounded credit budget.
            $row->lastbeat = $window;
        }
        $DB->update_record('sisplay_progress', $row);

        return $existing->origin === 'migrated' || (int) $existing->legacycompleted === 1 || $existing->legacygrade !== null;
    }

    /**
     * Pushes the final grade (the higher of the inherited and the calculated one) to the gradebook.
     *
     * The write is flagged as bulk so that the core neither fires completion events nor fills the course
     * completion criteria; the completion is copied afterwards from the original.
     *
     * @param stdClass $sisplay The new activity.
     * @param int $userid The learner.
     * @param float|null $legacygrade The inherited percentage, or null.
     */
    private static function write_grade(stdClass $sisplay, int $userid, ?float $legacygrade): void {
        if (empty($sisplay->grade) || $sisplay->grade <= 0) {
            return;
        }
        $grades = sisplay_get_user_grades($sisplay, $userid);
        if (!isset($grades[$userid]) || ($legacygrade === null && $grades[$userid]->rawgrade <= 0)) {
            return;
        }
        sisplay_grade_item_update($sisplay, $grades[$userid], true);
    }

    /**
     * Copies the completion state, its time and the first view date from the original activity.
     *
     * The better of the original and the current state wins, so completion is never lowered, and a view
     * the learner already has in the new activity is kept. The consolidation of course completion is left
     * to the next normal write or to cron, as the bulk mode of the core does.
     *
     * @param stdClass $migration The ledger row.
     * @param int $userid The learner.
     * @param stdClass|null $original The original completion row.
     * @param stdClass|null $viewed The original viewed row.
     */
    private static function write_completion(stdClass $migration, int $userid, ?stdClass $original, ?stdClass $viewed): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/completionlib.php');

        $originalstate = $original ? (int) $original->completionstate : COMPLETION_INCOMPLETE;
        if ($originalstate === COMPLETION_INCOMPLETE && !$viewed) {
            return;
        }

        $cm = $DB->get_record('course_modules', ['id' => $migration->newcmid], '*', MUST_EXIST);
        $current = $DB->get_record('course_modules_completion', ['coursemoduleid' => $cm->id, 'userid' => $userid]);
        $currentviewed = $DB->record_exists('course_modules_viewed', ['coursemoduleid' => $cm->id, 'userid' => $userid]);

        $source = $original;
        if (
            $current && (
                !$original
                || (self::STATE_RANK[(int) $current->completionstate] ?? 0) > (self::STATE_RANK[$originalstate] ?? 0)
            )
        ) {
            $source = $current;
        }
        $state = $source ? (int) $source->completionstate : COMPLETION_INCOMPLETE;
        $time = $source ? (int) $source->timemodified : (int) $viewed->timecreated;
        // A completed learner needs a view row when the new activity requires one, or the next recalculation
        // (which reads course_modules_viewed) would revoke the completion.
        $forceview = !$viewed && !$currentviewed && (int) $cm->completionview === COMPLETION_VIEW_REQUIRED
            && in_array($state, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS], true);
        $data = (object) [
            'id' => $current ? $current->id : 0,
            'coursemoduleid' => $cm->id,
            'userid' => $userid,
            'completionstate' => $state,
            'viewed' => ($viewed || $currentviewed || $forceview) ? 1 : 0,
            'overrideby' => $source ? $source->overrideby : null,
            'timemodified' => $time,
        ];
        $completion = new \completion_info(get_course($cm->course));
        $completion->internal_set_data($cm, $data, true);

        if ($viewed || $forceview) {
            // The core stamps a new view with the current time; restore the original date (the older one wins).
            // Without an original view, the completion time stands in for it.
            $viewtime = $viewed ? (int) $viewed->timecreated : $time;
            $DB->execute(
                'UPDATE {course_modules_viewed} SET timecreated = :time
                  WHERE coursemoduleid = :cmid AND userid = :userid AND timecreated > :time2',
                ['time' => $viewtime, 'cmid' => $cm->id, 'userid' => $userid, 'time2' => $viewtime]
            );
        }
    }

    /**
     * Clears the completion caches of the learner in the course.
     *
     * @param int $courseid The course.
     * @param int $userid The learner.
     */
    private static function clear_caches(int $courseid, int $userid): void {
        global $DB;

        $key = $userid . '_' . $courseid;
        \cache::make('core', 'completion')->delete($key);
        if ($DB->record_exists('course_completion_criteria', ['course' => $courseid])) {
            \cache::make('core', 'coursecompletion')->delete($key);
        }
    }

    /**
     * Decodes a stored JSON list.
     *
     * @param string|null $json The stored value.
     * @return array
     */
    private static function decode(?string $json): array {
        $decoded = json_decode((string) $json, true);

        return is_array($decoded) ? $decoded : [];
    }
}
