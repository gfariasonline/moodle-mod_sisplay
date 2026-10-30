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

namespace mod_sisplay\report;

use cm_info;
use context_module;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/completionlib.php');
require_once($CFG->libdir . '/grouplib.php');

/**
 * Builds the data of the teacher viewing report.
 *
 * Access is gated by mod/sisplay:viewreports. In separate groups, a teacher without
 * access-all-groups only sees the learners of their own groups.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class data_provider {

    /** @var int A group id that matches nobody, used to hide everything. */
    private const NO_GROUPS = -1;

    /**
     * Returns one page of the report.
     *
     * @param cm_info $cm The activity course module.
     * @param int $groupid The selected group, or 0 for all the caller may see.
     * @param int $page The zero-based page number.
     * @param int $perpage The number of rows per page.
     * @return array{rows: array, total: int}
     */
    public static function get_page(cm_info $cm, int $groupid, int $page, int $perpage): array {
        $context = context_module::instance($cm->id);
        require_capability('mod/sisplay:viewreports', $context);

        $course = get_course($cm->course);
        $groupids = self::effective_groupids($cm, $course, $context, $groupid);

        $perpage = $perpage > 0 ? $perpage : 100;
        $page = max(0, $page);
        $orderby = 'u.lastname, u.firstname, u.id';
        $userfields = 'u.id, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, '
            . 'u.middlename, u.alternatename, u.imagealt';

        $total = count_enrolled_users($context, 'mod/sisplay:view', $groupids, true);
        $users = get_enrolled_users(
            $context,
            'mod/sisplay:view',
            $groupids,
            $userfields,
            $orderby,
            $page * $perpage,
            $perpage,
            true
        );

        return [
            'rows' => self::build_rows($cm, $users),
            'total' => (int) $total,
        ];
    }

    /**
     * Returns the intervals and duration needed to draw one learner's map.
     *
     * @param cm_info $cm The activity course module.
     * @param int $userid The learner.
     * @return array{intervals: array, durationms: int}|null Null when the activity does not exist.
     */
    public static function get_user_detail(cm_info $cm, int $userid): ?array {
        global $DB;

        $context = context_module::instance($cm->id);
        require_capability('mod/sisplay:viewreports', $context);

        $sisplay = $DB->get_record('sisplay', ['id' => $cm->instance]);
        if (!$sisplay) {
            return null;
        }

        $intervals = [];
        $progress = $DB->get_record('sisplay_progress', ['sisplayid' => $cm->instance, 'userid' => $userid]);
        if ($progress) {
            $decoded = json_decode((string) $progress->intervals, true);
            if (is_array($decoded)) {
                foreach ($decoded as $pair) {
                    if (is_array($pair) && count($pair) === 2) {
                        $intervals[] = ['start' => (int) $pair[0], 'end' => (int) $pair[1]];
                    }
                }
            }
        }

        return [
            'intervals' => $intervals,
            'durationms' => (int) $sisplay->durationms,
        ];
    }

    /**
     * Resolves the group ids the current user may see, honouring separate groups.
     *
     * @param cm_info $cm The activity course module.
     * @param \stdClass $course The course.
     * @param context_module $context The activity context.
     * @param int $groupid The requested group, or 0.
     * @return int|array 0 for all, an array of allowed group ids, or [self::NO_GROUPS] for none.
     */
    private static function effective_groupids(cm_info $cm, \stdClass $course, context_module $context, int $groupid) {
        global $USER;

        $groupmode = groups_get_activity_groupmode($cm, $course);
        $accessall = has_capability('moodle/site:accessallgroups', $context);

        if ($groupmode == SEPARATEGROUPS && !$accessall) {
            $mygroups = array_map('intval', array_keys(groups_get_all_groups($course->id, $USER->id, $cm->groupingid)));
            if ($groupid) {
                return in_array($groupid, $mygroups, true) ? [$groupid] : [self::NO_GROUPS];
            }
            return $mygroups ?: [self::NO_GROUPS];
        }

        return $groupid ? [$groupid] : 0;
    }

    /**
     * Adds the progress and completion columns to a page of enrolled users.
     *
     * @param cm_info $cm The activity course module.
     * @param array $users The enrolled user records, in display order.
     * @return array The report rows, in the same order.
     */
    private static function build_rows(cm_info $cm, array $users): array {
        global $DB;

        if (empty($users)) {
            return [];
        }

        $userids = array_map(static function ($user): int {
            return (int) $user->id;
        }, $users);
        [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);

        $progress = $DB->get_records_sql(
            "SELECT userid, percent, watchedms, lastpositionms, origin, lastbeat
               FROM {sisplay_progress}
              WHERE sisplayid = :sisplayid AND userid $insql",
            $inparams + ['sisplayid' => $cm->instance]
        );
        $completion = $DB->get_records_sql(
            "SELECT userid, completionstate
               FROM {course_modules_completion}
              WHERE coursemoduleid = :cmid AND userid $insql",
            $inparams + ['cmid' => $cm->id]
        );

        $rows = [];
        foreach ($users as $user) {
            $p = $progress[$user->id] ?? null;
            $c = $completion[$user->id] ?? null;
            $rows[] = [
                'userid' => (int) $user->id,
                'fullname' => fullname($user),
                'percent' => (float) ($p->percent ?? 0),
                'watchedms' => (int) ($p->watchedms ?? 0),
                'lastpositionms' => (int) ($p->lastpositionms ?? 0),
                'completed' => ((int) ($c->completionstate ?? 0) === COMPLETION_COMPLETE) ? 1 : 0,
                'origin' => (string) ($p->origin ?? ''),
                'lastbeat' => (int) ($p->lastbeat ?? 0),
            ];
        }

        return $rows;
    }
}
