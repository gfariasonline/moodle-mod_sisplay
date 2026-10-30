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

namespace mod_sisplay\completion;

use core_completion\activity_custom_completion;

/**
 * The custom completion rule of the SIS Play module.
 *
 * The activity is complete when the learner has watched at least the required percentage, or
 * when they had already completed the original activity before a migration. The rule only reads
 * the current state; it never revokes a completion that is already stored.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class custom_completion extends activity_custom_completion {

    /**
     * Fetches the completion state for the given custom rule.
     *
     * @param string $rule The rule name; only 'completionpercent' is defined.
     * @return int The completion state.
     */
    public function get_state(string $rule): int {
        global $DB;

        $this->validate_rule($rule);

        $row = $DB->get_record(
            'sisplay_progress',
            ['sisplayid' => $this->cm->instance, 'userid' => $this->userid],
            'percent, legacycompleted'
        );

        // A learner migrated from the original activity keeps the completion regardless of the percentage.
        if ($row && (int) $row->legacycompleted === 1) {
            return COMPLETION_COMPLETE;
        }

        $target = (int) ($this->cm->customdata['customcompletionrules'][$rule] ?? 0);
        if ($target <= 0 || !$row) {
            return COMPLETION_INCOMPLETE;
        }

        return (float) $row->percent >= $target ? COMPLETION_COMPLETE : COMPLETION_INCOMPLETE;
    }

    /**
     * The custom rules this module defines.
     *
     * @return array
     */
    public static function get_defined_custom_rules(): array {
        return ['completionpercent'];
    }

    /**
     * The human-readable descriptions of the custom rules.
     *
     * @return array
     */
    public function get_custom_rule_descriptions(): array {
        $percent = (int) ($this->cm->customdata['customcompletionrules']['completionpercent'] ?? 0);

        return ['completionpercent' => get_string('completiondetail:percent', 'mod_sisplay', $percent)];
    }

    /**
     * The display order of all completion rules, core and custom.
     *
     * @return array
     */
    public function get_sort_order(): array {
        return [
            'completionview',
            'completionpercent',
            'completionusegrade',
            'completionpassgrade',
        ];
    }
}
