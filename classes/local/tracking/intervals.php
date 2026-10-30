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

/**
 * Pure set arithmetic over the watched intervals of a learner.
 *
 * An interval is a pair [startms, endms] of integer milliseconds, end exclusive. Every method
 * accepts unnormalised input and normalises it first, so callers can never double-count
 * overlapping or adjacent segments. Segments shorter than the minimum only earn credit when
 * they merge with neighbours into something long enough; the minimum is applied after merging,
 * so a burst of tiny heartbeat segments still counts while a single tiny forged one does not.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class intervals {

    /** @var int The shortest merged interval that earns credit, in milliseconds. */
    private const MIN_LENGTH_MS = 250;

    /**
     * Sorts, merges and filters raw segments.
     *
     * @param array $segments Raw [startms, endms] pairs; malformed entries are dropped.
     * @return array The merged intervals, sorted by start.
     */
    public static function normalize(array $segments): array {
        $valid = [];
        foreach ($segments as $segment) {
            $cast = self::cast_segment($segment);
            if ($cast !== null) {
                $valid[] = $cast;
            }
        }

        usort($valid, static function (array $a, array $b): int {
            return $a[0] <=> $b[0] ?: $a[1] <=> $b[1];
        });

        $merged = [];
        foreach ($valid as [$start, $end]) {
            $last = count($merged) - 1;
            if ($last >= 0 && $start <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }

        $long = [];
        foreach ($merged as $interval) {
            if ($interval[1] - $interval[0] >= self::MIN_LENGTH_MS) {
                $long[] = $interval;
            }
        }

        return $long;
    }

    /**
     * Merges new segments into the stored intervals.
     *
     * @param array $existing The stored intervals.
     * @param array $new The incoming raw segments.
     * @return array The merged intervals.
     */
    public static function add(array $existing, array $new): array {
        return self::normalize(array_merge($existing, $new));
    }

    /**
     * Sums the watched length.
     *
     * @param array $intervals Intervals or raw segments.
     * @return int The merged length in milliseconds.
     */
    public static function total(array $intervals): int {
        $total = 0;
        foreach (self::normalize($intervals) as [$start, $end]) {
            $total += $end - $start;
        }

        return $total;
    }

    /**
     * Truncates the intervals to the video duration.
     *
     * @param array $intervals Intervals or raw segments.
     * @param int $durationms The duration in milliseconds; nothing survives a non-positive one.
     * @return array The clamped intervals.
     */
    public static function clamp(array $intervals, int $durationms): array {
        if ($durationms <= 0) {
            return [];
        }

        $clamped = [];
        foreach (self::normalize($intervals) as [$start, $end]) {
            if ($start < $durationms) {
                $clamped[] = [$start, min($end, $durationms)];
            }
        }

        return $clamped;
    }

    /**
     * Computes the watched percentage.
     *
     * @param array $intervals Intervals or raw segments.
     * @param int $durationms The duration in milliseconds.
     * @return float The percentage rounded to two decimals, capped at 100.0, or 0.0 when the duration is not positive.
     */
    public static function percent(array $intervals, int $durationms): float {
        if ($durationms <= 0) {
            return 0.0;
        }

        return round(min(self::total($intervals) * 100 / $durationms, 100.0), 2);
    }

    /**
     * Casts one raw segment to a pair of int milliseconds.
     *
     * @param mixed $segment The candidate segment.
     * @return array{0: int, 1: int}|null Null when the segment is not a usable [start, end] pair.
     */
    private static function cast_segment(mixed $segment): ?array {
        if (!is_array($segment) || !array_is_list($segment) || count($segment) !== 2) {
            return null;
        }

        $start = self::cast_ms($segment[0]);
        $end = self::cast_ms($segment[1]);
        if ($start === null || $end === null || $start < 0 || $end <= $start) {
            return null;
        }

        return [$start, $end];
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
}
