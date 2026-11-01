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

use cm_info;
use context_module;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/grouplib.php');

/**
 * Shared access checks of the report web service functions.
 *
 * The functions only validate the request; the capability, group and enrolment rules of the data come from
 * mod_sisplay\report\data_provider, the same code the report page uses.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait report_access {
    /**
     * Validates the course module, the context, the capability and the group of a report request.
     *
     * @param int $cmid The course module id.
     * @param int $groupid The requested group, or 0.
     * @return cm_info The activity.
     * @throws \invalid_parameter_exception When the group does not belong to the course.
     */
    protected static function get_report_cm(int $cmid, int $groupid): cm_info {
        [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'sisplay');
        $context = context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/sisplay:viewreports', $context);

        if ($groupid) {
            $group = groups_get_group($groupid);
            if (!$group || (int) $group->courseid !== (int) $course->id) {
                throw new \invalid_parameter_exception('The group does not belong to the course');
            }
        }

        return $cm;
    }
}
