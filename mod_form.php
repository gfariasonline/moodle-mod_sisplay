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
 * The activity settings form of the SIS Play module.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use mod_sisplay\local\source\blocklist;
use mod_sisplay\output\player;
use mod_sisplay\local\source\parser;
use mod_sisplay\local\source\source;

require_once($CFG->dirroot . '/course/moodleform_mod.php');
require_once(__DIR__ . '/lib.php');

/**
 * The activity settings form.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mod_sisplay_mod_form extends moodleform_mod {
    /** @var string[] The source types, in the order shown in the menu. */
    private const SOURCETYPES = ['youtube', 'vimeo', 'upload', 'link', 'embed'];

    /**
     * Defines the form.
     */
    public function definition() {
        global $PAGE;

        $mform = $this->_form;

        $mform->addElement('header', 'general', get_string('general', 'form'));

        $mform->addElement('text', 'name', get_string('name'), ['size' => '64']);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');

        $this->standard_intro_elements();

        $mform->addElement('header', 'videosection', get_string('videosection', 'mod_sisplay'));

        $types = [];
        foreach (self::SOURCETYPES as $type) {
            $types[$type] = get_string('sourcetype_' . $type, 'mod_sisplay');
        }
        $mform->addElement('select', 'sourcetype', get_string('sourcetype', 'mod_sisplay'), $types);
        $mform->setDefault('sourcetype', 'youtube');

        $mform->addElement('text', 'sourceref', get_string('sourceref', 'mod_sisplay'), ['size' => '64']);
        $mform->setType('sourceref', PARAM_RAW_TRIMMED);
        $mform->addHelpButton('sourceref', 'sourceref', 'mod_sisplay');
        $mform->hideIf('sourceref', 'sourcetype', 'eq', 'upload');

        $mform->addElement('filemanager', 'files', get_string('sourcefile', 'mod_sisplay'), null, [
            'subdirs' => 0,
            'maxfiles' => 1,
            'accepted_types' => ['video', 'audio'],
        ]);
        $mform->hideIf('files', 'sourcetype', 'neq', 'upload');

        // The browser measures the duration of the video here so the teacher need not open the activity first.
        $mform->addElement('hidden', 'durationms', 0);
        $mform->setType('durationms', PARAM_INT);
        $mform->addElement('hidden', 'durationmeasured', 0);
        $mform->setType('durationmeasured', PARAM_INT);
        $mform->addElement(
            'static',
            'durationpreview',
            get_string('durationpreview', 'mod_sisplay'),
            \html_writer::span('', '', ['data-region' => 'sisplay-duration-status', 'aria-live' => 'polite'])
        );
        $PAGE->requires->js_call_amd('mod_sisplay/preview_duration', 'init', [[
            'hls' => (new \moodle_url('/mod/sisplay/thirdparty/hls/hls.min.js'))->out(false),
            'vimeo' => (new \moodle_url('/mod/sisplay/thirdparty/vimeo-player/player.min.js'))->out(false),
        ]]);

        $mform->addElement('advcheckbox', 'blockseek', get_string('blockseek', 'mod_sisplay'));
        $mform->setDefault('blockseek', 0);
        $mform->addHelpButton('blockseek', 'blockseek', 'mod_sisplay');

        $mform->addElement('select', 'playersize', get_string('playersize', 'mod_sisplay'), player::size_options());
        $mform->setType('playersize', PARAM_TEXT);
        $mform->setDefault('playersize', '16:9');

        $mform->addElement('advcheckbox', 'showcontrols', get_string('showcontrols', 'mod_sisplay'));
        $mform->setDefault('showcontrols', 1);
        $mform->addHelpButton('showcontrols', 'showcontrols', 'mod_sisplay');

        $this->standard_grading_coursemodule_elements();
        $this->standard_coursemodule_elements();
        $this->add_action_buttons();
    }

    /**
     * Adds the "require watched percentage" completion rule to the completion section.
     *
     * @return array The element names that make up the custom completion rules.
     */
    public function add_completion_rules() {
        $mform = $this->_form;
        $suffix = $this->get_suffix();

        $enabledfield = 'completionpercentenabled' . $suffix;
        $percentfield = 'completionpercent' . $suffix;
        $groupfield = 'completionpercentgroup' . $suffix;

        $group = [];
        $group[] =& $mform->createElement(
            'checkbox',
            $enabledfield,
            '',
            get_string('completionpercentenabled', 'mod_sisplay')
        );
        $group[] =& $mform->createElement('text', $percentfield, '', ['size' => '3']);
        $mform->setType($percentfield, PARAM_INT);
        $mform->addGroup($group, $groupfield, get_string('completionpercent', 'mod_sisplay'), [' '], false);
        $mform->addHelpButton($groupfield, 'completionpercent', 'mod_sisplay');
        $mform->hideIf($percentfield, $enabledfield, 'notchecked');

        return [$groupfield];
    }

    /**
     * Whether the custom completion rule is selected.
     *
     * @param array $data The submitted data.
     * @return bool
     */
    public function completion_rule_enabled($data) {
        $suffix = $this->get_suffix();

        return !empty($data['completionpercentenabled' . $suffix]) && !empty($data['completionpercent' . $suffix]);
    }

    /**
     * Turns the required percentage off when the rule is not selected or completion is not automatic.
     *
     * @param stdClass $data The form data returned by get_data().
     */
    public function data_postprocessing($data) {
        parent::data_postprocessing($data);

        if (!empty($data->completionunlocked)) {
            $suffix = $this->get_suffix();
            $completion = $data->{'completion' . $suffix} ?? COMPLETION_TRACKING_NONE;
            $autocompletion = !empty($completion) && $completion == COMPLETION_TRACKING_AUTOMATIC;
            if (empty($data->{'completionpercentenabled' . $suffix}) || !$autocompletion) {
                $data->{'completionpercent' . $suffix} = 0;
            }
        }
    }

    /**
     * Prepares the file manager draft area when editing an existing activity.
     *
     * @param array $defaultvalues The values the form will be filled with.
     */
    public function data_preprocessing(&$defaultvalues) {
        parent::data_preprocessing($defaultvalues);

        $draftitemid = file_get_submitted_draft_itemid('files');
        file_prepare_draft_area(
            $draftitemid,
            $this->context->id,
            'mod_sisplay',
            'content',
            0,
            ['subdirs' => 0, 'maxfiles' => 1]
        );
        $defaultvalues['files'] = $draftitemid;

        // Set up the completion checkbox, which is not part of the stored data.
        $suffix = $this->get_suffix();
        $percentfield = 'completionpercent' . $suffix;
        $defaultvalues['completionpercentenabled' . $suffix] = !empty($defaultvalues[$percentfield]) ? 1 : 0;
    }

    /**
     * Validates the submitted data on the server.
     *
     * @param array $data The submitted data.
     * @param array $files The uploaded files.
     * @return array The errors, keyed by element name.
     */
    public function validation($data, $files) {
        global $USER;

        $errors = parent::validation($data, $files);

        if ($data['sourcetype'] === 'upload') {
            $drafts = get_file_storage()->get_area_files(
                context_user::instance($USER->id)->id,
                'user',
                'draft',
                (int) $data['files'],
                'id',
                false
            );
            if (!$drafts) {
                $errors['files'] = get_string('sourcefile_required', 'mod_sisplay');
            }
        } else if (trim((string) $data['sourceref']) === '') {
            $errors['sourceref'] = get_string('sourceref_required', 'mod_sisplay');
        } else if (($source = parser::parse($data['sourcetype'], $data['sourceref'])) === null) {
            $errors['sourceref'] = get_string('invalidsource', 'mod_sisplay');
        } else if (blocklist::is_blocked(self::blockcheck_url($source, (string) $data['sourceref']))) {
            $errors['sourceref'] = get_string('sourceblocked', 'mod_sisplay');
        }

        $suffix = $this->get_suffix();
        $percentfield = 'completionpercent' . $suffix;
        $enabledfield = 'completionpercentenabled' . $suffix;
        if (!empty($data[$enabledfield])) {
            $percent = (int) ($data[$percentfield] ?? 0);
            if ($percent < 1 || $percent > 100) {
                $errors[$percentfield] = get_string('completionpercentrange', 'mod_sisplay');
            }
        }

        if (isset($data['grade']) && is_numeric($data['grade']) && $data['grade'] < 0) {
            $errors['grade'] = get_string('scalesnotsupported', 'mod_sisplay');
        }

        return $errors;
    }

    /**
     * Returns the URL whose domain decides whether the parsed source is allowed.
     *
     * Providers with an id are checked against their canonical domain, so that blocking the
     * domain also blocks a teacher who enters only the id.
     *
     * @param source $source The parsed source.
     * @param string $input The raw value entered for the source.
     * @return string
     */
    private static function blockcheck_url(source $source, string $input): string {
        switch ($source->type) {
            case source::YOUTUBE:
                return 'https://www.youtube.com/';
            case source::VIMEO:
                return 'https://vimeo.com/';
            default:
                return $input;
        }
    }
}
