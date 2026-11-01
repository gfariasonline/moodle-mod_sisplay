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
 * Migration of the SuperVideo activities of a course to SIS Play.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_sisplay\local\migration\controller;
use mod_sisplay\local\migration\undoer;
use mod_sisplay\output\migration_page;

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

$id = required_param('id', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$undo = optional_param('undo', 0, PARAM_INT);

if ($id == SITEID) {
    throw new invalid_parameter_exception('The site course has no migration');
}
$course = get_course($id);
require_login($course);
$context = context_course::instance($course->id);
require_all_capabilities(controller::CAPABILITIES, $context);

$returnurl = new moodle_url('/mod/sisplay/migrate.php', ['id' => $course->id]);
$PAGE->set_url($returnurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('migratefromsupervideo', 'mod_sisplay'));
$PAGE->set_heading(format_string($course->fullname));

$page = new migration_page($course);
$ispost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

if ($undo) {
    // The undo button of a row: first the review page.
    $action = 'undoreview';
}
if ($action !== '' && !$ispost) {
    // Every action comes from a form; a link or a refresh only shows the list.
    redirect($returnurl);
}

// Actions that write: the controller checks the session key and the capability.
if ($action === controller::ACTION_MIGRATE || $action === controller::ACTION_UNDO) {
    $cmids = array_filter(explode(',', optional_param('cmids', '', PARAM_SEQUENCE)));
    $migrationid = optional_param('migrationid', 0, PARAM_INT);
    $confirmed = optional_param('confirmed', 0, PARAM_BOOL);
    $result = (new controller($course))->handle($action, $cmids, $migrationid, (bool) $confirmed);
    if ($result === undoer::RESULT_NEEDS_CONFIRMATION) {
        // The loss appeared after the review: show the review again.
        $action = 'undoreview';
        $undo = $migrationid;
    } else {
        [$string, $type] = controller::notification_for($result);
        redirect($returnurl, get_string($string, 'mod_sisplay'), null, $type);
    }
}

// The pages that only show something: validate before any output.
$confirmation = null;
if ($action === 'undoreview') {
    require_sesskey();
    $migrationid = $undo ?: required_param('migrationid', PARAM_INT);
    // The button confirms a loss only when this review shows one.
    $review = (new controller($course))->undo_review($migrationid);
    $confirmation = [
        'heading' => get_string('migrateundo', 'mod_sisplay'),
        'message' => s($review->message),
        'continue' => new single_button(
            new moodle_url($returnurl, $review->params),
            get_string('migrateundo', 'mod_sisplay'),
            'post',
            single_button::BUTTON_DANGER
        ),
    ];
} else if ($action === 'review') {
    require_sesskey();
    $selected = optional_param_array('cmids', [], PARAM_INT);
    $items = '';
    $chosen = [];
    foreach ($page->candidates() as $candidate) {
        if (!$candidate->selectable || !in_array($candidate->cmid, $selected)) {
            continue;
        }
        $chosen[] = $candidate->cmid;
        $details = array_map(fn($warning) => s($warning->text), $candidate->warnings);
        if ($candidate->hasreport) {
            $details = array_merge($details, array_map(fn($entry) => s($entry->text), $candidate->report->review));
        }
        $items .= html_writer::tag('li', s($candidate->name) . ($details ? html_writer::alist($details) : ''));
    }
    if ($chosen) {
        $confirmation = [
            'heading' => get_string('migrateconfirm', 'mod_sisplay'),
            'message' => s(get_string('migrateconfirmtext', 'mod_sisplay')) . html_writer::tag('ul', $items),
            'continue' => new single_button(
                new moodle_url($returnurl, [
                    'action' => controller::ACTION_MIGRATE,
                    'cmids' => implode(',', $chosen),
                    'confirmed' => 1,
                ]),
                get_string('migrateconfirmbutton', 'mod_sisplay'),
                'post',
                single_button::BUTTON_PRIMARY
            ),
        ];
    } else {
        redirect($returnurl, get_string('migratenothingselected', 'mod_sisplay'), null, \core\output\notification::NOTIFY_WARNING);
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('migratefromsupervideo', 'mod_sisplay'));
if ($confirmation) {
    echo $OUTPUT->heading($confirmation['heading'], 3);
    echo $OUTPUT->confirm($confirmation['message'], $confirmation['continue'], $returnurl);
} else {
    echo $OUTPUT->render_from_template('mod_sisplay/migration_report', $page->export_for_template($OUTPUT));
}
echo $OUTPUT->footer();
