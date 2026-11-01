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

namespace mod_sisplay\local\migration;

use mod_sisplay\local\duration;
use mod_sisplay\local\source\blocklist;
use mod_sisplay\local\source\parser;
use mod_sisplay\local\source\source;
use stdClass;

/**
 * Maps a supervideo record to the equivalent SIS Play source settings.
 *
 * The mapper is pure: it never touches the network or the database. Reasons and warnings are
 * short codes the UI can localise. A source that cannot be migrated converts nothing.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class source_mapper {
    /** @var string Player size used when the supervideo one is unknown. */
    private const DEFAULT_SIZE = '16:9';

    /**
     * Supervideo size values that map straight to a SIS Play ratio.
     * Any other "WxH" value maps to the ratio with the nearest width/height proportion (see
     * {@see self::convert_size()}); anything else, such as "pdf", falls back to 16:9.
     */
    private const SIZES = [
        '16x9' => '16:9',
        '4x3' => '4:3',
        '21x9' => '21:9',
        '1x1' => '1:1',
    ];

    /** @var float[] The width/height proportion of each accepted SIS Play ratio. */
    private const RATIOS = [
        '16:9' => 16 / 9,
        '4:3' => 4 / 3,
        '21:9' => 21 / 9,
        '1:1' => 1.0,
    ];

    /** @var int Minimum share, in percent, of the rows the dominant duration must cover. */
    private const MIN_DOMINANT_PERCENT = 60;

    /** @var int Longest duration accepted, in seconds (86,400,000 ms). */
    private const MAX_SECONDS = 86400;

    /** @var string[] Origins that are not supported, with the reason of each. */
    private const UNSUPPORTED = [
        'drive' => 'driveunsupported',
        'pandavideo' => 'pandaunsupported',
        'ottflix' => 'ottflixunsupported',
    ];

    /**
     * Maps a supervideo record.
     *
     * @param stdClass $supervideo The supervideo record.
     * @param bool $hasfile Whether the uploaded file exists in the file storage.
     * @return stdClass With migratable, reason, sourcetype, sourceref, sourcehash, playersize, showcontrols,
     *                  grade and warnings.
     */
    public static function map(stdClass $supervideo, bool $hasfile): stdClass {
        $result = (object) [
            'migratable' => false,
            'reason' => '',
            'sourcetype' => '',
            'sourceref' => '',
            'sourcehash' => '',
            'playersize' => self::DEFAULT_SIZE,
            'showcontrols' => 1,
            'grade' => 0,
            'warnings' => [],
        ];

        $origem = strtolower((string) ($supervideo->origem ?? ''));
        $videourl = trim((string) ($supervideo->videourl ?? ''));

        $source = null;
        if (isset(self::UNSUPPORTED[$origem])) {
            $result->reason = self::UNSUPPORTED[$origem];
        } else if ($origem === 'upload') {
            if ($hasfile) {
                $source = new source(source::UPLOAD, '');
            } else {
                $result->reason = 'missingfile';
            }
        } else if (in_array($origem, [source::YOUTUBE, source::VIMEO, source::LINK, source::EMBED], true)) {
            if (in_array($origem, [source::LINK, source::EMBED], true) && stripos($videourl, 'http://') === 0) {
                $result->reason = 'insecureurl';
            } else {
                $source = parser::parse($origem, $videourl);
                if ($source === null) {
                    $result->reason = 'invalidsource';
                } else if (blocklist::is_blocked(self::blocklist_url($source))) {
                    $source = null;
                    $result->reason = 'blockeddomain';
                }
            }
        } else {
            $result->reason = 'unknownorigin';
        }

        if ($source === null) {
            return $result;
        }

        $result->migratable = true;
        $result->sourcetype = $source->type;
        $result->sourceref = $source->reference;
        $result->sourcehash = $source->hash;
        $result->playersize = self::convert_size((string) ($supervideo->playersize ?? ''));
        $result->showcontrols = isset($supervideo->showcontrols) ? (int) !empty($supervideo->showcontrols) : 1;
        $result->grade = !empty($supervideo->grade_approval) ? 100 : 0;
        if (!empty($supervideo->autoplay)) {
            $result->warnings[] = 'autoplaydiscarded';
        }
        $markers = trim((string) ($supervideo->markers ?? ''));
        if (!in_array($markers, ['', '[]', '{}', 'null', '0'], true)) {
            $result->warnings[] = 'markersdiscarded';
        }

        return $result;
    }

    /**
     * The most frequent positive duration of the progress rows, as the provisional duration.
     *
     * When the dominant value covers less than 60% of the rows with a duration, the rows diverge
     * too much to trust any of them and the duration stays unknown.
     *
     * @param int[] $durationsseconds The supervideo_view.duration values, in seconds.
     * @return array{0: int, 1: string} The duration in milliseconds and its state.
     */
    public static function provisional_duration(array $durationsseconds): array {
        $counts = [];
        foreach ($durationsseconds as $seconds) {
            $seconds = (int) $seconds;
            if ($seconds > 0 && $seconds <= self::MAX_SECONDS) {
                $counts[$seconds] = ($counts[$seconds] ?? 0) + 1;
            }
        }
        $total = array_sum($counts);
        if ($total === 0) {
            return [0, duration::UNKNOWN];
        }

        // Highest count wins; on a tie the shorter duration, so the result is deterministic.
        $dominant = 0;
        $best = 0;
        foreach ($counts as $seconds => $count) {
            if ($count > $best || ($count === $best && $seconds < $dominant)) {
                $dominant = $seconds;
                $best = $count;
            }
        }
        if ($best * 100 < self::MIN_DOMINANT_PERCENT * $total) {
            return [0, duration::UNKNOWN];
        }

        return [$dominant * 1000, duration::PROVISIONAL];
    }

    /**
     * Converts a supervideo player size to one of the SIS Play ratios.
     *
     * @param string $size A value such as "16x9" or "640x360" (the YouTube oEmbed size).
     * @return string One of the ratios of the player.
     */
    private static function convert_size(string $size): string {
        $size = strtolower(trim($size));
        if (isset(self::SIZES[$size])) {
            return self::SIZES[$size];
        }
        if (!preg_match('/^(\d{1,5})x(\d{1,5})$/', $size, $matches) || (int) $matches[1] === 0 || (int) $matches[2] === 0) {
            return self::DEFAULT_SIZE;
        }

        $proportion = log((int) $matches[1] / (int) $matches[2]);
        $nearest = self::DEFAULT_SIZE;
        $distance = null;
        foreach (self::RATIOS as $ratio => $value) {
            $diff = abs($proportion - log($value));
            if ($distance === null || $diff < $distance) {
                $nearest = $ratio;
                $distance = $diff;
            }
        }

        return $nearest;
    }

    /**
     * A URL whose host represents the source for the blocklist check.
     *
     * @param source $source The validated source.
     * @return string
     */
    private static function blocklist_url(source $source): string {
        return match ($source->type) {
            source::YOUTUBE => 'https://www.youtube.com/',
            source::VIMEO => 'https://vimeo.com/',
            default => $source->reference,
        };
    }
}
