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

namespace mod_sisplay\completion;

use advanced_testcase;
use cm_info;
use completion_info;
use mod_sisplay\local\duration;
use stdClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/completionlib.php');
require_once($CFG->dirroot . '/mod/sisplay/lib.php');

/**
 * Tests for the custom completion rule of SIS Play.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\completion\custom_completion
 */
final class custom_completion_test extends advanced_testcase {

    /**
     * The rule is satisfied at the target and not below it.
     */
    public function test_state_is_complete_when_percent_reaches_target(): void {
        [, , $user, $cm] = $this->prepare(80, 80.0);
        $custom = new custom_completion($cm, $user->id);
        $this->assertEquals(COMPLETION_COMPLETE, $custom->get_state('completionpercent'));

        [, , $user2, $cm2] = $this->prepare(80, 79.99);
        $custom2 = new custom_completion($cm2, $user2->id);
        $this->assertEquals(COMPLETION_INCOMPLETE, $custom2->get_state('completionpercent'));
    }

    /**
     * A learner who completed the original activity stays complete even at zero percent (design, section 11).
     */
    public function test_legacy_completed_satisfies_rule_with_zero_percent(): void {
        [, , $user, $cm] = $this->prepare(80, 0.0, 1);
        $custom = new custom_completion($cm, $user->id);
        $this->assertEquals(COMPLETION_COMPLETE, $custom->get_state('completionpercent'));
    }

    /**
     * Without a progress row the rule is incomplete, never an error.
     */
    public function test_state_is_incomplete_without_progress(): void {
        [, , $user, $cm] = $this->prepare(80, null);
        $custom = new custom_completion($cm, $user->id);
        $this->assertEquals(COMPLETION_INCOMPLETE, $custom->get_state('completionpercent'));
    }

    /**
     * The rule description mentions the target percentage.
     */
    public function test_description_mentions_the_target_percent(): void {
        [, , $user, $cm] = $this->prepare(80, null);
        $custom = new custom_completion($cm, $user->id);
        $descriptions = $custom->get_custom_rule_descriptions();
        $this->assertArrayHasKey('completionpercent', $descriptions);
        $this->assertStringContainsString('80', $descriptions['completionpercent']);
    }

    /**
     * The defined rules, descriptions and sort order are exposed.
     */
    public function test_rule_metadata(): void {
        $this->assertSame(['completionpercent'], custom_completion::get_defined_custom_rules());
        [, , $user, $cm] = $this->prepare(50, null);
        $custom = new custom_completion($cm, $user->id);
        $this->assertContains('completionview', $custom->get_sort_order());
        $this->assertContains('completionpercent', $custom->get_sort_order());
    }

    /**
     * Changing the video after a learner completed it does not revoke the stored completion.
     */
    public function test_completion_is_not_revoked_when_source_changes(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course->id);
        $activity = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'completionpercent' => 80,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'durationms' => 100000,
            'durationstate' => duration::VERIFIED,
        ]);
        $this->insert_progress($activity->id, $user->id, 80.0);

        $cm = get_fast_modinfo($course)->get_cm($activity->cmid);
        $completion = new completion_info($course);
        $completion->update_state($cm, COMPLETION_UNKNOWN, $user->id);
        $this->assertEquals(COMPLETION_COMPLETE, $completion->get_data($cm, false, $user->id)->completionstate);

        // The teacher swaps the video; the progress is discarded but the completion is not revoked.
        $update = (object) [
            'instance' => $activity->id,
            'name' => $activity->name,
            'intro' => '',
            'introformat' => FORMAT_HTML,
            'sourcetype' => 'youtube',
            'sourceref' => 'zzzzzzzzzzz',
        ];
        $this->assertTrue(sisplay_update_instance($update));
        $state = $DB->get_field(
            'course_modules_completion',
            'completionstate',
            ['coursemoduleid' => $cm->id, 'userid' => $user->id]
        );
        $this->assertEquals(COMPLETION_COMPLETE, $state);
    }

    /**
     * Builds an activity with automatic completion, a watched percentage and a fresh cm_info.
     *
     * @param int $completionpercent The completion target.
     * @param float|null $percent The watched percentage, or null for no progress row.
     * @param int $legacycompleted The migrated-completion flag.
     * @return array{0: stdClass, 1: stdClass, 2: stdClass, 3: cm_info} course, activity, user, cm.
     */
    private function prepare(int $completionpercent, ?float $percent, int $legacycompleted = 0): array {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course->id);
        $activity = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'completionpercent' => $completionpercent,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'durationms' => 100000,
            'durationstate' => duration::VERIFIED,
        ]);
        if ($percent !== null) {
            $this->insert_progress($activity->id, $user->id, $percent, $legacycompleted);
        }
        $cm = get_fast_modinfo($course)->get_cm($activity->cmid);

        return [$course, $activity, $user, $cm];
    }

    /**
     * Inserts a progress row with the given percentage.
     *
     * @param int $sisplayid The activity id.
     * @param int $userid The learner.
     * @param float $percent The watched percentage.
     * @param int $legacycompleted The migrated-completion flag.
     */
    private function insert_progress(int $sisplayid, int $userid, float $percent, int $legacycompleted = 0): void {
        global $DB;
        $now = time();
        $DB->insert_record('sisplay_progress', (object) [
            'sisplayid' => $sisplayid,
            'userid' => $userid,
            'intervals' => '[[0,1000]]',
            'watchedms' => 1000,
            'percent' => $percent,
            'lastpositionms' => 1000,
            'lastbeat' => $now * 1000,
            'batchids' => '[]',
            'legacycompleted' => $legacycompleted,
            'origin' => 'tracked',
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }
}
