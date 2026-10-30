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

namespace mod_sisplay\local\provider;

use advanced_testcase;
use mod_sisplay\local\source\source;

/**
 * Tests for the provider manager.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\local\provider\manager
 */
final class manager_test extends advanced_testcase {

    /**
     * Each source type maps to the provider that plays it.
     */
    public function test_each_source_type_maps_to_its_provider(): void {
        $this->assertInstanceOf(youtube::class, manager::for_source(new source(source::YOUTUBE, 'dQw4w9WgXcQ')));
        $this->assertInstanceOf(vimeo::class, manager::for_source(new source(source::VIMEO, '76979871')));
        $this->assertInstanceOf(html5::class, manager::for_source(new source(source::UPLOAD, '')));
        $this->assertInstanceOf(html5::class, manager::for_source(new source(source::LINK, 'https://cdn.example.com/v.mp4')));
        $this->assertInstanceOf(embed::class, manager::for_source(new source(source::EMBED, 'https://x.example/p')));
    }

    /**
     * Only the generic embed cannot be tracked.
     */
    public function test_embed_does_not_support_tracking(): void {
        $this->assertFalse(manager::for_source(new source(source::EMBED, 'https://x.example/p'))->supports_tracking());
        $this->assertTrue(manager::for_source(new source(source::YOUTUBE, 'dQw4w9WgXcQ'))->supports_tracking());
        $this->assertTrue(manager::for_source(new source(source::VIMEO, '76979871'))->supports_tracking());
        $this->assertTrue(manager::for_source(new source(source::LINK, 'https://cdn.example.com/v.mp4'))->supports_tracking());
        $this->assertTrue(manager::for_source(new source(source::UPLOAD, ''))->supports_tracking());
    }

    /**
     * An unknown source type is rejected.
     */
    public function test_unknown_type_throws(): void {
        $this->expectException(\coding_exception::class);
        manager::for_source(new source('mystery', 'x'));
    }
}
