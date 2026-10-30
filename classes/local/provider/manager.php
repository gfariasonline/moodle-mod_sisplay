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

use coding_exception;
use mod_sisplay\local\source\source;

/**
 * Chooses the provider that plays a given source.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class manager {

    /**
     * Returns the provider for a source.
     *
     * @param source $source The validated source.
     * @return provider_interface
     * @throws coding_exception When the source type is not recognised.
     */
    public static function for_source(source $source): provider_interface {
        switch ($source->type) {
            case source::YOUTUBE:
                return new youtube();
            case source::VIMEO:
                return new vimeo();
            case source::UPLOAD:
            case source::LINK:
                return new html5();
            case source::EMBED:
                return new embed();
            default:
                throw new coding_exception('Unknown SIS Play source type: ' . $source->type);
        }
    }
}
