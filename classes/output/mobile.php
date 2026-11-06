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

namespace mod_sisplay\output;

use context_module;
use mod_sisplay\local\provider\manager;
use mod_sisplay\local\source\source;

/**
 * Content responses of the Moodle App for SIS Play.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mobile {
    /**
     * Template, JavaScript and data for the course module view in the app.
     *
     * @param array $args Handler arguments (cmid, courseid, userid, ...).
     * @return array
     */
    public static function mobile_course_view(array $args): array {
        global $CFG, $DB, $OUTPUT;
        require_once($CFG->dirroot . '/mod/sisplay/lib.php');

        $args = (object) $args;
        $cm = get_coursemodule_from_id('sisplay', (int) $args->cmid, 0, false, MUST_EXIST);
        $course = get_course($cm->course);

        require_login($course, false, $cm, true, true);
        $context = context_module::instance($cm->id);
        require_capability('mod/sisplay:view', $context);

        $sisplay = $DB->get_record('sisplay', ['id' => $cm->instance], '*', MUST_EXIST);
        [$source, $nosourcemessage] = sisplay_get_playable_source($sisplay);

        [$intro, $introformat] = \core_external\util::format_text(
            $sisplay->intro,
            $sisplay->introformat,
            $context,
            'mod_sisplay',
            'intro'
        );

        $data = [
            'cmid' => $cm->id,
            'courseid' => $course->id,
            'name' => format_string($sisplay->name),
            'intro' => $intro,
            'hasplayer' => (bool) $source,
            'nosourcemessage' => $source ? '' : get_string($nosourcemessage, 'mod_sisplay'),
            'ratio' => str_replace(':', '-', in_array($sisplay->playersize, player::SIZES, true) ? $sisplay->playersize : '16:9'),
        ];

        $options = [];
        if ($source) {
            $options = self::client_options($sisplay, $source, $context);
        }

        return [
            'templates' => [[
                'id' => 'main',
                'html' => $OUTPUT->render_from_template('mod_sisplay/mobileapp/main', $data),
            ]],
            'javascript' => file_get_contents($CFG->dirroot . '/mod/sisplay/js/mobileapp/player.js'),
            // Every otherdata field must be a scalar, so the options travel as one JSON string.
            'otherdata' => ['options' => json_encode($options)],
            'files' => \core_external\util::get_area_files($context->id, 'mod_sisplay', 'intro'),
        ];
    }

    /**
     * The values the app script needs to build the player of the activity.
     *
     * @param \stdClass $sisplay The activity record.
     * @param source $source The validated source.
     * @param context_module $context The activity context.
     * @return array
     */
    public static function client_options(\stdClass $sisplay, source $source, context_module $context): array {
        $options = sisplay_get_client_options($sisplay, $source, $context);
        $options['cmid'] = (int) $context->instanceid;
        $options['reference'] = $source->reference;
        $options['hash'] = $source->hash;
        $options['mediaurl'] = '';
        // Diagnostic messages for the app script, in the language of the user.
        $options['strings'] = [
            'mediaerror' => get_string('mobileerror_media', 'mod_sisplay'),
            'startfailed' => get_string('mobileerror_start', 'mod_sisplay'),
            'unknown' => get_string('mobileerror_unknown', 'mod_sisplay'),
            'vimeoerror' => get_string('mobileerror_vimeo', 'mod_sisplay'),
            'youtubeerror' => get_string('mobileerror_youtube', 'mod_sisplay'),
        ];

        if ($source->type === source::UPLOAD || $source->type === source::LINK) {
            // The html5 provider resolves the pluginfile URL of an upload and the validated link otherwise.
            $options['mediaurl'] = manager::for_source($source)->export($source, $sisplay, $context)['videourl'];
        }

        return $options;
    }
}
