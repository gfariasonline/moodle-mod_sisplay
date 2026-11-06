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

namespace mod_sisplay\backup;

use advanced_testcase;
use backup;
use backup_controller;
use backup_setting;
use restore_controller;
use restore_dbops;
use stdClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/sisplay/lib.php');

/**
 * Backup and restore tests for the SIS Play module.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \backup_sisplay_activity_task
 * @covers     \restore_sisplay_activity_task
 */
final class backup_restore_test extends advanced_testcase {
    /**
     * Loads the backup and restore fixtures.
     *
     * @return void
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        parent::setUpBeforeClass();
    }

    /**
     * A roundtrip with user data restores the progress rows for the mapped learners.
     */
    public function test_backup_restore_roundtrip_with_user_data(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $activity = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'durationms' => 100000,
            'durationstate' => 'verified',
        ]);
        $this->insert_progress((int) $activity->id, (int) $student->id, '[[0,50000]]', 50.0);
        $DB->set_field('sisplay_progress', 'legacygrade', 75.0, ['sisplayid' => $activity->id]);

        $newcourseid = $this->backup_and_restore($course, true);

        $activity2 = $DB->get_record('sisplay', ['course' => $newcourseid]);
        $this->assertNotFalse($activity2);
        $this->assertEquals(100000, $activity2->durationms);
        $this->assertSame('verified', $activity2->durationstate);

        $progress2 = $DB->get_record('sisplay_progress', [
            'sisplayid' => $activity2->id,
            'userid' => $student->id,
        ]);
        $this->assertNotFalse($progress2);
        $this->assertSame('[[0,50000]]', $progress2->intervals);
        $this->assertEquals(50.0, (float) $progress2->percent);
        $this->assertEquals(75.0, (float) $progress2->legacygrade);
    }

    /**
     * A progress row without inherited grade comes back without one, not with 0.
     */
    public function test_backup_restore_keeps_null_legacygrade(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $activity = $this->getDataGenerator()->create_module('sisplay', ['course' => $course->id, 'durationms' => 100000]);
        $this->insert_progress((int) $activity->id, (int) $student->id, '[[0,50000]]', 50.0);
        $this->assertNull($DB->get_field('sisplay_progress', 'legacygrade', ['sisplayid' => $activity->id]));

        $newcourseid = $this->backup_and_restore($course, true);

        $activity2 = $DB->get_record('sisplay', ['course' => $newcourseid], '*', MUST_EXIST);
        $progress = $DB->get_record('sisplay_progress', ['sisplayid' => $activity2->id], '*', MUST_EXIST);
        $this->assertNull($progress->legacygrade);
        $this->assertEquals(50.0, (float) $progress->percent);
    }

    /**
     * A backup made before the inherited grade existed (no legacygrade element) restores the rows without one.
     */
    public function test_restore_of_backup_without_legacygrade_element(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $activity = $this->getDataGenerator()->create_module('sisplay', ['course' => $course->id, 'durationms' => 100000]);
        $this->insert_progress((int) $activity->id, (int) $student->id, '[[0,50000]]', 50.0);
        $DB->set_field('sisplay_progress', 'legacygrade', 75.0, ['sisplayid' => $activity->id]);

        $stripped = 0;
        $newcourseid = $this->backup_and_restore($course, true, function (string $backupid) use (&$stripped): void {
            global $CFG;
            foreach (glob($CFG->tempdir . '/backup/' . $backupid . '/activities/sisplay_*/sisplay.xml') as $file) {
                $xml = preg_replace('~\s*<legacygrade>[^<]*</legacygrade>~', '', file_get_contents($file), -1, $count);
                $stripped += $count;
                file_put_contents($file, $xml);
            }
        });

        $this->assertSame(1, $stripped);
        $activity2 = $DB->get_record('sisplay', ['course' => $newcourseid], '*', MUST_EXIST);
        $progress = $DB->get_record('sisplay_progress', ['sisplayid' => $activity2->id], '*', MUST_EXIST);
        $this->assertNull($progress->legacygrade);
        $this->assertSame('[[0,50000]]', $progress->intervals);
    }

    /**
     * Progress rows of learners that are not part of the restore are skipped, not inserted with an empty user.
     */
    public function test_restore_skips_progress_of_unmapped_users(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $students = [];
        for ($i = 0; $i < 3; $i++) {
            $students[] = $this->getDataGenerator()->create_and_enrol($course, 'student');
        }
        $activity = $this->getDataGenerator()->create_module('sisplay', ['course' => $course->id, 'durationms' => 100000]);
        foreach ($students as $student) {
            $this->insert_progress((int) $activity->id, (int) $student->id, '[[0,50000]]', 50.0);
        }

        $replaced = 0;
        $unmapped = [(int) $students[0]->id => 987654, (int) $students[1]->id => 987655];
        $newcourseid = $this->backup_and_restore($course, true, function (string $backupid) use (&$replaced, $unmapped): void {
            global $CFG;
            foreach (glob($CFG->tempdir . '/backup/' . $backupid . '/activities/sisplay_*/sisplay.xml') as $file) {
                $xml = file_get_contents($file);
                foreach ($unmapped as $old => $new) {
                    $xml = str_replace('<userid>' . $old . '</userid>', '<userid>' . $new . '</userid>', $xml, $count);
                    $replaced += $count;
                }
                file_put_contents($file, $xml);
            }
        });

        $this->assertSame(2, $replaced);
        $activity2 = $DB->get_record('sisplay', ['course' => $newcourseid], '*', MUST_EXIST);
        $rows = $DB->get_records('sisplay_progress', ['sisplayid' => $activity2->id]);
        $this->assertCount(1, $rows);
        $this->assertEquals($students[2]->id, reset($rows)->userid);
    }

    /**
     * A roundtrip without user data restores the activity but no progress rows.
     */
    public function test_backup_restore_without_user_data_has_no_progress(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $activity = $this->getDataGenerator()->create_module('sisplay', [
            'course' => $course->id,
            'durationms' => 100000,
            'durationstate' => 'verified',
        ]);
        $this->insert_progress((int) $activity->id, (int) $student->id, '[[0,50000]]', 50.0);

        $newcourseid = $this->backup_and_restore($course, false);

        $activity2 = $DB->get_record('sisplay', ['course' => $newcourseid]);
        $this->assertNotFalse($activity2);
        $this->assertEquals(0, $DB->count_records('sisplay_progress', ['sisplayid' => $activity2->id]));
    }

    /**
     * Inserts a progress row.
     *
     * @param int $sisplayid The activity id.
     * @param int $userid The learner.
     * @param string $intervals The intervals JSON.
     * @param float $percent The watched percentage.
     */
    private function insert_progress(int $sisplayid, int $userid, string $intervals, float $percent): void {
        global $DB;
        $now = time();
        $DB->insert_record('sisplay_progress', (object) [
            'sisplayid' => $sisplayid,
            'userid' => $userid,
            'intervals' => $intervals,
            'watchedms' => 50000,
            'percent' => $percent,
            'lastpositionms' => 50000,
            'lastbeat' => $now * 1000,
            'batchids' => '[]',
            'legacycompleted' => 0,
            'origin' => 'tracked',
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }

    /**
     * Backs a course up and restores it into a new course.
     *
     * @param stdClass $srccourse The course to back up.
     * @param bool $userdata Whether to include user data.
     * @param callable|null $alter Called with the backup id before the restore, to change the backup files.
     * @return int The id of the new course.
     */
    private function backup_and_restore(stdClass $srccourse, bool $userdata, ?callable $alter = null): int {
        global $USER, $CFG;

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');

        $CFG->backup_file_logger_level = backup::LOG_NONE;

        $bc = new backup_controller(
            backup::TYPE_1COURSE,
            $srccourse->id,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_IMPORT,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_status(backup_setting::NOT_LOCKED);
        $bc->get_plan()->get_setting('users')->set_value($userdata);
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();
        if ($alter) {
            $alter($backupid);
        }

        $newcourseid = restore_dbops::create_new_course(
            $srccourse->fullname,
            $srccourse->shortname . '_2',
            $srccourse->category
        );
        $rc = new restore_controller(
            $backupid,
            $newcourseid,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
            backup::TARGET_NEW_COURSE
        );
        $rc->get_plan()->get_setting('users')->set_status(backup_setting::NOT_LOCKED);
        $rc->get_plan()->get_setting('users')->set_value($userdata);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();

        return $newcourseid;
    }
}
