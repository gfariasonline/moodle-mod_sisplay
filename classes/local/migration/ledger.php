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
 * Ledger of the migration of each original activity: state, snapshot and report.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class ledger {
    /** @var string The migration is planned but not started. */
    public const PLANNED = 'planned';

    /** @var string The migration is running. */
    public const RUNNING = 'running';

    /** @var string The migration finished. */
    public const DONE = 'done';

    /** @var string The migration failed. */
    public const FAILED = 'failed';

    /** @var string The migration was undone. */
    public const UNDONE = 'undone';

    /** @var string The activity was skipped (not migratable). */
    public const SKIPPED = 'skipped';

    /** @var string[] The valid states. */
    private const STATES = [self::PLANNED, self::RUNNING, self::DONE, self::FAILED, self::UNDONE, self::SKIPPED];

    /**
     * Creates the ledger row of an original course module, or returns the existing one.
     *
     * @param int $courseid The course id.
     * @param int $oldcmid The original course module id.
     * @return stdClass The ledger row.
     */
    public static function plan(int $courseid, int $oldcmid): stdClass {
        global $DB, $USER;

        $existing = $DB->get_record('sisplay_migration', ['oldcmid' => $oldcmid]);
        if ($existing) {
            return $existing;
        }
        $now = time();
        $row = (object) [
            'courseid' => $courseid,
            'oldcmid' => $oldcmid,
            'oldinstance' => 0,
            'newcmid' => 0,
            'newinstance' => 0,
            'state' => self::PLANNED,
            'reason' => null,
            'snapshot' => null,
            'report' => null,
            'userid' => (int) ($USER->id ?? 0),
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        try {
            $row->id = $DB->insert_record('sisplay_migration', $row);
        } catch (\dml_write_exception $e) {
            // A concurrent call inserted the same original module first: return that row.
            $existing = $DB->get_record('sisplay_migration', ['oldcmid' => $oldcmid]);
            if (!$existing) {
                throw $e;
            }
            return $existing;
        }

        return $row;
    }

    /**
     * Records a state change.
     *
     * The end of the migration is stored in the report section "timedone" (one entry with "time"), in the same write:
     * timemodified moves with every later change of the row, that stamp does not. "done" stores it; "failed" stores it
     * when the row has a new module (its learners were migrated already) and has no stamp yet; "running" removes it,
     * since a new run ends at a new moment.
     *
     * @param int $id The ledger row id.
     * @param string $state One of the state constants.
     * @param string|null $reason Optional short reason code.
     */
    public static function set_state(int $id, string $state, ?string $reason = null): void {
        global $DB, $USER;

        if (!in_array($state, self::STATES, true)) {
            throw new \coding_exception('Invalid migration state: ' . $state);
        }
        $now = time();
        $record = (object) [
            'id' => $id,
            'state' => $state,
            'reason' => $reason === null ? null : \core_text::substr($reason, 0, 40),
            'userid' => (int) ($USER->id ?? 0),
            'timemodified' => $now,
        ];
        $report = null;
        if ($state === self::DONE) {
            $report = self::get_report($id);
            $report['timedone'] = [['time' => $now]];
        } else if ($state === self::RUNNING) {
            $report = self::get_report($id);
            if (isset($report['timedone'])) {
                unset($report['timedone']);
            } else {
                $report = null;
            }
        } else if ($state === self::FAILED) {
            $report = self::get_report($id);
            $hasnew = (int) $DB->get_field('sisplay_migration', 'newcmid', ['id' => $id], MUST_EXIST) !== 0;
            if ($hasnew && !isset($report['timedone'])) {
                $report['timedone'] = [['time' => $now]];
            } else {
                $report = null;
            }
        }
        if ($report !== null) {
            $record->report = self::encode($report);
        }
        $DB->update_record('sisplay_migration', $record);
    }

    /**
     * The moment the migration finished, stored when the state became "done".
     *
     * Rows written before that stamp existed fall back to their last change.
     *
     * @param int $id The ledger row id.
     * @return int A timestamp.
     */
    public static function get_time_done(int $id): int {
        global $DB;

        $time = self::get_report($id)['timedone'][0]['time'] ?? null;
        if ($time !== null) {
            return (int) $time;
        }

        return (int) $DB->get_field('sisplay_migration', 'timemodified', ['id' => $id], MUST_EXIST);
    }

    /**
     * Stores the state before a change; a key already stored is never overwritten.
     *
     * @param int $id The ledger row id.
     * @param string $key The snapshot key.
     * @param mixed $before The previous value (JSON-encodable).
     */
    public static function add_snapshot(int $id, string $key, mixed $before): void {
        global $DB;

        $snapshot = self::get_snapshot($id);
        if (array_key_exists($key, $snapshot)) {
            return;
        }
        $snapshot[$key] = $before;
        $DB->update_record('sisplay_migration', (object) [
            'id' => $id,
            'snapshot' => self::encode($snapshot),
            'timemodified' => time(),
        ]);
    }

    /**
     * Removes keys from the snapshot, so that they can be stored again.
     *
     * Used when a migration is undone: the keys of the repointing describe a state that no longer exists, and a key
     * that stayed would turn the next repointing into a no-op. Keys that are not stored are ignored.
     *
     * @param int $id The ledger row id.
     * @param string[] $keys The snapshot keys to remove.
     */
    public static function clear_snapshot_keys(int $id, array $keys): void {
        global $DB;

        $snapshot = self::get_snapshot($id);
        $remaining = array_diff_key($snapshot, array_flip($keys));
        if (count($remaining) === count($snapshot)) {
            return;
        }
        $DB->update_record('sisplay_migration', (object) [
            'id' => $id,
            'snapshot' => $remaining ? self::encode($remaining) : null,
            'timemodified' => time(),
        ]);
    }

    /**
     * Returns the snapshot.
     *
     * @param int $id The ledger row id.
     * @return array Values by key.
     */
    public static function get_snapshot(int $id): array {
        return self::read_json($id, 'snapshot');
    }

    /**
     * Appends entries to a report section.
     *
     * @param int $id The ledger row id.
     * @param string $section The section name.
     * @param array $entries The entries to append.
     */
    public static function add_report(int $id, string $section, array $entries): void {
        global $DB;

        $report = self::get_report($id);
        $report[$section] = array_merge($report[$section] ?? [], array_values($entries));
        $DB->update_record('sisplay_migration', (object) [
            'id' => $id,
            'report' => self::encode($report),
            'timemodified' => time(),
        ]);
    }

    /**
     * Replaces a whole report section.
     *
     * @param int $id The ledger row id.
     * @param string $section The section name.
     * @param array $entries The new entries; an empty list removes the section.
     */
    public static function set_report(int $id, string $section, array $entries): void {
        global $DB;

        $report = self::get_report($id);
        if ($entries) {
            $report[$section] = array_values($entries);
        } else {
            unset($report[$section]);
        }
        $DB->update_record('sisplay_migration', (object) [
            'id' => $id,
            'report' => self::encode($report),
            'timemodified' => time(),
        ]);
    }

    /**
     * Returns the report.
     *
     * @param int $id The ledger row id.
     * @return array Entries by section.
     */
    public static function get_report(int $id): array {
        return self::read_json($id, 'report');
    }

    /**
     * Reads a JSON column of a ledger row.
     *
     * @param int $id The ledger row id.
     * @param string $column The column name.
     * @return array
     */
    private static function read_json(int $id, string $column): array {
        global $DB;

        $raw = $DB->get_field('sisplay_migration', $column, ['id' => $id], MUST_EXIST);
        if ($raw === null || $raw === '') {
            return [];
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \coding_exception("Stored migration {$column} is corrupted: " . $e->getMessage());
        }
        if (!is_array($decoded)) {
            throw new \coding_exception("Stored migration {$column} is corrupted: not a JSON object or list");
        }

        return $decoded;
    }

    /**
     * Encodes a value as JSON, failing loudly.
     *
     * @param array $value The value to encode.
     * @return string
     */
    private static function encode(array $value): string {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \coding_exception('Migration data cannot be encoded as JSON: ' . $e->getMessage());
        }
    }
}
