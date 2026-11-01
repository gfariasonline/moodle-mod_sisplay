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

use stdClass;
use xmldb_field;
use xmldb_table;

/**
 * Test helper that creates the tables of the original supervideo plugin, which is not installed.
 *
 * The tables only exist for the duration of a test: call {@see self::install()} from the test and
 * {@see self::uninstall()} from tearDown, before the parent tearDown, because the PHPUnit data reset
 * only knows the tables of the installed plugins. Tables and rows are created directly, so the
 * original plugin code is never needed. The columns mirror mod_supervideo's install.xml.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class supervideo_schema {
    /**
     * Creates the supervideo and supervideo_view tables and registers the supervideo module.
     */
    public static function install(): void {
        global $DB;

        $manager = $DB->get_manager();

        $table = new xmldb_table('supervideo');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('course', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('name', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('intro', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('introformat', XMLDB_TYPE_INTEGER, '4', null, null, null, null);
        $table->add_field('origem', XMLDB_TYPE_CHAR, '10', null, null, null, null);
        $table->add_field('videourl', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('playersize', XMLDB_TYPE_CHAR, '15', null, null, null, null);
        $table->add_field('showcontrols', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('autoplay', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('markers', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('grade_approval', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('completionpercent', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        if (!$manager->table_exists($table)) {
            $manager->create_table($table);
        }

        $table = new xmldb_table('supervideo_view');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('cm_id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('user_id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('currenttime', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('duration', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('percent', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('map', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        if (!$manager->table_exists($table)) {
            $manager->create_table($table);
        }

        if (!$DB->record_exists('modules', ['name' => 'supervideo'])) {
            $DB->insert_record('modules', (object) [
                'name' => 'supervideo',
                'cron' => 0,
                'lastcron' => 0,
                'search' => '',
                'visible' => 1,
            ]);
        }
    }

    /**
     * Drops the tables created by {@see self::install()}.
     */
    public static function uninstall(): void {
        global $DB;

        $manager = $DB->get_manager();
        foreach (['supervideo_view', 'supervideo'] as $name) {
            $table = new xmldb_table($name);
            if ($manager->table_exists($table)) {
                $manager->drop_table($table);
            }
        }
        $DB->delete_records('modules', ['name' => 'supervideo']);
    }

    /**
     * Drops a column of the supervideo table, to simulate an older version of the plugin.
     *
     * @param string $table The table name.
     * @param string $column The column name.
     */
    public static function drop_column(string $table, string $column): void {
        global $DB;

        $DB->get_manager()->drop_field(new xmldb_table($table), new xmldb_field($column));
    }

    /**
     * Creates a supervideo instance with its course module, placed at the end of a section.
     *
     * @param stdClass $course The course.
     * @param array $fields Values for the supervideo and course_modules columns (idnumber, visible,
     *                      groupmode, groupingid, completion, completionview, completionexpected, section).
     * @return stdClass The course module record, with the extra property instanceid.
     */
    public static function add_activity(stdClass $course, array $fields = []): stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');

        $cmfields = ['idnumber', 'visible', 'groupmode', 'groupingid', 'completion', 'completionview', 'completionexpected',
            'availability', 'completiongradeitemnumber', 'completionpassgrade'];
        $cmdata = array_intersect_key($fields, array_flip($cmfields));
        $sectionnum = $fields['section'] ?? 1;
        $instance = (object) array_merge([
            'course' => $course->id,
            'name' => 'Original video',
            'intro' => '<p>Original intro</p>',
            'introformat' => FORMAT_HTML,
            'origem' => 'youtube',
            'videourl' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'playersize' => '16x9',
            'showcontrols' => 1,
            'autoplay' => 0,
            'markers' => '',
            'grade_approval' => 0,
            'completionpercent' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ], array_diff_key($fields, array_flip($cmfields), ['section' => 0]));
        $instance->id = $DB->insert_record('supervideo', $instance);

        $cm = (object) array_merge([
            'course' => $course->id,
            'module' => $DB->get_field('modules', 'id', ['name' => 'supervideo'], MUST_EXIST),
            'instance' => $instance->id,
            'section' => 0,
            'visible' => 1,
        ], $cmdata);
        $cmid = add_course_module($cm);
        course_add_cm_to_section($course, $cmid, $sectionnum);
        $cmrecord = $DB->get_record('course_modules', ['id' => $cmid], '*', MUST_EXIST);
        $cmrecord->instanceid = $instance->id;
        rebuild_course_cache($course->id, true);

        return $cmrecord;
    }

    /**
     * Creates the grade item of a supervideo instance, without any grade.
     *
     * @param stdClass $cm The record returned by {@see self::add_activity()}.
     * @param string $idnumber The grade item idnumber.
     * @param array $fields Other grade_items columns (hidden, gradepass, grademax...).
     * @return int The grade item id.
     */
    public static function add_grade_item(stdClass $cm, string $idnumber, array $fields = []): int {
        global $DB;

        return $DB->insert_record('grade_items', (object) ($fields + [
            'courseid' => $cm->course,
            'categoryid' => \grade_category::fetch_course_category($cm->course)->id,
            'itemtype' => 'mod',
            'itemmodule' => 'supervideo',
            'iteminstance' => $cm->instanceid,
            'itemnumber' => 0,
            'itemname' => 'Original video',
            'idnumber' => $idnumber,
            'gradetype' => GRADE_TYPE_VALUE,
            'grademax' => 100,
            'grademin' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]));
    }

    /**
     * Stores a file of the supervideo uploaded video.
     *
     * @param stdClass $cm The record returned by {@see self::add_activity()}.
     * @param string $content The file content.
     * @param string $filename The file name.
     */
    public static function add_file(stdClass $cm, string $content = 'video-bytes', string $filename = 'video.mp4'): void {
        $context = \context_module::instance($cm->id);
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'mod_supervideo',
            'filearea' => 'content',
            'itemid' => $cm->instanceid,
            'filepath' => '/',
            'filename' => $filename,
        ], $content);
    }
}
