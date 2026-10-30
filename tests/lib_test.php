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
 * Tests for the instance functions in lib.php.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     ::sisplay_add_instance
 * @covers     ::sisplay_delete_instance
 * @covers     ::sisplay_supports
 */
final class lib_test extends advanced_testcase {
    /**
     * Adding an instance creates the activity row and its course module.
     */
    public function test_add_instance_creates_row_and_course_module(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        $instance = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'sourcetype' => 'youtube',
            'sourceref' => 'dQw4w9WgXcQ',
            'durationms' => 212000,
            'durationstate' => 'verified',
            'completionpercent' => 80,
        ]);

        $this->assertSame(1, $DB->count_records('sisplay', ['course' => $course->id]));
        $this->assertNotFalse(get_coursemodule_from_instance('sisplay', $instance->id));
        $record = $DB->get_record('sisplay', ['id' => $instance->id], '*', MUST_EXIST);
        $this->assertEquals(80, $record->completionpercent);
        $this->assertSame('youtube', $record->sourcetype);
        $this->assertSame('dQw4w9WgXcQ', $record->sourceref);
        $this->assertEquals(212000, $record->durationms);
        $this->assertSame(\mod_sisplay\local\duration::VERIFIED, $record->durationstate);
    }

    /**
     * Deleting an instance removes the learners' progress rows too.
     */
    public function test_delete_instance_removes_progress_rows(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $instance = $this->getDataGenerator()->create_module('sisplay', ['course' => $course->id]);

        $now = time();
        $DB->insert_record('sisplay_progress', (object) [
            'sisplayid' => $instance->id,
            'userid' => $user->id,
            'intervals' => '[[0,1000]]',
            'watchedms' => 1000,
            'percent' => 1.5,
            'lastpositionms' => 1000,
            'lastbeat' => $now,
            'batchids' => '[]',
            'legacycompleted' => 0,
            'origin' => 'tracked',
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        $this->assertSame(1, $DB->count_records('sisplay_progress'));

        $this->assertTrue(sisplay_delete_instance($instance->id));

        $this->assertSame(0, $DB->count_records('sisplay_progress'));
        $this->assertSame(0, $DB->count_records('sisplay', ['id' => $instance->id]));
    }

    /**
     * Deleting an instance that does not exist reports failure.
     */
    public function test_delete_instance_returns_false_for_unknown_id(): void {
        $this->resetAfterTest();
        $this->assertFalse(sisplay_delete_instance(987654));
    }

    /**
     * An uploaded video is stored in the content file area with item id 0 and no source reference.
     */
    public function test_upload_source_stores_file_in_content_area(): void {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();

        $draftid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftid,
            'filepath' => '/',
            'filename' => 'clip.mp4',
        ], 'not really a video');

        $instance = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'sourcetype' => 'upload',
            'sourceref' => 'ignored',
            'files' => $draftid,
        ]);

        $cm = get_coursemodule_from_instance('sisplay', $instance->id, 0, false, MUST_EXIST);
        $files = get_file_storage()->get_area_files(
            \context_module::instance($cm->id)->id,
            'mod_sisplay',
            'content',
            0,
            'id',
            false
        );
        $this->assertCount(1, $files);
        $this->assertSame('clip.mp4', reset($files)->get_filename());
        $this->assertSame('', $instance->sourceref);
    }

    /**
     * Updating an instance keeps the stored duration, which the form does not submit.
     */
    public function test_update_instance_keeps_duration_fields(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'durationms' => 90000,
            'durationstate' => 'verified',
        ]);

        $update = (object) [
            'instance' => $instance->id,
            'name' => 'Renamed',
            'intro' => '',
            'introformat' => FORMAT_HTML,
            'sourcetype' => 'vimeo',
            'sourceref' => '76979871',
        ];
        $this->assertTrue(sisplay_update_instance($update));

        $record = $DB->get_record('sisplay', ['id' => $instance->id], '*', MUST_EXIST);
        $this->assertSame('Renamed', $record->name);
        $this->assertSame('vimeo', $record->sourcetype);
        $this->assertEquals(90000, $record->durationms);
        $this->assertSame('verified', $record->durationstate);
    }

    /**
     * The stored reference is the normalised value the parser returns, with the Vimeo hash kept apart.
     */
    public function test_source_is_normalised_before_storage(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        $instance = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'sourcetype' => 'youtube',
            'sourceref' => 'https://youtu.be/dQw4w9WgXcQ?t=42',
        ]);
        $record = $DB->get_record('sisplay', ['id' => $instance->id], '*', MUST_EXIST);
        $this->assertSame('dQw4w9WgXcQ', $record->sourceref);
        $this->assertSame('', $record->sourcehash);

        $instance = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'sourcetype' => 'vimeo',
            'sourceref' => 'https://vimeo.com/76979871/abcdef1234',
        ]);
        $record = $DB->get_record('sisplay', ['id' => $instance->id], '*', MUST_EXIST);
        $this->assertSame('76979871', $record->sourceref);
        $this->assertSame('abcdef1234', $record->sourcehash);

        $instance = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'sourcetype' => 'link',
            'sourceref' => 'https://cdn.example.com/v.mp4?token=a%2Bb&x=1+2',
        ]);
        $record = $DB->get_record('sisplay', ['id' => $instance->id], '*', MUST_EXIST);
        $this->assertSame('https://cdn.example.com/v.mp4?token=a%2Bb&x=1+2', $record->sourceref);
    }

    /**
     * The module declares the features required by the design.
     */
    public function test_supports_declares_required_features(): void {
        $features = [
            FEATURE_MOD_INTRO,
            FEATURE_SHOW_DESCRIPTION,
            FEATURE_COMPLETION_HAS_RULES,
            FEATURE_COMPLETION_TRACKS_VIEWS,
            FEATURE_GRADE_HAS_GRADE,
            FEATURE_BACKUP_MOODLE2,
            FEATURE_GROUPS,
            FEATURE_GROUPINGS,
        ];
        foreach ($features as $feature) {
            $this->assertTrue(sisplay_supports($feature), $feature);
        }
        $this->assertNull(sisplay_supports('some_unknown_feature'));
    }

    /**
     * The default plugin settings are installed.
     */
    public function test_default_settings(): void {
        $this->resetAfterTest();
        $this->assertEquals(2.5, get_config('mod_sisplay', 'maxspeedfactor'));
        $this->assertSame('', get_config('mod_sisplay', 'blockeddomains'));
    }
}
