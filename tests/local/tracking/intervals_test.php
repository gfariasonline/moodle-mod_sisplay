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

use advanced_testcase;

/**
 * Tests for the watched-interval engine.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\local\tracking\intervals
 */
final class intervals_test extends advanced_testcase {

    /**
     * Overlapping and adjacent segments become a single interval.
     */
    public function test_merges_overlapping_and_adjacent(): void {
        $this->assertSame(
            [[0, 3000]],
            intervals::normalize([[0, 1000], [1000, 2000], [1500, 3000]])
        );
    }

    /**
     * Empty, inverted and negative segments are dropped.
     */
    public function test_drops_invalid_segments(): void {
        $this->assertSame([], intervals::normalize([[5, 5], [10, 3], [-5, 10]]));
    }

    /**
     * Merged intervals shorter than the minimum earn no credit.
     */
    public function test_ignores_segments_shorter_than_250ms(): void {
        $this->assertSame([[1000, 1250]], intervals::normalize([[0, 249], [1000, 1250]]));
    }

    /**
     * Jumping to the end only credits what was actually watched.
     */
    public function test_skip_to_end_earns_no_credit_for_the_gap(): void {
        $intervals = intervals::normalize([[0, 1000], [3599000, 3600000]]);

        $this->assertSame(2000, intervals::total($intervals));
        $this->assertSame(0.06, intervals::percent($intervals, 3600000));
    }

    /**
     * Without a positive duration the percentage does not exist yet.
     */
    public function test_percent_is_zero_when_duration_is_not_positive(): void {
        $intervals = intervals::normalize([[0, 1000]]);

        $this->assertSame(0.0, intervals::percent($intervals, 0));
        $this->assertSame(0.0, intervals::percent($intervals, -1));
    }

    /**
     * The percentage never goes past one hundred.
     */
    public function test_percent_is_capped_at_one_hundred(): void {
        $this->assertSame(100.0, intervals::percent([[0, 5000]], 3000));
    }

    /**
     * Clamping truncates what goes beyond the duration.
     */
    public function test_clamp_truncates_beyond_duration(): void {
        $this->assertSame([[0, 3000]], intervals::clamp([[0, 5000]], 3000));
    }

    /**
     * Clamping drops what starts after the end and empties everything without a duration.
     */
    public function test_clamp_drops_intervals_after_the_end(): void {
        $this->assertSame([[0, 1000]], intervals::clamp([[0, 1000], [4000, 5000]], 3000));
        $this->assertSame([], intervals::clamp([[0, 1000]], 0));
    }

    /**
     * The total is the merged length, not the sum of the raw segments.
     */
    public function test_total_sums_merged_length(): void {
        $this->assertSame(2000, intervals::total([[0, 1000], [500, 2000]]));
    }

    /**
     * Adding new segments to the stored ones merges everything.
     */
    public function test_add_merges_existing_and_new_segments(): void {
        $merged = intervals::add([[0, 1000]], [[900, 1500], [5000, 5500]]);

        $this->assertSame([[0, 1500], [5000, 5500]], $merged);
        $this->assertSame(2000, intervals::total($merged));
    }

    /**
     * Numeric values coming from web service clients are cast, and malformed input is dropped.
     */
    public function test_normalize_casts_numeric_values_and_drops_malformed_input(): void {
        $this->assertSame(
            [[0, 1000], [2000, 2300]],
            intervals::normalize([['0', '1000.0'], [2000.4, 2300.7]])
        );
        $this->assertSame(
            [[0, 1000]],
            intervals::normalize([[0, 1000], 'junk', [0], [1, 2, 3], [null, 5], [0, NAN], [0, INF]])
        );
        $this->assertSame([], intervals::normalize([]));
    }
}
