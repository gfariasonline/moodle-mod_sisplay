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

/**
 * Tests for the supervideo bucket map converter.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\local\migration\map_converter
 */
final class map_converter_test extends \advanced_testcase {
    /**
     * Builds an analyse() input row.
     *
     * @param string $map The map JSON.
     * @param int $duration The duration in seconds.
     * @param int $percent The native percent.
     * @param int $id The row id.
     * @param int $currenttime The current time in seconds.
     * @return array The row.
     */
    private function row(string $map, int $duration, int $percent, int $id = 1, int $currenttime = 0): array {
        return [
            'map' => $map, 'duration' => $duration, 'currenttime' => $currenttime, 'percent' => $percent, 'id' => $id,
        ];
    }

    /**
     * Bucket i of a long video covers [i*D/100, (i+1)*D/100].
     */
    public function test_bucket_maps_to_proportional_interval(): void {
        $this->assertSame([[20000, 22000]], map_converter::convert_row('{"10":1}', 200));
    }

    /**
     * Videos up to 100 seconds use one bucket per second.
     */
    public function test_short_video_bucket_is_one_second(): void {
        $this->assertSame([[5000, 6000]], map_converter::convert_row('{"5":1}', 60));
    }

    /**
     * Keys outside 1..N never earn credit.
     */
    public function test_keys_outside_range_are_discarded(): void {
        $this->assertSame([], map_converter::convert_row('{"0":1,"101":1,"-3":1}', 200));
        $this->assertSame([[20000, 22000]], map_converter::convert_row('{"0":1,"10":1,"101":1,"-3":1}', 200));
        $this->assertSame([], map_converter::convert_row('{"61":1,"0":1}', 60));
        $this->assertSame([], map_converter::convert_row('{"abc":1,"1.5":1}', 200));
    }

    /**
     * Bucket 100 is an empty interval.
     */
    public function test_bucket_100_adds_no_credit(): void {
        $this->assertSame([], map_converter::convert_row('{"100":1}', 200));
        $this->assertSame([], map_converter::convert_row('{"60":1}', 60));
    }

    /**
     * Bucket 1 covers [D/100, 2D/100].
     */
    public function test_bucket_1_covers_second_percent(): void {
        $this->assertSame([[2000, 4000]], map_converter::convert_row('{"1":1}', 200));
    }

    /**
     * A bucket listed twice counts once.
     */
    public function test_duplicate_buckets_do_not_double_credit(): void {
        $this->assertSame([[20000, 22000]], map_converter::convert_row('{"10":1,"10":1}', 200));
        $result = map_converter::analyse([
            $this->row('{"10":1}', 200, 1, 1),
            $this->row('{"10":1}', 200, 1, 2),
        ]);
        $this->assertSame([[20000, 22000]], $result->intervals);
    }

    /**
     * Invalid maps and non-positive durations yield null.
     */
    public function test_invalid_input_returns_null(): void {
        $this->assertNull(map_converter::convert_row('not json', 200));
        $this->assertNull(map_converter::convert_row('', 200));
        $this->assertNull(map_converter::convert_row('{"10":1}', 0));
    }

    /**
     * Rows with a non-positive duration are ignored and reported.
     */
    public function test_zero_duration_row_is_ignored_and_reported(): void {
        $result = map_converter::analyse([$this->row('{"10":1}', 0, 10)]);
        $this->assertSame([], $result->intervals);
        $this->assertSame(0, $result->lastpositionms);
        $this->assertTrue($result->needsreview);
        $this->assertNotEmpty($result->reasons);
    }

    /**
     * Rows with very different durations are not credited.
     */
    public function test_divergent_durations_go_to_review_without_credit(): void {
        $result = map_converter::analyse([
            $this->row('{"10":1}', 100, 1, 1),
            $this->row('{"50":1}', 5000, 1, 2),
        ]);
        $this->assertTrue($result->needsreview);
        $this->assertNotEmpty($result->reasons);
        // Equal frequency: the later row (id 2, D=5000) is dominant, so the D=100 row earns nothing.
        $this->assertSame([[2500000, 2550000]], $result->intervals);

        $result = map_converter::analyse([
            $this->row('{"10":1}', 100, 1, 1),
            $this->row('{"20":1}', 100, 1, 2),
            $this->row('{"50":1}', 5000, 1, 3),
        ]);
        $this->assertTrue($result->needsreview);
        $this->assertSame([[10000, 11000], [20000, 21000]], $result->intervals);

        // Close durations are not divergent.
        $result = map_converter::analyse([
            $this->row('{"10":1}', 100, 1, 1),
            $this->row('{"20":1}', 110, 1, 2),
        ]);
        $this->assertFalse($result->needsreview);
        $this->assertCount(2, $result->intervals);
    }

    /**
     * Full maps with low percent, or maps with too many keys, are flagged and earn nothing.
     */
    public function test_suspicious_map_is_reported(): void {
        $full = json_encode(array_fill_keys(range(1, 100), 1));
        $result = map_converter::analyse([$this->row($full, 200, 10)]);
        $this->assertTrue($result->needsreview);
        $this->assertNotEmpty($result->reasons);
        $this->assertSame([], $result->intervals);

        $many = json_encode(array_fill_keys(range(1, 150), 1));
        $result = map_converter::analyse([$this->row($many, 200, 100)]);
        $this->assertTrue($result->needsreview);
        $this->assertSame([], $result->intervals);

        // A full map with a high percent is genuine.
        $result = map_converter::analyse([$this->row($full, 200, 100)]);
        $this->assertFalse($result->needsreview);
        $this->assertSame([[2000, 200000]], $result->intervals);
    }

    /**
     * The last position is taken from the highest row id that has progress.
     */
    public function test_last_position_comes_from_highest_row_id_with_percent(): void {
        $result = map_converter::analyse([
            $this->row('{"10":1}', 200, 1, 5, 30),
            $this->row('{"10":1}', 200, 1, 9, 45),
            $this->row('{}', 200, 0, 12, 99),
        ]);
        $this->assertSame(45000, $result->lastpositionms);

        $result = map_converter::analyse([$this->row('{"10":1}', 200, 1, 5, 900)]);
        $this->assertSame(200000, $result->lastpositionms);
    }

    /**
     * A map implying more than the row percent earns nothing; a consistent one keeps its credit.
     */
    public function test_result_percent_never_exceeds_native_map_percent(): void {
        $full = json_encode(array_fill_keys(range(1, 100), 1));
        $ninety = json_encode(array_fill_keys(range(1, 90), 1));
        $thirty = json_encode(array_fill_keys(range(1, 30), 1));

        foreach ([[$full, 200, 50], [$ninety, 200, 5], [$thirty, 200, 10], [$thirty, 60, 10]] as [$map, $duration, $percent]) {
            $result = map_converter::analyse([$this->row($map, $duration, $percent)]);
            $this->assertSame([], $result->intervals, "D={$duration} percent={$percent}");
            $this->assertTrue($result->needsreview);
            $this->assertNotEmpty($result->reasons);
        }
        $result = map_converter::analyse([$this->row($ninety, 200, 5)]);
        $this->assertSame(['inflatedmap:1'], $result->reasons);

        // Consistent within one point of tolerance.
        foreach ([[$thirty, 200, 30], [$thirty, 200, 29], [$ninety, 3600, 90]] as [$map, $duration, $percent]) {
            $result = map_converter::analyse([$this->row($map, $duration, $percent)]);
            $this->assertFalse($result->needsreview);
            $this->assertLessThanOrEqual($percent + 1, intervals::percent($result->intervals, $duration * 1000));
            $this->assertGreaterThan(0, intervals::total($result->intervals));
        }
    }

    /**
     * The real supervideo map is a JSON list padded at index 0: the index is the bucket and index 0 is ignored.
     */
    public function test_real_list_map_is_accepted(): void {
        // Buckets 1 to 3 of a 200 s video.
        $this->assertSame([[2000, 8000]], map_converter::convert_row('[0,1,1,1]', 200));
        // As sent by the player (sparse JavaScript array): index 0 null, unset buckets 0.
        $this->assertSame([[2000, 4000], [6000, 8000]], map_converter::convert_row('[null,1,0,1]', 200));
        // Index 0 never earns credit, even when set.
        $this->assertSame([[2000, 4000]], map_converter::convert_row('[1,1]', 200));
        $this->assertSame([], map_converter::convert_row('[]', 200));
        // Short video: one bucket per second.
        $this->assertSame([[1000, 3000]], map_converter::convert_row('[0,1,1]', 60));

        $result = map_converter::analyse([$this->row('[0,1,1,1]', 200, 3)]);
        $this->assertSame([[2000, 8000]], $result->intervals);
        $this->assertFalse($result->needsreview);
        $this->assertSame([], $result->reasons);

        // A full real list of a long video (101 entries, index 0 padded) is not suspicious.
        $full = json_encode(array_merge([0], array_fill(0, 100, 1)));
        $result = map_converter::analyse([$this->row($full, 200, 100)]);
        $this->assertFalse($result->needsreview);
        $this->assertSame([[2000, 200000]], $result->intervals);

        // The list is checked against the row percent like the object.
        $result = map_converter::analyse([$this->row(json_encode(array_merge([0], array_fill(0, 50, 1))), 200, 10)]);
        $this->assertSame(['inflatedmap:1'], $result->reasons);
    }

    /**
     * Only the value 1 marks a bucket.
     */
    public function test_only_value_one_marks_a_bucket(): void {
        $this->assertSame([[20000, 22000]], map_converter::convert_row('{"10":1,"11":2,"12":true,"13":"x","14":null,"15":0}', 200));
        $this->assertSame([[20000, 22000]], map_converter::convert_row('{"10":"1"}', 200));
    }

    /**
     * A key with a trailing newline is not an integer key.
     */
    public function test_key_with_trailing_newline_is_discarded(): void {
        $this->assertSame([], map_converter::convert_row("{\"5\\n\":1}", 200));
    }

    /**
     * Missing row fields cause neither warnings nor errors.
     */
    public function test_missing_fields_do_not_warn(): void {
        $result = map_converter::analyse([['percent' => 10], ['id' => 3, 'duration' => 200, 'percent' => 1]]);
        $this->assertFalse($result->needsreview && $result->intervals !== []);
        $this->assertSame([], $result->intervals);
        $this->assertNotEmpty($result->reasons);
    }

    /**
     * An absurd duration is an invalid row, not a TypeError.
     */
    public function test_huge_duration_is_invalid(): void {
        $this->assertNull(map_converter::convert_row('{"10":1}', PHP_INT_MAX));
        $result = map_converter::analyse([$this->row('{"10":1}', PHP_INT_MAX, 1)]);
        $this->assertSame([], $result->intervals);
        $this->assertTrue($result->needsreview);
        $this->assertSame(['invalidmap:1'], $result->reasons);
        $this->assertNotNull(map_converter::convert_row('{"10":1}', 86400));
    }
}
