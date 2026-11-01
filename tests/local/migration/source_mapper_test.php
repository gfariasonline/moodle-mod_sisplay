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
 * Tests for the supervideo source mapper.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\local\migration\source_mapper
 */
final class source_mapper_test extends \advanced_testcase {
    /**
     * Builds a supervideo record.
     *
     * @param string $origem The supervideo origin.
     * @param string $videourl The URL, id or 'file'.
     * @param array $extra Fields overriding the defaults.
     * @return stdClass The record.
     */
    private function supervideo(string $origem, string $videourl, array $extra = []): stdClass {
        return (object) ($extra + [
            'origem' => $origem, 'videourl' => $videourl, 'playersize' => '16x9', 'showcontrols' => 1,
            'autoplay' => 0, 'markers' => '', 'grade_approval' => 0,
        ]);
    }

    /**
     * A YouTube URL becomes the 11-character video id.
     */
    public function test_youtube_url_becomes_video_id(): void {
        $this->resetAfterTest();
        $result = source_mapper::map($this->supervideo('youtube', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'), false);
        $this->assertTrue($result->migratable);
        $this->assertSame('youtube', $result->sourcetype);
        $this->assertSame('dQw4w9WgXcQ', $result->sourceref);
        $this->assertSame('', $result->sourcehash);
    }

    /**
     * The unlisted hash of a Vimeo URL goes to sourcehash.
     */
    public function test_vimeo_unlisted_hash_goes_to_sourcehash(): void {
        $this->resetAfterTest();
        $result = source_mapper::map($this->supervideo('vimeo', 'https://vimeo.com/123456789/abcdef1234'), false);
        $this->assertTrue($result->migratable);
        $this->assertSame('vimeo', $result->sourcetype);
        $this->assertSame('123456789', $result->sourceref);
        $this->assertSame('abcdef1234', $result->sourcehash);
    }

    /**
     * An http link is not migratable and nothing is converted.
     */
    public function test_link_http_is_not_migratable(): void {
        $this->resetAfterTest();
        $result = source_mapper::map($this->supervideo('link', 'http://example.com/video.mp4'), false);
        $this->assertFalse($result->migratable);
        $this->assertSame('insecureurl', $result->reason);
        $this->assertSame('', $result->sourcetype);
        $this->assertSame('', $result->sourceref);
    }

    /**
     * An http embed is not migratable and nothing is converted.
     */
    public function test_embed_http_is_not_migratable(): void {
        $this->resetAfterTest();
        $result = source_mapper::map($this->supervideo('embed', 'http://example.com/embed/1'), false);
        $this->assertFalse($result->migratable);
        $this->assertSame('insecureurl', $result->reason);
        $this->assertSame('', $result->sourcetype);
        $this->assertSame('', $result->sourceref);
    }

    /**
     * An https link is migratable.
     */
    public function test_https_link_is_migratable(): void {
        $this->resetAfterTest();
        $result = source_mapper::map($this->supervideo('link', 'https://example.com/video.mp4'), false);
        $this->assertTrue($result->migratable);
        $this->assertSame('', $result->reason);
        $this->assertSame('link', $result->sourcetype);
        $this->assertSame('https://example.com/video.mp4', $result->sourceref);
    }

    /**
     * A blocked domain is not migratable.
     */
    public function test_blocked_domain_is_not_migratable(): void {
        $this->resetAfterTest();
        set_config('blockeddomains', "example.com\n", 'mod_sisplay');
        $result = source_mapper::map($this->supervideo('link', 'https://cdn.example.com/video.mp4'), false);
        $this->assertFalse($result->migratable);
        $this->assertSame('blockeddomain', $result->reason);
    }

    /**
     * Unsupported origins each have their own reason.
     */
    public function test_drive_panda_ottflix_are_not_migratable(): void {
        $this->resetAfterTest();
        $expected = ['drive' => 'driveunsupported', 'pandavideo' => 'pandaunsupported', 'ottflix' => 'ottflixunsupported'];
        foreach ($expected as $origem => $reason) {
            $result = source_mapper::map($this->supervideo($origem, 'abc123'), false);
            $this->assertFalse($result->migratable, $origem);
            $this->assertSame($reason, $result->reason, $origem);
            $this->assertSame('', $result->sourcetype, $origem);
        }
    }

    /**
     * An unknown origin and an invalid YouTube value are not migratable.
     */
    public function test_unknown_origin_and_invalid_source_are_not_migratable(): void {
        $this->resetAfterTest();
        $result = source_mapper::map($this->supervideo('weird', 'x'), false);
        $this->assertSame('unknownorigin', $result->reason);
        $result = source_mapper::map($this->supervideo('youtube', 'not a video'), false);
        $this->assertFalse($result->migratable);
        $this->assertSame('invalidsource', $result->reason);
    }

    /**
     * An upload is migratable only when the stored file exists.
     */
    public function test_upload_without_file_is_not_migratable(): void {
        $this->resetAfterTest();
        $result = source_mapper::map($this->supervideo('upload', 'file'), false);
        $this->assertFalse($result->migratable);
        $this->assertSame('missingfile', $result->reason);

        $result = source_mapper::map($this->supervideo('upload', 'file'), true);
        $this->assertTrue($result->migratable);
        $this->assertSame('upload', $result->sourcetype);
        $this->assertSame('', $result->sourceref);
    }

    /**
     * Autoplay and markers are dropped with a warning; grade approval maps to a grade.
     */
    public function test_autoplay_and_markers_produce_warnings(): void {
        $this->resetAfterTest();
        $plain = source_mapper::map($this->supervideo('link', 'https://example.com/a.mp4'), false);
        $this->assertSame([], $plain->warnings);
        $this->assertSame(0, $plain->grade);

        $video = $this->supervideo('link', 'https://example.com/a.mp4', [
            'autoplay' => 1, 'markers' => '[{"t":10}]', 'grade_approval' => 1, 'showcontrols' => 0,
        ]);
        $result = source_mapper::map($video, false);
        $this->assertSame(['autoplaydiscarded', 'markersdiscarded'], $result->warnings);
        $this->assertSame(100, $result->grade);
        $this->assertSame(0, $result->showcontrols);
    }

    /**
     * Sizes are converted to the accepted ratios; unknown ones fall back to 16:9.
     */
    public function test_playersize_is_converted_and_unknown_falls_back_to_16_9(): void {
        $this->resetAfterTest();
        $cases = [
            '16x9' => '16:9', '4x3' => '4:3', '21x9' => '21:9', '1x1' => '1:1',
            '640x360' => '16:9', '480x360' => '4:3', '1000x1000' => '1:1', '2560x1080' => '21:9',
            'pdf' => '16:9', '' => '16:9', '0' => '16:9', '0x0' => '16:9', 'axb' => '16:9',
        ];
        foreach ($cases as $input => $expected) {
            $video = $this->supervideo('link', 'https://example.com/a.mp4', ['playersize' => (string) $input]);
            $this->assertSame($expected, source_mapper::map($video, false)->playersize, 'input "' . $input . '"');
        }
    }

    /**
     * The most frequent duration is the provisional one.
     */
    public function test_most_frequent_duration_is_provisional(): void {
        $this->assertSame([100000, 'provisional'], source_mapper::provisional_duration([100, 100, 100, 99]));
    }

    /**
     * Rows without duration are ignored.
     */
    public function test_zero_durations_are_ignored(): void {
        $this->assertSame([100000, 'provisional'], source_mapper::provisional_duration([0, 100, 100, 0]));
    }

    /**
     * A dominant value covering less than 60% of the rows gives unknown.
     */
    public function test_large_divergence_gives_unknown(): void {
        $this->assertSame([0, 'unknown'], source_mapper::provisional_duration([100, 300, 900]));
    }

    /**
     * No rows (or only zero durations) give unknown.
     */
    public function test_no_rows_gives_unknown(): void {
        $this->assertSame([0, 'unknown'], source_mapper::provisional_duration([]));
        $this->assertSame([0, 'unknown'], source_mapper::provisional_duration([0, 0]));
    }
}
