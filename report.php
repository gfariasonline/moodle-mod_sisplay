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
 * The teacher viewing report of a SIS Play activity.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_once($CFG->libdir . '/grouplib.php');

$id = required_param('id', PARAM_INT);
$userid = optional_param('userid', 0, PARAM_INT);
$page = optional_param('page', 0, PARAM_INT);
$perpage = optional_param('perpage', 20, PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'sisplay');
$cminfo = cm_info::create($cm);
$context = context_module::instance($cm->id);

require_login($course, true, $cm);
require_capability('mod/sisplay:viewreports', $context);

$groupid = (int) groups_get_activity_group($cminfo, true);

$baseurl = new moodle_url('/mod/sisplay/report.php', ['id' => $cm->id]);
$PAGE->set_url($baseurl);
$PAGE->set_context($context);
$PAGE->set_title(format_string($course->shortname) . ': ' . get_string('reporttitle', 'mod_sisplay'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_pagelayout('report');

// CSV export of the whole current selection, before any output.
if ($download === 'csv' && empty($userid)) {
    $first = \mod_sisplay\report\data_provider::get_page($cminfo, $groupid, 0, 1);
    $all = \mod_sisplay\report\data_provider::get_page($cminfo, $groupid, 0, max(1, $first['total']));
    $columns = \mod_sisplay\report\table::headers();
    array_pop($columns); // The "detail" link is not exported.
    $rows = [];
    foreach ($all['rows'] as $row) {
        $cells = \mod_sisplay\report\table::format_row($cminfo, $row);
        array_pop($cells);
        $rows[] = $cells;
    }
    \core\dataformat::download_data('sisplay_report_' . $cm->id, $columns, $rows);
    // The request is terminated inside download_data().
}

echo $OUTPUT->header();

if (!empty($userid)) {
    // Per-learner detail with the watched-interval map.
    $detail = \mod_sisplay\report\data_provider::get_user_detail($cminfo, $userid);
    $user = \core_user::get_user($userid);
    $backurl = new moodle_url('/mod/sisplay/report.php', ['id' => $cm->id, 'group' => $groupid ?: null]);
    $data = [
        'fullname' => fullname($user),
        'durationms' => $detail['durationms'] ?? 0,
        'intervals' => $detail['intervals'] ?? [],
        'intervalsjson' => json_encode($detail['intervals'] ?? []),
        'hasintervals' => !empty($detail['intervals']),
        'backurl' => $backurl->out(false),
        'backlabel' => get_string('reportbacktolist', 'mod_sisplay'),
        'maplabel' => get_string('reportmaplabel', 'mod_sisplay'),
        'mapstart' => get_string('reportmapstart', 'mod_sisplay'),
        'mapend' => get_string('reportmapend', 'mod_sisplay'),
        'nointervals' => get_string('reportnointervals', 'mod_sisplay'),
    ];
    echo $OUTPUT->render_from_template('mod_sisplay/report_user', $data);
    $PAGE->requires->js_call_amd('mod_sisplay/map', 'init');
} else {
    echo $OUTPUT->heading(get_string('reporttitle', 'mod_sisplay'));
    groups_print_activity_menu($cminfo, $baseurl);

    $table = new \mod_sisplay\report\table($cminfo, $groupid);
    $table->out($page, $perpage);

    $csvurl = new moodle_url('/mod/sisplay/report.php', [
        'id' => $cm->id,
        'group' => $groupid ?: null,
        'download' => 'csv',
    ]);
    echo $OUTPUT->container_start('mod_sisplay_report_actions');
    echo $OUTPUT->single_button($csvurl, get_string('reportdownloadcsv', 'mod_sisplay'), 'get');
    echo $OUTPUT->container_end();
}

echo $OUTPUT->footer();
