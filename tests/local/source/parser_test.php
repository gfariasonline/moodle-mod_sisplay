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

namespace mod_sisplay\local\source;

use advanced_testcase;

/**
 * Tests for the video source parser.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\local\source\parser
 */
final class parser_test extends advanced_testcase {
    /**
     * Every accepted YouTube format yields the bare video id.
     *
     * @param string $input What the teacher entered.
     * @dataProvider youtube_formats_provider
     */
    public function test_youtube_formats_yield_the_video_id(string $input): void {
        $source = parser::parse(source::YOUTUBE, $input);

        $this->assertNotNull($source, $input);
        $this->assertSame(source::YOUTUBE, $source->type);
        $this->assertSame('dQw4w9WgXcQ', $source->reference);
        $this->assertSame('', $source->hash);
        $this->assertFalse($source->is_hls());
    }

    /**
     * The accepted YouTube formats.
     *
     * @return array[]
     */
    public static function youtube_formats_provider(): array {
        return [
            'watch url' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'watch url with extra parameters' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=42s&list=PL0123456789'],
            'short host with time' => ['https://youtu.be/dQw4w9WgXcQ?t=42'],
            'shorts' => ['https://www.youtube.com/shorts/dQw4w9WgXcQ'],
            'embed' => ['https://www.youtube.com/embed/dQw4w9WgXcQ'],
            'live' => ['https://www.youtube.com/live/dQw4w9WgXcQ'],
            'mobile host' => ['https://m.youtube.com/watch?v=dQw4w9WgXcQ'],
            'privacy enhanced host' => ['https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ'],
            'bare id' => ['dQw4w9WgXcQ'],
        ];
    }

    /**
     * Every accepted Vimeo format yields the id and, when present, the unlisted hash.
     *
     * @param string $input What the teacher entered.
     * @param string $expectedhash The unlisted hash expected in the value object.
     * @dataProvider vimeo_formats_provider
     */
    public function test_vimeo_formats_yield_id_and_hash(string $input, string $expectedhash): void {
        $source = parser::parse(source::VIMEO, $input);

        $this->assertNotNull($source, $input);
        $this->assertSame(source::VIMEO, $source->type);
        $this->assertSame('76979871', $source->reference);
        $this->assertSame($expectedhash, $source->hash);
    }

    /**
     * The accepted Vimeo formats.
     *
     * @return array[]
     */
    public static function vimeo_formats_provider(): array {
        return [
            'plain url' => ['https://vimeo.com/76979871', ''],
            'unlisted url' => ['https://vimeo.com/76979871/abcdef1234', 'abcdef1234'],
            'player url with hash' => ['https://player.vimeo.com/video/76979871?h=abcdef1234', 'abcdef1234'],
            'bare id' => ['76979871', ''],
        ];
    }

    /**
     * A direct link is stored exactly as entered, query string included.
     */
    public function test_link_keeps_query_string_unchanged(): void {
        $url = 'https://cdn.example.com/v.mp4?token=a%2Bb&x=1+2';
        $source = parser::parse(source::LINK, $url);

        $this->assertNotNull($source);
        $this->assertSame(source::LINK, $source->type);
        $this->assertSame($url, $source->reference);
        $this->assertFalse($source->is_hls());

        $hls = parser::parse(source::LINK, 'https://cdn.example.com/live/master.m3u8?sig=a&b=c');
        $this->assertNotNull($hls);
        $this->assertTrue($hls->is_hls());
    }

    /**
     * A generic embed is stored exactly as entered.
     */
    public function test_embed_keeps_input_unchanged(): void {
        $url = 'https://player.example.com/embed/123?autoplay=0';
        $source = parser::parse(source::EMBED, $url);

        $this->assertNotNull($source);
        $this->assertSame(source::EMBED, $source->type);
        $this->assertSame($url, $source->reference);
        $this->assertFalse($source->is_hls());
    }

    /**
     * A generic embed never points to the site itself, localhost or a literal IP address.
     *
     * @param string $url What the teacher entered.
     * @dataProvider forbidden_embed_hosts_provider
     */
    public function test_embed_rejects_own_host_localhost_and_ip_literals(string $url): void {
        $this->assertNull(parser::parse(source::EMBED, $url), $url);
        $this->assertTrue(parser::has_forbidden_embed_host($url), $url);
    }

    /**
     * Embed URLs on forbidden hosts.
     *
     * @return array[]
     */
    public static function forbidden_embed_hosts_provider(): array {
        return [
            'own host' => ['https://www.example.com/moodle/login/index.php'],
            'own host upper case' => ['https://WWW.EXAMPLE.COM/x'],
            'own host trailing dot' => ['https://www.example.com./x'],
            'localhost' => ['https://localhost/x'],
            'localhost with port' => ['https://localhost:8443/x'],
            'localhost subdomain' => ['https://admin.localhost/x'],
            'ipv4' => ['https://192.168.0.10/x'],
            'ipv4 loopback' => ['https://127.0.0.1/x'],
            'ipv4 metadata' => ['https://169.254.169.254/latest/meta-data'],
            'ipv4 decimal' => ['https://2130706433/x'],
            'ipv4 hex' => ['https://0x7f.0.0.1/x'],
            'ipv4 octal' => ['https://0177.0.0.1/x'],
            'ipv6 loopback' => ['https://[::1]/x'],
            'ipv6 mapped' => ['https://[::ffff:127.0.0.1]/x'],
            'userinfo trick' => ['https://player.example.com@127.0.0.1/x'],
        ];
    }

    /**
     * Direct links and other hosts are not affected by the embed host rules.
     */
    public function test_embed_host_rules_do_not_touch_links_or_other_hosts(): void {
        $this->assertNotNull(parser::parse(source::EMBED, 'https://player.example.com/embed/1'));
        $this->assertNotNull(parser::parse(source::EMBED, 'https://example.com/embed/1'));
        $this->assertNotNull(parser::parse(source::EMBED, 'https://localhostel.example.com/embed/1'));
        $this->assertNotNull(parser::parse(source::LINK, 'https://www.example.com/video.mp4'));
        $this->assertNotNull(parser::parse(source::LINK, 'https://127.0.0.1/video.mp4'));
    }

    /**
     * Hostile or malformed input never becomes a source.
     *
     * @param string $type The source type being parsed.
     * @param string $input What the teacher entered.
     * @dataProvider hostile_inputs_provider
     */
    public function test_hostile_urls_are_rejected(string $type, string $input): void {
        $this->assertNull(parser::parse($type, $input), $type . ': ' . $input);
    }

    /**
     * Inputs that must be rejected, by type.
     *
     * @return array[]
     */
    public static function hostile_inputs_provider(): array {
        $common = [
            'attribute injection' => 'https://x.example/p" onload="alert(1)',
            'space in path' => 'https://x.example/ p',
            'script tag' => 'https://x.example/p<script>',
            'javascript scheme' => 'javascript:alert(1)',
            'data scheme' => 'data:text/html,x',
            'plain http' => 'http://cdn.example.com/v.mp4',
            'ftp scheme' => 'ftp://x.example/v.mp4',
            'null byte' => "https://cdn.example.com/v.mp4\0",
            'empty input' => '',
        ];

        $cases = [];
        foreach ([source::LINK, source::EMBED, source::YOUTUBE, source::VIMEO] as $type) {
            foreach ($common as $name => $input) {
                $cases[$type . ': ' . $name] = [$type, $input];
            }
        }
        // A valid https URL on a foreign host is only hostile for the id-based providers.
        $foreign = 'https://evil.example/watch?v=dQw4w9WgXcQ';
        $cases['youtube: foreign host'] = [source::YOUTUBE, $foreign];
        $cases['vimeo: foreign host'] = [source::VIMEO, $foreign];

        return $cases;
    }

    /**
     * An upload has no parseable reference.
     */
    public function test_upload_is_not_parseable(): void {
        $this->assertNull(parser::parse(source::UPLOAD, ''));
        $this->assertNull(parser::parse(source::UPLOAD, 'whatever'));
        $this->assertNull(parser::parse('unknown', 'https://cdn.example.com/v.mp4'));
    }
}
