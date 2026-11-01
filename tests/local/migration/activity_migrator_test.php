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
 * Tests for the creation of the new activity from an original supervideo.
 *
 * No enrolled students and no grade items are created here: the migration of progress is tested elsewhere.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\local\migration\activity_migrator
 */
final class activity_migrator_test extends \advanced_testcase {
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
     * Creates the new activity of an original course module.
     *
     * @param \stdClass $course The course.
     * @param \stdClass $cm The original course module record.
     * @return array The new cm_info and the ledger row id.
     */
    private function migrate(\stdClass $course, \stdClass $cm): array {
        $candidate = null;
        foreach (detector::list_candidates($course->id) as $item) {
            if ($item->cm->id == $cm->id) {
                $candidate = $item;
            }
        }
        $row = ledger::plan($course->id, $cm->id);
        return [activity_migrator::create_activity($candidate, $row->id), $row->id];
    }

    /**
     * Name, intro, section, position and group settings are copied.
     */
    public function test_new_activity_copies_name_section_position_groupmode(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course(['numsections' => 3]);
        $grouping = $this->getDataGenerator()->create_grouping(['courseid' => $course->id]);
        $first = supervideo_schema::add_activity($course, ['section' => 2, 'name' => 'First']);
        $orig = supervideo_schema::add_activity($course, [
            'section' => 2,
            'name' => 'Lesson one',
            'intro' => '<p>Intro text</p>',
            'groupmode' => SEPARATEGROUPS,
            'groupingid' => $grouping->id,
            'playersize' => '4x3',
        ]);
        $last = supervideo_schema::add_activity($course, ['section' => 2, 'name' => 'Last']);

        [$new] = $this->migrate($course, $orig);

        $this->assertSame('sisplay', $new->modname);
        $this->assertSame('Lesson one', $new->name);
        $sisplay = $DB->get_record('sisplay', ['id' => $new->instance], '*', MUST_EXIST);
        $this->assertSame('<p>Intro text</p>', $sisplay->intro);
        $this->assertSame('youtube', $sisplay->sourcetype);
        $this->assertSame('dQw4w9WgXcQ', $sisplay->sourceref);
        $this->assertSame('4:3', $sisplay->playersize);
        $this->assertEquals(SEPARATEGROUPS, $new->groupmode);
        $this->assertEquals($grouping->id, $new->groupingid);
        $section = $DB->get_record('course_sections', ['id' => $new->section], '*', MUST_EXIST);
        $this->assertEquals(2, $section->section);
        $sequence = array_map('intval', explode(',', $section->sequence));
        $this->assertSame([(int) $first->id, (int) $orig->id, (int) $new->id, (int) $last->id], $sequence);
    }

    /**
     * The new activity is visible or hidden as the original was.
     */
    public function test_new_activity_starts_with_original_visibility(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course(['numsections' => 2]);
        $shown = supervideo_schema::add_activity($course, ['visible' => 1]);
        $hidden = supervideo_schema::add_activity($course, ['visible' => 0]);

        [$newshown] = $this->migrate($course, $shown);
        [$newhidden] = $this->migrate($course, $hidden);

        $this->assertEquals(1, $newshown->visible);
        $this->assertEquals(0, $newhidden->visible);
    }

    /**
     * The original is hidden and gives its idnumber to the new one, after a snapshot.
     */
    public function test_original_is_hidden_and_idnumber_moves(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course();
        $orig = supervideo_schema::add_activity($course, ['visible' => 1, 'idnumber' => 'VID-01']);
        $gradeitemid = supervideo_schema::add_grade_item($orig, 'VID-01');

        [$new, $rowid] = $this->migrate($course, $orig);

        $this->assertNull($DB->get_field('grade_items', 'idnumber', ['id' => $gradeitemid]));
        $snapshot = ledger::get_snapshot($rowid);
        $this->assertSame('VID-01', $snapshot['gradeitemidnumber']);
        $this->assertEquals($gradeitemid, $snapshot['gradeitemid']);

        $old = $DB->get_record('course_modules', ['id' => $orig->id], '*', MUST_EXIST);
        $this->assertEquals(0, $old->visible);
        $this->assertSame('', (string) $old->idnumber);
        $this->assertSame('VID-01', $new->idnumber);
        $this->assertEquals(1, $new->visible);
        $snapshot = ledger::get_snapshot($rowid);
        $this->assertEquals(1, $snapshot['visible']);
        $this->assertEquals(1, $snapshot['visibleold']);
        $this->assertSame('VID-01', $snapshot['idnumber']);
        $row = $DB->get_record('sisplay_migration', ['id' => $rowid], '*', MUST_EXIST);
        $this->assertEquals($new->id, $row->newcmid);
        $this->assertEquals($new->instance, $row->newinstance);
        $this->assertEquals($orig->instanceid, $row->oldinstance);
        // The data of the original activity is untouched.
        $this->assertTrue($DB->record_exists('supervideo', ['id' => $orig->instanceid]));
    }

    /**
     * The uploaded video is copied to the new activity and kept in the original.
     */
    public function test_uploaded_file_is_copied_and_original_kept(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course();
        $orig = supervideo_schema::add_activity($course, ['origem' => 'upload', 'videourl' => '']);
        supervideo_schema::add_file($orig, 'some-video-bytes', 'clip.mp4');

        [$new] = $this->migrate($course, $orig);

        $storage = get_file_storage();
        $files = $storage->get_area_files($new->context->id, 'mod_sisplay', 'content', 0, 'id', false);
        $this->assertCount(1, $files);
        $file = reset($files);
        $this->assertSame('clip.mp4', $file->get_filename());
        $this->assertSame('some-video-bytes', $file->get_content());
        $origcontext = \context_module::instance($orig->id);
        $kept = $storage->get_area_files($origcontext->id, 'mod_supervideo', 'content', $orig->instanceid, 'id', false);
        $this->assertCount(1, $kept);
        $this->assertSame(sha1('some-video-bytes'), $DB->get_field('sisplay', 'sourcehash', ['id' => $new->instance]));
        $this->assertSame('upload', $DB->get_field('sisplay', 'sourcetype', ['id' => $new->instance]));
    }

    /**
     * Running the creation again returns the same activity without creating another.
     */
    public function test_rerun_does_not_duplicate_cm(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course();
        $orig = supervideo_schema::add_activity($course, ['idnumber' => 'X1']);

        [$first, $rowid] = $this->migrate($course, $orig);
        [$second] = $this->migrate($course, $orig);

        $this->assertEquals($first->id, $second->id);
        $this->assertEquals(1, $DB->count_records('sisplay'));
        $moduleid = $DB->get_field('modules', 'id', ['name' => 'sisplay']);
        $this->assertEquals(1, $DB->count_records('course_modules', ['module' => $moduleid]));
        // The snapshot still holds the very first state, not the hidden original.
        $snapshot = ledger::get_snapshot($rowid);
        $this->assertEquals(1, $snapshot['visible']);
        $this->assertSame('X1', $snapshot['idnumber']);
    }

    /**
     * Tags and competency links of the original are copied.
     */
    public function test_tags_and_competencies_are_copied(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        set_config('enabled', 1, 'core_competency');
        $course = $this->getDataGenerator()->create_course();
        $orig = supervideo_schema::add_activity($course);
        $origcontext = \context_module::instance($orig->id);
        \core_tag_tag::set_item_tags('core', 'course_modules', $orig->id, $origcontext, ['alpha', 'beta']);
        $generator = $this->getDataGenerator()->get_plugin_generator('core_competency');
        $framework = $generator->create_framework();
        $competency = $generator->create_competency(['competencyframeworkid' => $framework->get('id')]);
        \core_competency\api::add_competency_to_course($course->id, $competency->get('id'));
        // The original is not a module the course cache knows, so the link is stored directly.
        (new \core_competency\course_module_competency(0, (object) [
            'cmid' => $orig->id,
            'competencyid' => $competency->get('id'),
            'sortorder' => 0,
            'ruleoutcome' => \core_competency\course_module_competency::OUTCOME_EVIDENCE,
        ]))->create();

        [$new] = $this->migrate($course, $orig);

        $tags = \core_tag_tag::get_item_tags_array('core', 'course_modules', $new->id);
        $this->assertEqualsCanonicalizing(['alpha', 'beta'], array_values($tags));
        $links = \core_competency\api::list_course_module_competencies($new->id);
        $this->assertCount(1, $links);
        $link = $links[0]['coursemodulecompetency'];
        $this->assertEquals($competency->get('id'), $link->get('competencyid'));
        $this->assertEquals(\core_competency\course_module_competency::OUTCOME_EVIDENCE, $link->get('ruleoutcome'));
    }

    /**
     * Completion settings and the expected date are copied.
     */
    public function test_completionexpected_is_copied(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $expected = time() + WEEKSECS;
        $orig = supervideo_schema::add_activity($course, [
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionview' => 1,
            'completionexpected' => $expected,
            'completionpercent' => 80,
        ]);

        [$new] = $this->migrate($course, $orig);

        $this->assertEquals(COMPLETION_TRACKING_AUTOMATIC, $new->completion);
        $this->assertEquals(1, $new->completionview);
        $this->assertEquals($expected, $new->completionexpected);
        $this->assertEquals(80, $DB->get_field('sisplay', 'completionpercent', ['id' => $new->instance]));
    }

    /**
     * A failure after the module is created leaves no orphan, and the rerun creates exactly one.
     */
    public function test_failure_after_creation_leaves_no_orphan_and_rerun_creates_one(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course();
        $orig = supervideo_schema::add_activity($course, ['idnumber' => 'FAIL-1']);
        $moduleid = $DB->get_field('modules', 'id', ['name' => 'sisplay']);
        $sequence = $DB->get_field('course_sections', 'sequence', ['id' => $orig->section]);

        activity_migrator::$aftercreatehook = function (int $cmid): void {
            throw new \RuntimeException('injected failure');
        };
        try {
            $this->migrate($course, $orig);
            $this->fail('The injected failure must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('injected failure', $e->getMessage());
        }
        $row = $DB->get_record('sisplay_migration', ['oldcmid' => $orig->id], '*', MUST_EXIST);
        $this->assertEquals(0, $row->newcmid);
        $this->assertEquals(0, $DB->count_records('course_modules', ['module' => $moduleid]));
        $this->assertEquals(0, $DB->count_records('sisplay'));
        $this->assertSame('FAIL-1', $DB->get_field('course_modules', 'idnumber', ['id' => $orig->id]));
        $this->assertSame($sequence, $DB->get_field('course_sections', 'sequence', ['id' => $orig->section]));
        $this->assertArrayNotHasKey('newavailability', ledger::get_snapshot($row->id));

        activity_migrator::$aftercreatehook = null;
        [$new, $rowid] = $this->migrate($course, $orig);
        [$again] = $this->migrate($course, $orig);

        $this->assertEquals($new->id, $again->id);
        $this->assertEquals(1, $DB->count_records('course_modules', ['module' => $moduleid]));
        $this->assertEquals(1, $DB->count_records('sisplay'));
        $this->assertEquals($new->id, $DB->get_field('sisplay_migration', 'newcmid', ['id' => $rowid]));
        $this->assertSame('FAIL-1', $new->idnumber);
        $this->assertSame('FAIL-1', ledger::get_snapshot($rowid)['idnumber']);
    }

    /**
     * The access restrictions of the original are copied identically to the new activity.
     */
    public function test_availability_restrictions_are_copied(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course();
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $json = json_encode([
            'op' => '&',
            'c' => [
                ['type' => 'date', 'd' => '>=', 't' => 1893456000],
                ['type' => 'group', 'id' => (int) $group->id],
            ],
            'showc' => [true, true],
        ]);
        $orig = supervideo_schema::add_activity($course, ['availability' => $json]);

        [$new, $rowid] = $this->migrate($course, $orig);

        $this->assertSame($json, $DB->get_field('course_modules', 'availability', ['id' => $new->id]));
        $this->assertSame($json, $new->availability);
        $this->assertSame($json, ledger::get_snapshot($rowid)['newavailability']);
        // The original keeps its own restrictions.
        $this->assertSame($json, $DB->get_field('course_modules', 'availability', ['id' => $orig->id]));
    }

    /**
     * Completion by grade and by passing grade is copied when the new activity is graded.
     */
    public function test_completion_by_grade_is_copied(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $orig = supervideo_schema::add_activity($course, [
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completiongradeitemnumber' => 0,
            'completionpassgrade' => 1,
            'grade_approval' => 1,
        ]);

        [$new] = $this->migrate($course, $orig);

        $record = $DB->get_record('course_modules', ['id' => $new->id], '*', MUST_EXIST);
        $this->assertNotNull($record->completiongradeitemnumber);
        $this->assertEquals(0, $record->completiongradeitemnumber);
        $this->assertEquals(1, $record->completionpassgrade);
    }

    /**
     * The new grade item exists as soon as the activity is created, takes over the idnumber of the original one
     * and its passing grade (scaled to the new maximum), and the passing grade rule of the completion is kept.
     */
    public function test_new_grade_item_is_created_with_idnumber_and_gradepass(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $orig = supervideo_schema::add_activity($course, [
            'idnumber' => 'VID-01',
            'grade_approval' => 1,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completiongradeitemnumber' => 0,
            'completionpassgrade' => 1,
        ]);
        $oldgi = supervideo_schema::add_grade_item($orig, 'GI-01', ['grademax' => 10, 'gradepass' => 6]);

        [$new, $rowid] = $this->migrate($course, $orig);

        $item = $DB->get_record('grade_items', [
            'courseid' => $course->id, 'itemtype' => 'mod', 'itemmodule' => 'sisplay',
            'iteminstance' => $new->instance, 'itemnumber' => 0,
        ]);
        $this->assertNotFalse($item, 'The new grade item must exist right after the creation');
        $this->assertSame('GI-01', $item->idnumber);
        $this->assertNull($DB->get_field('grade_items', 'idnumber', ['id' => $oldgi]));
        $this->assertEquals(100, $item->grademax);
        $this->assertEquals(60, $item->gradepass);
        $this->assertEquals(1, $DB->get_field('course_modules', 'completionpassgrade', ['id' => $new->id]));
        $this->assertSame('GI-01', ledger::get_snapshot($rowid)['gradeitemidnumber']);

        // A rerun keeps one item and the same values.
        $this->migrate($course, $orig);
        $this->assertSame(1, $DB->count_records('grade_items', ['itemmodule' => 'sisplay', 'iteminstance' => $new->instance]));
        $this->assertSame('GI-01', $DB->get_field('grade_items', 'idnumber', ['id' => $item->id]));
    }

    /**
     * The visibility of the new grade item is the one the original item had before the original was hidden.
     */
    public function test_new_grade_item_keeps_visibility_from_before_the_hiding(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course(['numsections' => 2]);
        $shown = supervideo_schema::add_activity($course, ['grade_approval' => 1]);
        $shownitem = supervideo_schema::add_grade_item($shown, 'A');
        $hidden = supervideo_schema::add_activity($course, ['grade_approval' => 1, 'visible' => 0]);
        supervideo_schema::add_grade_item($hidden, 'B', ['hidden' => 1]);

        [, $rowid] = $this->migrate($course, $shown);
        $this->migrate($course, $hidden);

        // Hiding the original hid its grade item; the snapshot keeps what it was before.
        $this->assertNotEquals(0, $DB->get_field('grade_items', 'hidden', ['id' => $shownitem]));
        $this->assertSame(0, ledger::get_snapshot($rowid)['gradeitemhidden']);
        $this->assertEquals(0, $DB->get_field('grade_items', 'hidden', ['idnumber' => 'A', 'itemmodule' => 'sisplay']));
        $this->assertNotEquals(0, $DB->get_field('grade_items', 'hidden', ['idnumber' => 'B', 'itemmodule' => 'sisplay']));
    }

    /**
     * A copy that stopped halfway is completed by the next run, without duplicates.
     */
    public function test_partial_file_copy_is_completed_per_file(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course();
        $orig = supervideo_schema::add_activity($course, ['origem' => 'upload', 'videourl' => '']);
        supervideo_schema::add_file($orig, 'first-bytes', 'a.mp4');
        supervideo_schema::add_file($orig, 'second-bytes', 'b.mp4');
        $origcontext = \context_module::instance($orig->id);
        $storage = get_file_storage();

        // Simulates a previous run that copied only a.mp4 before stopping.
        activity_migrator::$aftercreatehook = function (int $cmid) use ($storage): void {
            $storage->create_file_from_string([
                'contextid' => \context_module::instance($cmid)->id,
                'component' => 'mod_sisplay',
                'filearea' => 'content',
                'itemid' => 0,
                'filepath' => '/',
                'filename' => 'a.mp4',
            ], 'first-bytes');
        };
        [$new] = $this->migrate($course, $orig);
        activity_migrator::$aftercreatehook = null;

        $names = function (int $contextid, string $component, int $itemid) use ($storage): array {
            $files = $storage->get_area_files($contextid, $component, 'content', $itemid, 'filename', false);
            return array_values(array_map(fn($file) => $file->get_filename(), $files));
        };
        $this->assertSame(['a.mp4', 'b.mp4'], $names($new->context->id, 'mod_sisplay', 0));
        $this->assertSame(['a.mp4', 'b.mp4'], $names($origcontext->id, 'mod_supervideo', $orig->instanceid));

        $this->migrate($course, $orig);
        $this->assertSame(['a.mp4', 'b.mp4'], $names($new->context->id, 'mod_sisplay', 0));
    }

    /**
     * The newavailability snapshot key is written on a rerun of an already created module.
     */
    public function test_newavailability_snapshot_is_written_on_rerun(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course();
        $orig = supervideo_schema::add_activity($course);

        [, $rowid] = $this->migrate($course, $orig);
        // Simulates a crash after the creation was committed but before the key was stored.
        $snapshot = ledger::get_snapshot($rowid);
        unset($snapshot['newavailability']);
        $DB->set_field('sisplay_migration', 'snapshot', json_encode($snapshot), ['id' => $rowid]);
        $this->assertArrayNotHasKey('newavailability', ledger::get_snapshot($rowid));

        $this->migrate($course, $orig);

        $this->assertArrayHasKey('newavailability', ledger::get_snapshot($rowid));
    }
}
