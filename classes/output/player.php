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
use renderable;
use renderer_base;
use stdClass;
use templatable;

/**
 * The video player renderable.
 *
 * It delegates the actual markup to the provider chosen for the source, so that only
 * already-validated values ever reach a template.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class player implements renderable, templatable {
    /** @var string[] The accepted player aspect ratios. */
    public const SIZES = ['16:9', '4:3', '21:9', '1:1'];

    /**
     * The aspect ratios offered by the form, as value => label.
     *
     * @return string[]
     */
    public static function size_options(): array {
        return array_combine(self::SIZES, self::SIZES);
    }

    /**
     * The CSS class of an aspect ratio; anything not in the accepted list falls back to 16:9.
     *
     * @param string $size The stored ratio.
     * @return string
     */
    public static function ratio_class(string $size): string {
        $size = in_array($size, self::SIZES, true) ? $size : self::SIZES[0];

        return 'mod_sisplay-ratio-' . str_replace(':', '-', $size);
    }
    /**
     * Constructor.
     *
     * @param source $source The validated source.
     * @param stdClass $sisplay The activity record.
     * @param context_module $context The activity context.
     */
    public function __construct(
        /** @var source The validated source. */
        protected source $source,
        /** @var stdClass The activity record. */
        protected stdClass $sisplay,
        /** @var context_module The activity context. */
        protected context_module $context
    ) {
    }

    /**
     * The template the provider uses.
     *
     * @return string
     */
    public function get_template(): string {
        return manager::for_source($this->source)->get_template();
    }

    /**
     * Exports the provider's safe template data.
     *
     * @param renderer_base $output The renderer.
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $data = manager::for_source($this->source)->export($this->source, $this->sisplay, $this->context);
        $data['ratioclass'] = self::ratio_class((string) ($this->sisplay->playersize ?? ''));

        return $data;
    }
}
