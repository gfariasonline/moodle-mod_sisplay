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

namespace mod_sisplay\report;

use advanced_testcase;
use cm_info;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/sisplay/lib.php');
require_once($CFG->dirroot . '/lib/grouplib.php');

/**
 * Tests for the report summary and retention aggregation.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\report\aggregator
 */
final class aggregator_test extends advanced_testcase {
    /**
     * Summary counts opened learners and averages over all of them.
     */
    public function test_summary_counts_and_average(): void {
        [$course, $activity, $cm] = $this->prepare(['completion' => COMPLETION_TRACKING_MANUAL], true);
        $this->setAdminUser();
        $full = $this->learner($course);
        $half = $this->learner($course);
        $zero = $this->learner($course);
        $this->learner($course);
        $this->progress($activity, $full, 100, '[]', 120000);
        $this->progress($activity, $half, 50, '[]', 60000);
        $this->progress($activity, $zero, 0, '[]', 0);
        $this->complete($cm, $full);
        $this->complete($cm, $half, COMPLETION_COMPLETE_PASS);

        $summary = aggregator::summary($cm, 0);

        $this->assertSame(4, $summary['enrolled']);
        $this->assertSame(2, $summary['opened']);
        $this->assertSame(37.5, $summary['averagepercent']);
        $this->assertSame(180000, $summary['watchedms']);
        $this->assertTrue($summary['completionenabled']);
        $this->assertSame(2, $summary['completed']);
        $this->assertSame(50.0, $summary['completedpercent']);
        $this->assertSame(['notstarted' => 2, 'inprogress' => 0, 'completed' => 2], $summary['statuscounts']);
    }

    /**
     * Without completion the completed figures are null.
     */
    public function test_summary_without_completion_has_nulls(): void {
        [$course, , $cm] = $this->prepare();
        $this->setAdminUser();
        $this->learner($course);

        $summary = aggregator::summary($cm, 0);

        $this->assertFalse($summary['completionenabled']);
        $this->assertNull($summary['completed']);
        $this->assertNull($summary['completedpercent']);
    }

    /**
     * An empty course gives zeros, not a division error.
     */
    public function test_summary_without_learners(): void {
        [, , $cm] = $this->prepare();
        $this->setAdminUser();

        $summary = aggregator::summary($cm, 0);

        $this->assertSame(0, $summary['enrolled']);
        $this->assertSame(0.0, $summary['averagepercent']);
    }

    /**
     * A bucket counts when at least half of it is covered.
     */
    public function test_retention_counts_half_covered_buckets(): void {
        [$course, $activity, $cm] = $this->prepare(['durationms' => 100000]);
        $this->setAdminUser();
        $this->progress($activity, $this->learner($course), 1, '[[0,1000]]', 1000);
        $this->progress($activity, $this->learner($course), 1, '[[0,999]]', 999);

        $retention = aggregator::retention($cm, 0);

        $this->assertSame(50, $retention['buckets']);
        $this->assertSame(2, $retention['learners']);
        $this->assertSame(1, $retention['values'][0]);
        $this->assertSame(0, $retention['values'][1]);
    }

    /**
     * Overlapping intervals are merged and out-of-range or garbage intervals do not break the curve.
     */
    public function test_retention_clamps_and_ignores_garbage(): void {
        [$course, $activity, $cm] = $this->prepare(['durationms' => 100000]);
        $this->setAdminUser();
        $this->progress($activity, $this->learner($course), 100, '[[0,500000]]', 100000);
        $this->progress($activity, $this->learner($course), 0, 'not json', 0);
        $this->progress($activity, $this->learner($course), 0, '[[5,1]]', 0);
        $this->progress($activity, $this->learner($course), 0, 'null', 0);
        $this->progress($activity, $this->learner($course), 100, '[[0,60000],[30000,100000]]', 100000);

        $retention = aggregator::retention($cm, 0);

        $this->assertSame(array_fill(0, 50, 2), $retention['values']);
    }

    /**
     * Unknown duration gives no curve.
     */
    public function test_retention_zero_duration_returns_no_buckets(): void {
        [$course, $activity, $cm] = $this->prepare(['durationms' => 0]);
        $this->setAdminUser();
        $this->progress($activity, $this->learner($course), 10, '[[0,1000]]', 1000);

        $retention = aggregator::retention($cm, 0);

        $this->assertSame(0, $retention['buckets']);
        $this->assertSame([], $retention['values']);
    }

    /**
     * Short videos use one bucket per second, at least one.
     */
    public function test_bucket_count(): void {
        $this->assertSame(0, aggregator::bucket_count(0));
        $this->assertSame(1, aggregator::bucket_count(400));
        $this->assertSame(10, aggregator::bucket_count(10500));
        $this->assertSame(50, aggregator::bucket_count(600000));
    }

    /**
     * Retention and summary leave out suspended learners and foreign groups.
     */
    public function test_aggregation_respects_suspended_and_separate_groups(): void {
        [$course, $activity, $cm] = $this->prepare(['durationms' => 100000, 'groupmode' => SEPARATEGROUPS]);
        $a = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $b = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $teacher = $this->learner($course, 'teacher');
        $own = $this->learner($course);
        $foreign = $this->learner($course);
        $suspended = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($suspended->id, $course->id, 'student', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        groups_add_member($a, $teacher);
        groups_add_member($a, $own);
        groups_add_member($a, $suspended);
        groups_add_member($b, $foreign);
        $this->progress($activity, $own, 100, '[[0,100000]]', 100000);
        $this->progress($activity, $foreign, 100, '[[0,100000]]', 100000);
        $this->progress($activity, $suspended, 100, '[[0,100000]]', 100000);
        $this->setUser($teacher);

        $retention = aggregator::retention($cm, 0);
        $summary = aggregator::summary($cm, (int) $b->id);

        $this->assertSame(2, $retention['learners']);
        $this->assertSame(1, $retention['values'][0]);
        $this->assertSame(0, $summary['enrolled']);
        $this->assertSame(0, aggregator::retention($cm, (int) $b->id)['learners']);
        // A learner in no group never shows up for a teacher restricted to groups.
        $this->learner($course);
        $this->assertSame(2, aggregator::retention($cm, 0)['learners']);
    }

    /**
     * Creates a course with an activity.
     *
     * @param array $overrides Activity generator overrides.
     * @param bool $completion Whether the course has completion enabled.
     * @return array{0: \stdClass, 1: \stdClass, 2: cm_info}
     */
    private function prepare(array $overrides = [], bool $completion = false): array {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => $completion ? 1 : 0]);
        $activity = $this->getDataGenerator()->create_module('sisplay', array_merge(['course' => $course->id], $overrides));

        return [$course, $activity, get_fast_modinfo($course)->get_cm($activity->cmid)];
    }

    /**
     * Creates and enrols a user.
     *
     * @param \stdClass $course The course.
     * @param string $role The role shortname.
     * @return \stdClass
     */
    private function learner(\stdClass $course, string $role = 'student'): \stdClass {
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course->id, $role);

        return $user;
    }

    /**
     * Stores a progress row.
     *
     * @param \stdClass $activity The activity record.
     * @param \stdClass $user The learner.
     * @param float $percent The watched percentage.
     * @param string $intervals The stored intervals JSON.
     * @param int $watchedms The watched milliseconds.
     */
    private function progress(\stdClass $activity, \stdClass $user, float $percent, string $intervals, int $watchedms): void {
        global $DB;
        $now = time();
        $DB->insert_record('sisplay_progress', (object) [
            'sisplayid' => $activity->id,
            'userid' => $user->id,
            'intervals' => $intervals,
            'watchedms' => $watchedms,
            'percent' => $percent,
            'lastpositionms' => 0,
            'lastbeat' => $now * 1000,
            'batchids' => '[]',
            'legacycompleted' => 0,
            'origin' => 'tracked',
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }

    /**
     * Marks the activity as completed for a learner.
     *
     * @param cm_info $cm The activity.
     * @param \stdClass $user The learner.
     * @param int $state The completion state.
     */
    private function complete(cm_info $cm, \stdClass $user, int $state = COMPLETION_COMPLETE): void {
        global $DB;
        $DB->insert_record('course_modules_completion', (object) [
            'coursemoduleid' => $cm->id,
            'userid' => $user->id,
            'completionstate' => $state,
            'viewed' => 0,
            'overrideby' => null,
            'timemodified' => time(),
        ]);
    }
}
