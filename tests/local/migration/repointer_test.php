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

global $CFG;
require_once(__DIR__ . '/../../fixtures/supervideo_schema.php');
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->libdir . '/completionlib.php');

/**
 * Tests for the repointing of restrictions, completion criteria, badges and grades to the new activity.
 *
 * No students are enrolled in these tests: they never write grades or completion.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\local\migration\repointer
 */
final class repointer_test extends \advanced_testcase {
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
        repointer::$beforecommithook = null;
        try {
            supervideo_schema::uninstall();
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Creates a course with an original activity (with grade item) and its migrated new activity.
     *
     * @param bool $withgrades Whether both grade items exist.
     * @return array The course, the original cm record, the ledger row, the old and the new grade item ids.
     */
    private function setup_migration(bool $withgrades = true): array {
        global $DB;
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1, 'numsections' => 3]);
        $orig = supervideo_schema::add_activity($course, ['grade_approval' => $withgrades ? 1 : 0]);
        $oldgi = $withgrades ? supervideo_schema::add_grade_item($orig, 'VID') : 0;
        $candidate = null;
        foreach (detector::list_candidates($course->id) as $item) {
            if ($item->cm->id == $orig->id) {
                $candidate = $item;
            }
        }
        $row = ledger::plan($course->id, $orig->id);
        activity_migrator::create_activity($candidate, $row->id);
        $row = $DB->get_record('sisplay_migration', ['id' => $row->id], '*', MUST_EXIST);
        $newgi = 0;
        if ($withgrades) {
            $existing = $DB->get_record('grade_items', [
                'courseid' => $course->id, 'itemmodule' => 'sisplay', 'iteminstance' => $row->newinstance, 'itemnumber' => 0,
            ]);
            $newgi = $existing ? (int) $existing->id : (int) $DB->insert_record('grade_items', (object) [
                'courseid' => $course->id,
                'categoryid' => \grade_category::fetch_course_category($course->id)->id,
                'itemtype' => 'mod',
                'itemmodule' => 'sisplay',
                'iteminstance' => $row->newinstance,
                'itemnumber' => 0,
                'itemname' => 'New video',
                'gradetype' => GRADE_TYPE_VALUE,
                'grademax' => 100,
                'grademin' => 0,
                'timecreated' => time(),
                'timemodified' => time(),
            ]);
        }

        return [$course, $orig, $row, (int) $oldgi, $newgi];
    }

    /**
     * Sets the availability JSON of a course module and refreshes the course cache.
     *
     * @param int $cmid The module.
     * @param string $json The availability JSON.
     * @param int $courseid The course.
     */
    private function set_cm_availability(int $cmid, string $json, int $courseid): void {
        global $DB;
        $DB->set_field('course_modules', 'availability', $json, ['id' => $cmid]);
        rebuild_course_cache($courseid, true);
    }

    /**
     * Builds a completion condition JSON.
     *
     * @param int $cmid The module required.
     * @return string
     */
    private function completion_json(int $cmid): string {
        return '{"op":"&","c":[{"type":"completion","cm":' . $cmid . ',"e":1}],"showc":[true]}';
    }

    /**
     * A completion restriction on the original points to the new activity.
     */
    public function test_availability_completion_condition_points_to_new_cm(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row] = $this->setup_migration();
        $other = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $this->set_cm_availability($other->cmid, $this->completion_json($orig->id), $course->id);

        $summary = (new repointer())->snapshot_and_repoint($row);

        $json = json_decode($DB->get_field('course_modules', 'availability', ['id' => $other->cmid]));
        $this->assertEquals($row->newcmid, $json->c[0]->cm);
        $this->assertContains((int) $other->cmid, $summary['availability']['cms']);
        // The course cache was rebuilt: the modinfo shows the new dependency.
        $info = get_fast_modinfo($course->id)->get_cm($other->cmid);
        $this->assertStringContainsString('"cm":' . $row->newcmid, $info->availability);
    }

    /**
     * A grade restriction on the original grade item points to the new grade item.
     */
    public function test_availability_grade_condition_points_to_new_grade_item(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, , $row, $oldgi, $newgi] = $this->setup_migration();
        $other = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $this->set_cm_availability(
            $other->cmid,
            '{"op":"&","c":[{"type":"grade","id":' . $oldgi . ',"min":50}],"showc":[true]}',
            $course->id
        );

        (new repointer())->snapshot_and_repoint($row);

        $json = json_decode($DB->get_field('course_modules', 'availability', ['id' => $other->cmid]));
        $this->assertEquals($newgi, $json->c[0]->id);
        $this->assertEquals(50, $json->c[0]->min);
    }

    /**
     * Restrictions that do not refer to the original are not rewritten.
     */
    public function test_unrelated_restrictions_are_untouched(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, , $row] = $this->setup_migration();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $third = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $thirdjson = '{"op":"|","c":[{"type":"completion","cm":' . $third->cmid . ',"e":1},'
            . '{"type":"date","d":">=","t":1700000000}],"show":true}';
        $this->set_cm_availability($page->cmid, $thirdjson, $course->id);

        $summary = (new repointer())->snapshot_and_repoint($row);

        $this->assertSame($thirdjson, $DB->get_field('course_modules', 'availability', ['id' => $page->cmid]));
        $this->assertNotContains((int) $page->cmid, $summary['availability']['cms']);
    }

    /**
     * A section restriction is repointed as well.
     */
    public function test_section_restriction_is_repointed(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row] = $this->setup_migration();
        $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 3], '*', MUST_EXIST);
        $DB->set_field('course_sections', 'availability', $this->completion_json($orig->id), ['id' => $section->id]);
        rebuild_course_cache($course->id, true);

        $summary = (new repointer())->snapshot_and_repoint($row);

        $json = json_decode($DB->get_field('course_sections', 'availability', ['id' => $section->id]));
        $this->assertEquals($row->newcmid, $json->c[0]->cm);
        $this->assertContains((int) $section->id, $summary['availability']['sections']);
    }

    /**
     * The activity completion criterion moves to the new module and keeps the completion already recorded.
     */
    public function test_course_completion_criterion_keeps_existing_completion(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row] = $this->setup_migration();
        $criterionid = $DB->insert_record('course_completion_criteria', (object) [
            'course' => $course->id,
            'criteriatype' => COMPLETION_CRITERIA_TYPE_ACTIVITY,
            'module' => 'supervideo',
            'moduleinstance' => $orig->id,
        ]);
        $compl = $DB->insert_record('course_completion_crit_compl', (object) [
            'userid' => 99999,
            'course' => $course->id,
            'criteriaid' => $criterionid,
            'timecompleted' => 1700000000,
        ]);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $otherid = $DB->insert_record('course_completion_criteria', (object) [
            'course' => $course->id,
            'criteriatype' => COMPLETION_CRITERIA_TYPE_ACTIVITY,
            'module' => 'page',
            'moduleinstance' => $page->cmid,
        ]);
        \cache::make('core', 'coursecompletion')->set('stale', 1);

        (new repointer())->snapshot_and_repoint($row);

        $criterion = $DB->get_record('course_completion_criteria', ['id' => $criterionid], '*', MUST_EXIST);
        $this->assertSame('sisplay', $criterion->module);
        $this->assertEquals($row->newcmid, $criterion->moduleinstance);
        $crit = $DB->get_record('course_completion_crit_compl', ['id' => $compl], '*', MUST_EXIST);
        $this->assertEquals($criterionid, $crit->criteriaid);
        $this->assertEquals(1700000000, $crit->timecompleted);
        $this->assertSame('page', $DB->get_field('course_completion_criteria', 'module', ['id' => $otherid]));
        $this->assertEquals($page->cmid, $DB->get_field('course_completion_criteria', 'moduleinstance', ['id' => $otherid]));
        $this->assertFalse(\cache::make('core', 'coursecompletion')->get('stale'));
    }

    /**
     * Badge criteria are repointed (name and value) and issued badges stay.
     */
    public function test_badge_criteria_param_is_repointed_and_issued_badges_unchanged(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row] = $this->setup_migration();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_badges');
        $badge = $generator->create_badge([
            'type' => BADGE_TYPE_COURSE, 'courseid' => $course->id, 'status' => BADGE_STATUS_INACTIVE,
        ]);
        $critid = $DB->insert_record('badge_criteria', (object) [
            'badgeid' => $badge->id,
            'criteriatype' => BADGE_CRITERIA_TYPE_ACTIVITY,
            'method' => BADGE_CRITERIA_AGGREGATION_ALL,
        ]);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $modparam = $DB->insert_record('badge_criteria_param', (object) [
            'critid' => $critid, 'name' => 'module_' . $orig->id, 'value' => $orig->id,
        ]);
        $dateparam = $DB->insert_record('badge_criteria_param', (object) [
            'critid' => $critid, 'name' => 'bydate_' . $orig->id, 'value' => 1900000000,
        ]);
        $otherparam = $DB->insert_record('badge_criteria_param', (object) [
            'critid' => $critid, 'name' => 'module_' . $page->cmid, 'value' => $page->cmid,
        ]);
        $prefixmod = $DB->insert_record('badge_criteria_param', (object) [
            'critid' => $critid, 'name' => 'module_' . $orig->id . '0', 'value' => $orig->id . '0',
        ]);
        $prefixdate = $DB->insert_record('badge_criteria_param', (object) [
            'critid' => $critid, 'name' => 'bydate_' . $orig->id . '0', 'value' => 1800000000,
        ]);
        $prefixbefore = $DB->get_records_list('badge_criteria_param', 'id', [$prefixmod, $prefixdate], 'id');
        $user = $this->getDataGenerator()->create_user();
        $issuedid = $DB->insert_record('badge_issued', (object) [
            'badgeid' => $badge->id, 'userid' => $user->id, 'uniquehash' => 'abc', 'dateissued' => 1700000000, 'visible' => 1,
        ]);
        $issuedbefore = $DB->get_record('badge_issued', ['id' => $issuedid]);
        $metid = $DB->insert_record('badge_criteria_met', (object) [
            'issuedid' => $issuedid, 'critid' => $critid, 'userid' => $user->id, 'datemet' => 1700000000,
        ]);
        $metbefore = $DB->get_record('badge_criteria_met', ['id' => $metid]);

        (new repointer())->snapshot_and_repoint($row);

        $mod = $DB->get_record('badge_criteria_param', ['id' => $modparam], '*', MUST_EXIST);
        $this->assertSame('module_' . $row->newcmid, $mod->name);
        $this->assertEquals($row->newcmid, $mod->value);
        $date = $DB->get_record('badge_criteria_param', ['id' => $dateparam], '*', MUST_EXIST);
        $this->assertSame('bydate_' . $row->newcmid, $date->name);
        $this->assertEquals(1900000000, $date->value);
        $other = $DB->get_record('badge_criteria_param', ['id' => $otherparam], '*', MUST_EXIST);
        $this->assertSame('module_' . $page->cmid, $other->name);
        $this->assertEquals($issuedbefore, $DB->get_record('badge_issued', ['id' => $issuedid]));
        $this->assertEquals($metbefore, $DB->get_record('badge_criteria_met', ['id' => $metid]));
        $this->assertEquals($prefixbefore, $DB->get_records_list('badge_criteria_param', 'id', [$prefixmod, $prefixdate], 'id'));
    }

    /**
     * The old grade item leaves the aggregation and the new one inherits category, weights and flags.
     */
    public function test_old_grade_item_leaves_aggregation_and_new_inherits_category(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, , $row, $oldgi, $newgi] = $this->setup_migration();
        $coursecat = \grade_category::fetch_course_category($course->id);
        $category = new \grade_category(['courseid' => $course->id, 'fullname' => 'Videos'], false);
        $category->aggregation = GRADE_AGGREGATE_SUM;
        $category->insert();
        $DB->update_record('grade_items', (object) [
            'id' => $oldgi,
            'categoryid' => $category->id,
            'aggregationcoef' => 2.5,
            'aggregationcoef2' => 0.4,
            'weightoverride' => 1,
            'hidden' => 0,
        ]);

        $summary = (new repointer())->snapshot_and_repoint($row);

        $old = $DB->get_record('grade_items', ['id' => $oldgi], '*', MUST_EXIST);
        $this->assertEquals(0, $old->aggregationcoef);
        $this->assertEquals(0, $old->aggregationcoef2);
        $this->assertEquals(1, $old->weightoverride);
        $this->assertNotEquals(0, $old->hidden);
        $new = $DB->get_record('grade_items', ['id' => $newgi], '*', MUST_EXIST);
        $this->assertEquals($category->id, $new->categoryid);
        $this->assertEquals(2.5, $new->aggregationcoef);
        $this->assertEquals(0.4, $new->aggregationcoef2);
        $this->assertEquals(1, $new->weightoverride);
        $this->assertEquals(0, $new->hidden);
        $this->assertNotEquals($coursecat->id, $new->categoryid);
        $this->assertTrue($summary['gradeitems']);
        $snapshot = ledger::get_snapshot($row->id);
        $this->assertEquals(2.5, $snapshot['repoint_gradeitems']['old']['aggregationcoef']);
        $this->assertEquals($category->id, $snapshot['repoint_gradeitems']['old']['categoryid']);
    }

    /**
     * Without grade items on either side nothing fails.
     */
    public function test_missing_grade_items_are_not_an_error(): void {
        $this->resetAfterTest();
        [, , $row] = $this->setup_migration(false);

        $summary = (new repointer())->snapshot_and_repoint($row);

        $this->assertFalse($summary['gradeitems']);
    }

    /**
     * The snapshot has the availability JSON of every module and section, before and after.
     */
    public function test_snapshot_contains_prior_availability_json(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row] = $this->setup_migration();
        $other = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $untouched = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $beforejson = $this->completion_json($orig->id);
        $this->set_cm_availability($other->cmid, $beforejson, $course->id);
        $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 2], '*', MUST_EXIST);
        $sectionjson = '{"op":"&","c":[{"type":"date","d":">=","t":1700000000}],"showc":[true]}';
        $DB->set_field('course_sections', 'availability', $sectionjson, ['id' => $section->id]);
        rebuild_course_cache($course->id, true);

        (new repointer())->snapshot_and_repoint($row);

        $snapshot = ledger::get_snapshot($row->id);
        $this->assertSame($beforejson, $snapshot['repoint_cm_availability_before'][$other->cmid]);
        $this->assertArrayHasKey($untouched->cmid, $snapshot['repoint_cm_availability_before']);
        $this->assertNull($snapshot['repoint_cm_availability_before'][$untouched->cmid]);
        $this->assertSame($sectionjson, $snapshot['repoint_section_availability_before'][$section->id]);
        $after = $DB->get_field('course_modules', 'availability', ['id' => $other->cmid]);
        $this->assertNotSame($beforejson, $after);
        $this->assertSame($after, $snapshot['repoint_cm_availability_after'][$other->cmid]);
        $this->assertArrayNotHasKey($untouched->cmid, $snapshot['repoint_cm_availability_after']);
        $this->assertArrayNotHasKey($section->id, $snapshot['repoint_section_availability_after']);
    }

    /**
     * When the snapshot cannot be saved nothing is written.
     */
    public function test_nothing_written_when_snapshot_cannot_be_saved(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row, $oldgi] = $this->setup_migration();
        $other = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $this->set_cm_availability($other->cmid, $this->completion_json($orig->id), $course->id);
        $criterionid = $DB->insert_record('course_completion_criteria', (object) [
            'course' => $course->id,
            'criteriatype' => COMPLETION_CRITERIA_TYPE_ACTIVITY,
            'module' => 'supervideo',
            'moduleinstance' => $orig->id,
        ]);
        $cmsbefore = $DB->get_records('course_modules');
        $itemsbefore = $DB->get_records('grade_items');
        // A ledger row that does not exist: the snapshot cannot be stored.
        $missing = clone $row;
        $missing->id = $row->id + 1000;

        try {
            (new repointer())->snapshot_and_repoint($missing);
            $this->fail('An exception was expected');
        } catch (\moodle_exception | \coding_exception $e) {
            $this->assertNotNull($e);
        }

        $this->assertEquals($cmsbefore, $DB->get_records('course_modules'));
        $this->assertEquals($itemsbefore, $DB->get_records('grade_items'));
        $this->assertSame('supervideo', $DB->get_field('course_completion_criteria', 'module', ['id' => $criterionid]));
        $this->assertSame([], ledger::get_snapshot($row->id)['repoint_cm_availability_before'] ?? []);
    }

    /**
     * Links to the original and role overrides are listed in the report, and nothing is rewritten.
     */
    public function test_report_lists_links_and_role_overrides(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row] = $this->setup_migration();
        $link = '<a href="https://x.test/mod/supervideo/view.php?id=' . $orig->id . '">watch</a>';
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'content' => $link]);
        $label = $this->getDataGenerator()->create_module('label', [
            'course' => $course->id,
            'intro' => '<a href="/mod/supervideo/view.php?id=' . $orig->id . '9">other</a>',
        ]);
        $forceview = $this->getDataGenerator()->create_module('label', [
            'course' => $course->id,
            'intro' => '<a href="/mod/supervideo/view.php?forceview=1&amp;id=' . $orig->id . '">a</a>',
        ]);
        $forceview2 = $this->getDataGenerator()->create_module('label', [
            'course' => $course->id,
            'intro' => '<a href="/mod/supervideo/view.php?id=' . $orig->id . '&forceview=1">b</a>',
        ]);
        $role = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
        assign_capability('moodle/course:view', CAP_PROHIBIT, $role->id, \context_module::instance($orig->id)->id, true);

        (new repointer())->snapshot_and_repoint($row);

        $report = ledger::get_report($row->id);
        $this->assertCount(3, $report['links']);
        $cmids = array_column($report['links'], 'cmid');
        $this->assertEqualsCanonicalizing([(int) $page->cmid, (int) $forceview->cmid, (int) $forceview2->cmid], $cmids);
        $this->assertSame('content', $report['links'][array_search((int) $page->cmid, $cmids)]['field']);
        $this->assertCount(1, $report['roleoverrides']);
        $this->assertSame('moodle/course:view', $report['roleoverrides'][0]['capability']);
        $this->assertSame($link, $DB->get_field('page', 'content', ['id' => $page->id]));
        $this->assertNotEmpty($label->cmid);
    }

    /**
     * Restore puts back what the snapshot keeps, when nothing was edited since.
     */
    public function test_restore_returns_everything_to_the_snapshot(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row, $oldgi, $newgi] = $this->setup_migration();
        $other = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $beforejson = $this->completion_json($orig->id);
        $this->set_cm_availability($other->cmid, $beforejson, $course->id);
        $criterionid = $DB->insert_record('course_completion_criteria', (object) [
            'course' => $course->id,
            'criteriatype' => COMPLETION_CRITERIA_TYPE_ACTIVITY,
            'module' => 'supervideo',
            'moduleinstance' => $orig->id,
        ]);
        $badge = $this->getDataGenerator()->get_plugin_generator('core_badges')->create_badge([
            'type' => BADGE_TYPE_COURSE, 'courseid' => $course->id, 'status' => BADGE_STATUS_INACTIVE,
        ]);
        $critid = $DB->insert_record('badge_criteria', (object) [
            'badgeid' => $badge->id, 'criteriatype' => BADGE_CRITERIA_TYPE_ACTIVITY, 'method' => 1,
        ]);
        $paramid = $DB->insert_record('badge_criteria_param', (object) [
            'critid' => $critid, 'name' => 'module_' . $orig->id, 'value' => $orig->id,
        ]);
        $DB->update_record('grade_items', (object) ['id' => $oldgi, 'aggregationcoef' => 3, 'weightoverride' => 1]);
        $gibefore = $DB->get_record('grade_items', ['id' => $oldgi]);
        $newgibefore = $DB->get_record('grade_items', ['id' => $newgi]);
        $repointer = new repointer();
        $repointer->snapshot_and_repoint($row);

        $result = $repointer->restore($row);

        $this->assertSame([], $result['conflicts']);
        $this->assertSame($beforejson, $DB->get_field('course_modules', 'availability', ['id' => $other->cmid]));
        $criterion = $DB->get_record('course_completion_criteria', ['id' => $criterionid]);
        $this->assertSame('supervideo', $criterion->module);
        $this->assertEquals($orig->id, $criterion->moduleinstance);
        $param = $DB->get_record('badge_criteria_param', ['id' => $paramid]);
        $this->assertSame('module_' . $orig->id, $param->name);
        $this->assertEquals($orig->id, $param->value);
        $old = $DB->get_record('grade_items', ['id' => $oldgi]);
        foreach (['categoryid', 'aggregationcoef', 'aggregationcoef2', 'weightoverride', 'hidden'] as $field) {
            $this->assertEquals($gibefore->$field, $old->$field, $field);
        }
        $new = $DB->get_record('grade_items', ['id' => $newgi]);
        $this->assertEquals($newgibefore->categoryid, $new->categoryid);
        $this->assertEquals($newgibefore->aggregationcoef, $new->aggregationcoef);
    }

    /**
     * Restore does not overwrite a restriction edited by hand after the repointing.
     */
    public function test_restore_reports_conflict_for_manually_edited_json(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row] = $this->setup_migration();
        $other = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $this->set_cm_availability($other->cmid, $this->completion_json($orig->id), $course->id);
        $repointer = new repointer();
        $repointer->snapshot_and_repoint($row);
        $edited = '{"op":"&","c":[{"type":"date","d":">=","t":1800000000}],"showc":[true]}';
        $DB->set_field('course_modules', 'availability', $edited, ['id' => $other->cmid]);

        $result = $repointer->restore($row);

        $this->assertSame($edited, $DB->get_field('course_modules', 'availability', ['id' => $other->cmid]));
        $this->assertCount(1, $result['conflicts']);
        $this->assertSame('cm', $result['conflicts'][0]['type']);
        $this->assertEquals($other->cmid, $result['conflicts'][0]['id']);
    }

    /**
     * Creates a manual grade item in the course category.
     *
     * @param int $courseid The course.
     * @return \grade_item
     */
    private function add_manual_item(int $courseid): \grade_item {
        $item = new \grade_item([
            'courseid' => $courseid,
            'categoryid' => \grade_category::fetch_course_category($courseid)->id,
            'itemtype' => 'manual',
            'itemname' => 'Manual',
            'gradetype' => GRADE_TYPE_VALUE,
            'grademax' => 100,
            'grademin' => 0,
        ], false);
        $item->insert();

        return $item;
    }

    /**
     * Builds a category with the old item, the new item and a manual one, and a grade of a user in each.
     *
     * The user is not enrolled: the grades are written straight to grade_grades.
     *
     * @param int $aggregation The aggregation method of the course category.
     * @return array The ledger row, the course, the user and the course total reader.
     */
    private function build_total_scenario(int $aggregation): array {
        global $DB;
        [$course, , $row, $oldgi, $newgi] = $this->setup_migration();
        $category = \grade_category::fetch_course_category($course->id);
        $category->aggregation = $aggregation;
        $category->update();
        $manual = $this->add_manual_item($course->id);
        if ($aggregation === GRADE_AGGREGATE_WEIGHTED_MEAN) {
            foreach ([$oldgi, $newgi, $manual->id] as $itemid) {
                $DB->set_field('grade_items', 'aggregationcoef', 1, ['id' => $itemid]);
            }
        }
        $user = $this->getDataGenerator()->create_user();
        foreach ([$oldgi => 80, $manual->id => 60, $newgi => 80] as $itemid => $grade) {
            $DB->insert_record('grade_grades', (object) [
                'itemid' => $itemid, 'userid' => $user->id, 'rawgrade' => $grade, 'finalgrade' => $grade,
                'rawgrademin' => 0, 'rawgrademax' => 100, 'timecreated' => time(), 'timemodified' => time(),
            ]);
        }
        $total = function () use ($course, $user, $DB): float {
            // Only the category is aggregated: the original module (not installed here) cannot be regraded.
            $category = \grade_category::fetch_course_category($course->id);
            $category->pre_regrade_final_grades();
            $category->generate_grades();
            $item = \grade_item::fetch_course_item($course->id);

            return (float) $DB->get_field('grade_grades', 'finalgrade', ['itemid' => $item->id, 'userid' => $user->id]);
        };

        return [$row, $course, $user, $total];
    }

    /**
     * With Natural aggregation the old item no longer counts in the course total.
     */
    public function test_course_total_has_no_double_counting_with_natural(): void {
        $this->resetAfterTest();
        [$row, , , $total] = $this->build_total_scenario(GRADE_AGGREGATE_SUM);
        $this->assertEqualsWithDelta(220, $total(), 0.001);

        (new repointer())->snapshot_and_repoint($row);

        $this->assertEqualsWithDelta(140, $total(), 0.001);
        $this->assertSame([], ledger::get_report($row->id)['warnings'] ?? []);
    }

    /**
     * With Weighted mean of grades the old item no longer counts in the course total.
     */
    public function test_course_total_has_no_double_counting_with_weighted_mean(): void {
        $this->resetAfterTest();
        [$row, , , $total] = $this->build_total_scenario(GRADE_AGGREGATE_WEIGHTED_MEAN);
        $this->assertEqualsWithDelta(73.333, $total(), 0.01);

        (new repointer())->snapshot_and_repoint($row);

        $this->assertEqualsWithDelta(70, $total(), 0.001);
    }

    /**
     * An aggregation method that cannot exclude the item only hides it and warns in the report.
     */
    public function test_unsupported_aggregation_warns_that_old_item_still_counts(): void {
        global $DB;
        $this->resetAfterTest();
        [$row, , , ] = $this->build_total_scenario(GRADE_AGGREGATE_MEAN);
        $olditem = $DB->get_record('grade_items', [
            'itemmodule' => 'supervideo', 'iteminstance' => $row->oldinstance,
        ], '*', MUST_EXIST);

        (new repointer())->snapshot_and_repoint($row);

        $warnings = ledger::get_report($row->id)['warnings'];
        $this->assertSame('gradeitem_still_counts', $warnings[0]['code']);
        $after = $DB->get_record('grade_items', ['id' => $olditem->id], '*', MUST_EXIST);
        $this->assertEquals($olditem->aggregationcoef, $after->aggregationcoef);
        $this->assertEquals($olditem->weightoverride, $after->weightoverride);
        $this->assertNotEquals(0, $after->hidden);
    }

    /**
     * Only one of the two grade items: nothing is moved and the report warns.
     */
    public function test_single_grade_item_warns(): void {
        global $DB;
        $this->resetAfterTest();
        [, , $row, $oldgi, $newgi] = $this->setup_migration();
        $DB->delete_records('grade_items', ['id' => $newgi]);
        $before = $DB->get_record('grade_items', ['id' => $oldgi]);

        $summary = (new repointer())->snapshot_and_repoint($row);

        $this->assertFalse($summary['gradeitems']);
        $this->assertSame('single_gradeitem', ledger::get_report($row->id)['warnings'][0]['code']);
        $this->assertEquals($before, $DB->get_record('grade_items', ['id' => $oldgi]));
    }

    /**
     * A second call is a no-op: the database is as after the first run and the new item keeps what it inherited.
     */
    public function test_second_run_is_a_noop_and_new_item_keeps_inherited_values(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row, $oldgi, $newgi] = $this->setup_migration();
        $other = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $this->set_cm_availability($other->cmid, $this->completion_json($orig->id), $course->id);
        $DB->update_record('grade_items', (object) ['id' => $oldgi, 'aggregationcoef' => 2.5, 'hidden' => 0]);
        $repointer = new repointer();
        $first = $repointer->snapshot_and_repoint($row);
        $tables = ['course_modules', 'course_sections', 'grade_items', 'course_completion_criteria', 'badge_criteria_param'];
        $state = [];
        foreach ($tables as $table) {
            $state[$table] = $DB->get_records($table);
        }
        $snapshot = ledger::get_snapshot($row->id);

        $second = $repointer->snapshot_and_repoint($row);

        $this->assertEquals($first, $second);
        foreach ($tables as $table) {
            $this->assertEquals($state[$table], $DB->get_records($table), $table);
        }
        $this->assertEquals($snapshot, ledger::get_snapshot($row->id));
        $new = $DB->get_record('grade_items', ['id' => $newgi]);
        $this->assertEquals(2.5, $new->aggregationcoef);
        $this->assertEquals(0, $new->hidden);
        $codes = array_column(ledger::get_report($row->id)['warnings'], 'code');
        $this->assertSame(['repeated_call'], $codes);
        $repointer->snapshot_and_repoint($row);
        $this->assertCount(1, ledger::get_report($row->id)['warnings']);
    }

    /**
     * A failure after all the writes rolls everything back.
     */
    public function test_failure_after_writes_rolls_everything_back(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row, $oldgi] = $this->setup_migration();
        $other = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $this->set_cm_availability($other->cmid, $this->completion_json($orig->id), $course->id);
        $DB->insert_record('course_completion_criteria', (object) [
            'course' => $course->id,
            'criteriatype' => COMPLETION_CRITERIA_TYPE_ACTIVITY,
            'module' => 'supervideo',
            'moduleinstance' => $orig->id,
        ]);
        $badge = $this->getDataGenerator()->get_plugin_generator('core_badges')->create_badge([
            'type' => BADGE_TYPE_COURSE, 'courseid' => $course->id, 'status' => BADGE_STATUS_INACTIVE,
        ]);
        $critid = $DB->insert_record('badge_criteria', (object) [
            'badgeid' => $badge->id, 'criteriatype' => BADGE_CRITERIA_TYPE_ACTIVITY, 'method' => 1,
        ]);
        $DB->insert_record('badge_criteria_param', (object) [
            'critid' => $critid, 'name' => 'module_' . $orig->id, 'value' => $orig->id,
        ]);
        $tables = [
            'course_modules', 'course_sections', 'grade_items', 'course_completion_criteria', 'badge_criteria_param',
            'sisplay_migration',
        ];
        $state = [];
        foreach ($tables as $table) {
            $state[$table] = $DB->get_records($table);
        }
        repointer::$beforecommithook = static function (): void {
            throw new \coding_exception('Injected failure');
        };

        try {
            (new repointer())->snapshot_and_repoint($row);
            $this->fail('An exception was expected');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('Injected failure', $e->getMessage());
        }

        foreach ($tables as $table) {
            $this->assertEquals($state[$table], $DB->get_records($table), $table);
        }
    }

    /**
     * Real-world restrictions that do not refer to the original are kept byte by byte.
     */
    public function test_nested_mixed_and_lookalike_restrictions(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row] = $this->setup_migration();
        $manual = $this->add_manual_item($course->id);
        $old = (int) $orig->id;
        $lookalike = $old * 10;
        $generator = $this->getDataGenerator();
        $mixed = $generator->create_module('page', ['course' => $course->id]);
        $nested = $generator->create_module('page', ['course' => $course->id]);
        $gradeother = $generator->create_module('page', ['course' => $course->id]);
        $prefix = $generator->create_module('page', ['course' => $course->id]);
        $date = '{"type":"date","d":">=","t":1700000000}';
        $this->set_cm_availability(
            $mixed->cmid,
            '{"op":"|","c":[{"type":"completion","cm":' . $old . ',"e":1},' . $date . '],"show":true}',
            $course->id
        );
        $nestedother = '{"type":"completion","cm":' . $lookalike . ',"e":2}';
        $this->set_cm_availability(
            $nested->cmid,
            '{"op":"&","c":[{"op":"|","c":[{"type":"completion","cm":' . $old . ',"e":1},' . $nestedother . ']},'
                . '{"type":"grade","id":' . $manual->id . ',"min":10}],"showc":[true,true]}',
            $course->id
        );
        $gradejson = '{"op":"&","c":[{"type":"grade","id":' . $manual->id . ',"min":10}],"showc":[true]}';
        $this->set_cm_availability($gradeother->cmid, $gradejson, $course->id);
        $prefixjson = '{"op":"&","c":[' . $nestedother . '],"showc":[true]}';
        $this->set_cm_availability($prefix->cmid, $prefixjson, $course->id);
        $many = [];
        for ($i = 0; $i < 20; $i++) {
            $cm = $generator->create_module('page', ['course' => $course->id]);
            $json = '{"op":"&","c":[{"type":"completion","cm":' . $prefix->cmid . ',"e":1}],"showc":[true]}';
            $DB->set_field('course_modules', 'availability', $json, ['id' => $cm->cmid]);
            $many[$cm->cmid] = $json;
        }
        rebuild_course_cache($course->id, true);

        $summary = (new repointer())->snapshot_and_repoint($row);

        $new = (int) $row->newcmid;
        $get = static fn ($cmid) => $DB->get_field('course_modules', 'availability', ['id' => $cmid]);
        $mixedafter = json_decode($get($mixed->cmid));
        $this->assertEquals($new, $mixedafter->c[0]->cm);
        $this->assertSame($date, json_encode($mixedafter->c[1]));
        $this->assertSame('|', $mixedafter->op);
        $nestedafter = json_decode($get($nested->cmid));
        $this->assertEquals($new, $nestedafter->c[0]->c[0]->cm);
        $this->assertSame($nestedother, json_encode($nestedafter->c[0]->c[1]));
        $this->assertEquals($manual->id, $nestedafter->c[1]->id);
        $this->assertSame($gradejson, $get($gradeother->cmid));
        $this->assertSame($prefixjson, $get($prefix->cmid));
        foreach ($many as $cmid => $json) {
            $this->assertSame($json, $get($cmid));
        }
        $this->assertEqualsCanonicalizing([(int) $mixed->cmid, (int) $nested->cmid], $summary['availability']['cms']);
    }

    /**
     * Restore puts a section restriction back to its exact JSON.
     */
    public function test_restore_puts_section_restriction_back(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $orig, $row] = $this->setup_migration();
        $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 3], '*', MUST_EXIST);
        $other = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 2], '*', MUST_EXIST);
        $json = $this->completion_json($orig->id);
        $otherjson = '{"op":"&","c":[{"type":"date","d":">=","t":1700000000}],"showc":[true]}';
        $DB->set_field('course_sections', 'availability', $json, ['id' => $section->id]);
        $DB->set_field('course_sections', 'availability', $otherjson, ['id' => $other->id]);
        rebuild_course_cache($course->id, true);
        $repointer = new repointer();
        $repointer->snapshot_and_repoint($row);

        $result = $repointer->restore($row);

        $this->assertSame([], $result['conflicts']);
        $this->assertSame($json, $DB->get_field('course_sections', 'availability', ['id' => $section->id]));
        $this->assertSame($otherjson, $DB->get_field('course_sections', 'availability', ['id' => $other->id]));
    }

    /**
     * Restore does not overwrite a grade item edited by hand after the repointing.
     */
    public function test_restore_reports_conflict_for_edited_grade_item(): void {
        global $DB;
        $this->resetAfterTest();
        [, , $row, $oldgi, $newgi] = $this->setup_migration();
        $DB->update_record('grade_items', (object) ['id' => $oldgi, 'aggregationcoef' => 3]);
        $DB->update_record('grade_items', (object) ['id' => $newgi, 'hidden' => 0]);
        $repointer = new repointer();
        $repointer->snapshot_and_repoint($row);
        $DB->set_field('grade_items', 'hidden', 0, ['id' => $oldgi]);

        $result = $repointer->restore($row);

        $this->assertCount(1, $result['conflicts']);
        $this->assertSame('gradeitem', $result['conflicts'][0]['type']);
        $this->assertEquals($oldgi, $result['conflicts'][0]['id']);
        $this->assertEquals(0, $DB->get_field('grade_items', 'aggregationcoef', ['id' => $oldgi]));
        $this->assertEquals(0, $DB->get_field('grade_items', 'aggregationcoef', ['id' => $newgi]));
    }
}
