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
 * Backup task for the SIS Play module.
 *
 * @package    mod_sisplay
 * @category   backup
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/sisplay/backup/moodle2/backup_sisplay_stepslib.php');

/**
 * Provides the steps to perform one complete backup of a SIS Play activity.
 *
 * @package    mod_sisplay
 * @category   backup
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_sisplay_activity_task extends backup_activity_task {

    /**
     * No specific settings for this activity.
     *
     * @return void
     */
    protected function define_my_settings() {
    }

    /**
     * Defines the single structure step that stores the instance data in sisplay.xml.
     *
     * @return void
     */
    protected function define_my_steps() {
        $this->add_step(new backup_sisplay_activity_structure_step('sisplay_structure', 'sisplay.xml'));
    }

    /**
     * Encodes URLs to the index.php and view.php scripts.
     *
     * @param string $content Some HTML text that may contain URLs to the activity scripts.
     * @return string The content with the URLs encoded.
     */
    public static function encode_content_links($content) {
        global $CFG;

        $base = preg_quote($CFG->wwwroot, '/');

        // Link to the list of SIS Plays.
        $search = "/(" . $base . "\/mod\/sisplay\/index.php\?id\=)([0-9]+)/";
        $content = preg_replace($search, '$@SISPLAYINDEX*$2@$', $content);

        // Link to a SIS Play view by module id.
        $search = "/(" . $base . "\/mod\/sisplay\/view.php\?id\=)([0-9]+)/";
        $content = preg_replace($search, '$@SISPLAYVIEWBYID*$2@$', $content);

        return $content;
    }
}
