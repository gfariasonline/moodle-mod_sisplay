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
 * Backup steps for the SIS Play module.
 *
 * @package    mod_sisplay
 * @category   backup
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Defines the complete structure of one SIS Play activity for backup, with file and id annotations.
 *
 * @package    mod_sisplay
 * @category   backup
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_sisplay_activity_structure_step extends backup_activity_structure_step {
    /**
     * Defines the structure of the sisplay.xml file.
     *
     * @return backup_nested_element
     */
    protected function define_structure() {
        $userinfo = $this->get_setting_value('userinfo');

        $sisplay = new backup_nested_element('sisplay', ['id'], [
            'name', 'intro', 'introformat', 'sourcetype', 'sourceref', 'sourcehash',
            'durationms', 'durationstate', 'completionpercent', 'grade', 'blockseek',
            'playersize', 'showcontrols',
            'timecreated', 'timemodified',
        ]);

        $progresses = new backup_nested_element('progresses');
        $progress = new backup_nested_element('progress', ['id'], [
            'userid', 'intervals', 'watchedms', 'percent', 'lastpositionms',
            'lastbeat', 'batchids', 'legacycompleted', 'legacygrade', 'origin', 'timecreated', 'timemodified',
        ]);

        $sisplay->add_child($progresses);
        $progresses->add_child($progress);

        $sisplay->set_source_table('sisplay', ['id' => backup::VAR_ACTIVITYID]);
        if ($userinfo) {
            $progress->set_source_table('sisplay_progress', ['sisplayid' => backup::VAR_PARENTID]);
            $progress->annotate_ids('user', 'userid');
        }

        $sisplay->annotate_files('mod_sisplay', 'intro', null);
        $sisplay->annotate_files('mod_sisplay', 'content', null);

        return $this->prepare_activity_structure($sisplay);
    }
}
