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

namespace mod_sisplay\local\tracking;

use core\clock;
use core\di;
use core\lock\lock_config;
use mod_sisplay\local\duration;
use stdClass;

/**
 * Records and reads the watched progress of a learner, on the server's terms.
 *
 * Progress is only credited inside a wall-clock budget: a batch can add at most
 * (milliseconds since the previous batch + a small allowance) x the maximum speed factor.
 * Every write happens under a per-learner lock inside a transaction, so two devices or two
 * tabs reporting at once cannot double-count or duplicate the row.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class progress_service {

    /** @var int The most segments accepted in one batch. */
    private const MAX_SEGMENTS = 50;

    /** @var int How many recent batch ids are remembered for idempotency. */
    private const MAX_BATCH_IDS = 20;

    /** @var int The credit window granted to the very first batch, in milliseconds. */
    private const FIRST_BATCH_WINDOW_MS = 15000;

    /** @var int The slack added to the elapsed wall clock before applying the speed factor, in milliseconds. */
    private const CLOCK_ALLOWANCE_MS = 5000;

    /** @var int How long to wait for the per-learner lock, in seconds. */
    private const LOCK_TIMEOUT = 5;

    /**
     * Records one batch of watched segments for a learner.
     *
     * @param stdClass $sisplay The activity record.
     * @param int $userid The learner.
     * @param string $batchid A client-chosen id; a repeated id makes the call a no-op.
     * @param array $segments A list of ['start' => ms, 'end' => ms] pairs.
     * @param int $positionms The current playback position, in milliseconds.
     * @return progress_result The outcome of the batch.
     * @throws \moodle_exception When the batch is too large or the lock cannot be taken.
     */
    public static function record_batch(
        stdClass $sisplay,
        int $userid,
        string $batchid,
        array $segments,
        int $positionms
    ): progress_result {
        global $DB;

        if (count($segments) > self::MAX_SEGMENTS) {
            throw new \moodle_exception('toomanysegments', 'mod_sisplay', '', self::MAX_SEGMENTS);
        }

        $clock = di::get(clock::class);
        $now = $clock->time();
        $nowms = $now * 1000;

        $factory = lock_config::get_lock_factory('mod_sisplay');
        $lock = $factory->get_lock("progress:{$sisplay->id}:{$userid}", self::LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('progresslocktimeout', 'mod_sisplay');
        }

        try {
            $tx = $DB->start_delegated_transaction();

            $row = $DB->get_record('sisplay_progress', ['sisplayid' => $sisplay->id, 'userid' => $userid]);
            if ($row === false) {
                $row = self::create_row((int) $sisplay->id, $userid, $nowms, $now);
            }

            $batchids = self::decode($row->batchids);
            if (in_array($batchid, $batchids, true)) {
                $tx->allow_commit();
                return new progress_result(
                    (float) $row->percent,
                    false,
                    (int) $row->lastpositionms,
                    (int) $row->watchedms
                );
            }

            $elapsed = max(0, $nowms - (int) $row->lastbeat);
            $budget = (int) floor(($elapsed + self::CLOCK_ALLOWANCE_MS) * self::speed_factor());
            $accepted = self::apply_budget(self::sanitize_segments($segments), $budget);

            $merged = intervals::add(self::decode($row->intervals), $accepted);
            $durationms = self::effective_duration($sisplay);
            $watchedms = intervals::total($merged);
            $percent = intervals::percent($merged, $durationms);
            $clampedposition = self::clamp_position($positionms, $durationms);

            $batchids[] = $batchid;
            $batchids = array_slice($batchids, -self::MAX_BATCH_IDS);

            $DB->update_record('sisplay_progress', (object) [
                'id' => $row->id,
                'intervals' => json_encode(array_values($merged)),
                'watchedms' => $watchedms,
                'percent' => $percent,
                'lastpositionms' => $clampedposition,
                'lastbeat' => $nowms,
                'batchids' => json_encode(array_values($batchids)),
                'timemodified' => $now,
            ]);

            $tx->allow_commit();
        } finally {
            $lock->release();
        }

        return new progress_result($percent, true, $clampedposition, $watchedms);
    }

    /**
     * Returns the stored progress row of a learner, or null when there is none.
     *
     * @param stdClass $sisplay The activity record.
     * @param int $userid The learner.
     * @return stdClass|null
     */
    public static function get_state(stdClass $sisplay, int $userid): ?stdClass {
        global $DB;

        $row = $DB->get_record('sisplay_progress', ['sisplayid' => $sisplay->id, 'userid' => $userid]);

        return $row === false ? null : $row;
    }

    /**
     * Discards the progress of every learner in an activity, keeping the rows and the migrated flag.
     *
     * @param int $sisplayid The activity id.
     */
    public static function reset_instance(int $sisplayid): void {
        global $DB;

        $clock = di::get(clock::class);
        $now = $clock->time();
        $nowms = $now * 1000;

        $tx = $DB->start_delegated_transaction();
        $rows = $DB->get_records(
            'sisplay_progress',
            ['sisplayid' => $sisplayid],
            '',
            'id, legacycompleted, origin, timecreated'
        );
        foreach ($rows as $row) {
            $DB->update_record('sisplay_progress', (object) [
                'id' => $row->id,
                'intervals' => '[]',
                'watchedms' => 0,
                'percent' => 0,
                'lastpositionms' => 0,
                'lastbeat' => $nowms - self::FIRST_BATCH_WINDOW_MS,
                'batchids' => '[]',
                'legacycompleted' => $row->legacycompleted,
                'origin' => $row->origin,
                'timecreated' => $row->timecreated,
                'timemodified' => $now,
            ]);
        }
        $tx->allow_commit();
    }

    /**
     * Recomputes the stored percentage of every learner from the current duration.
     *
     * @param stdClass $sisplay The activity record, with the duration to use.
     */
    public static function recompute_percent(stdClass $sisplay): void {
        global $DB;

        $durationms = self::effective_duration($sisplay);
        $rows = $DB->get_records('sisplay_progress', ['sisplayid' => $sisplay->id], '', 'id, intervals');
        foreach ($rows as $row) {
            $percent = intervals::percent(self::decode($row->intervals), $durationms);
            $DB->set_field('sisplay_progress', 'percent', $percent, ['id' => $row->id]);
        }
    }

    /**
     * Creates the empty progress row of a learner, opening the first-batch window.
     *
     * @param int $sisplayid The activity id.
     * @param int $userid The learner.
     * @param int $nowms The current clock reading, in milliseconds.
     * @param int $now The current clock reading, in seconds.
     * @return stdClass The created row.
     */
    private static function create_row(int $sisplayid, int $userid, int $nowms, int $now): stdClass {
        global $DB;

        $row = (object) [
            'sisplayid' => $sisplayid,
            'userid' => $userid,
            'intervals' => '[]',
            'watchedms' => 0,
            'percent' => 0,
            'lastpositionms' => 0,
            'lastbeat' => $nowms - self::FIRST_BATCH_WINDOW_MS,
            'batchids' => '[]',
            'legacycompleted' => 0,
            'origin' => 'tracked',
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        $row->id = $DB->insert_record('sisplay_progress', $row);

        return $row;
    }

    /**
     * Turns the raw submitted segments into clean [start, end] integer pairs.
     *
     * @param array $segments The submitted segments.
     * @return array The usable pairs, in the received order.
     */
    private static function sanitize_segments(array $segments): array {
        $pairs = [];
        foreach ($segments as $segment) {
            if (!is_array($segment) || !isset($segment['start'], $segment['end'])) {
                continue;
            }
            $start = self::cast_ms($segment['start']);
            $end = self::cast_ms($segment['end']);
            if ($start === null || $end === null || $start < 0 || $end <= $start) {
                continue;
            }
            $pairs[] = [$start, $end];
        }

        return $pairs;
    }

    /**
     * Trims a batch to the credit the wall clock allows, in the received order.
     *
     * @param array $pairs The clean segments.
     * @param int $budget The maximum milliseconds of video this batch may credit.
     * @return array The segments that fit, the last one possibly shortened.
     */
    private static function apply_budget(array $pairs, int $budget): array {
        if ($budget <= 0) {
            return [];
        }

        $accepted = [];
        $remaining = $budget;
        foreach ($pairs as [$start, $end]) {
            $length = $end - $start;
            if ($length <= $remaining) {
                $accepted[] = [$start, $end];
                $remaining -= $length;
            } else {
                $accepted[] = [$start, $start + $remaining];
                break;
            }
            if ($remaining <= 0) {
                break;
            }
        }

        return $accepted;
    }

    /**
     * The duration to divide by, which is zero while it is not known.
     *
     * @param stdClass $sisplay The activity record.
     * @return int
     */
    private static function effective_duration(stdClass $sisplay): int {
        if (($sisplay->durationstate ?? duration::UNKNOWN) === duration::UNKNOWN) {
            return 0;
        }

        return max(0, (int) ($sisplay->durationms ?? 0));
    }

    /**
     * Keeps the playback position within the video.
     *
     * @param int $positionms The reported position, in milliseconds.
     * @param int $durationms The effective duration, in milliseconds.
     * @return int
     */
    private static function clamp_position(int $positionms, int $durationms): int {
        $position = max(0, $positionms);
        if ($durationms > 0) {
            $position = min($position, $durationms);
        }

        return $position;
    }

    /**
     * The configured maximum playback speed factor.
     *
     * @return float
     */
    private static function speed_factor(): float {
        $factor = get_config('mod_sisplay', 'maxspeedfactor');
        $factor = is_numeric($factor) ? (float) $factor : 2.5;

        return $factor > 0 ? $factor : 2.5;
    }

    /**
     * Casts one raw time value to integer milliseconds.
     *
     * @param mixed $value The candidate value; numeric strings and finite floats are floored.
     * @return int|null Null when the value is not a usable time.
     */
    private static function cast_ms(mixed $value): ?int {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && is_finite($value)) {
            return (int) floor($value);
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) floor((float) $value);
        }

        return null;
    }

    /**
     * Decodes a stored JSON list, tolerating null and malformed values.
     *
     * @param string|null $json The stored value.
     * @return array The decoded list, or an empty array.
     */
    private static function decode(?string $json): array {
        $decoded = json_decode((string) $json, true);

        return is_array($decoded) ? $decoded : [];
    }
}
