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
use mod_sisplay\local\duration;
use stdClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/sisplay/lib.php');

/**
 * Tests for the progress service.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\local\tracking\progress_service
 */
final class progress_service_test extends advanced_testcase {

    /**
     * The first batch creates the single progress row of the learner.
     */
    public function test_first_batch_creates_single_row(): void {
        global $DB;
        $this->resetAfterTest();
        $this->mock_clock_with_frozen(1700000000);
        $activity = $this->create_activity();
        $user = $this->getDataGenerator()->create_user();

        $result = progress_service::record_batch(
            $activity,
            $user->id,
            'batch-1',
            [['start' => 0, 'end' => 10000]],
            10000
        );

        $this->assertTrue($result->accepted);
        $this->assertSame(10.0, $result->percent);
        $this->assertSame(10000, $result->watchedms);
        $this->assertSame(10000, $result->positionms);
        $this->assertSame(1, $DB->count_records('sisplay_progress', ['sisplayid' => $activity->id]));

        $state = progress_service::get_state($activity, $user->id);
        $this->assertNotNull($state);
        $this->assertSame('[[0,10000]]', $state->intervals);
    }

    /**
     * Re-sending the same batch id changes nothing.
     */
    public function test_same_batchid_is_idempotent(): void {
        global $DB;
        $this->resetAfterTest();
        $this->mock_clock_with_frozen(1700000000);
        $activity = $this->create_activity();
        $user = $this->getDataGenerator()->create_user();

        $first = progress_service::record_batch($activity, $user->id, 'batch-1', [['start' => 0, 'end' => 10000]], 10000);
        $second = progress_service::record_batch($activity, $user->id, 'batch-1', [['start' => 0, 'end' => 10000]], 10000);

        $this->assertTrue($first->accepted);
        $this->assertFalse($second->accepted);
        $this->assertSame($first->watchedms, $second->watchedms);
        $this->assertSame(1, $DB->count_records('sisplay_progress', ['sisplayid' => $activity->id]));
    }

    /**
     * Jumping forward only credits the segments actually sent.
     */
    public function test_forward_skip_earns_no_credit_for_the_gap(): void {
        $this->resetAfterTest();
        $this->mock_clock_with_frozen(1700000000);
        $activity = $this->create_activity();
        $user = $this->getDataGenerator()->create_user();

        progress_service::record_batch($activity, $user->id, 'batch-1', [['start' => 0, 'end' => 5000]], 5000);
        $result = progress_service::record_batch(
            $activity,
            $user->id,
            'batch-2',
            [['start' => 95000, 'end' => 100000]],
            100000
        );

        $this->assertSame(10000, $result->watchedms);
        $this->assertSame(10.0, $result->percent);
    }

    /**
     * The credit of a batch is bounded by the wall clock times the speed factor.
     */
    public function test_credit_is_capped_by_wall_clock(): void {
        $this->resetAfterTest();
        $clock = $this->mock_clock_with_frozen(1700000000);
        $activity = $this->create_activity(['durationms' => 3600000]);
        $user = $this->getDataGenerator()->create_user();

        progress_service::record_batch($activity, $user->id, 'batch-1', [['start' => 0, 'end' => 10000]], 10000);
        $clock->bump(10);
        $result = progress_service::record_batch($activity, $user->id, 'batch-2', [['start' => 0, 'end' => 600000]], 600000);

        // Ten seconds since the previous batch: at most (10000 + 5000) * 2.5 milliseconds of credit.
        $this->assertLessThanOrEqual(37500, $result->watchedms);
        $this->assertGreaterThan(0, $result->watchedms);
    }

    /**
     * Two devices sending the same content produce one row and no double credit.
     */
    public function test_overlapping_batches_from_two_devices_do_not_double_count(): void {
        global $DB;
        $this->resetAfterTest();
        $this->mock_clock_with_frozen(1700000000);
        $activity = $this->create_activity();
        $user = $this->getDataGenerator()->create_user();

        progress_service::record_batch($activity, $user->id, 'device-a', [['start' => 0, 'end' => 10000]], 10000);
        $result = progress_service::record_batch($activity, $user->id, 'device-b', [['start' => 0, 'end' => 10000]], 10000);

        $this->assertSame(10000, $result->watchedms);
        $this->assertSame(1, $DB->count_records('sisplay_progress', ['sisplayid' => $activity->id]));
    }

    /**
     * Without a known duration the intervals are stored but the percentage stays zero.
     */
    public function test_unknown_duration_records_intervals_but_percent_is_zero(): void {
        $this->resetAfterTest();
        $this->mock_clock_with_frozen(1700000000);
        $activity = $this->create_activity(['durationms' => 0, 'durationstate' => duration::UNKNOWN]);
        $user = $this->getDataGenerator()->create_user();

        $result = progress_service::record_batch($activity, $user->id, 'batch-1', [['start' => 0, 'end' => 10000]], 10000);

        $this->assertSame(0.0, $result->percent);
        $state = progress_service::get_state($activity, $user->id);
        $this->assertSame('[[0,10000]]', $state->intervals);
        $this->assertEquals(10000, $state->watchedms);
    }

    /**
     * The unique index forbids a second row for the same learner and activity.
     */
    public function test_unique_index_one_row_per_user_and_activity(): void {
        global $DB;
        $this->resetAfterTest();
        $activity = $this->create_activity();
        $user = $this->getDataGenerator()->create_user();

        $row = (object) ['sisplayid' => $activity->id, 'userid' => $user->id];
        $DB->insert_record('sisplay_progress', $row);

        $this->expectException(\dml_write_exception::class);
        $DB->insert_record('sisplay_progress', $row);
    }

    /**
     * Changing the video discards the progress of the old one, keeping the migrated flag.
     */
    public function test_changing_source_discards_intervals(): void {
        global $DB;
        $this->resetAfterTest();
        $this->mock_clock_with_frozen(1700000000);
        $activity = $this->create_activity();
        $user = $this->getDataGenerator()->create_user();
        progress_service::record_batch($activity, $user->id, 'batch-1', [['start' => 0, 'end' => 10000]], 10000);
        $DB->set_field('sisplay_progress', 'legacycompleted', 1, ['sisplayid' => $activity->id, 'userid' => $user->id]);

        $update = (object) [
            'instance' => $activity->id,
            'name' => $activity->name,
            'intro' => '',
            'introformat' => FORMAT_HTML,
            'sourcetype' => 'youtube',
            'sourceref' => 'zzzzzzzzzzz',
        ];
        $this->assertTrue(sisplay_update_instance($update));

        $state = progress_service::get_state($activity, $user->id);
        $this->assertNotNull($state);
        $this->assertSame('[]', $state->intervals);
        $this->assertEquals(0, $state->watchedms);
        $this->assertEquals(0.0, (float) $state->percent);
        $this->assertEquals(1, $state->legacycompleted);
    }

    /**
     * Replacing the uploaded file discards the progress; resubmitting the same file does not.
     */
    public function test_upload_hash_change_controls_the_reset(): void {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->mock_clock_with_frozen(1700000000);
        $course = $this->getDataGenerator()->create_course();

        $draftid = file_get_unused_draft_itemid();
        $this->create_draft_video($draftid, 'video A');
        $activity = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'sourcetype' => 'upload',
            'files' => $draftid,
            'durationms' => 100000,
            'durationstate' => duration::VERIFIED,
        ]);
        $cm = get_coursemodule_from_instance('sisplay', $activity->id, 0, false, MUST_EXIST);
        $this->assertNotSame('', $activity->sourcehash);

        $user = $this->getDataGenerator()->create_user();
        progress_service::record_batch($activity, $user->id, 'batch-1', [['start' => 0, 'end' => 10000]], 10000);

        // The same file, resubmitted: the progress survives.
        $this->update_upload($activity->id, $cm->id, 'video A');
        $state = progress_service::get_state($activity, $user->id);
        $this->assertEquals(10000, $state->watchedms);

        // A different file: the progress of the old video is discarded.
        $this->update_upload($activity->id, $cm->id, 'video B');
        $state = progress_service::get_state($activity, $user->id);
        $this->assertSame('[]', $state->intervals);
        $this->assertEquals(0, $state->watchedms);
    }

    /**
     * The reported position never goes beyond the duration.
     */
    public function test_position_is_clamped_to_duration(): void {
        $this->resetAfterTest();
        $this->mock_clock_with_frozen(1700000000);
        $activity = $this->create_activity();
        $user = $this->getDataGenerator()->create_user();

        $result = progress_service::record_batch($activity, $user->id, 'batch-1', [['start' => 0, 'end' => 10000]], 999999);

        $this->assertSame(100000, $result->positionms);
        $state = progress_service::get_state($activity, $user->id);
        $this->assertEquals(100000, $state->lastpositionms);
    }

    /**
     * A batch larger than the limit is rejected whole.
     */
    public function test_rejects_more_than_50_segments(): void {
        $this->resetAfterTest();
        $this->mock_clock_with_frozen(1700000000);
        $activity = $this->create_activity();
        $user = $this->getDataGenerator()->create_user();

        $segments = [];
        for ($i = 0; $i < 51; $i++) {
            $segments[] = ['start' => $i * 1000, 'end' => $i * 1000 + 500];
        }

        $this->expectException(\moodle_exception::class);
        progress_service::record_batch($activity, $user->id, 'batch-1', $segments, 0);
    }

    /**
     * Without progress the state is null.
     */
    public function test_get_state_returns_null_without_progress(): void {
        $this->resetAfterTest();
        $activity = $this->create_activity();
        $user = $this->getDataGenerator()->create_user();

        $this->assertNull(progress_service::get_state($activity, $user->id));
    }

    /**
     * Creates an activity with a verified hundred-second video.
     *
     * @param array $overrides Generator overrides.
     * @return stdClass The activity record.
     */
    private function create_activity(array $overrides = []): stdClass {
        $course = $this->getDataGenerator()->create_course();

        return $this->getDataGenerator()->create_module('sisplay', array_merge([
            'course' => $course->id,
            'durationms' => 100000,
            'durationstate' => duration::VERIFIED,
        ], $overrides));
    }

    /**
     * Creates a draft video file with the given content.
     *
     * @param int $draftid The draft item id.
     * @param string $content The file content; different content means a different video.
     */
    private function create_draft_video(int $draftid, string $content): void {
        global $USER;
        get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftid,
            'filepath' => '/',
            'filename' => 'clip.mp4',
        ], $content);
    }

    /**
     * Runs an update of an upload activity with a freshly submitted file.
     *
     * @param int $instanceid The activity id.
     * @param int $cmid The course module id.
     * @param string $content The content of the resubmitted file.
     */
    private function update_upload(int $instanceid, int $cmid, string $content): void {
        $draftid = file_get_unused_draft_itemid();
        $this->create_draft_video($draftid, $content);

        $update = (object) [
            'instance' => $instanceid,
            'coursemodule' => $cmid,
            'name' => 'Uploaded video',
            'intro' => '',
            'introformat' => FORMAT_HTML,
            'sourcetype' => 'upload',
            'files' => $draftid,
        ];
        $this->assertTrue(sisplay_update_instance($update));
    }
}
