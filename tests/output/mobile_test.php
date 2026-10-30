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

namespace mod_sisplay\output;

use advanced_testcase;

/**
 * Tests for the Moodle App content response.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\output\mobile
 */
final class mobile_test extends advanced_testcase {
    /**
     * The response has the template, the script and scalar-only otherdata.
     */
    public function test_course_view_returns_template_script_and_json_options(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'sourcetype' => 'youtube',
            'sourceref' => 'dQw4w9WgXcQ',
            'playersize' => '4:3',
        ]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        $result = mobile::mobile_course_view(['cmid' => $activity->cmid, 'courseid' => $course->id]);

        $this->assertSame('main', $result['templates'][0]['id']);
        $this->assertStringContainsString('mod-sisplay-yt-' . $activity->cmid, $result['templates'][0]['html']);
        $this->assertStringContainsString('mod-sisplay-ratio-4-3', $result['templates'][0]['html']);
        $this->assertStringContainsString('mod_sisplay_view_sisplay', $result['templates'][0]['html']);
        $this->assertNotSame('', $result['javascript']);

        foreach ($result['otherdata'] as $value) {
            $this->assertTrue(is_scalar($value), 'otherdata must hold scalars only');
        }
        $options = json_decode($result['otherdata']['options'], true);
        $this->assertSame('youtube', $options['sourcetype']);
        $this->assertSame('dQw4w9WgXcQ', $options['reference']);
        $this->assertSame((int) $activity->cmid, $options['cmid']);
        $this->assertFalse($options['canset']);
    }

    /**
     * A direct link is handed to the app unchanged.
     */
    public function test_options_carry_the_direct_link_unchanged(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $link = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'sourcetype' => 'link',
            'sourceref' => 'https://cdn.example.com/a.mp4?x=1&y=2',
        ]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        $result = mobile::mobile_course_view(['cmid' => $link->cmid, 'courseid' => $course->id]);
        $options = json_decode($result['otherdata']['options'], true);
        $this->assertSame('https://cdn.example.com/a.mp4?x=1&y=2', $options['mediaurl']);
    }

    /**
     * An unlisted Vimeo hash travels with the id.
     */
    public function test_options_carry_the_vimeo_hash(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $vimeo = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'sourcetype' => 'vimeo',
            'sourceref' => 'https://vimeo.com/76979871/abcdef1234',
        ]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        $result = mobile::mobile_course_view(['cmid' => $vimeo->cmid, 'courseid' => $course->id]);
        $options = json_decode($result['otherdata']['options'], true);
        $this->assertSame('76979871', $options['reference']);
        $this->assertSame('abcdef1234', $options['hash']);
    }

    /**
     * Someone who cannot view the activity gets nothing.
     */
    public function test_course_view_requires_access(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('sisplay', ['course' => $course->id]);
        $outsider = $this->getDataGenerator()->create_user();
        $this->setUser($outsider);

        $this->expectException(\require_login_exception::class);
        mobile::mobile_course_view(['cmid' => $activity->cmid, 'courseid' => $course->id]);
    }
}
