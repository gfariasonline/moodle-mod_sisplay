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
 * Library of interface functions and constants for the SIS Play module.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Indicates which Moodle features the module supports.
 *
 * @param string $feature FEATURE_xx constant for the requested feature.
 * @return bool|string|null True or the feature value if supported, null if unknown.
 */
function sisplay_supports(string $feature) {
    switch ($feature) {
        case FEATURE_MOD_INTRO:
        case FEATURE_SHOW_DESCRIPTION:
        case FEATURE_COMPLETION_HAS_RULES:
        case FEATURE_COMPLETION_TRACKS_VIEWS:
        case FEATURE_GRADE_HAS_GRADE:
        case FEATURE_BACKUP_MOODLE2:
        case FEATURE_GROUPS:
        case FEATURE_GROUPINGS:
            return true;
        case FEATURE_MOD_PURPOSE:
            return MOD_PURPOSE_CONTENT;
        default:
            return null;
    }
}

/**
 * Fills the columns that the form does not always submit with their defaults.
 *
 * Only used when creating an activity: on update the stored values (notably the duration) must survive.
 *
 * @param stdClass $data Activity data coming from the form or from a generator.
 */
function sisplay_apply_defaults(stdClass $data): void {
    $defaults = [
        'sourcetype' => 'youtube',
        'sourcehash' => '',
        'durationms' => 0,
        'durationstate' => \mod_sisplay\local\duration::UNKNOWN,
        'completionpercent' => 0,
        'grade' => 0,
        'blockseek' => 0,
        'playersize' => '16:9',
        'showcontrols' => 1,
    ];
    foreach ($defaults as $name => $value) {
        if (!isset($data->$name) || $data->$name === '') {
            $data->$name = $value;
        }
    }
    if (!isset($data->sourceref)) {
        $data->sourceref = '';
    }
    sisplay_normalise_source($data);
}

/**
 * Normalises the source of an activity before it is stored.
 *
 * Uploaded-file activities keep their video in the content file area and have no reference.
 * For the other types the stored reference is the one the parser returns (the video id for
 * YouTube and Vimeo, the https URL for links and embeds) and the Vimeo unlisted hash goes to
 * sourcehash, so that the same video keeps matching the same progress no matter how the
 * teacher wrote the address. Input the parser rejects is stored unchanged; rejecting it is
 * the job of the form validation.
 *
 * @param stdClass $data Activity data.
 */
function sisplay_normalise_source(stdClass $data): void {
    if (!isset($data->sourcetype)) {
        return;
    }
    if ($data->sourcetype === 'upload') {
        $data->sourceref = '';
        $data->sourcehash = '';
        return;
    }
    if (!isset($data->sourceref) || $data->sourceref === '') {
        return;
    }
    $source = \mod_sisplay\local\source\parser::parse($data->sourcetype, $data->sourceref);
    if ($source !== null) {
        $data->sourceref = $source->reference;
        $data->sourcehash = $source->hash;
    }
}

/**
 * Saves the video file of an activity whose source type is an uploaded file.
 *
 * @param stdClass $data Activity data, with coursemodule and the files draft item id.
 */
function sisplay_save_content_files(stdClass $data): void {
    if ($data->sourcetype !== 'upload' || empty($data->coursemodule) || !isset($data->files)) {
        return;
    }
    $context = context_module::instance($data->coursemodule);
    file_save_draft_area_files(
        $data->files,
        $context->id,
        'mod_sisplay',
        'content',
        0,
        ['subdirs' => 0, 'maxfiles' => 1]
    );
}

/**
 * Stores the content hash of the uploaded video file in sourcehash.
 *
 * The hash identifies the actual file, so that replacing the video of an activity can be
 * detected even though its sourceref stays empty.
 *
 * @param stdClass $data Activity data, with id and coursemodule.
 */
function sisplay_sync_source_hash(stdClass $data): void {
    global $DB;

    if (($data->sourcetype ?? '') !== 'upload' || empty($data->coursemodule) || empty($data->id)) {
        return;
    }

    $context = context_module::instance($data->coursemodule);
    $files = get_file_storage()->get_area_files($context->id, 'mod_sisplay', 'content', 0, 'id', false);
    $hash = $files ? reset($files)->get_contenthash() : '';

    $data->sourcehash = $hash;
    $DB->set_field('sisplay', 'sourcehash', $hash, ['id' => $data->id]);
}

/**
 * Whether the video of an activity changed between two saved versions.
 *
 * @param stdClass $old The stored record before the update.
 * @param stdClass $new The normalised data being saved.
 * @return bool
 */
function sisplay_source_changed(stdClass $old, stdClass $new): bool {
    return ($old->sourcetype ?? '') !== ($new->sourcetype ?? '')
        || (string) ($old->sourceref ?? '') !== (string) ($new->sourceref ?? '')
        || (string) ($old->sourcehash ?? '') !== (string) ($new->sourcehash ?? '');
}

/**
 * Builds the options passed to the browser client (mod_sisplay/app) for an activity.
 *
 * @param stdClass $sisplay The activity record.
 * @param \mod_sisplay\local\source\source $source The validated source.
 * @param context_module $context The activity context.
 * @return array
 */
function sisplay_get_client_options(
    stdClass $sisplay,
    \mod_sisplay\local\source\source $source,
    context_module $context
): array {
    return [
        'sourcetype' => $source->type,
        'ishls' => $source->is_hls(),
        'blockseek' => (bool) $sisplay->blockseek,
        'showcontrols' => !empty($sisplay->showcontrols),
        'canset' => has_capability('moodle/course:manageactivities', $context),
        'durationstate' => (string) $sisplay->durationstate,
        'libs' => [
            'hls' => (new moodle_url('/mod/sisplay/thirdparty/hls/hls.min.js'))->out(false),
            'vimeo' => (new moodle_url('/mod/sisplay/thirdparty/vimeo-player/player.min.js'))->out(false),
        ],
    ];
}

/**
 * Reconstructs the source value object of an activity from its stored columns.
 *
 * Uploaded files have no reference; the Vimeo unlisted hash is stored apart from the id, so it is
 * put back into the value object here.
 *
 * @param stdClass $sisplay The activity record.
 * @return \mod_sisplay\local\source\source|null Null when the stored source is not usable.
 */
function sisplay_get_source(stdClass $sisplay): ?\mod_sisplay\local\source\source {
    $sourcetype = $sisplay->sourcetype ?? '';
    if ($sourcetype === \mod_sisplay\local\source\source::UPLOAD) {
        return new \mod_sisplay\local\source\source(\mod_sisplay\local\source\source::UPLOAD, '');
    }

    $source = \mod_sisplay\local\source\parser::parse($sourcetype, (string) ($sisplay->sourceref ?? ''));
    if ($source && $sourcetype === \mod_sisplay\local\source\source::VIMEO && !empty($sisplay->sourcehash)) {
        $source = new \mod_sisplay\local\source\source(
            \mod_sisplay\local\source\source::VIMEO,
            $source->reference,
            (string) $sisplay->sourcehash
        );
    }

    return $source;
}

/**
 * Resolves the source an activity may play right now.
 *
 * A stored source that no longer validates (for example an embed on a forbidden host) or whose domain was added
 * to the blocklist after the activity was created is not played.
 *
 * @param stdClass $sisplay The activity record.
 * @return array{0: \mod_sisplay\local\source\source|null, 1: string} The source, or null together with the
 *         identifier of the language string that explains why there is nothing to play.
 */
function sisplay_get_playable_source(stdClass $sisplay): array {
    $source = sisplay_get_source($sisplay);
    if ($source === null) {
        return [null, 'novideo'];
    }
    if (\mod_sisplay\local\source\blocklist::is_source_blocked($source)) {
        return [null, 'sourceblockedplayer'];
    }

    return [$source, ''];
}

/**
 * Decides the stored duration of an activity from what the form preview measured.
 *
 * A measured duration (the form sets durationmeasured and durationms) is taken for a new activity, for a new
 * video, or when the stored duration is not verified yet; it must be inside the allowed range. A new video
 * without a measurement starts with an unknown duration, never with the one of the previous video.
 *
 * @param stdClass $data The submitted data.
 * @param stdClass|null $old The stored record, or null for a new activity.
 * @param bool $sourcechanged Whether the video is not the one stored.
 * @return array{0: int, 1: string} The duration in milliseconds and its state.
 */
function sisplay_resolve_form_duration(stdClass $data, ?stdClass $old, bool $sourcechanged): array {
    $ms = isset($data->durationms) ? (int) $data->durationms : 0;
    $measured = !empty($data->durationmeasured) && $ms >= 1 && $ms <= 86400000;

    if ($measured && (!$old || $sourcechanged || $old->durationstate !== \mod_sisplay\local\duration::VERIFIED)) {
        return [$ms, \mod_sisplay\local\duration::VERIFIED];
    }
    if (!$old || $sourcechanged) {
        return [0, \mod_sisplay\local\duration::UNKNOWN];
    }

    return [(int) $old->durationms, (string) $old->durationstate];
}

/**
 * Stores a verified duration, recomputes every learner's percentage and refreshes completion and grade.
 *
 * @param stdClass $sisplay The activity record.
 * @param int $durationms The verified duration in milliseconds.
 */
function sisplay_apply_verified_duration(stdClass $sisplay, int $durationms): void {
    global $DB;

    $DB->update_record('sisplay', (object) [
        'id' => $sisplay->id,
        'durationms' => $durationms,
        'durationstate' => \mod_sisplay\local\duration::VERIFIED,
        'timemodified' => time(),
    ]);
    $sisplay->durationms = $durationms;
    $sisplay->durationstate = \mod_sisplay\local\duration::VERIFIED;
    \mod_sisplay\local\tracking\progress_service::recompute_percent($sisplay);

    // Learners who watched while the duration was unknown may now meet the completion rule and have a grade.
    $userids = $DB->get_fieldset_select('sisplay_progress', 'userid', 'sisplayid = :id', ['id' => $sisplay->id]);
    foreach ($userids as $userid) {
        sisplay_update_completion_and_grade($sisplay, (int) $userid);
    }
}

/**
 * Adds a new instance of the module.
 *
 * @param stdClass $data Activity data from the form.
 * @param mod_sisplay_mod_form|null $mform The form, when called from it.
 * @return int The id of the new instance.
 */
function sisplay_add_instance(stdClass $data, ?mod_sisplay_mod_form $mform = null): int {
    global $DB;

    sisplay_apply_defaults($data);
    if (property_exists($data, 'durationmeasured')) {
        // Submitted by the form: its duration only counts when the preview measured it.
        [$data->durationms, $data->durationstate] = sisplay_resolve_form_duration($data, null, true);
    }
    $data->timecreated = time();
    $data->timemodified = $data->timecreated;

    $data->id = $DB->insert_record('sisplay', $data);
    sisplay_save_content_files($data);
    sisplay_sync_source_hash($data);

    return $data->id;
}

/**
 * Updates an instance of the module.
 *
 * When the video itself changes — a different address, a different uploaded file — the
 * progress of the old video is discarded; the learners start over on the new one.
 *
 * @param stdClass $data Activity data from the form, with the instance id in $data->instance.
 * @param mod_sisplay_mod_form|null $mform The form, when called from it.
 * @return bool True on success.
 */
function sisplay_update_instance(stdClass $data, ?mod_sisplay_mod_form $mform = null): bool {
    global $DB;

    $old = $DB->get_record('sisplay', ['id' => $data->instance]);

    sisplay_normalise_source($data);
    $data->id = $data->instance;
    $data->timemodified = time();

    // From the form (or without a duration), the duration is decided once the video is known, so keep it out of
    // the update itself. A caller that passes a duration without the form's flag is trusted as before.
    $trusted = isset($data->durationms) && !property_exists($data, 'durationmeasured');
    $submitted = (object) [
        'durationms' => $data->durationms ?? 0,
        'durationmeasured' => $data->durationmeasured ?? 0,
    ];
    if (!$trusted) {
        unset($data->durationms, $data->durationstate);
    }
    unset($data->durationmeasured);

    $result = $DB->update_record('sisplay', $data);
    sisplay_save_content_files($data);
    sisplay_sync_source_hash($data);

    if ($result && $old) {
        $changed = sisplay_source_changed($old, $data);
        if ($changed) {
            \mod_sisplay\local\tracking\progress_service::reset_instance((int) $data->instance);
        }

        if ($trusted) {
            return $result;
        }

        [$durationms, $state] = sisplay_resolve_form_duration($submitted, $old, $changed);
        if ($state === \mod_sisplay\local\duration::VERIFIED && $durationms !== (int) $old->durationms) {
            $record = $DB->get_record('sisplay', ['id' => $data->instance], '*', MUST_EXIST);
            sisplay_apply_verified_duration($record, $durationms);
        } else if ($state !== (string) $old->durationstate || $durationms !== (int) $old->durationms) {
            $DB->update_record('sisplay', (object) [
                'id' => $data->instance,
                'durationms' => $durationms,
                'durationstate' => $state,
            ]);
        }
    }

    return $result;
}

/**
 * Deletes an instance of the module and everything that depends on it.
 *
 * @param int $id The instance id.
 * @return bool False when the instance does not exist.
 */
function sisplay_delete_instance(int $id): bool {
    global $DB;

    $sisplay = $DB->get_record('sisplay', ['id' => $id]);
    if (!$sisplay) {
        return false;
    }

    $DB->delete_records('sisplay_progress', ['sisplayid' => $sisplay->id]);
    $DB->delete_records('sisplay', ['id' => $sisplay->id]);
    // Deliberately not touched: sisplay_migration rows whose newinstance is this activity. The undo of a migration
    // needs newcmid (a row without it is "not undoable") and survives a missing new module, so keeping the row lets
    // a teacher still bring the original activity back; zeroing the link here would strand it hidden.

    return true;
}

/**
 * Adds the "delete viewing progress" checkbox to the course reset form.
 *
 * @param MoodleQuickForm $mform The course reset form.
 * @return void
 */
function sisplay_reset_course_form_definition(&$mform): void {
    $mform->addElement('checkbox', 'reset_sisplay_progress', get_string('resetprogress', 'mod_sisplay'));
}

/**
 * Course reset form defaults: deleting the progress is on by default.
 *
 * @param stdClass $mform The course reset form.
 * @param stdClass $course The course being reset.
 * @return array The default values.
 */
function sisplay_reset_course_form_defaults($mform, $course): array {
    return ['reset_sisplay_progress' => 1];
}

/**
 * Deletes the learners' progress of every SIS Play activity of a course, keeping the activities.
 *
 * @param stdClass $data The reset options, with courseid and reset_sisplay_progress.
 * @return array The status messages.
 */
function sisplay_reset_userdata($data): array {
    global $DB;

    $status = [];
    if (!empty($data->reset_sisplay_progress)) {
        $DB->execute(
            "DELETE FROM {sisplay_progress}
              WHERE sisplayid IN (SELECT id FROM {sisplay} WHERE course = :courseid)",
            ['courseid' => $data->courseid]
        );
        $status[] = [
            'component' => get_string('modulenameplural', 'mod_sisplay'),
            'item' => get_string('resetprogress', 'mod_sisplay'),
            'error' => false,
        ];
    }

    return $status;
}

/**
 * Returns the information used to build the course-module cache, including the completion rule.
 *
 * @param stdClass $coursemodule The course module, with instance, showdescription and completion.
 * @return cached_cm_info|false False when the activity does not exist.
 */
function sisplay_get_coursemodule_info($coursemodule) {
    global $DB;

    $fields = 'id, name, intro, introformat, completionpercent, blockseek';
    if (!$sisplay = $DB->get_record('sisplay', ['id' => $coursemodule->instance], $fields)) {
        return false;
    }

    $info = new cached_cm_info();
    $info->name = $sisplay->name;

    if ($coursemodule->showdescription) {
        $info->content = format_module_intro('sisplay', $sisplay, $coursemodule->id, false);
    }

    // Expose the target percentage only when completion tracking is automatic.
    if ($coursemodule->completion == COMPLETION_TRACKING_AUTOMATIC) {
        $info->customdata['customcompletionrules']['completionpercent'] = $sisplay->completionpercent;
    }

    return $info;
}

/**
 * Creates, updates or resets the gradebook item of an activity.
 *
 * The grade is the watched percentage scaled to the maximum grade; when the activity is not
 * graded the item type is NONE and no grade item is kept.
 *
 * @param stdClass $sisplay The activity record, with course, id, name and grade.
 * @param mixed $grades A grade object, a list of them keyed by user, 'reset', or null.
 * @param bool $isbulkupdate Whether this is a bulk write (the core then skips completion events and criteria).
 * @return int The result of grade_update.
 */
function sisplay_grade_item_update(stdClass $sisplay, $grades = null, bool $isbulkupdate = false): int {
    global $CFG;
    if (!function_exists('grade_update')) {
        require_once($CFG->libdir . '/gradelib.php');
    }

    $params = ['itemname' => $sisplay->name];
    if (property_exists($sisplay, 'cmidnumber')) {
        $params['idnumber'] = $sisplay->cmidnumber;
    }

    if (!empty($sisplay->grade) && $sisplay->grade > 0) {
        $params['gradetype'] = GRADE_TYPE_VALUE;
        $params['grademax'] = $sisplay->grade;
        $params['grademin'] = 0;
    } else {
        $params['gradetype'] = GRADE_TYPE_NONE;
    }

    if ($grades === 'reset') {
        $params['reset'] = true;
        $grades = null;
    } else if (!empty($grades)) {
        if (is_object($grades)) {
            $grades = [$grades->userid => $grades];
        } else if (array_key_exists('userid', $grades)) {
            $grades = [$grades['userid'] => $grades];
        }
        foreach ($grades as $key => $grade) {
            $grade = (array) $grade;
            if ($grade['rawgrade'] !== null && isset($params['grademax'])) {
                $grade['rawgrade'] = $grade['rawgrade'] * $params['grademax'] / 100;
            } else {
                $grade['rawgrade'] = null;
            }
            $grades[$key] = $grade;
        }
    }

    return grade_update('mod/sisplay', $sisplay->course, 'mod', 'sisplay', $sisplay->id, 0, $grades, $params, $isbulkupdate);
}

/**
 * Returns the raw grades of the learners: the higher of the watched percentage and the inherited grade.
 *
 * @param stdClass $sisplay The activity record.
 * @param int $userid A single learner, or 0 for all of them.
 * @return array Grade objects keyed by user id.
 */
function sisplay_get_user_grades(stdClass $sisplay, int $userid = 0): array {
    global $DB;

    $params = ['sisplayid' => $sisplay->id];
    $usersql = '';
    if ($userid) {
        $usersql = 'AND userid = :userid';
        $params['userid'] = $userid;
    }
    $rows = $DB->get_records_sql(
        "SELECT userid, percent, legacygrade, timemodified
           FROM {sisplay_progress}
          WHERE sisplayid = :sisplayid $usersql",
        $params
    );

    $grades = [];
    foreach ($rows as $row) {
        $grade = new stdClass();
        $grade->id = $row->userid;
        $grade->userid = $row->userid;
        $grade->rawgrade = (float) $row->percent;
        if ($row->legacygrade !== null) {
            $grade->rawgrade = max($grade->rawgrade, (float) $row->legacygrade);
        }
        $grade->dategraded = $row->timemodified ? (int) $row->timemodified : null;
        $grade->datemodified = $row->timemodified ? (int) $row->timemodified : null;
        $grades[$row->userid] = $grade;
    }

    return $grades;
}

/**
 * Pushes the current watched percentages of an activity to the gradebook.
 *
 * @param stdClass $sisplay The activity record.
 * @param int $userid A single learner, or 0 for all of them.
 * @param bool $nullifnone Whether to store a null grade for a learner without progress.
 */
function sisplay_update_grades(stdClass $sisplay, int $userid = 0, bool $nullifnone = true): void {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');

    if (empty($sisplay->grade) || $sisplay->grade <= 0) {
        sisplay_grade_item_update($sisplay);
        return;
    }

    if ($grades = sisplay_get_user_grades($sisplay, $userid)) {
        sisplay_grade_item_update($sisplay, $grades);
    } else if ($userid && $nullifnone) {
        $grade = new stdClass();
        $grade->userid = $userid;
        $grade->rawgrade = null;
        sisplay_grade_item_update($sisplay, $grade);
    } else {
        sisplay_grade_item_update($sisplay);
    }
}

/**
 * Refreshes the grade and the completion state of a learner after new progress.
 *
 * @param stdClass $sisplay The activity record.
 * @param int $userid The learner.
 * @return bool True when the resulting completion state is complete.
 */
function sisplay_update_completion_and_grade(stdClass $sisplay, int $userid): bool {
    global $CFG;
    require_once($CFG->libdir . '/completionlib.php');

    sisplay_update_grades($sisplay, $userid);

    $cm = get_coursemodule_from_instance('sisplay', $sisplay->id, $sisplay->course, false, MUST_EXIST);
    $completion = new completion_info(get_course($sisplay->course));
    if (!$completion->is_enabled($cm)) {
        return false;
    }
    $completion->update_state($cm, COMPLETION_UNKNOWN, $userid);

    return $completion->get_data($cm, false, $userid)->completionstate == COMPLETION_COMPLETE;
}

/**
 * Provides the calendar action for an upcoming SIS Play event.
 *
 * @param calendar_event $event The calendar event.
 * @param \core_calendar\action_factory $factory The action factory.
 * @param int $userid The user the action is for; 0 for the current user.
 * @return \core_calendar\local\event\entities\action_interface|null The action, or null when none applies.
 */
function mod_sisplay_core_calendar_provide_event_action(
    calendar_event $event,
    \core_calendar\action_factory $factory,
    int $userid = 0
) {
    global $USER;

    if (empty($userid)) {
        $userid = $USER->id;
    }

    $cm = get_fast_modinfo($event->courseid, $userid)->instances['sisplay'][$event->instance];
    $completion = new completion_info($cm->get_course());
    $completiondata = $completion->get_data($cm, false, $userid);
    if ($completiondata->completionstate != COMPLETION_INCOMPLETE) {
        return null;
    }

    return $factory->create_instance(
        get_string('view'),
        new \moodle_url('/mod/sisplay/view.php', ['id' => $cm->id]),
        1,
        true
    );
}

/**
 * Adds the viewing report link to the activity settings navigation.
 *
 * @param settings_navigation $settings The settings navigation.
 * @param navigation_node $sisplaynode The activity node.
 * @return void
 */
function sisplay_extend_settings_navigation(settings_navigation $settings, navigation_node $sisplaynode): void {
    global $PAGE;

    $cm = $PAGE->cm;
    if (!$cm) {
        return;
    }
    $context = context_module::instance($cm->id);
    if (!has_capability('mod/sisplay:viewreports', $context)) {
        return;
    }

    $url = new moodle_url('/mod/sisplay/report.php', ['id' => $cm->id]);
    $sisplaynode->add(
        get_string('report', 'mod_sisplay'),
        $url,
        navigation_node::TYPE_SETTING,
        null,
        'mod_sisplay_report'
    );
}

/**
 * Adds the migration item to the course administration menu.
 *
 * Moodle also calls this on module and user pages inside the course, so it only checks the course context.
 * The first parameter has no type on purpose: in Moodle 5.3 the class moved to a namespace and the global name is an alias.
 *
 * @param navigation_node $navigation The course administration node (untyped, see above).
 * @param stdClass $course The course.
 * @param context_course $context The course context.
 * @return void
 */
function mod_sisplay_extend_navigation_course($navigation, stdClass $course, context_course $context): void {
    $capabilities = \mod_sisplay\local\migration\controller::CAPABILITIES;
    if ((int) $course->id === (int) SITEID || !has_all_capabilities($capabilities, $context)) {
        return;
    }
    if (!\mod_sisplay\local\migration\detector::course_has_activities((int) $course->id)) {
        return;
    }

    $navigation->add(
        get_string('migratefromsupervideo', 'mod_sisplay'),
        new moodle_url('/mod/sisplay/migrate.php', ['id' => $course->id]),
        navigation_node::TYPE_SETTING,
        null,
        'mod_sisplay_migrate',
        new pix_icon('i/import', '')
    );
}

/**
 * Serves the uploaded video file of an activity.
 *
 * @param stdClass $course The course of the module.
 * @param stdClass $cm The course module.
 * @param context $context The module context.
 * @param string $filearea The file area; only 'content' is served.
 * @param array $args The remaining path; the first item is the item id.
 * @param bool $forcedownload Whether to force a download rather than display.
 * @param array $options Additional options passed to send_stored_file.
 * @return void Sends the file or a 404; never returns.
 */
function sisplay_pluginfile($course, $cm, $context, string $filearea, array $args, bool $forcedownload, array $options = []) {
    if ($context->contextlevel != CONTEXT_MODULE || $filearea !== 'content') {
        send_file_not_found();
    }

    require_login($course, true, $cm);
    require_capability('mod/sisplay:view', $context);

    $file = sisplay_get_content_file($context, $args);
    if (!$file) {
        send_file_not_found();
    }

    send_stored_file($file, null, 0, $forcedownload, $options);
}

/**
 * Resolves the uploaded video file from the pluginfile path arguments.
 *
 * The first argument is the item id; the rest are the file path and the file name. Treating the
 * item id as part of the path would miss the file and serve a 404 instead of the video.
 *
 * @param context_module $context The module context.
 * @param array $args The path parts; the first is the item id.
 * @return stored_file|null The file, or null when it cannot be resolved.
 */
function sisplay_get_content_file(context_module $context, array $args): ?stored_file {
    if (count($args) < 2) {
        return null;
    }

    $itemid = (int) array_shift($args);
    $filename = array_pop($args);
    $filepath = $args ? '/' . implode('/', $args) . '/' : '/';

    $file = get_file_storage()->get_file($context->id, 'mod_sisplay', 'content', $itemid, $filepath, $filename);
    if ($file && $file->is_directory()) {
        return null;
    }

    return $file ?: null;
}
