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
use context_module;
use context_system;
use DOMDocument;
use mod_sisplay\local\provider\manager;
use mod_sisplay\local\source\source;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/sisplay/lib.php');

/**
 * Security tests for the rendered player templates.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\output\player
 * @covers     \mod_sisplay\local\provider\manager
 * @covers     \mod_sisplay\local\provider\html5
 */
final class security_render_test extends advanced_testcase {
    /** @var string[] The only attributes an iframe may carry. */
    private const IFRAME_WHITELIST = [
        'id', 'class', 'src', 'title', 'sandbox', 'referrerpolicy',
        'allow', 'allowfullscreen', 'loading', 'data-region',
    ];

    /**
     * A hostile URL passed straight to the embed template cannot add an attribute.
     */
    public function test_embed_template_escapes_attribute_injection(): void {
        $this->resetAfterTest();
        $html = $this->render_template('mod_sisplay/player_embed', [
            'videourl' => 'https://x.example/p" onload="x',
            'title' => 'Test',
            'sandbox' => 'allow-scripts',
            'referrerpolicy' => 'strict-origin-when-cross-origin',
        ]);

        $iframe = $this->iframes($html)[0] ?? null;
        $this->assertNotNull($iframe, 'The embed template must render exactly one iframe.');
        $this->assertFalse($iframe->hasAttribute('onload'));
        $this->assertSame('https://x.example/p" onload="x', $iframe->getAttribute('src'));
    }

    /**
     * Every provider renders an iframe with only whitelisted attributes.
     */
    public function test_iframe_attributes_are_whitelisted(): void {
        [$sisplay, $context] = $this->prepare_activity();

        $sources = [
            new source(source::YOUTUBE, 'dQw4w9WgXcQ'),
            new source(source::VIMEO, '76979871', 'abcdef1234'),
            new source(source::LINK, 'https://cdn.example.com/v.mp4'),
            new source(source::EMBED, 'https://embed.example/p'),
        ];

        foreach ($sources as $source) {
            $provider = manager::for_source($source);
            $data = $provider->export($source, $sisplay, $context);
            $html = $this->render_template($provider->get_template(), $data);
            foreach ($this->iframes($html) as $iframe) {
                foreach ($iframe->attributes as $attribute) {
                    $this->assertContains(
                        $attribute->nodeName,
                        self::IFRAME_WHITELIST,
                        'Unexpected iframe attribute for ' . $source->type
                    );
                }
            }
        }
    }

    /**
     * A legitimate URL with &, % and + reaches the iframe src unchanged.
     */
    public function test_embed_url_with_ampersand_percent_plus_reaches_iframe_unchanged(): void {
        $this->resetAfterTest();
        $url = 'https://x.example/p?a=1&b=%20+c';
        $html = $this->render_template('mod_sisplay/player_embed', [
            'videourl' => $url,
            'title' => 'Test',
            'sandbox' => 'allow-scripts allow-same-origin',
            'referrerpolicy' => 'strict-origin-when-cross-origin',
        ]);

        $iframe = $this->iframes($html)[0] ?? null;
        $this->assertNotNull($iframe);
        $this->assertSame($url, $iframe->getAttribute('src'));
    }

    /**
     * No template uses triple braces, which would render user input unescaped.
     */
    public function test_templates_do_not_use_triple_braces(): void {
        global $CFG;
        $files = glob($CFG->dirroot . '/mod/sisplay/templates/*.mustache');
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $this->assertStringNotContainsString('{{{', file_get_contents($file), basename($file));
        }
    }

    /**
     * The content file lookup treats the first path argument as the item id.
     */
    public function test_content_file_lookup_takes_itemid_first(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'sourcetype' => 'upload',
        ]);
        $cm = get_coursemodule_from_instance('sisplay', $activity->id);
        $context = context_module::instance($cm->id);
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'mod_sisplay',
            'filearea' => 'content',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'video.mp4',
        ], 'not really a video');

        $file = sisplay_get_content_file($context, ['0', 'video.mp4']);
        $this->assertNotNull($file);
        $this->assertSame('video.mp4', $file->get_filename());
        $this->assertNull(sisplay_get_content_file($context, ['video.mp4']));
    }

    /**
     * Creates a course and a sisplay activity, returning the record and its context.
     *
     * @return array{0: \stdClass, 1: context_module, 2: \stdClass} activity, context, cm.
     */
    private function prepare_activity(): array {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'name' => 'Security test video',
        ]);
        $cm = get_coursemodule_from_instance('sisplay', $activity->id);

        return [$activity, context_module::instance($cm->id), $cm];
    }

    /**
     * Renders a template with the core renderer.
     *
     * @param string $template The template name.
     * @param array $data The template data.
     * @return string The rendered HTML.
     */
    private function render_template(string $template, array $data): string {
        global $PAGE;
        $PAGE->set_context(context_system::instance());

        return $PAGE->get_renderer('core')->render_from_template($template, $data);
    }

    /**
     * Parses the rendered HTML and returns its iframe elements.
     *
     * @param string $html The rendered HTML.
     * @return \DOMElement[] The iframe elements.
     */
    private function iframes(string $html): array {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $iframes = [];
        foreach ($dom->getElementsByTagName('iframe') as $iframe) {
            $iframes[] = $iframe;
        }

        return $iframes;
    }
}
