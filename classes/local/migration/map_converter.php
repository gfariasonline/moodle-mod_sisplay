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

use mod_sisplay\local\tracking\intervals;
use stdClass;

/**
 * Converts the supervideo bucket maps into watched intervals.
 *
 * Supervideo stores the watched map either as a JSON list padded at index 0, [0,1,1,...] (the player sends the
 * sparse array it fills, [null,1,0,...]), or as an object {"<bucket>":1}; in both the index is the bucket and only
 * the value 1 marks it. Index 0 is never a bucket and is ignored. With a duration of 100 seconds or
 * less the bucket is the second; otherwise it is floor(currenttime / duration * 100) limited to
 * 1..100. Bucket i becomes [i * D / 100, (i + 1) * D / 100] (one-second buckets for short
 * videos). Keys outside 1..N are discarded, and bucket N becomes an empty interval once clamped
 * to the duration, so it earns nothing. The conversion never grants more credit than the native
 * map: anything doubtful is reported for review instead of credited.
 *
 * Reasons are returned as short codes of the form "code:detail" so the UI can localise them.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class map_converter {
    /** @var int Number of buckets of a long video. */
    private const BUCKETS = 100;

    /** @var int Videos up to this many seconds use one bucket per second. */
    private const SHORT_VIDEO_SECONDS = 100;

    /** @var int A map with all buckets set and a native percent below this is suspicious. */
    public const SUSPICIOUS_LOW_PERCENT = 50;

    /** @var int Longest duration in seconds accepted (24 hours); anything above is an invalid row. */
    public const MAX_DURATION_SECONDS = 86400;

    /** @var int Points by which the percent implied by the map may exceed the row percent (rounding of floor). */
    public const PERCENT_TOLERANCE = 1;

    /** @var float Durations whose max/min ratio exceeds this are divergent. */
    public const MAX_DURATION_RATIO = 1.2;

    /**
     * Converts one bucket map to intervals.
     *
     * @param string $mapjson The supervideo map JSON.
     * @param int $durationseconds The duration in seconds.
     * @return array|null The intervals in ms, or null when the map is invalid or the duration is not positive.
     */
    public static function convert_row(string $mapjson, int $durationseconds): ?array {
        $keys = self::decode_keys($mapjson);
        if ($keys === null || $durationseconds <= 0 || $durationseconds > self::MAX_DURATION_SECONDS) {
            return null;
        }

        $durationms = $durationseconds * 1000;
        $short = $durationseconds <= self::SHORT_VIDEO_SECONDS;
        $max = $short ? $durationseconds : self::BUCKETS;
        $segments = [];
        foreach ($keys as $bucket) {
            if ($bucket < 1 || $bucket > $max) {
                continue;
            }
            if ($short) {
                $segments[] = [$bucket * 1000, ($bucket + 1) * 1000];
            } else {
                $segments[] = [
                    intdiv($bucket * $durationms, self::BUCKETS),
                    intdiv(($bucket + 1) * $durationms, self::BUCKETS),
                ];
            }
        }

        return intervals::clamp(intervals::normalize($segments), $durationms);
    }

    /**
     * Combines all the supervideo_view rows of one user and activity.
     *
     * @param array $rows Rows with map, duration, currenttime, percent and id.
     * @return stdClass With intervals, lastpositionms, needsreview and reasons.
     */
    public static function analyse(array $rows): stdClass {
        $result = (object) ['intervals' => [], 'lastpositionms' => 0, 'needsreview' => false, 'reasons' => []];

        $usable = [];
        foreach ($rows as $raw) {
            $row = self::normalise_row($raw);
            if ($row->duration > self::MAX_DURATION_SECONDS) {
                $result->reasons[] = 'invalidmap:' . $row->id;
                $result->needsreview = true;
            } else if ($row->duration <= 0) {
                $result->reasons[] = 'zeroduration:' . $row->id;
                if ($row->percent > 0) {
                    $result->needsreview = true;
                }
            } else if ($row->percent > 0) {
                $usable[] = $row;
            }
        }
        if (!$usable) {
            return $result;
        }

        $group = self::dominant_group($usable, $result);
        $durationms = self::dominant_duration($group) * 1000;

        $segments = [];
        foreach ($group as $row) {
            $converted = self::convert_checked($row, $result);
            if ($converted !== null) {
                $segments = array_merge($segments, $converted);
            }
        }
        $result->intervals = intervals::clamp(intervals::normalize($segments), $durationms);

        $last = null;
        foreach ($group as $row) {
            if ($last === null || $row->id > $last->id) {
                $last = $row;
            }
        }
        $result->lastpositionms = min(max($last->currenttime, 0) * 1000, $durationms);

        return $result;
    }

    /**
     * Converts a row unless its map is invalid or suspicious, recording why.
     *
     * @param stdClass $row The row.
     * @param stdClass $result The result being built.
     * @return array|null The intervals, or null when the row earns no credit.
     */
    private static function convert_checked(stdClass $row, stdClass $result): ?array {
        $keys = self::decode_keys($row->map);
        if ($keys === null) {
            $result->reasons[] = 'invalidmap:' . $row->id;
            $result->needsreview = true;
            return null;
        }

        // Index 0 is the padding of the list format, never a bucket.
        $toomany = count(array_diff($keys, [0])) > self::BUCKETS;
        $buckets = $row->duration <= self::SHORT_VIDEO_SECONDS ? $row->duration : self::BUCKETS;
        $valid = count(array_filter($keys, static fn(int $k) => $k >= 1 && $k <= $buckets));
        $full = $buckets === self::BUCKETS && $valid === self::BUCKETS;
        if ($toomany || ($full && $row->percent < self::SUSPICIOUS_LOW_PERCENT)) {
            $result->reasons[] = 'suspiciousmap:' . $row->id;
            $result->needsreview = true;
            return null;
        }
        if ($valid * 100 / $buckets - $row->percent > self::PERCENT_TOLERANCE) {
            $result->reasons[] = 'inflatedmap:' . $row->id;
            $result->needsreview = true;
            return null;
        }

        return self::convert_row($row->map, $row->duration);
    }

    /**
     * Selects the rows that share the dominant duration, recording the divergent ones.
     *
     * @param array $rows Rows with a positive duration and percent.
     * @param stdClass $result The result being built.
     * @return array The rows of the dominant group.
     */
    private static function dominant_group(array $rows, stdClass $result): array {
        $durations = array_map(static fn($row) => $row->duration, $rows);
        if (max($durations) / min($durations) <= self::MAX_DURATION_RATIO) {
            return $rows;
        }

        $dominant = self::dominant_duration($rows);
        $group = [];
        foreach ($rows as $row) {
            $duration = $row->duration;
            if (max($duration, $dominant) / min($duration, $dominant) <= self::MAX_DURATION_RATIO) {
                $group[] = $row;
            } else {
                $result->reasons[] = 'divergentduration:' . $row->id;
                $result->needsreview = true;
            }
        }

        return $group;
    }

    /**
     * Finds the most frequent duration; on a tie, the one of the highest row id.
     *
     * @param array $rows Rows with duration and id.
     * @return int The duration in seconds.
     */
    private static function dominant_duration(array $rows): int {
        $counts = [];
        $latest = [];
        foreach ($rows as $row) {
            $duration = $row->duration;
            $counts[$duration] = ($counts[$duration] ?? 0) + 1;
            $latest[$duration] = max($latest[$duration] ?? 0, $row->id);
        }

        $best = null;
        foreach ($counts as $duration => $count) {
            if (
                $best === null || $count > $counts[$best]
                || ($count === $counts[$best] && $latest[$duration] > $latest[$best])
            ) {
                $best = $duration;
            }
        }

        return (int) $best;
    }

    /**
     * Casts a raw row to an object with every field present and typed.
     *
     * @param array|object $raw The raw row; missing fields default to zero or an empty map.
     * @return stdClass The row with int id, duration, currenttime, float percent and string map.
     */
    private static function normalise_row(array|object $raw): stdClass {
        $raw = (array) $raw;

        return (object) [
            'id' => (int) ($raw['id'] ?? 0),
            'map' => (string) ($raw['map'] ?? ''),
            'duration' => (int) ($raw['duration'] ?? 0),
            'currenttime' => (int) ($raw['currenttime'] ?? 0),
            'percent' => (float) ($raw['percent'] ?? 0),
        ];
    }

    /**
     * Decodes a map into the list of integer bucket keys that are set.
     *
     * A list and an object are read alike: the index (or key) is the bucket. Non-integer keys are dropped; only the
     * value 1 (int or '1') marks a bucket. Index 0 is returned like any key and discarded by the range checks.
     *
     * @param string $mapjson The map JSON.
     * @return int[]|null The distinct keys, or null when the JSON is neither a list nor an object.
     */
    private static function decode_keys(string $mapjson): ?array {
        $map = json_decode($mapjson, true);
        if (!is_array($map)) {
            return null;
        }

        $keys = [];
        foreach ($map as $key => $value) {
            if ($value !== 1 && $value !== '1') {
                continue;
            }
            if (is_int($key)) {
                $keys[] = $key;
            } else if (preg_match('/^-?\d+$/D', (string) $key)) {
                $keys[] = (int) $key;
            }
        }

        return array_values(array_unique($keys));
    }
}
