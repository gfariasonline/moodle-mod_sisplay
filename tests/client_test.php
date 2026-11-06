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

namespace mod_sisplay;

use advanced_testcase;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/sisplay/lib.php');

/**
 * Tests for what the server hands to the browser client and the packaged libraries.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     ::sisplay_get_client_options
 */
final class client_test extends advanced_testcase {
    /**
     * Learners get the source type and the packaged library URLs, and cannot set the duration.
     */
    public function test_client_options_for_a_student(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'sourcetype' => 'link',
            'sourceref' => 'https://cdn.example.com/video/index.m3u8',
            'blockseek' => 1,
        ]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        $sisplay = $DB->get_record('sisplay', ['id' => $activity->id], '*', MUST_EXIST);
        $context = \context_module::instance($activity->cmid);
        $options = sisplay_get_client_options($sisplay, sisplay_get_source($sisplay), $context);

        $this->assertSame('link', $options['sourcetype']);
        $this->assertTrue($options['ishls']);
        $this->assertTrue($options['blockseek']);
        $this->assertFalse($options['canset']);
        $this->assertStringEndsWith('/mod/sisplay/thirdparty/hls/hls.min.js', $options['libs']['hls']);
        $this->assertStringEndsWith('/mod/sisplay/thirdparty/vimeo-player/player.min.js', $options['libs']['vimeo']);
    }

    /**
     * Teachers may set the duration.
     */
    public function test_client_options_let_a_teacher_set_the_duration(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'sourcetype' => 'youtube',
            'sourceref' => 'dQw4w9WgXcQ',
        ]);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);

        $sisplay = $DB->get_record('sisplay', ['id' => $activity->id], '*', MUST_EXIST);
        $context = \context_module::instance($activity->cmid);
        $options = sisplay_get_client_options($sisplay, sisplay_get_source($sisplay), $context);

        $this->assertTrue($options['canset']);
        $this->assertSame('unknown', $options['durationstate']);
    }

    /**
     * The player size and the controls switch reach the markup, and an unknown size falls back to 16:9.
     */
    public function test_player_size_and_controls_reach_the_markup(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'sourcetype' => 'youtube',
            'sourceref' => 'dQw4w9WgXcQ',
            'playersize' => '4:3',
            'showcontrols' => 0,
        ]);
        $sisplay = $DB->get_record('sisplay', ['id' => $activity->id], '*', MUST_EXIST);
        $context = \context_module::instance($activity->cmid);
        $output = $PAGE->get_renderer('core');

        $data = (new \mod_sisplay\output\player(sisplay_get_source($sisplay), $sisplay, $context))
            ->export_for_template($output);
        $this->assertSame('mod_sisplay-ratio-4-3', $data['ratioclass']);
        $this->assertStringContainsString('&controls=0', $data['embedurl']);

        $sisplay->showcontrols = 1;
        $sisplay->playersize = '<script>';
        $data = (new \mod_sisplay\output\player(sisplay_get_source($sisplay), $sisplay, $context))
            ->export_for_template($output);
        $this->assertSame('mod_sisplay-ratio-16-9', $data['ratioclass']);
        $this->assertStringNotContainsString('controls=0', $data['embedurl']);
        $options = sisplay_get_client_options($sisplay, sisplay_get_source($sisplay), $context);
        $this->assertTrue($options['showcontrols']);
    }

    /**
     * An existing activity stops playing once its domain is blocked, and a stored embed on a forbidden host is refused.
     */
    public function test_playable_source_honours_the_blocklist_and_the_embed_rules(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'sourcetype' => 'link',
            'sourceref' => 'https://cdn.later.example/video.mp4',
        ]);
        $sisplay = $DB->get_record('sisplay', ['id' => $activity->id], '*', MUST_EXIST);

        [$source, $reason] = sisplay_get_playable_source($sisplay);
        $this->assertNotNull($source);
        $this->assertSame('', $reason);

        set_config('blockeddomains', 'later.example', 'mod_sisplay');
        [$source, $reason] = sisplay_get_playable_source($sisplay);
        $this->assertNull($source);
        $this->assertSame('sourceblockedplayer', $reason);
        $this->assertNotSame('', get_string($reason, 'mod_sisplay'));

        // Rows stored before the embed rules existed are not played either.
        foreach (['https://www.example.com/moodle/login/', 'https://127.0.0.1/x', 'https://[::1]/x'] as $url) {
            $sisplay->sourcetype = 'embed';
            $sisplay->sourceref = $url;
            [$source, $reason] = sisplay_get_playable_source($sisplay);
            $this->assertNull($source, $url);
            $this->assertSame('novideo', $reason);
        }
    }

    /**
     * Every file under thirdparty/ is declared with a version and a license.
     */
    public function test_thirdparty_libs_are_declared(): void {
        global $CFG;
        $base = $CFG->dirroot . '/mod/sisplay/';
        $xml = simplexml_load_file($base . 'thirdpartylibs.xml');

        $declared = [];
        foreach ($xml->library as $library) {
            $declared[] = (string) $library->location;
            $this->assertNotSame('', (string) $library->version);
            $this->assertNotSame('', (string) $library->license);
            $this->assertFileExists($base . $library->location);
        }

        $directory = new \RecursiveDirectoryIterator($base . 'thirdparty', \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($directory) as $file) {
            if (preg_match('/\.(js|css)$/', $file->getFilename())) {
                $relative = substr($file->getPathname(), strlen($base));
                $this->assertContains($relative, $declared);
            }
        }
    }
}
