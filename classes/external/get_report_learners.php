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

namespace mod_sisplay\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mod_sisplay\report\data_provider;

/**
 * Web service that returns one page of the learners of the viewing report.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_report_learners extends external_api {
    use report_access;

    /** @var int The most learners one call returns. */
    public const MAX_PER_PAGE = 100;

    /**
     * Describes the parameters of execute.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'The course module id'),
            'groupid' => new external_value(PARAM_INT, 'The group id, or 0 for all the caller may see', VALUE_DEFAULT, 0),
            'status' => new external_value(
                PARAM_ALPHA,
                'Filter: all, notstarted, inprogress or completed (only with completion tracking)',
                VALUE_DEFAULT,
                'all'
            ),
            'page' => new external_value(PARAM_INT, 'The zero-based page', VALUE_DEFAULT, 0),
            'perpage' => new external_value(PARAM_INT, 'Learners per page, 1 to 100', VALUE_DEFAULT, 20),
        ]);
    }

    /**
     * Returns one page of learners.
     *
     * @param int $cmid The course module id.
     * @param int $groupid The group id, or 0.
     * @param string $status The status filter.
     * @param int $page The zero-based page.
     * @param int $perpage Learners per page.
     * @return array
     */
    public static function execute(int $cmid, int $groupid = 0, string $status = 'all', int $page = 0, int $perpage = 20): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'groupid' => $groupid,
            'status' => $status,
            'page' => $page,
            'perpage' => $perpage,
        ]);
        $cm = self::get_report_cm($params['cmid'], $params['groupid']);

        $page = max(0, $params['page']);
        $perpage = max(1, min(self::MAX_PER_PAGE, $params['perpage']));
        $completionenabled = data_provider::completion_enabled($cm);
        $data = data_provider::get_page($cm, $params['groupid'], $page, $perpage, $params['status']);

        $learners = [];
        foreach ($data['rows'] as $row) {
            $learner = [
                'userid' => $row['userid'],
                'fullname' => $row['fullname'],
                'percent' => $row['percent'],
                'watchedms' => $row['watchedms'],
                'lastpositionms' => $row['lastpositionms'],
                'origin' => $row['origin'],
                'lastbeat' => intdiv($row['lastbeat'], 1000),
                'status' => $row['status'],
            ];
            if ($completionenabled) {
                $learner['completed'] = $row['completed'];
            }
            $learners[] = $learner;
        }

        return [
            'learners' => $learners,
            'total' => $data['total'],
            'page' => $page,
            'perpage' => $perpage,
            'completionenabled' => $completionenabled,
        ];
    }

    /**
     * Describes the return value of execute.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'learners' => new external_multiple_structure(
                new external_single_structure([
                    'userid' => new external_value(PARAM_INT, 'The learner id'),
                    'fullname' => new external_value(PARAM_TEXT, 'The learner full name'),
                    'percent' => new external_value(PARAM_FLOAT, 'The watched percentage'),
                    'watchedms' => new external_value(PARAM_INT, 'The watched time, in milliseconds'),
                    'lastpositionms' => new external_value(PARAM_INT, 'The last playback position, in milliseconds'),
                    'completed' => new external_value(
                        PARAM_INT,
                        '1 when the learner completed the activity; absent without completion tracking',
                        VALUE_OPTIONAL
                    ),
                    'origin' => new external_value(PARAM_ALPHA, 'tracked, migrated or empty when there is no progress'),
                    'lastbeat' => new external_value(PARAM_INT, 'The time of the last progress report, in seconds; 0 if none'),
                    'status' => new external_value(PARAM_ALPHA, 'notstarted, inprogress or completed'),
                ]),
                'The learners of the page'
            ),
            'total' => new external_value(PARAM_INT, 'The learners that match the filters'),
            'page' => new external_value(PARAM_INT, 'The page returned'),
            'perpage' => new external_value(PARAM_INT, 'The page size used'),
            'completionenabled' => new external_value(PARAM_BOOL, 'Whether the activity has completion tracking'),
        ]);
    }
}
