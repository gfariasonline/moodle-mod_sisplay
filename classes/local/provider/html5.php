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

namespace mod_sisplay\local\provider;

use context_module;
use mod_sisplay\local\source\source;
use moodle_url;
use stdClass;
use stored_file;

/**
 * Plays an uploaded file or a direct link with the native HTML5 video element.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class html5 implements provider_interface {
    /**
     * The template that renders this provider's player.
     *
     * @return string
     */
    public function get_template(): string {
        return 'mod_sisplay/player';
    }

    /**
     * Exports the media URL: a pluginfile URL for uploads, the validated link otherwise.
     *
     * @param source $source The validated source.
     * @param stdClass $sisplay The activity record.
     * @param context_module $context The activity context.
     * @return array
     */
    public function export(source $source, stdClass $sisplay, context_module $context): array {
        $videourl = '';
        $mimetype = '';

        if ($source->type === source::UPLOAD) {
            $file = $this->content_file($context);
            if ($file) {
                $videourl = (string) moodle_url::make_pluginfile_url(
                    $context->id,
                    'mod_sisplay',
                    'content',
                    $file->get_itemid(),
                    $file->get_filepath(),
                    $file->get_filename(),
                    false
                );
                $mimetype = $file->get_mimetype();
            }
        } else {
            $videourl = $source->reference;
            $mimetype = $source->is_hls() ? 'application/x-mpegURL' : 'video/mp4';
        }

        return [
            'videourl' => $videourl,
            'mimetype' => $mimetype,
            'ishls' => $source->is_hls(),
            'controls' => !empty($sisplay->showcontrols),
            'title' => format_string($sisplay->name),
            'istracked' => $this->supports_tracking(),
        ];
    }

    /**
     * Progress is tracked from the native video element events.
     *
     * @return bool
     */
    public function supports_tracking(): bool {
        return true;
    }

    /**
     * Returns the single video file stored in the content area, if any.
     *
     * @param context_module $context The activity context.
     * @return stored_file|null
     */
    private function content_file(context_module $context): ?stored_file {
        $files = get_file_storage()->get_area_files(
            $context->id,
            'mod_sisplay',
            'content',
            0,
            'itemid, filepath, filename',
            false
        );
        $file = $files ? reset($files) : false;

        return $file ?: null;
    }
}
