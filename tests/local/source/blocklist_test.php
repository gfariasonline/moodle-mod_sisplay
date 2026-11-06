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
 * Tests for the blocked domain list.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\local\source\blocklist
 */
final class blocklist_test extends advanced_testcase {
    /**
     * A blocked domain also blocks its subdomains, and nothing else.
     */
    public function test_blocked_domain_and_subdomains(): void {
        $this->resetAfterTest();
        set_config('blockeddomains', "bad.example\nfoo.test", 'mod_sisplay');

        $this->assertTrue(blocklist::is_blocked('https://bad.example/x'));
        $this->assertTrue(blocklist::is_blocked('https://cdn.bad.example/x'));
        $this->assertFalse(blocklist::is_blocked('https://good.example/x'));
        $this->assertFalse(blocklist::is_blocked('https://notbad.example/x'));
    }

    /**
     * Without configuration nothing is blocked.
     */
    public function test_nothing_is_blocked_without_configuration(): void {
        $this->resetAfterTest();

        $this->assertFalse(blocklist::is_blocked('https://bad.example/x'));
    }

    /**
     * Entries may carry a scheme, a path, surrounding spaces, upper case and CRLF line endings.
     */
    public function test_entries_are_normalised_before_comparison(): void {
        $this->resetAfterTest();
        set_config('blockeddomains', "https://Bad.Example/some/path\r\n  FOO.test  ", 'mod_sisplay');

        $this->assertTrue(blocklist::is_blocked('https://bad.example/x'));
        $this->assertTrue(blocklist::is_blocked('https://sub.foo.test/x'));
        $this->assertFalse(blocklist::is_blocked('https://good.example/x'));
    }

    /**
     * Values without a host, such as a bare video id, are never blocked.
     */
    public function test_values_without_host_are_not_blocked(): void {
        $this->resetAfterTest();
        set_config('blockeddomains', "bad.example\nyoutube.com", 'mod_sisplay');

        $this->assertFalse(blocklist::is_blocked('dQw4w9WgXcQ'));
        $this->assertFalse(blocklist::is_blocked(''));
        $this->assertFalse(blocklist::is_blocked('not a url'));
    }

    /**
     * Sources are checked against the domain that serves them; uploads are never blocked.
     */
    public function test_is_source_blocked_uses_the_serving_domain(): void {
        $this->resetAfterTest();
        set_config('blockeddomains', "youtube.com\nbad.example", 'mod_sisplay');

        $this->assertTrue(blocklist::is_source_blocked(new source(source::YOUTUBE, 'dQw4w9WgXcQ')));
        $this->assertFalse(blocklist::is_source_blocked(new source(source::VIMEO, '76979871')));
        $this->assertTrue(blocklist::is_source_blocked(new source(source::LINK, 'https://cdn.bad.example/v.mp4')));
        $this->assertTrue(blocklist::is_source_blocked(new source(source::EMBED, 'https://bad.example/e/1')));
        $this->assertFalse(blocklist::is_source_blocked(new source(source::UPLOAD, '')));
    }
}
