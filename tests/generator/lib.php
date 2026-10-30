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
 * Data generator for mod_sisplay.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Generator of SIS Play activities.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mod_sisplay_generator extends testing_module_generator {
    /**
     * Creates an activity.
     *
     * Accepts the usual module generator record plus: sourcetype, sourceref, sourcehash, durationms,
     * durationstate, completionpercent, grade and blockseek.
     *
     * @param stdClass|array|null $record Values overriding the defaults.
     * @param array|null $options Course module options.
     * @return stdClass The activity record.
     */
    public function create_instance($record = null, ?array $options = null) {
        $record = (object) (array) $record;

        $defaults = [
            'sourcetype' => 'youtube',
            'sourceref' => 'dQw4w9WgXcQ',
            'sourcehash' => '',
            'durationms' => 0,
            'durationstate' => \mod_sisplay\local\duration::UNKNOWN,
            'completionpercent' => 0,
            'grade' => 0,
            'blockseek' => 0,
        ];
        foreach ($defaults as $name => $value) {
            if (!isset($record->$name)) {
                $record->$name = $value;
            }
        }

        return parent::create_instance($record, (array) $options);
    }
}
