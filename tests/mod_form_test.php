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
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/mod/sisplay/mod_form.php');

/**
 * Tests for the activity settings form.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay_mod_form
 */
final class mod_form_test extends advanced_testcase {
    /**
     * Renders the form for a new activity and for an existing one.
     */
    public function test_form_renders_for_new_and_existing_activity(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $PAGE->set_url('/course/modedit.php');
        $PAGE->set_course($course);

        [$module, $context, $cw, $cm, $data] = prepare_new_moduleinfo_data($course, 'sisplay', 0);
        $form = new \mod_sisplay_mod_form($data, $cw->section, $cm, $course);
        ob_start();
        $form->display();
        $html = ob_get_clean();
        foreach (['sourcetype', 'sourceref', 'files', 'completionpercent', 'blockseek', 'grade'] as $field) {
            $this->assertStringContainsString('name="' . $field, $html, $field);
        }

        $instance = $this->getDataGenerator()->create_module('sisplay', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('sisplay', $instance->id);
        [$cm, $context, $module, $data, $cw] = get_moduleinfo_data($cm, $course);
        $this->assertSame('youtube', $data->sourcetype);
        $form = new \mod_sisplay_mod_form($data, $cw->section, $cm, $course);
        ob_start();
        $form->display();
        $html = ob_get_clean();
        $this->assertStringContainsString('name="sourceref"', $html);
    }

    /**
     * The server-side validation accepts parsed sources and rejects everything else.
     *
     * @param string $type The source type selected in the form.
     * @param string $reference The value entered for the source.
     * @param bool $valid Whether the source must be accepted.
     * @dataProvider source_validation_provider
     */
    public function test_validation_rejects_invalid_sources(string $type, string $reference, bool $valid): void {
        $form = $this->build_form();

        $errors = $form->validation($this->submitted_data(['sourcetype' => $type, 'sourceref' => $reference]), []);

        $this->assertSame($valid, !isset($errors['sourceref']), $type . ': ' . $reference);
    }

    /**
     * Sources to accept and to reject.
     *
     * @return array[]
     */
    public static function source_validation_provider(): array {
        return [
            'youtube bare id' => ['youtube', 'dQw4w9WgXcQ', true],
            'youtube url' => ['youtube', 'https://youtu.be/dQw4w9WgXcQ?t=42', true],
            'youtube foreign host' => ['youtube', 'https://evil.example/watch?v=dQw4w9WgXcQ', false],
            'vimeo unlisted url' => ['vimeo', 'https://vimeo.com/76979871/abcdef1234', true],
            'link https' => ['link', 'https://cdn.example.com/v.mp4?token=a%2Bb', true],
            'link plain http' => ['link', 'http://cdn.example.com/v.mp4', false],
            'embed https' => ['embed', 'https://player.example.com/embed/1', true],
            'embed attribute injection' => ['embed', 'https://x.example/p" onload="alert(1)', false],
        ];
    }

    /**
     * A source hosted on a blocked domain is rejected, by URL or by bare provider id.
     */
    public function test_validation_rejects_blocked_domains(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('blockeddomains', "bad.example\nyoutube.com", 'mod_sisplay');
        $form = $this->build_form();

        $errors = $form->validation($this->submitted_data([
            'sourcetype' => 'link',
            'sourceref' => 'https://cdn.bad.example/v.mp4',
        ]), []);
        $this->assertArrayHasKey('sourceref', $errors);
        $this->assertSame(get_string('sourceblocked', 'mod_sisplay'), $errors['sourceref']);

        $errors = $form->validation($this->submitted_data([
            'sourcetype' => 'youtube',
            'sourceref' => 'dQw4w9WgXcQ',
        ]), []);
        $this->assertArrayHasKey('sourceref', $errors);

        $errors = $form->validation($this->submitted_data([
            'sourcetype' => 'link',
            'sourceref' => 'https://good.example/v.mp4',
        ]), []);
        $this->assertArrayNotHasKey('sourceref', $errors);
    }

    /**
     * An embed on the site itself, localhost or an IP address is refused with its own message.
     */
    public function test_validation_rejects_forbidden_embed_hosts_with_a_specific_message(): void {
        $form = $this->build_form();

        foreach (['https://www.example.com/moodle/x', 'https://localhost/x', 'https://10.0.0.5/x', 'https://[::1]/x'] as $url) {
            $errors = $form->validation($this->submitted_data(['sourcetype' => 'embed', 'sourceref' => $url]), []);
            $this->assertSame(get_string('embedhostnotallowed', 'mod_sisplay'), $errors['sourceref'] ?? '', $url);
        }

        // Direct links keep their rules, and a malformed embed keeps the generic message.
        $errors = $form->validation($this->submitted_data(['sourcetype' => 'link', 'sourceref' => 'https://10.0.0.5/v.mp4']), []);
        $this->assertArrayNotHasKey('sourceref', $errors);
        $errors = $form->validation($this->submitted_data(['sourcetype' => 'embed', 'sourceref' => 'http://x.example/e']), []);
        $this->assertSame(get_string('invalidsource', 'mod_sisplay'), $errors['sourceref']);
    }

    /**
     * Builds the activity form for a new activity.
     *
     * @return \mod_sisplay_mod_form
     */
    private function build_form(): \mod_sisplay_mod_form {
        global $PAGE, $COURSE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $COURSE = $course;
        $PAGE->set_url('/course/modedit.php');
        $PAGE->set_course($course);
        [$module, $context, $cw, $cm, $data] = prepare_new_moduleinfo_data($course, 'sisplay', 0);

        return new \mod_sisplay_mod_form($data, $cw->section, $cm, $course);
    }

    /**
     * Builds submitted data for the validation call.
     *
     * @param array $overrides Values keyed by element name.
     * @return array
     */
    private function submitted_data(array $overrides): array {
        return array_merge([
            'name' => 'Test activity',
            'modulename' => 'sisplay',
            'instance' => 0,
            'coursemodule' => 0,
            'cmidnumber' => '',
            'availabilityconditionsjson' => '',
            'sourcetype' => 'youtube',
            'sourceref' => 'dQw4w9WgXcQ',
            'completionpercent' => 0,
            'blockseek' => 0,
            'grade' => 0,
        ], $overrides);
    }
}
