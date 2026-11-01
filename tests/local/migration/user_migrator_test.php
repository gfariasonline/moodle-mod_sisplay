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

namespace mod_sisplay\local\migration;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../fixtures/supervideo_schema.php');

/**
 * Tests for the migration of the progress, grade and completion of one learner.
 *
 * Learners are not enrolled: the rows of the original activity are inserted directly, and the grade is read
 * with sisplay_get_user_grades so that the tests do not depend on the gradebook of the site.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\local\migration\user_migrator
 */
final class user_migrator_test extends \advanced_testcase {
    /**
     * Turns off the rollback reset: on PostgreSQL the test runs inside a transaction, but these tests need real
     * transactions (rollback of a failure, queueing refused inside a transaction, caches cleared on commit).
     */
    protected function setUp(): void {
        parent::setUp();
        $this->preventResetByRollback();
    }

    /**
     * Drops the supervideo tables created by the test, before the data reset.
     */
    protected function tearDown(): void {
        activity_migrator::$aftercreatehook = null;
        try {
            supervideo_schema::uninstall();
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Creates a course with an original activity and its new activity.
     *
     * @param array $fields Extra fields of the original activity.
     * @return array The candidate, the ledger row (refreshed), the course and the new sisplay record.
     */
    private function setup_migration(array $fields = []): array {
        global $DB;
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $orig = supervideo_schema::add_activity($course, $fields + [
            'grade_approval' => 1,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionpercent' => 80,
        ]);
        $candidate = null;
        foreach (detector::list_candidates($course->id) as $item) {
            if ($item->cm->id == $orig->id) {
                $candidate = $item;
            }
        }
        $row = ledger::plan($course->id, $orig->id);
        activity_migrator::create_activity($candidate, $row->id);
        $row = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
        // The views are inserted after the creation, so give the new activity the duration they imply.
        $DB->update_record('sisplay', (object) [
            'id' => $row->newinstance,
            'durationms' => 100000,
            'durationstate' => \mod_sisplay\local\duration::PROVISIONAL,
        ]);
        $sisplay = $DB->get_record('sisplay', ['id' => $row->newinstance], '*', MUST_EXIST);

        return [$candidate, $row, $course, $sisplay];
    }

    /**
     * Inserts a supervideo_view row.
     *
     * @param \stdClass $candidate The candidate.
     * @param int $userid The user.
     * @param int $buckets Number of buckets set, from 1.
     * @param int $percent The native percent.
     * @param int $duration The duration in seconds.
     */
    private function add_view(\stdClass $candidate, int $userid, int $buckets, int $percent, int $duration = 100): void {
        global $DB;
        // The real format: a JSON list whose index is the bucket, index 0 padded.
        $map = $buckets ? array_merge([0], array_fill(0, $buckets, 1)) : [];
        $DB->insert_record('supervideo_view', (object) [
            'cm_id' => $candidate->cm->id,
            'user_id' => $userid,
            'currenttime' => $buckets,
            'duration' => $duration,
            'percent' => $percent,
            'map' => json_encode($map),
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Inserts the completion rows of the original activity.
     *
     * @param \stdClass $candidate The candidate.
     * @param int $userid The user.
     * @param int $state The completion state.
     * @param int $time The completion time.
     */
    private function add_completion(\stdClass $candidate, int $userid, int $state, int $time): void {
        global $DB;
        $DB->insert_record('course_modules_completion', (object) [
            'coursemoduleid' => $candidate->cm->id,
            'userid' => $userid,
            'completionstate' => $state,
            'overrideby' => null,
            'timemodified' => $time,
        ]);
        $DB->insert_record('course_modules_viewed', (object) [
            'coursemoduleid' => $candidate->cm->id,
            'userid' => $userid,
            'timecreated' => $time - 60,
        ]);
    }

    /**
     * Running twice keeps one progress row.
     */
    public function test_progress_row_is_upserted_by_user_and_activity(): void {
        global $DB;
        $this->resetAfterTest();
        [$candidate, $migration, , $sisplay] = $this->setup_migration();
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($candidate, $user->id, 50, 50);

        $this->assertSame('done', user_migrator::migrate_user($candidate, $migration, $user->id));
        $this->assertSame('done', user_migrator::migrate_user($candidate, $migration, $user->id));

        $rows = $DB->get_records('sisplay_progress', ['sisplayid' => $sisplay->id]);
        $this->assertCount(1, $rows);
        $row = reset($rows);
        $this->assertEquals(50000, $row->watchedms);
        $this->assertEqualsWithDelta(50.0, (float) $row->percent, 0.01);
    }

    /**
     * The row is marked as migrated and carries the legacy flags.
     */
    public function test_migrated_row_has_origin_and_legacy_flags(): void {
        global $DB;
        $this->resetAfterTest();
        [$candidate, $migration, , $sisplay] = $this->setup_migration();
        $done = $this->getDataGenerator()->create_user();
        $started = $this->getDataGenerator()->create_user();
        $this->add_view($candidate, $done->id, 90, 90);
        $this->add_completion($candidate, $done->id, COMPLETION_COMPLETE_PASS, 1700000000);
        $this->add_view($candidate, $started->id, 10, 10);

        user_migrator::migrate_user($candidate, $migration, $done->id);
        user_migrator::migrate_user($candidate, $migration, $started->id);

        $row = $DB->get_record('sisplay_progress', ['sisplayid' => $sisplay->id, 'userid' => $done->id], '*', MUST_EXIST);
        $this->assertSame('migrated', $row->origin);
        $this->assertGreaterThan(0, $row->lastbeat);
        $this->assertSame('[]', $row->batchids);
        $this->assertEquals(1, $row->legacycompleted);
        $this->assertEqualsWithDelta(90.0, (float) $row->legacygrade, 0.01);
        $other = $DB->get_record('sisplay_progress', ['sisplayid' => $sisplay->id, 'userid' => $started->id], '*', MUST_EXIST);
        $this->assertEquals(0, $other->legacycompleted);
        $this->assertSame('migrated', $other->origin);
    }

    /**
     * A completed learner keeps the state, the completion time and the first view date.
     */
    public function test_completed_user_gets_legacycompleted_and_same_completion_time(): void {
        global $DB;
        $this->resetAfterTest();
        [$candidate, $migration, , $sisplay] = $this->setup_migration();
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($candidate, $user->id, 90, 90);
        $this->add_completion($candidate, $user->id, COMPLETION_COMPLETE, 1700000000);

        $this->assertSame('done', user_migrator::migrate_user($candidate, $migration, $user->id));

        $row = $DB->get_record('sisplay_progress', ['sisplayid' => $sisplay->id, 'userid' => $user->id], '*', MUST_EXIST);
        $this->assertEquals(1, $row->legacycompleted);
        $completion = $DB->get_record(
            'course_modules_completion',
            ['coursemoduleid' => $migration->newcmid, 'userid' => $user->id],
            '*',
            MUST_EXIST
        );
        $this->assertEquals(COMPLETION_COMPLETE, $completion->completionstate);
        $this->assertEquals(1700000000, $completion->timemodified);
        $viewed = $DB->get_record('course_modules_viewed', ['coursemoduleid' => $migration->newcmid, 'userid' => $user->id]);
        $this->assertEquals(1700000000 - 60, $viewed->timecreated);
    }

    /**
     * A learner who did not complete gets no completion row.
     */
    public function test_incomplete_user_gets_no_completion_row_change(): void {
        global $DB;
        $this->resetAfterTest();
        [$candidate, $migration, , $sisplay] = $this->setup_migration();
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($candidate, $user->id, 30, 30);

        user_migrator::migrate_user($candidate, $migration, $user->id);

        $this->assertFalse($DB->record_exists('course_modules_completion', ['coursemoduleid' => $migration->newcmid]));
        $this->assertFalse($DB->record_exists('course_modules_viewed', ['coursemoduleid' => $migration->newcmid]));
        $row = $DB->get_record('sisplay_progress', ['sisplayid' => $sisplay->id, 'userid' => $user->id], '*', MUST_EXIST);
        $this->assertEquals(0, $row->legacycompleted);
    }

    /**
     * The grade is the higher of the inherited and the calculated one.
     */
    public function test_grade_is_max_of_legacy_and_calculated(): void {
        $this->resetAfterTest();
        [$candidate, $migration, , $sisplay] = $this->setup_migration();
        $higherlegacy = $this->getDataGenerator()->create_user();
        $highercalc = $this->getDataGenerator()->create_user();
        $this->add_view($candidate, $higherlegacy->id, 50, 80);
        $this->add_view($candidate, $highercalc->id, 50, 49);

        user_migrator::migrate_user($candidate, $migration, $higherlegacy->id);
        user_migrator::migrate_user($candidate, $migration, $highercalc->id);

        $grades = sisplay_get_user_grades($sisplay);
        $this->assertEqualsWithDelta(80.0, $grades[$higherlegacy->id]->rawgrade, 0.01);
        $this->assertEqualsWithDelta(50.0, $grades[$highercalc->id]->rawgrade, 0.01);
        $item = \grade_item::fetch([
            'itemtype' => 'mod', 'itemmodule' => 'sisplay', 'iteminstance' => $sisplay->id, 'itemnumber' => 0,
        ]);
        $this->assertEqualsWithDelta(80.0, (float) $item->get_grade($higherlegacy->id)->rawgrade, 0.01);
    }

    /**
     * Without grade approval in the original there is no inherited grade and no grade item values.
     */
    public function test_no_grade_item_values_when_grade_approval_is_off(): void {
        global $DB;
        $this->resetAfterTest();
        [$candidate, $migration, , $sisplay] = $this->setup_migration(['grade_approval' => 0]);
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($candidate, $user->id, 50, 50);

        user_migrator::migrate_user($candidate, $migration, $user->id);

        $row = $DB->get_record('sisplay_progress', ['sisplayid' => $sisplay->id, 'userid' => $user->id], '*', MUST_EXIST);
        $this->assertNull($row->legacygrade);
        $item = $DB->get_record('grade_items', ['itemmodule' => 'sisplay', 'iteminstance' => $sisplay->id]);
        $this->assertTrue(!$item || !$DB->record_exists('grade_grades', ['itemid' => $item->id]));
    }

    /**
     * A later verified duration that lowers the percentage does not revoke the completion.
     */
    public function test_completion_not_revoked_after_duration_verified(): void {
        global $DB;
        $this->resetAfterTest();
        [$candidate, $migration, , $sisplay] = $this->setup_migration();
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($candidate, $user->id, 90, 90);
        $this->add_completion($candidate, $user->id, COMPLETION_COMPLETE, 1700000000);
        user_migrator::migrate_user($candidate, $migration, $user->id);

        sisplay_apply_verified_duration($sisplay, 10000000);

        $row = $DB->get_record('sisplay_progress', ['sisplayid' => $sisplay->id, 'userid' => $user->id], '*', MUST_EXIST);
        $this->assertLessThan(80, (float) $row->percent);
        $params = ['coursemoduleid' => $migration->newcmid, 'userid' => $user->id];
        $completion = $DB->get_record('course_modules_completion', $params);
        $this->assertEquals(COMPLETION_COMPLETE, $completion->completionstate);
        $this->assertEquals(1, $row->legacycompleted);
        $this->assertEqualsWithDelta(90.0, sisplay_get_user_grades($sisplay)[$user->id]->rawgrade, 0.01);
    }

    /**
     * A suspicious map earns no credit and is reported for review.
     */
    public function test_review_user_gets_row_without_credit_and_is_reported(): void {
        global $DB;
        $this->resetAfterTest();
        [$candidate, $migration, , $sisplay] = $this->setup_migration();
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($candidate, $user->id, 100, 20, 200);

        $this->assertSame('review', user_migrator::migrate_user($candidate, $migration, $user->id));

        $row = $DB->get_record('sisplay_progress', ['sisplayid' => $sisplay->id, 'userid' => $user->id], '*', MUST_EXIST);
        $this->assertSame('[]', $row->intervals);
        $this->assertEquals(0, $row->watchedms);
        $this->assertEquals(0, (float) $row->percent);
        $this->assertNull($row->legacygrade);
        $report = ledger::get_report($migration->id);
        $this->assertCount(1, $report['review']);
        $this->assertEquals($user->id, $report['review'][0]['userid']);
        $this->assertStringContainsString('suspiciousmap', implode(',', $report['review'][0]['reasons']));
    }

    /**
     * A completed learner without view rows keeps the completion.
     */
    public function test_user_without_view_rows_but_completed_keeps_completion(): void {
        global $DB;
        $this->resetAfterTest();
        [$candidate, $migration, , $sisplay] = $this->setup_migration();
        $user = $this->getDataGenerator()->create_user();
        $this->add_completion($candidate, $user->id, COMPLETION_COMPLETE, 1700000000);

        $this->assertSame('done', user_migrator::migrate_user($candidate, $migration, $user->id));

        $params = ['coursemoduleid' => $migration->newcmid, 'userid' => $user->id];
        $completion = $DB->get_record('course_modules_completion', $params);
        $this->assertEquals(COMPLETION_COMPLETE, $completion->completionstate);
        $row = $DB->get_record('sisplay_progress', ['sisplayid' => $sisplay->id, 'userid' => $user->id], '*', MUST_EXIST);
        $this->assertEquals(1, $row->legacycompleted);
        $this->assertNull($row->legacygrade);
    }

    /**
     * Suspended users are migrated.
     */
    public function test_suspended_user_is_migrated(): void {
        global $DB;
        $this->resetAfterTest();
        [$candidate, $migration, , $sisplay] = $this->setup_migration();
        $user = $this->getDataGenerator()->create_user(['suspended' => 1]);
        $this->add_view($candidate, $user->id, 50, 50);

        $this->assertSame('done', user_migrator::migrate_user($candidate, $migration, $user->id));

        $this->assertTrue($DB->record_exists('sisplay_progress', ['sisplayid' => $sisplay->id, 'userid' => $user->id]));
    }

    /**
     * A failure leaves nothing for the learner and is reported.
     */
    public function test_failure_rolls_back_and_is_reported(): void {
        global $DB;
        $this->resetAfterTest();
        [$candidate, $migration, , $sisplay] = $this->setup_migration();
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($candidate, $user->id, 50, 50);
        $this->add_completion($candidate, $user->id, COMPLETION_COMPLETE, 1700000000);
        // The new course module vanishes after the progress row is written: the completion step fails.
        $realcmid = $migration->newcmid;
        $migration->newcmid = 999999;

        $this->assertSame('failed', user_migrator::migrate_user($candidate, $migration, $user->id));

        $this->assertFalse($DB->record_exists('sisplay_progress', ['sisplayid' => $sisplay->id]));
        $itemids = $DB->get_fieldset_select('grade_items', 'id', "itemmodule = 'sisplay' AND iteminstance = ?", [$sisplay->id]);
        $this->assertFalse($itemids && $DB->record_exists_select('grade_grades', 'itemid IN (' . implode(',', $itemids) . ')'));
        $this->assertFalse($DB->record_exists('course_modules_completion', ['coursemoduleid' => $realcmid, 'userid' => $user->id]));
        $report = ledger::get_report($migration->id);
        $this->assertCount(1, $report['failed']);
        $this->assertEquals($user->id, $report['failed'][0]['userid']);
    }

    /**
     * Records a batch covering the whole video and returns how many milliseconds it added.
     *
     * @param \stdClass $sisplay The activity.
     * @param int $userid The learner.
     * @return int The gain of watchedms.
     */
    private function record_whole_video(\stdClass $sisplay, int $userid): int {
        global $DB;
        $before = (int) $DB->get_field('sisplay_progress', 'watchedms', ['sisplayid' => $sisplay->id, 'userid' => $userid]);
        $fresh = $DB->get_record('sisplay', ['id' => $sisplay->id], '*', MUST_EXIST);
        \mod_sisplay\local\tracking\progress_service::record_batch(
            $fresh,
            $userid,
            'b1',
            [['start' => 0, 'end' => (int) $fresh->durationms]],
            0
        );

        return (int) $DB->get_field('sisplay_progress', 'watchedms', ['sisplayid' => $sisplay->id, 'userid' => $userid]) - $before;
    }

    /**
     * The first real batch after a migration is bounded by the usual first-batch window.
     */
    public function test_first_batch_after_migration_is_bounded(): void {
        global $DB;
        $this->resetAfterTest();
        [$candidate, $migration, , $sisplay] = $this->setup_migration();
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($candidate, $user->id, 10, 10);

        user_migrator::migrate_user($candidate, $migration, $user->id);

        $lastbeat = (int) $DB->get_field('sisplay_progress', 'lastbeat', ['sisplayid' => $sisplay->id, 'userid' => $user->id]);
        $this->assertGreaterThan(0, $lastbeat);
        $this->assertLessThanOrEqual(50000, $this->record_whole_video($sisplay, $user->id));
    }

    /**
     * A rerun repairs a migrated row that still has lastbeat zero.
     */
    public function test_rerun_repairs_zero_lastbeat(): void {
        global $DB;
        $this->resetAfterTest();
        [$candidate, $migration, , $sisplay] = $this->setup_migration();
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($candidate, $user->id, 10, 10);
        user_migrator::migrate_user($candidate, $migration, $user->id);
        $DB->set_field('sisplay_progress', 'lastbeat', 0, ['sisplayid' => $sisplay->id, 'userid' => $user->id]);

        user_migrator::migrate_user($candidate, $migration, $user->id);

        $this->assertGreaterThan(0, $DB->get_field('sisplay_progress', 'lastbeat', ['sisplayid' => $sisplay->id]));
    }

    /**
     * A learner with inherited completion keeps it when the new activity also requires a passing grade.
     */
    public function test_legacy_completion_survives_grade_rule(): void {
        global $DB;
        $this->resetAfterTest();
        [$candidate, $migration, , $sisplay] = $this->setup_migration([
            'completiongradeitemnumber' => 0,
            'completionpassgrade' => 1,
        ]);
        $this->assertSame(100, (int) $sisplay->grade);
        sisplay_grade_item_update($sisplay);
        $DB->set_field('grade_items', 'gradepass', 80, ['itemmodule' => 'sisplay', 'iteminstance' => $sisplay->id]);
        $nograde = $this->getDataGenerator()->create_user();
        $lowgrade = $this->getDataGenerator()->create_user();
        $this->add_completion($candidate, $nograde->id, COMPLETION_COMPLETE, 1700000000);
        $this->add_view($candidate, $lowgrade->id, 50, 50);
        $this->add_completion($candidate, $lowgrade->id, COMPLETION_COMPLETE, 1700000000);
        user_migrator::migrate_user($candidate, $migration, $nograde->id);
        user_migrator::migrate_user($candidate, $migration, $lowgrade->id);

        sisplay_apply_verified_duration($sisplay, 10000000);

        foreach ([$nograde, $lowgrade] as $user) {
            $state = $DB->get_field(
                'course_modules_completion',
                'completionstate',
                ['coursemoduleid' => $migration->newcmid, 'userid' => $user->id]
            );
            $this->assertContains((int) $state, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS]);
        }
    }

    /**
     * The migration writes no completion event and no course completion criteria row.
     */
    public function test_migration_fires_no_completion_event_or_criteria(): void {
        global $DB;
        $this->resetAfterTest();
        [$candidate, $migration, $course, $sisplay] = $this->setup_migration(['completiongradeitemnumber' => 0]);
        $DB->insert_record('course_completion_criteria', (object) [
            'course' => $course->id,
            'criteriatype' => COMPLETION_CRITERIA_TYPE_ACTIVITY,
            'module' => 'sisplay',
            'moduleinstance' => $migration->newcmid,
        ]);
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($candidate, $user->id, 90, 90);
        $this->add_completion($candidate, $user->id, COMPLETION_COMPLETE, 1700000000);
        $sink = $this->redirectEvents();

        user_migrator::migrate_user($candidate, $migration, $user->id);

        $events = array_filter(
            $sink->get_events(),
            static fn($event) => $event instanceof \core\event\course_module_completion_updated
        );
        $sink->close();
        $this->assertCount(0, $events);
        $this->assertFalse($DB->record_exists('course_completion_crit_compl', ['course' => $course->id]));
        $this->assertEquals(1700000000, $DB->get_field(
            'course_modules_completion',
            'timemodified',
            ['coursemoduleid' => $migration->newcmid, 'userid' => $user->id]
        ));
    }

    /**
     * A view the learner already has in the new activity is not erased.
     */
    public function test_existing_view_in_new_activity_is_kept(): void {
        global $DB;
        $this->resetAfterTest();
        [$candidate, $migration] = $this->setup_migration();
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($candidate, $user->id, 90, 90);
        $DB->insert_record('course_modules_completion', (object) [
            'coursemoduleid' => $candidate->cm->id, 'userid' => $user->id,
            'completionstate' => COMPLETION_COMPLETE, 'timemodified' => 1700000000,
        ]);
        $DB->insert_record('course_modules_viewed', (object) [
            'coursemoduleid' => $migration->newcmid, 'userid' => $user->id, 'timecreated' => 1600000000,
        ]);

        user_migrator::migrate_user($candidate, $migration, $user->id);

        $viewed = $DB->get_record('course_modules_viewed', ['coursemoduleid' => $migration->newcmid, 'userid' => $user->id]);
        $this->assertNotFalse($viewed);
        $this->assertEquals(1600000000, $viewed->timecreated);
    }

    /**
     * A better state already present in the new activity is not lowered.
     */
    public function test_better_current_state_is_not_lowered(): void {
        global $DB;
        $this->resetAfterTest();
        [$candidate, $migration] = $this->setup_migration();
        $user = $this->getDataGenerator()->create_user();
        $this->add_completion($candidate, $user->id, COMPLETION_COMPLETE_FAIL, 1700000000);
        $DB->insert_record('course_modules_completion', (object) [
            'coursemoduleid' => $migration->newcmid, 'userid' => $user->id,
            'completionstate' => COMPLETION_COMPLETE_PASS, 'timemodified' => 1650000000,
        ]);

        user_migrator::migrate_user($candidate, $migration, $user->id);

        $row = $DB->get_record('course_modules_completion', ['coursemoduleid' => $migration->newcmid, 'userid' => $user->id]);
        $this->assertEquals(COMPLETION_COMPLETE_PASS, $row->completionstate);
        $this->assertEquals(1650000000, $row->timemodified);
    }

    /**
     * The official grade of the original item (a teacher override) counts for the inherited grade.
     */
    public function test_legacygrade_uses_official_grade_of_original_item(): void {
        global $DB;
        $this->resetAfterTest();
        [$candidate, $migration, , $sisplay] = $this->setup_migration();
        $original = clone $candidate->cm;
        $original->instanceid = $candidate->supervideo->id;
        $itemid = supervideo_schema::add_grade_item($original, 'ORIG');
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($candidate, $user->id, 50, 50);
        $DB->insert_record('grade_grades', (object) [
            'itemid' => $itemid, 'userid' => $user->id, 'rawgrade' => 50, 'finalgrade' => 90, 'timecreated' => time(),
            'timemodified' => time(),
        ]);

        user_migrator::migrate_user($candidate, $migration, $user->id);

        $row = $DB->get_record('sisplay_progress', ['sisplayid' => $sisplay->id, 'userid' => $user->id], '*', MUST_EXIST);
        $this->assertEqualsWithDelta(90.0, (float) $row->legacygrade, 0.01);
        $this->assertEqualsWithDelta(90.0, sisplay_get_user_grades($sisplay)[$user->id]->rawgrade, 0.01);
    }

    /**
     * Rerunning does not duplicate report entries and clears a failure once the learner migrates.
     */
    public function test_rerun_does_not_duplicate_report_and_clears_failed(): void {
        $this->resetAfterTest();
        [$candidate, $migration] = $this->setup_migration();
        $reviewer = $this->getDataGenerator()->create_user();
        $failing = $this->getDataGenerator()->create_user();
        $this->add_view($candidate, $reviewer->id, 100, 20, 200);
        $this->add_view($candidate, $failing->id, 50, 50);
        $this->add_completion($candidate, $failing->id, COMPLETION_COMPLETE, 1700000000);
        $broken = clone $migration;
        $broken->newcmid = 999999;

        user_migrator::migrate_user($candidate, $migration, $reviewer->id);
        user_migrator::migrate_user($candidate, $migration, $reviewer->id);
        user_migrator::migrate_user($candidate, $broken, $failing->id);
        user_migrator::migrate_user($candidate, $broken, $failing->id);
        $report = ledger::get_report($migration->id);
        $this->assertCount(1, $report['review']);
        $this->assertCount(1, $report['failed']);

        $this->assertSame('done', user_migrator::migrate_user($candidate, $migration, $failing->id));
        $this->assertSame('done', user_migrator::migrate_user($candidate, $migration, $failing->id));
        $report = ledger::get_report($migration->id);
        $this->assertArrayNotHasKey('failed', $report);
        $this->assertSame([['count' => 1]], $report['migratedcount']);
    }

    /**
     * A real tracked row keeps its origin when the migration adds the legacy data.
     */
    public function test_tracked_row_with_real_time_keeps_origin(): void {
        global $DB;
        $this->resetAfterTest();
        [$candidate, $migration, , $sisplay] = $this->setup_migration();
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($candidate, $user->id, 50, 50);
        $DB->insert_record('sisplay_progress', (object) [
            'sisplayid' => $sisplay->id, 'userid' => $user->id, 'intervals' => '[[0,5000]]', 'watchedms' => 5000,
            'percent' => 5, 'lastpositionms' => 5000, 'lastbeat' => 1700000000000, 'batchids' => '["x"]',
            'legacycompleted' => 0, 'origin' => 'tracked', 'timecreated' => 1, 'timemodified' => 1,
        ]);

        user_migrator::migrate_user($candidate, $migration, $user->id);

        $row = $DB->get_record('sisplay_progress', ['sisplayid' => $sisplay->id, 'userid' => $user->id], '*', MUST_EXIST);
        $this->assertSame('tracked', $row->origin);
        $this->assertEquals(1700000000000, $row->lastbeat);
        $this->assertEquals(51000, $row->watchedms);
    }

    /**
     * A deleted user is not migrated.
     */
    public function test_deleted_user_fails(): void {
        global $DB;
        $this->resetAfterTest();
        [$candidate, $migration, , $sisplay] = $this->setup_migration();
        $user = $this->getDataGenerator()->create_user();
        $this->add_view($candidate, $user->id, 50, 50);
        delete_user($user);

        $this->assertSame('failed', user_migrator::migrate_user($candidate, $migration, $user->id));

        $this->assertFalse($DB->record_exists('sisplay_progress', ['sisplayid' => $sisplay->id]));
        $this->assertCount(1, ledger::get_report($migration->id)['failed']);
    }

    /**
     * A learner who completed without any view row keeps the completion when the new activity requires a view.
     */
    public function test_legacy_completion_without_view_survives_view_requirement(): void {
        global $DB;
        $this->resetAfterTest();
        [$candidate, $migration, , $sisplay] = $this->setup_migration();
        $user = $this->getDataGenerator()->create_user();
        $DB->insert_record('course_modules_completion', (object) [
            'coursemoduleid' => $candidate->cm->id, 'userid' => $user->id,
            'completionstate' => COMPLETION_COMPLETE, 'timemodified' => 1700000000,
        ]);
        $DB->set_field('course_modules', 'completionview', 1, ['id' => $migration->newcmid]);
        rebuild_course_cache($sisplay->course, true);

        user_migrator::migrate_user($candidate, $migration, $user->id);
        sisplay_apply_verified_duration($sisplay, 10000000);

        $params = ['coursemoduleid' => $migration->newcmid, 'userid' => $user->id];
        $this->assertEquals(COMPLETION_COMPLETE, $DB->get_field('course_modules_completion', 'completionstate', $params));
        $this->assertEquals(1700000000, $DB->get_field('course_modules_viewed', 'timecreated', $params));
    }
}
