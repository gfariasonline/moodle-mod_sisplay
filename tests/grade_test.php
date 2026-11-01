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
use mod_sisplay\local\duration;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->dirroot . '/mod/sisplay/lib.php');

/**
 * Tests for the gradebook integration of SIS Play.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     ::sisplay_grade_item_update
 * @covers     ::sisplay_update_grades
 */
final class grade_test extends advanced_testcase {
    /**
     * The grade is the watched percentage scaled to the maximum grade.
     */
    public function test_grade_equals_percent_scaled_to_grade_max(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $activity = $this->create_graded_activity($course->id, 10);
        $this->insert_progress($activity->id, $user->id, 50.0);

        sisplay_update_grades($activity, $user->id);

        $this->assertEquals(5.0, $this->stored_final_grade($course->id, $activity->id, $user->id));
    }

    /**
     * A learner without progress gets no grade value.
     */
    public function test_learner_without_progress_has_no_grade(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $activity = $this->create_graded_activity($course->id, 10);

        sisplay_update_grades($activity, $user->id);

        $this->assertNull($this->stored_final_grade($course->id, $activity->id, $user->id));
    }

    /**
     * When the activity is not graded there is no grade item at all.
     */
    public function test_no_grade_item_when_grade_is_zero(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->create_graded_activity($course->id, 0);

        sisplay_grade_item_update($activity);

        $this->assertFalse(\grade_item::fetch([
            'itemtype' => 'mod',
            'itemmodule' => 'sisplay',
            'iteminstance' => $activity->id,
            'courseid' => $course->id,
        ]));
    }

    /**
     * The final grade never falls below the inherited grade.
     */
    public function test_final_grade_never_below_legacygrade(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $activity = $this->create_graded_activity($course->id, 100);
        $this->insert_progress($activity->id, $user->id, 40.0, 75.0);

        $grades = sisplay_get_user_grades($activity, $user->id);

        $this->assertSame(75.0, $grades[$user->id]->rawgrade);
    }

    /**
     * A higher calculated grade wins over the inherited one.
     */
    public function test_calculated_grade_wins_when_higher(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $activity = $this->create_graded_activity($course->id, 100);
        $this->insert_progress($activity->id, $user->id, 90.0, 75.0);

        $grades = sisplay_get_user_grades($activity, $user->id);

        $this->assertSame(90.0, $grades[$user->id]->rawgrade);
    }

    /**
     * Without an inherited grade the percentage is used as before.
     */
    public function test_null_legacygrade_keeps_percent(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $activity = $this->create_graded_activity($course->id, 100);
        $this->insert_progress($activity->id, $user->id, 40.0);

        $grades = sisplay_get_user_grades($activity, $user->id);

        $this->assertSame(40.0, $grades[$user->id]->rawgrade);
    }

    /**
     * Reads the stored final grade of a learner directly, without triggering a course regrade.
     *
     * @param int $courseid The course id.
     * @param int $instanceid The activity id.
     * @param int $userid The learner.
     * @return float|null The final grade, or null when there is none.
     */
    private function stored_final_grade(int $courseid, int $instanceid, int $userid): ?float {
        $item = \grade_item::fetch([
            'itemtype' => 'mod',
            'itemmodule' => 'sisplay',
            'iteminstance' => $instanceid,
            'courseid' => $courseid,
        ]);
        if (!$item) {
            return null;
        }
        $grade = \grade_grade::fetch(['itemid' => $item->id, 'userid' => $userid]);

        if (!$grade || $grade->finalgrade === null) {
            return null;
        }

        return (float) $grade->finalgrade;
    }

    /**
     * Creates a graded SIS Play activity.
     *
     * @param int $courseid The course id.
     * @param int $grade The maximum grade.
     * @return \stdClass The activity record.
     */
    private function create_graded_activity(int $courseid, int $grade): \stdClass {
        return $this->getDataGenerator()->create_module('sisplay', [
            'course' => $courseid,
            'grade' => $grade,
            'durationms' => 100000,
            'durationstate' => duration::VERIFIED,
        ]);
    }

    /**
     * Inserts a progress row with the given percentage.
     *
     * @param int $sisplayid The activity id.
     * @param int $userid The learner.
     * @param float $percent The watched percentage.
     * @param float|null $legacygrade The inherited grade, if any.
     */
    private function insert_progress(int $sisplayid, int $userid, float $percent, ?float $legacygrade = null): void {
        global $DB;
        $now = time();
        $DB->insert_record('sisplay_progress', (object) [
            'sisplayid' => $sisplayid,
            'userid' => $userid,
            'intervals' => '[[0,50000]]',
            'watchedms' => 50000,
            'percent' => $percent,
            'lastpositionms' => 50000,
            'lastbeat' => $now * 1000,
            'batchids' => '[]',
            'legacycompleted' => 0,
            'legacygrade' => $legacygrade,
            'origin' => 'tracked',
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }
}
