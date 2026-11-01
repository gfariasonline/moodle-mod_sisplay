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
use core_external\external_single_structure;
use core_external\external_value;
use mod_sisplay\report\aggregator;

/**
 * Web service that returns the summary figures of the viewing report.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_report_summary extends external_api {
    use report_access;

    /**
     * Describes the parameters of execute.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'The course module id'),
            'groupid' => new external_value(PARAM_INT, 'The group id, or 0 for all the caller may see', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * Returns the summary figures.
     *
     * @param int $cmid The course module id.
     * @param int $groupid The group id, or 0.
     * @return array
     */
    public static function execute(int $cmid, int $groupid = 0): array {
        $params = self::validate_parameters(self::execute_parameters(), ['cmid' => $cmid, 'groupid' => $groupid]);
        $cm = self::get_report_cm($params['cmid'], $params['groupid']);

        return aggregator::summary($cm, $params['groupid']);
    }

    /**
     * Describes the return value of execute.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'enrolled' => new external_value(PARAM_INT, 'Learners who can view the activity'),
            'opened' => new external_value(PARAM_INT, 'Learners with some progress'),
            'completionenabled' => new external_value(PARAM_BOOL, 'Whether the activity has completion tracking'),
            'completed' => new external_value(PARAM_INT, 'Learners who completed it', VALUE_OPTIONAL, null, NULL_ALLOWED),
            'completedpercent' => new external_value(
                PARAM_FLOAT,
                'Percentage of the learners who completed it',
                VALUE_OPTIONAL,
                null,
                NULL_ALLOWED
            ),
            'averagepercent' => new external_value(PARAM_FLOAT, 'Average watched percentage over all the learners'),
            'watchedms' => new external_value(PARAM_INT, 'Total watched time, in milliseconds'),
        ]);
    }
}
