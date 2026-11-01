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

/**
 * Detects the original supervideo activities of a course that can be migrated.
 *
 * Only reads: the supervideo tables and files are never changed.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class detector {
    /** @var string[][] The tables and columns of the original plugin that the migration reads. */
    private const REQUIRED = [
        'supervideo' => ['origem', 'videourl'],
        'supervideo_view' => ['cm_id', 'user_id', 'map', 'duration', 'currenttime', 'percent'],
    ];

    /**
     * Whether the original plugin is installed in a version the migration understands.
     *
     * The check is on the tables and columns, not on the plugin version, so that any version
     * with the columns the migration reads is accepted.
     *
     * @param \database_manager|null $manager The manager to ask; the site one by default.
     * @return bool
     */
    public static function is_available(?\database_manager $manager = null): bool {
        global $DB;

        $manager = $manager ?? $DB->get_manager();
        foreach (self::REQUIRED as $table => $columns) {
            if (!$manager->table_exists($table)) {
                return false;
            }
            foreach ($columns as $column) {
                if (!$manager->field_exists($table, $column)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether the course has at least one original activity (the tables must exist).
     *
     * @param int $courseid The course id.
     * @return bool
     */
    public static function course_has_activities(int $courseid): bool {
        global $DB;

        if (!self::is_available()) {
            return false;
        }

        return $DB->record_exists_sql(
            "SELECT 1
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module AND m.name = :modname
              WHERE cm.course = :courseid AND cm.deletioninprogress = 0",
            ['modname' => 'supervideo', 'courseid' => $courseid]
        );
    }

    /**
     * Lists the original activities of a course with their mapping and migration state.
     *
     * @param int $courseid The course id.
     * @return stdClass[] Each with cm (the course_modules record), supervideo (the instance),
     *                    mapping (the source_mapper result) and state (the ledger state, "planned" when none).
     */
    public static function list_candidates(int $courseid): array {
        global $DB;

        if (!self::is_available()) {
            return [];
        }

        $sql = "SELECT cm.id AS cmid, sv.id AS svid
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {supervideo} sv ON sv.id = cm.instance
                 WHERE cm.course = :courseid AND cm.deletioninprogress = 0
              ORDER BY cm.id";
        $rows = $DB->get_records_sql($sql, ['modname' => 'supervideo', 'courseid' => $courseid]);
        $states = $DB->get_records_menu('sisplay_migration', ['courseid' => $courseid], '', 'oldcmid, state');

        $candidates = [];
        foreach ($rows as $row) {
            $cm = $DB->get_record('course_modules', ['id' => $row->cmid], '*', MUST_EXIST);
            $supervideo = $DB->get_record('supervideo', ['id' => $row->svid], '*', MUST_EXIST);
            $candidates[] = (object) [
                'cm' => $cm,
                'supervideo' => $supervideo,
                'mapping' => source_mapper::map($supervideo, self::has_file($cm, $supervideo)),
                'state' => $states[$cm->id] ?? ledger::PLANNED,
            ];
        }

        return $candidates;
    }

    /**
     * Whether the uploaded video of an original activity exists in the file storage.
     *
     * @param stdClass $cm The original course module.
     * @param stdClass $supervideo The original instance.
     * @return bool
     */
    public static function has_file(stdClass $cm, stdClass $supervideo): bool {
        if (strtolower((string) $supervideo->origem) !== 'upload') {
            return false;
        }
        $context = \context_module::instance($cm->id, IGNORE_MISSING);
        if (!$context) {
            return false;
        }
        $files = get_file_storage()->get_area_files($context->id, 'mod_supervideo', 'content', $supervideo->id, 'id', false);

        return !empty($files);
    }
}
