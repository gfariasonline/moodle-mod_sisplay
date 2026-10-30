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

use context_module;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mod_sisplay\local\tracking\progress_service;

/**
 * Web service that returns the current learner's progress state of an activity.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_state extends external_api {

    /**
     * Describes the parameters of execute.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'The course module id'),
        ]);
    }

    /**
     * Returns the progress state of the current user for the activity.
     *
     * @param int $cmid The course module id.
     * @return array The state.
     */
    public static function execute(int $cmid): array {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), ['cmid' => $cmid]);

        [$course, $cm] = get_course_and_cm_from_cmid($params['cmid'], 'sisplay');
        $context = context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/sisplay:view', $context);

        $sisplay = $DB->get_record('sisplay', ['id' => $cm->instance], '*', MUST_EXIST);
        $state = progress_service::get_state($sisplay, (int) $USER->id);

        $intervals = [];
        if ($state) {
            $decoded = json_decode((string) $state->intervals, true);
            if (is_array($decoded)) {
                foreach ($decoded as $pair) {
                    if (is_array($pair) && count($pair) === 2) {
                        $intervals[] = ['start' => (int) $pair[0], 'end' => (int) $pair[1]];
                    }
                }
            }
        }

        return [
            'intervals' => $intervals,
            'percent' => $state ? (float) $state->percent : 0.0,
            'positionms' => $state ? (int) $state->lastpositionms : 0,
            'durationms' => (int) $sisplay->durationms,
            'durationstate' => (string) $sisplay->durationstate,
        ];
    }

    /**
     * Describes the return value of execute.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'intervals' => new external_multiple_structure(
                new external_single_structure([
                    'start' => new external_value(PARAM_INT, 'Interval start, in milliseconds'),
                    'end' => new external_value(PARAM_INT, 'Interval end, in milliseconds'),
                ]),
                'The merged watched intervals'
            ),
            'percent' => new external_value(PARAM_FLOAT, 'The watched percentage'),
            'positionms' => new external_value(PARAM_INT, 'The last playback position, in milliseconds'),
            'durationms' => new external_value(PARAM_INT, 'The video duration, in milliseconds'),
            'durationstate' => new external_value(PARAM_TEXT, 'The duration state: unknown, provisional or verified'),
        ]);
    }
}
