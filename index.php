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
 * Lists all the SIS Play activities of a course.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);

$course = get_course($id);
require_course_login($course);

$event = \mod_sisplay\event\course_module_instance_list_viewed::create([
    'context' => context_course::instance($course->id),
]);
$event->trigger();

$PAGE->set_url('/mod/sisplay/index.php', ['id' => $course->id]);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(format_string($course->shortname) . ': ' . get_string('modulenameplural', 'mod_sisplay'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->navbar->add(get_string('modulenameplural', 'mod_sisplay'));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('modulenameplural', 'mod_sisplay'));

$instances = get_fast_modinfo($course)->get_instances_of('sisplay');
$visible = array_filter($instances, static fn($cm) => $cm->uservisible);
if (!$visible) {
    notice(get_string('nosisplays', 'mod_sisplay'), new moodle_url('/course/view.php', ['id' => $course->id]));
}

$usesections = course_format_uses_sections($course->format);
$table = new html_table();
$table->attributes['class'] = 'generaltable mod_index';
$table->head = $usesections ? [get_string('sectionname', 'format_' . $course->format)] : [];
$table->head[] = get_string('name');
$table->head[] = get_string('moduleintro');

foreach ($visible as $cm) {
    $row = [];
    if ($usesections) {
        $row[] = get_section_name($course, $cm->sectionnum);
    }
    $link = html_writer::link(
        $cm->url,
        format_string($cm->name),
        $cm->visible ? [] : ['class' => 'dimmed']
    );
    $row[] = $link;
    $row[] = format_module_intro('sisplay', $cm->get_instance_record(), $cm->id);
    $table->data[] = $row;
}

echo html_writer::table($table);
echo $OUTPUT->footer();
