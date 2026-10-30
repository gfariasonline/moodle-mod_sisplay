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
 * Restore task for the SIS Play module.
 *
 * @package    mod_sisplay
 * @category   backup
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/sisplay/backup/moodle2/restore_sisplay_stepslib.php');

/**
 * SIS Play restore task that provides all the settings and steps to restore one activity.
 *
 * @package    mod_sisplay
 * @category   backup
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_sisplay_activity_task extends restore_activity_task {

    /**
     * No particular settings for this activity.
     *
     * @return void
     */
    protected function define_my_settings() {
    }

    /**
     * Defines the single structure step.
     *
     * @return void
     */
    protected function define_my_steps() {
        $this->add_step(new restore_sisplay_activity_structure_step('sisplay_structure', 'sisplay.xml'));
    }

    /**
     * Defines the contents that must be processed by the link decoder.
     *
     * @return array
     */
    public static function define_decode_contents() {
        return [
            new restore_decode_content('sisplay', ['intro'], 'sisplay'),
        ];
    }

    /**
     * Defines the decoding rules for links belonging to the activity.
     *
     * @return array
     */
    public static function define_decode_rules() {
        return [
            new restore_decode_rule('SISPLAYVIEWBYID', '/mod/sisplay/view.php?id=$1', 'course_module'),
            new restore_decode_rule('SISPLAYINDEX', '/mod/sisplay/index.php?id=$1', 'course'),
        ];
    }

    /**
     * Defines the restore log rules applied when restoring activity logs.
     *
     * @return array
     */
    public static function define_restore_log_rules() {
        return [
            new restore_log_rule('sisplay', 'add', 'view.php?id={course_module}', '{sisplay}'),
            new restore_log_rule('sisplay', 'update', 'view.php?id={course_module}', '{sisplay}'),
            new restore_log_rule('sisplay', 'view', 'view.php?id={course_module}', '{sisplay}'),
        ];
    }

    /**
     * Defines the restore log rules applied when restoring course logs.
     *
     * @return array
     */
    public static function define_restore_log_rules_for_course() {
        return [
            new restore_log_rule('sisplay', 'view all', 'index.php?id={course}', null),
        ];
    }
}
