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
use core_external\external_single_structure;
use core_external\external_value;
use invalid_parameter_exception;
use mod_sisplay\local\duration;
use mod_sisplay\local\tracking\progress_service;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/sisplay/lib.php');

/**
 * Web service that sets the verified duration of an activity, from the teacher's preview.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class set_duration extends external_api {
    /** @var int The shortest accepted duration, in milliseconds. */
    private const MIN_DURATION_MS = 1;

    /** @var int The longest accepted duration, in milliseconds (24 hours). */
    private const MAX_DURATION_MS = 86400000;

    /**
     * Describes the parameters of execute.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'The course module id'),
            'durationms' => new external_value(PARAM_INT, 'The verified duration, in milliseconds'),
        ]);
    }

    /**
     * Stores the verified duration and recomputes every learner's percentage.
     *
     * @param int $cmid The course module id.
     * @param int $durationms The verified duration, in milliseconds.
     * @return array The stored duration and its state.
     */
    public static function execute(int $cmid, int $durationms): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'durationms' => $durationms,
        ]);

        [$course, $cm] = get_course_and_cm_from_cmid($params['cmid'], 'sisplay');
        $context = context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/sisplay:addinstance', $context);

        $durationms = (int) $params['durationms'];
        if ($durationms < self::MIN_DURATION_MS || $durationms > self::MAX_DURATION_MS) {
            throw new invalid_parameter_exception('Duration out of range.');
        }

        $sisplay = $DB->get_record('sisplay', ['id' => $cm->instance], '*', MUST_EXIST);
        $DB->update_record('sisplay', (object) [
            'id' => $sisplay->id,
            'durationms' => $durationms,
            'durationstate' => duration::VERIFIED,
            'timemodified' => time(),
        ]);

        $sisplay->durationms = $durationms;
        $sisplay->durationstate = duration::VERIFIED;
        progress_service::recompute_percent($sisplay);

        // Learners who watched while the duration was unknown may now meet the completion rule and have a grade.
        $userids = $DB->get_fieldset_select('sisplay_progress', 'userid', 'sisplayid = :id', ['id' => $sisplay->id]);
        foreach ($userids as $userid) {
            sisplay_update_completion_and_grade($sisplay, (int) $userid);
        }

        return [
            'durationms' => $durationms,
            'durationstate' => duration::VERIFIED,
        ];
    }

    /**
     * Describes the return value of execute.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'durationms' => new external_value(PARAM_INT, 'The stored duration, in milliseconds'),
            'durationstate' => new external_value(PARAM_TEXT, 'The duration state, now verified'),
        ]);
    }
}
