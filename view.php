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
 * Shows one SIS Play activity and its player.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

$id = required_param('id', PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'sisplay');
$sisplay = $DB->get_record('sisplay', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/sisplay:view', $context);

// Record the view: the event for the logs and the completion "viewed" flag.
$event = \mod_sisplay\event\course_module_viewed::create([
    'objectid' => $sisplay->id,
    'context' => $context,
]);
$event->add_record_snapshot('course', $course);
$event->add_record_snapshot('sisplay', $sisplay);
$event->trigger();

$completion = new completion_info($course);
$completion->set_module_viewed($cm);

$PAGE->set_url('/mod/sisplay/view.php', ['id' => $cm->id]);
$PAGE->set_title(format_string($sisplay->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($context);

echo $OUTPUT->header();

if (trim((string) $sisplay->intro) !== '') {
    echo $OUTPUT->box(format_module_intro('sisplay', $sisplay, $cm->id), 'mod_intro_box');
}

[$source, $nosourcemessage] = sisplay_get_playable_source($sisplay);
if ($source) {
    $player = new \mod_sisplay\output\player($source, $sisplay, $context);
    echo $OUTPUT->render_from_template($player->get_template(), $player->export_for_template($OUTPUT));

    // Embeds are shown only; every other source is tracked in the browser.
    if ($source->type !== \mod_sisplay\local\source\source::EMBED) {
        $PAGE->requires->js_call_amd('mod_sisplay/app', 'init', [
            $cm->id,
            sisplay_get_client_options($sisplay, $source, $context),
        ]);
    }
} else {
    echo $OUTPUT->notification(get_string($nosourcemessage, 'mod_sisplay'), \core\output\notification::NOTIFY_INFO);
}

echo $OUTPUT->footer();
