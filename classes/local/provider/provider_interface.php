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
 * A video provider turns a validated source into safe template data.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface provider_interface {

    /**
     * The template that renders this provider's player.
     *
     * @return string
     */
    public function get_template(): string;

    /**
     * Exports only already-validated values for the template.
     *
     * @param source $source The validated source.
     * @param stdClass $sisplay The activity record.
     * @param context_module $context The activity context.
     * @return array The template data.
     */
    public function export(source $source, stdClass $sisplay, context_module $context): array;

    /**
     * Whether progress can be tracked for this provider.
     *
     * @return bool
     */
    public function supports_tracking(): bool;
}
