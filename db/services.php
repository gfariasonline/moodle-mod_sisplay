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

/**
 * SIS Play external functions and service definitions.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'mod_sisplay_save_progress' => [
        'classname' => 'mod_sisplay\external\save_progress',
        'description' => 'Record a batch of watched video segments for the current user.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/sisplay:view',
        'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'mod_sisplay_get_state' => [
        'classname' => 'mod_sisplay\external\get_state',
        'description' => 'Return the current user progress state of a SIS Play activity.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'mod/sisplay:view',
        'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'mod_sisplay_set_duration' => [
        'classname' => 'mod_sisplay\external\set_duration',
        'description' => 'Set the verified duration of a SIS Play activity from the teacher preview.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'moodle/course:manageactivities',
        'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'mod_sisplay_view_sisplay' => [
        'classname' => 'mod_sisplay\external\view_sisplay',
        'description' => 'Trigger the course module viewed event and update the completion status.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/sisplay:view',
        'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'mod_sisplay_get_report_summary' => [
        'classname' => 'mod_sisplay\external\get_report_summary',
        'description' => 'Return the summary figures of the viewing report of a SIS Play activity.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'mod/sisplay:viewreports',
    ],
    'mod_sisplay_get_report_learners' => [
        'classname' => 'mod_sisplay\external\get_report_learners',
        'description' => 'Return one page of the learners of the viewing report of a SIS Play activity.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'mod/sisplay:viewreports',
    ],
    'mod_sisplay_get_report_retention' => [
        'classname' => 'mod_sisplay\external\get_report_retention',
        'description' => 'Return the retention curve of the viewing report of a SIS Play activity.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'mod/sisplay:viewreports',
    ],
];
