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

namespace mod_sisplay\task;

use mod_sisplay\local\migration\engine;
use mod_sisplay\local\migration\ledger;

/**
 * Ad hoc task that migrates the planned original activities of one course.
 *
 * The custom data holds the course id. The activities are processed one by one; the learners of each one
 * are migrated in their own delegated transaction.
 *
 * Rows that are planned, failed or running are processed. A row left running means that a process died: the
 * engine takes the lock of the row first, so a row that another live process is running is skipped.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class migrate_course extends \core\task\adhoc_task {
    /**
     * The name of the task.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('migratetask', 'mod_sisplay');
    }

    /**
     * Creates the engine; tests replace it.
     *
     * @return engine
     */
    protected function create_engine(): engine {
        return new engine();
    }

    /**
     * Migrates the planned activities of the course.
     */
    public function execute(): void {
        global $DB;

        $data = $this->get_custom_data();
        $courseid = (int) ($data->courseid ?? 0);
        if (!$courseid || !$DB->record_exists('course', ['id' => $courseid])) {
            mtrace('SIS Play migration: the course does not exist, nothing to do.');
            return;
        }
        \core_php_time_limit::raise();
        [$insql, $params] = $DB->get_in_or_equal([ledger::PLANNED, ledger::FAILED, ledger::RUNNING], SQL_PARAMS_NAMED);
        $rows = $DB->get_records_select(
            'sisplay_migration',
            "courseid = :courseid AND state $insql",
            $params + ['courseid' => $courseid],
            'id'
        );
        $engine = $this->create_engine();
        foreach ($rows as $row) {
            mtrace('SIS Play migration: course ' . $courseid . ', module ' . $row->oldcmid . '...');
            try {
                $engine->run_activity((int) $row->id);
            } catch (\Throwable $e) {
                // Written under the lock of the row, so a row that another process holds is left alone.
                $engine->record_unexpected_failure((int) $row->id, $e);
                continue;
            }
            mtrace('  state: ' . $DB->get_field('sisplay_migration', 'state', ['id' => $row->id]));
        }
    }
}
