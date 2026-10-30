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
use stdClass;

/**
 * Plays a YouTube video through the privacy-enhanced iframe API.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class youtube implements provider_interface {
    /**
     * The template that renders this provider's player.
     *
     * @return string
     */
    public function get_template(): string {
        return 'mod_sisplay/player';
    }

    /**
     * Exports the embed URL built from the validated video id.
     *
     * @param source $source The validated source.
     * @param stdClass $sisplay The activity record.
     * @param context_module $context The activity context.
     * @return array
     */
    public function export(source $source, stdClass $sisplay, context_module $context): array {
        global $CFG;

        $parts = parse_url((string) $CFG->wwwroot);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . $parts['port'] : '');

        $embedurl = 'https://www.youtube-nocookie.com/embed/' . rawurlencode($source->reference)
            . '?enablejsapi=1&playsinline=1&rel=0&origin=' . rawurlencode($origin);
        if (empty($sisplay->showcontrols)) {
            $embedurl .= '&controls=0';
        }

        return [
            'embedurl' => $embedurl,
            'title' => format_string($sisplay->name),
            'istracked' => $this->supports_tracking(),
        ];
    }

    /**
     * Progress can be tracked through the iframe API.
     *
     * @return bool
     */
    public function supports_tracking(): bool {
        return true;
    }
}
