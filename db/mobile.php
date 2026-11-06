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
 * Moodle App (mobile) support: the course module handler.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$addons = [
    'mod_sisplay' => [
        'handlers' => [
            'coursesisplay' => [
                'displaydata' => [
                    'icon' => $CFG->wwwroot . '/mod/sisplay/pix/monologo.svg',
                    'class' => '',
                ],
                'delegate' => 'CoreCourseModuleDelegate',
                'method' => 'mobile_course_view',
                'styles' => [
                    'url' => $CFG->wwwroot . '/mod/sisplay/mobile.css',
                    'version' => 2026110900,
                ],
            ],
        ],
        'lang' => [
            ['pluginname', 'mod_sisplay'],
            ['watchedmap', 'mod_sisplay'],
            ['mobileplayererror', 'mod_sisplay'],
            ['mobileembednote', 'mod_sisplay'],
        ],
    ],
];
