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

namespace mod_sisplay\local\source;

/**
 * The video source of an activity, as a value object.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class source {

    /** @var string A YouTube video; the reference is the 11-character video id. */
    public const YOUTUBE = 'youtube';

    /** @var string A Vimeo video; the reference is the numeric id and the hash may hold the unlisted hash. */
    public const VIMEO = 'vimeo';

    /** @var string A file uploaded to the activity; it has no reference. */
    public const UPLOAD = 'upload';

    /** @var string A direct https link to a media file (mp4 or m3u8); the reference is the URL. */
    public const LINK = 'link';

    /** @var string A generic https embed code URL, played in a sandboxed iframe; the reference is the URL. */
    public const EMBED = 'embed';

    /**
     * Constructor.
     *
     * @param string $type One of the class constants.
     * @param string $reference The video id (YouTube, Vimeo) or the https URL (link, embed).
     * @param string $hash The Vimeo unlisted hash; empty for every other source.
     */
    public function __construct(
        /** @var string One of the class constants. */
        public readonly string $type,
        /** @var string The video id (YouTube, Vimeo) or the https URL (link, embed). */
        public readonly string $reference,
        /** @var string The Vimeo unlisted hash; empty for every other source. */
        public readonly string $hash = ''
    ) {
    }

    /**
     * Whether this source is an HLS stream, which needs a different player.
     *
     * @return bool
     */
    public function is_hls(): bool {
        if ($this->type !== self::LINK) {
            return false;
        }
        $path = parse_url($this->reference, PHP_URL_PATH);

        return is_string($path) && str_ends_with(strtolower($path), '.m3u8');
    }
}
