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
 * Restore steps for the SIS Play module.
 *
 * @package    mod_sisplay
 * @category   backup
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Structure step to restore one SIS Play activity and, with user data, its progress rows.
 *
 * @package    mod_sisplay
 * @category   backup
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_sisplay_activity_structure_step extends restore_activity_structure_step {
    /**
     * Defines the restore structure.
     *
     * @return array The restore paths.
     */
    protected function define_structure() {
        $paths = [];
        $userinfo = $this->get_setting_value('userinfo');

        $paths[] = new restore_path_element('sisplay', '/activity/sisplay');
        if ($userinfo) {
            $paths[] = new restore_path_element('sisplay_progress', '/activity/sisplay/progresses/progress');
        }

        return $this->prepare_activity_structure($paths);
    }

    /**
     * Restores the activity record.
     *
     * @param array $data The decoded element data.
     * @return void
     */
    protected function process_sisplay($data) {
        global $DB;

        $data = (object) $data;
        $data->course = $this->get_courseid();
        $data->timecreated = $this->apply_date_offset($data->timecreated);
        $data->timemodified = $this->apply_date_offset($data->timemodified);

        $newitemid = $DB->insert_record('sisplay', $data);
        $this->apply_activity_instance($newitemid);
    }

    /**
     * Restores one progress row, mapping the learner to the target site.
     *
     * @param array $data The decoded element data.
     * @return void
     */
    protected function process_sisplay_progress($data) {
        global $DB;

        $data = (object) $data;
        $data->sisplayid = $this->get_new_parentid('sisplay');
        $newuserid = $this->get_mappingid('user', $data->userid);
        if (!$newuserid) {
            // The learner is not part of this restore: an empty userid would collide with the unique index.
            return;
        }
        $data->userid = $newuserid;
        $data->timecreated = $this->apply_date_offset($data->timecreated);
        $data->timemodified = $this->apply_date_offset($data->timemodified);

        $DB->insert_record('sisplay_progress', $data);
    }

    /**
     * Adds the related files once the structure has been restored.
     *
     * @return void
     */
    protected function after_execute() {
        $this->add_related_files('mod_sisplay', 'intro', null);
        $this->add_related_files('mod_sisplay', 'content', null);
    }
}
