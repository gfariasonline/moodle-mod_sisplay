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

namespace mod_sisplay\report;

use cm_info;

/**
 * Aggregates the viewing data of an activity for the report summary and the retention curve.
 *
 * Both calculations use the learner universe of the report (see data_provider::learner_ids), so the page and the
 * web service always agree.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class aggregator {
    /** @var int The most buckets of the retention curve. */
    public const MAX_BUCKETS = 50;

    /** @var int How many user ids go in one SQL IN list. */
    private const CHUNK = 1000;

    /**
     * The number of buckets of the retention curve for a video.
     *
     * @param int $durationms The video duration, in milliseconds.
     * @return int 0 when the duration is unknown, otherwise 1 to MAX_BUCKETS.
     */
    public static function bucket_count(int $durationms): int {
        if ($durationms <= 0) {
            return 0;
        }

        return max(1, min(self::MAX_BUCKETS, intdiv($durationms, 1000)));
    }

    /**
     * The summary cards of the report.
     *
     * @param cm_info $cm The activity course module.
     * @param int $groupid The selected group, or 0.
     * @return array{enrolled: int, opened: int, completed: ?int, completedpercent: ?float, averagepercent: float,
     *     watchedms: int, completionenabled: bool, statuscounts: array{notstarted: int, inprogress: int, completed: int}}
     */
    public static function summary(cm_info $cm, int $groupid): array {
        global $DB;

        $ids = data_provider::learner_ids($cm, $groupid);
        $completionenabled = data_provider::completion_enabled($cm);

        $opened = 0;
        $sumpercent = 0.0;
        $watchedms = 0;
        $completedids = [];
        $startedids = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            [$insql, $inparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
            $rs = $DB->get_recordset_sql(
                "SELECT userid, percent, watchedms
                   FROM {sisplay_progress}
                  WHERE sisplayid = :sisplayid AND userid $insql",
                $inparams + ['sisplayid' => $cm->instance]
            );
            foreach ($rs as $row) {
                if ((float) $row->percent > 0) {
                    $opened++;
                    $startedids[(int) $row->userid] = true;
                }
                $sumpercent += (float) $row->percent;
                $watchedms += (int) $row->watchedms;
            }
            $rs->close();

            if ($completionenabled) {
                $rs = $DB->get_recordset_sql(
                    "SELECT userid
                       FROM {course_modules_completion}
                      WHERE coursemoduleid = :cmid AND completionstate IN (:complete, :pass) AND userid $insql",
                    $inparams + ['cmid' => $cm->id, 'complete' => COMPLETION_COMPLETE, 'pass' => COMPLETION_COMPLETE_PASS]
                );
                foreach ($rs as $row) {
                    $completedids[(int) $row->userid] = true;
                }
                $rs->close();
            }
        }
        $completed = count($completedids);
        $inprogress = count(array_diff_key($startedids, $completedids));

        $enrolled = count($ids);

        return [
            'enrolled' => $enrolled,
            'opened' => $opened,
            'completed' => $completionenabled ? $completed : null,
            'completedpercent' => $completionenabled ? ($enrolled ? round(100 * $completed / $enrolled, 2) : 0.0) : null,
            'averagepercent' => $enrolled ? round($sumpercent / $enrolled, 2) : 0.0,
            'watchedms' => $watchedms,
            'completionenabled' => $completionenabled,
            'statuscounts' => [
                'notstarted' => $enrolled - $completed - $inprogress,
                'inprogress' => $inprogress,
                'completed' => $completed,
            ],
        ];
    }

    /**
     * The retention curve: how many learners watched each part of the video.
     *
     * A bucket counts for a learner when the union of the learner's intervals covers at least half of it.
     * Intervals are clamped to the video duration and malformed ones are ignored.
     *
     * @param cm_info $cm The activity course module.
     * @param int $groupid The selected group, or 0.
     * @return array{durationms: int, buckets: int, learners: int, values: int[]}
     */
    public static function retention(cm_info $cm, int $groupid): array {
        global $DB;

        $ids = data_provider::learner_ids($cm, $groupid);
        $durationms = (int) $DB->get_field('sisplay', 'durationms', ['id' => $cm->instance], MUST_EXIST);
        $buckets = self::bucket_count($durationms);
        $result = ['durationms' => $durationms, 'buckets' => $buckets, 'learners' => count($ids), 'values' => []];
        if ($buckets === 0) {
            return $result;
        }

        $values = array_fill(0, $buckets, 0);
        $width = $durationms / $buckets;
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            [$insql, $inparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
            $rs = $DB->get_recordset_sql(
                "SELECT userid, intervals
                   FROM {sisplay_progress}
                  WHERE sisplayid = :sisplayid AND userid $insql",
                $inparams + ['sisplayid' => $cm->instance]
            );
            foreach ($rs as $row) {
                foreach (self::covered_buckets((string) $row->intervals, $durationms, $buckets, $width) as $index) {
                    $values[$index]++;
                }
            }
            $rs->close();
        }
        $result['values'] = $values;

        return $result;
    }

    /**
     * The buckets one learner covers by at least half.
     *
     * @param string $json The stored intervals, a JSON list of [startms, endms] pairs.
     * @param int $durationms The video duration.
     * @param int $buckets The number of buckets.
     * @param float $width The width of a bucket, in milliseconds.
     * @return int[] Bucket indexes.
     */
    private static function covered_buckets(string $json, int $durationms, int $buckets, float $width): array {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }

        $intervals = [];
        foreach ($decoded as $pair) {
            if (!is_array($pair) || count($pair) !== 2 || !is_numeric($pair[0] ?? null) || !is_numeric($pair[1] ?? null)) {
                continue;
            }
            $start = max(0, (int) $pair[0]);
            $end = min($durationms, (int) $pair[1]);
            if ($end > $start) {
                $intervals[] = [$start, $end];
            }
        }
        if (!$intervals) {
            return [];
        }

        // Merge overlapping intervals so a bucket is not counted twice.
        usort($intervals, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [$intervals[0]];
        foreach (array_slice($intervals, 1) as [$start, $end]) {
            $last = count($merged) - 1;
            if ($start <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }

        $overlap = [];
        foreach ($merged as [$start, $end]) {
            $first = (int) floor($start / $width);
            $last = min($buckets - 1, (int) floor(($end - 1) / $width));
            for ($i = $first; $i <= $last; $i++) {
                $overlap[$i] = ($overlap[$i] ?? 0) + min($end, ($i + 1) * $width) - max($start, $i * $width);
            }
        }

        $covered = [];
        foreach ($overlap as $index => $length) {
            if (2 * $length >= $width) {
                $covered[] = $index;
            }
        }

        return $covered;
    }
}
