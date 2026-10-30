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

namespace mod_sisplay\local\tracking;

/**
 * The outcome of one batch of watched segments.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class progress_result {

    /**
     * Constructor.
     *
     * @param float $percent The watched percentage after this batch.
     * @param bool $accepted Whether the batch was accepted; false for a batch id already seen.
     * @param int $positionms The playback position, clamped to the duration, in milliseconds.
     * @param int $watchedms The total watched milliseconds after this batch.
     */
    public function __construct(
        /** @var float The watched percentage after this batch. */
        public readonly float $percent,
        /** @var bool Whether the batch was accepted; false for a batch id already seen. */
        public readonly bool $accepted,
        /** @var int The playback position, clamped to the duration, in milliseconds. */
        public readonly int $positionms,
        /** @var int The total watched milliseconds after this batch. */
        public readonly int $watchedms
    ) {
    }
}
