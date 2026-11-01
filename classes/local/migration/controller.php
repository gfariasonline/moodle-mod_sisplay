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

namespace mod_sisplay\local\migration;

use stdClass;

/**
 * The actions behind the buttons of the migration screen.
 *
 * Every action checks the session key and the capabilities. The result is a code the page turns into a message.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class controller {
    /** @var string Queue the migration of the selected activities. */
    public const ACTION_MIGRATE = 'migrate';

    /** @var string Undo the migration of one activity. */
    public const ACTION_UNDO = 'undo';

    /** @var string The migration was queued. */
    public const RESULT_QUEUED = 'queued';

    /** @var string The user did not confirm; nothing was written. */
    public const RESULT_NOT_CONFIRMED = 'notconfirmed';

    /** @var string No selected activity can be migrated; nothing was written. */
    public const RESULT_NOTHING_SELECTED = 'nothingselected';

    /** @var string[] Capabilities needed in the course to see the screen and to act. */
    public const CAPABILITIES = ['mod/sisplay:migrate', 'moodle/course:manageactivities'];

    /** @var stdClass The course. */
    private stdClass $course;

    /**
     * Creates the controller.
     *
     * @param stdClass $course The course the screen belongs to.
     */
    public function __construct(stdClass $course) {
        $this->course = $course;
    }

    /**
     * Runs an action.
     *
     * @param string $action One of the ACTION constants.
     * @param int[] $cmids The selected original course modules (migrate).
     * @param int $migrationid The ledger row (undo).
     * @param bool $confirmed Whether the user confirmed.
     * @return string A RESULT constant of this class, or of the {@see undoer}.
     */
    public function handle(string $action, array $cmids, int $migrationid, bool $confirmed): string {
        global $DB, $USER;

        require_sesskey();
        if ((int) $this->course->id === (int) SITEID) {
            throw new \invalid_parameter_exception('The site course has no migration');
        }
        require_all_capabilities(self::CAPABILITIES, \context_course::instance($this->course->id));

        if ($action === self::ACTION_MIGRATE) {
            if (!$confirmed) {
                return self::RESULT_NOT_CONFIRMED;
            }
            $allowed = [];
            foreach (detector::list_candidates((int) $this->course->id) as $candidate) {
                if (
                    $candidate->mapping->migratable
                    && !in_array($candidate->state, [ledger::DONE, ledger::RUNNING], true)
                ) {
                    $allowed[] = (int) $candidate->cm->id;
                }
            }
            $selected = array_values(array_intersect($allowed, array_map('intval', $cmids)));
            if (!$selected) {
                return self::RESULT_NOTHING_SELECTED;
            }
            engine::queue((int) $this->course->id, $selected, (int) $USER->id);

            return self::RESULT_QUEUED;
        }

        if ($action === self::ACTION_UNDO) {
            if (!$DB->record_exists('sisplay_migration', ['id' => $migrationid, 'courseid' => $this->course->id])) {
                throw new \invalid_parameter_exception('The migration does not belong to this course');
            }

            return (new undoer())->undo($migrationid, $confirmed);
        }

        throw new \invalid_parameter_exception('Unknown action');
    }

    /**
     * What the review before an undo shows, and what its button sends.
     *
     * The button confirms the loss of progress only when the review showed one; a loss that appears afterwards makes
     * the undoer ask again ({@see undoer::RESULT_NEEDS_CONFIRMATION}) instead of being confirmed blindly.
     *
     * @param int $migrationid The ledger row.
     * @return stdClass message (plain text, not escaped) and params (action, migrationid, confirmed 0 or 1).
     */
    public function undo_review(int $migrationid): stdClass {
        global $DB;

        if (!$DB->record_exists('sisplay_migration', ['id' => $migrationid, 'courseid' => $this->course->id])) {
            throw new \invalid_parameter_exception('The migration does not belong to this course');
        }
        $inspection = (new undoer())->inspect($migrationid);
        $message = $inspection->hasonlynewprogress
            ? get_string('migrateundoloss', 'mod_sisplay', $inspection->affectedusers)
            : get_string('migrateundoconfirm', 'mod_sisplay');

        return (object) [
            'message' => $message,
            'params' => [
                'action' => self::ACTION_UNDO,
                'migrationid' => $migrationid,
                'confirmed' => $inspection->hasonlynewprogress ? 1 : 0,
            ],
        ];
    }

    /**
     * The message shown after an action: the language string and the notification type.
     *
     * @param string $result A RESULT constant of this class or of the {@see undoer}.
     * @return array{0: string, 1: string} The string name (component mod_sisplay) and the notification type.
     */
    public static function notification_for(string $result): array {
        $success = \core\output\notification::NOTIFY_SUCCESS;
        $warning = \core\output\notification::NOTIFY_WARNING;
        $error = \core\output\notification::NOTIFY_ERROR;
        $info = \core\output\notification::NOTIFY_INFO;
        $map = [
            self::RESULT_QUEUED => ['migratequeued', $success],
            self::RESULT_NOT_CONFIRMED => ['migratenotconfirmed', $warning],
            self::RESULT_NOTHING_SELECTED => ['migratenothingselected', $warning],
            undoer::RESULT_UNDONE => ['migrateundone', $success],
            undoer::RESULT_NEEDS_CONFIRMATION => ['migratenotconfirmed', $warning],
            undoer::RESULT_FAILED => ['migrateundofailed', $error],
            undoer::RESULT_LOCKED => ['migrateundolocked', $warning],
            undoer::RESULT_NOT_UNDOABLE => ['migrateundonothing', $info],
            undoer::RESULT_PARTIAL => ['migrateundopartial', $warning],
        ];

        return $map[$result] ?? ['migrateunknownresult', $error];
    }
}
