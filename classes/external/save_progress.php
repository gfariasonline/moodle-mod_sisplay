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
use invalid_parameter_exception;
use mod_sisplay\local\tracking\progress_service;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/sisplay/lib.php');

/**
 * Web service that records a batch of watched segments for the current learner.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class save_progress extends external_api {

    /** @var int The longest accepted batch id. */
    private const MAX_BATCHID_LENGTH = 36;

    /**
     * Describes the parameters of execute.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'The course module id'),
            'batchid' => new external_value(PARAM_ALPHANUMEXT, 'A client-chosen batch id, for idempotency'),
            'segments' => new external_multiple_structure(
                new external_single_structure([
                    'start' => new external_value(PARAM_INT, 'Segment start, in milliseconds'),
                    'end' => new external_value(PARAM_INT, 'Segment end, in milliseconds'),
                ]),
                'The watched segments of this batch'
            ),
            'positionms' => new external_value(PARAM_INT, 'The current playback position, in milliseconds'),
        ]);
    }

    /**
     * Records the batch for the current user and refreshes completion and grade.
     *
     * @param int $cmid The course module id.
     * @param string $batchid The client batch id.
     * @param array $segments The watched segments.
     * @param int $positionms The current playback position.
     * @return array The outcome.
     */
    public static function execute(int $cmid, string $batchid, array $segments, int $positionms): array {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'batchid' => $batchid,
            'segments' => $segments,
            'positionms' => $positionms,
        ]);

        if (strlen($params['batchid']) > self::MAX_BATCHID_LENGTH) {
            throw new invalid_parameter_exception('The batch id is longer than ' . self::MAX_BATCHID_LENGTH . ' characters.');
        }

        [$course, $cm] = get_course_and_cm_from_cmid($params['cmid'], 'sisplay');
        $context = context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/sisplay:view', $context);

        $sisplay = $DB->get_record('sisplay', ['id' => $cm->instance], '*', MUST_EXIST);

        $result = progress_service::record_batch(
            $sisplay,
            (int) $USER->id,
            $params['batchid'],
            $params['segments'],
            (int) $params['positionms']
        );
        $completed = sisplay_update_completion_and_grade($sisplay, (int) $USER->id);

        return [
            'percent' => $result->percent,
            'accepted' => $result->accepted,
            'completed' => $completed,
            'positionms' => $result->positionms,
        ];
    }

    /**
     * Describes the return value of execute.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'percent' => new external_value(PARAM_FLOAT, 'The watched percentage after this batch'),
            'accepted' => new external_value(PARAM_BOOL, 'Whether the batch was accepted; false for a repeated batch id'),
            'completed' => new external_value(PARAM_BOOL, 'Whether the activity is now complete for the learner'),
            'positionms' => new external_value(PARAM_INT, 'The playback position, clamped to the duration'),
        ]);
    }
}
