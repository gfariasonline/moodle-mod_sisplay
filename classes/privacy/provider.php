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

namespace mod_sisplay\privacy;

use context;
use context_module;
use core_privacy\local\metadata\collection;
use mod_sisplay\local\migration\ledger;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use stdClass;

/**
 * Privacy API implementation for the SIS Play module.
 *
 * @package    mod_sisplay
 * @category   privacy
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /**
     * Describes the personal data stored or sent by this plugin.
     *
     * @param collection $collection The initialised collection to add items to.
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(
            'sisplay_progress',
            [
                'userid' => 'privacy:metadata:sisplay_progress:userid',
                'intervals' => 'privacy:metadata:sisplay_progress:intervals',
                'watchedms' => 'privacy:metadata:sisplay_progress:watchedms',
                'percent' => 'privacy:metadata:sisplay_progress:percent',
                'lastpositionms' => 'privacy:metadata:sisplay_progress:lastpositionms',
                'lastbeat' => 'privacy:metadata:sisplay_progress:lastbeat',
                'batchids' => 'privacy:metadata:sisplay_progress:batchids',
                'legacycompleted' => 'privacy:metadata:sisplay_progress:legacycompleted',
                'legacygrade' => 'privacy:metadata:sisplay_progress:legacygrade',
                'origin' => 'privacy:metadata:sisplay_progress:origin',
                'timecreated' => 'privacy:metadata:sisplay_progress:timecreated',
                'timemodified' => 'privacy:metadata:sisplay_progress:timemodified',
            ],
            'privacy:metadata:sisplay_progress'
        );

        $collection->add_database_table(
            'sisplay_migration',
            [
                'userid' => 'privacy:metadata:sisplay_migration:userid',
                'courseid' => 'privacy:metadata:sisplay_migration:courseid',
                'oldcmid' => 'privacy:metadata:sisplay_migration:oldcmid',
                'oldinstance' => 'privacy:metadata:sisplay_migration:oldinstance',
                'newcmid' => 'privacy:metadata:sisplay_migration:newcmid',
                'newinstance' => 'privacy:metadata:sisplay_migration:newinstance',
                'state' => 'privacy:metadata:sisplay_migration:state',
                'reason' => 'privacy:metadata:sisplay_migration:reason',
                'snapshot' => 'privacy:metadata:sisplay_migration:snapshot',
                'report' => 'privacy:metadata:sisplay_migration:report',
                'timecreated' => 'privacy:metadata:sisplay_migration:timecreated',
                'timemodified' => 'privacy:metadata:sisplay_migration:timemodified',
            ],
            'privacy:metadata:sisplay_migration'
        );

        $collection->add_external_location_link('youtube.com', [
            'ip' => 'privacy:metadata:external:ip',
            'referrer' => 'privacy:metadata:external:referrer',
            'videoid' => 'privacy:metadata:external:videoid',
        ], 'privacy:metadata:external:youtube');

        $collection->add_external_location_link('vimeo.com', [
            'ip' => 'privacy:metadata:external:ip',
            'referrer' => 'privacy:metadata:external:referrer',
            'videoid' => 'privacy:metadata:external:videoid',
        ], 'privacy:metadata:external:vimeo');

        $collection->add_external_location_link('thirdpartyvideohosts', [
            'ip' => 'privacy:metadata:external:ip',
            'referrer' => 'privacy:metadata:external:referrer',
        ], 'privacy:metadata:external:thirdparty');

        return $collection;
    }

    /**
     * Returns the contexts where the given user has progress.
     *
     * @param int $userid The user id.
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        $contextlist->add_from_sql(
            "SELECT ctx.id
               FROM {context} ctx
               JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :contextlevel
               JOIN {modules} m ON m.id = cm.module AND m.name = :modname
               JOIN {sisplay} s ON s.id = cm.instance
               JOIN {sisplay_progress} p ON p.sisplayid = s.id
              WHERE p.userid = :userid",
            [
                'contextlevel' => CONTEXT_MODULE,
                'modname' => 'sisplay',
                'userid' => $userid,
            ]
        );

        $contextlist->add_from_sql(
            "SELECT ctx.id
               FROM {context} ctx
               JOIN {sisplay_migration} mg ON mg.courseid = ctx.instanceid AND ctx.contextlevel = :courselevel
              WHERE mg.userid = :migrationuserid",
            ['courselevel' => CONTEXT_COURSE, 'migrationuserid' => $userid]
        );

        return $contextlist;
    }

    /**
     * Adds the users with progress in the given context to the userlist.
     *
     * @param userlist $userlist The userlist to fill.
     * @return void
     */
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if ($context instanceof \context_course) {
            $userlist->add_from_sql(
                'userid',
                'SELECT userid FROM {sisplay_migration} WHERE courseid = :courseid AND userid <> 0',
                ['courseid' => $context->instanceid]
            );
            return;
        }
        if (!$context instanceof context_module) {
            return;
        }

        $userlist->add_from_sql(
            'userid',
            "SELECT p.userid
               FROM {sisplay_progress} p
               JOIN {sisplay} s ON s.id = p.sisplayid
               JOIN {course_modules} cm ON cm.instance = s.id
               JOIN {modules} m ON m.id = cm.module AND m.name = :modname
              WHERE cm.id = :cmid",
            ['modname' => 'sisplay', 'cmid' => $context->instanceid]
        );
    }

    /**
     * Exports the progress of the user for the approved contexts.
     *
     * @param approved_contextlist $contextlist The approved contexts of one user.
     * @return void
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;

        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_course) {
                self::export_migrations($context, $userid);
                continue;
            }
            if (!$context instanceof context_module) {
                continue;
            }
            $progress = self::progress_for_context($context, $userid);
            if (!$progress) {
                continue;
            }

            $data = (object) [
                'percent' => (float) $progress->percent,
                'watchedms' => (int) $progress->watchedms,
                'lastpositionms' => (int) $progress->lastpositionms,
                'intervals' => $progress->intervals,
                'legacygrade' => $progress->legacygrade === null ? null : (float) $progress->legacygrade,
                'origin' => $progress->origin,
                'lastbeat' => $progress->lastbeat ? transform::datetime(intdiv((int) $progress->lastbeat, 1000)) : '',
                'batchids' => self::decode_list($progress->batchids),
                'legacycompleted' => transform::yesno((bool) $progress->legacycompleted),
                'timecreated' => transform::datetime((int) $progress->timecreated),
                'timemodified' => transform::datetime((int) $progress->timemodified),
            ];
            writer::with_context($context)->export_data([], $data);
        }
    }

    /**
     * Deletes the progress of every user in the given context.
     *
     * @param context $context The context.
     * @return void
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;

        if ($context instanceof \context_course) {
            $DB->set_field('sisplay_migration', 'userid', 0, ['courseid' => $context->instanceid]);
            return;
        }
        if (!$context instanceof context_module) {
            return;
        }
        $cm = get_coursemodule_from_id('sisplay', $context->instanceid);
        if ($cm) {
            $DB->delete_records('sisplay_progress', ['sisplayid' => $cm->instance]);
            self::scrub_report((int) $cm->id, null);
        }
    }

    /**
     * Deletes the progress of one user for the approved contexts.
     *
     * @param approved_contextlist $contextlist The approved contexts of one user.
     * @return void
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        global $DB;

        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_course) {
                $DB->set_field('sisplay_migration', 'userid', 0, ['courseid' => $context->instanceid, 'userid' => $userid]);
                continue;
            }
            if (!$context instanceof context_module) {
                continue;
            }
            $cm = get_coursemodule_from_id('sisplay', $context->instanceid);
            if ($cm) {
                $DB->delete_records('sisplay_progress', ['sisplayid' => $cm->instance, 'userid' => $userid]);
                self::scrub_report((int) $cm->id, [$userid]);
            }
        }
    }

    /**
     * Deletes the progress of several users in one context.
     *
     * @param approved_userlist $userlist The approved users of one context.
     * @return void
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;

        $context = $userlist->get_context();
        if ($context instanceof \context_course) {
            $courseusers = $userlist->get_userids();
            if (!empty($courseusers)) {
                [$insql, $params] = $DB->get_in_or_equal($courseusers, SQL_PARAMS_NAMED);
                $params['courseid'] = $context->instanceid;
                $DB->set_field_select('sisplay_migration', 'userid', 0, "courseid = :courseid AND userid $insql", $params);
            }
            return;
        }
        if (!$context instanceof context_module) {
            return;
        }
        $cm = get_coursemodule_from_id('sisplay', $context->instanceid);
        if (!$cm) {
            return;
        }
        $userids = $userlist->get_userids();
        if (empty($userids)) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params['sisplayid'] = $cm->instance;
        $DB->delete_records_select('sisplay_progress', "sisplayid = :sisplayid AND userid $insql", $params);
        self::scrub_report((int) $cm->id, array_map('intval', $userids));
    }

    /**
     * Removes learner entries from the report of the migrations that created a module.
     *
     * @param int $newcmid The course module created by the migration.
     * @param int[]|null $userids The learners to remove, or null for all of them.
     * @return void
     */
    private static function scrub_report(int $newcmid, ?array $userids): void {
        global $DB;

        foreach ($DB->get_records('sisplay_migration', ['newcmid' => $newcmid], '', 'id') as $record) {
            foreach (['review', 'failed'] as $section) {
                $entries = ledger::get_report((int) $record->id)[$section] ?? [];
                $kept = array_values(array_filter($entries, static function ($entry) use ($userids) {
                    return $userids !== null && !in_array((int) ($entry['userid'] ?? 0), $userids, true);
                }));
                if (count($kept) !== count($entries)) {
                    ledger::set_report((int) $record->id, $section, $kept);
                }
            }
        }
    }

    /**
     * Exports the migrations a user ran in a course context.
     *
     * @param \context_course $context The course context.
     * @param int $userid The user who ran the migrations.
     * @return void
     */
    private static function export_migrations(\context_course $context, int $userid): void {
        global $DB;

        $records = $DB->get_records('sisplay_migration', ['courseid' => $context->instanceid, 'userid' => $userid], 'id');
        if (!$records) {
            return;
        }
        $migrations = [];
        foreach ($records as $record) {
            $migrations[] = (object) [
                'oldcmid' => (int) $record->oldcmid,
                'oldinstance' => (int) $record->oldinstance,
                'newcmid' => (int) $record->newcmid,
                'newinstance' => (int) $record->newinstance,
                'state' => $record->state,
                'reason' => $record->reason,
                'snapshot' => self::decode_list($record->snapshot),
                'timecreated' => transform::datetime($record->timecreated),
                'timemodified' => transform::datetime($record->timemodified),
            ];
        }
        writer::with_context($context)->export_data(['sisplay_migration'], (object) ['migrations' => $migrations]);
    }

    /**
     * Decodes a JSON column for the export; an empty or unreadable value becomes an empty list.
     *
     * @param string|null $json The stored JSON.
     * @return array
     */
    private static function decode_list(?string $json): array {
        $decoded = json_decode((string) $json, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Returns the progress row of a user in a module context, if any.
     *
     * @param context_module $context The module context.
     * @param int $userid The user id.
     * @return stdClass|null
     */
    private static function progress_for_context(context_module $context, int $userid): ?stdClass {
        global $DB;

        $cm = get_coursemodule_from_id('sisplay', $context->instanceid);
        if (!$cm) {
            return null;
        }

        $progress = $DB->get_record('sisplay_progress', ['sisplayid' => $cm->instance, 'userid' => $userid]);

        return $progress ?: null;
    }
}
