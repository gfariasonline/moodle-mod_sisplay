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
 * Turns what the teacher entered into a validated source value object.
 *
 * The parser is deliberately strict: anything it does not recognise is rejected, so that no
 * unvalidated user input ever reaches a template, a player or the database.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class parser {

    /** @var string Characters that never belong to an acceptable source input. */
    private const FORBIDDEN = '/[\s"\'<>\\\\\x00-\x1f\x7f]/';

    /** @var string The shape of a YouTube video id. */
    private const YOUTUBE_ID = '/^[A-Za-z0-9_-]{11}$/';

    /** @var string The shape of a Vimeo unlisted hash. */
    private const VIMEO_HASH = '/^[A-Za-z0-9]{6,32}$/';

    /** @var string The shape of a plain host name. */
    private const HOST = '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/';

    /** @var string[] Hosts accepted for YouTube URLs. */
    private const YOUTUBE_HOSTS = [
        'youtube.com',
        'www.youtube.com',
        'm.youtube.com',
        'youtu.be',
        'www.youtu.be',
        'youtube-nocookie.com',
        'www.youtube-nocookie.com',
    ];

    /** @var string[] Hosts accepted for Vimeo URLs. */
    private const VIMEO_HOSTS = [
        'vimeo.com',
        'www.vimeo.com',
        'player.vimeo.com',
    ];

    /**
     * Parses the teacher input for a source type.
     *
     * @param string $type One of the source type constants; upload has no reference and is not parseable.
     * @param string $input The raw value entered for the source.
     * @return source|null The value object, or null when the input is not acceptable.
     */
    public static function parse(string $type, string $input): ?source {
        if ($input === '' || preg_match(self::FORBIDDEN, $input)) {
            return null;
        }

        switch ($type) {
            case source::YOUTUBE:
                return self::parse_youtube($input);
            case source::VIMEO:
                return self::parse_vimeo($input);
            case source::LINK:
            case source::EMBED:
                return self::https_url($input) === null ? null : new source($type, $input);
            default:
                return null;
        }
    }

    /**
     * Parses a YouTube video id or URL.
     *
     * @param string $input The raw value, already screened for forbidden characters.
     * @return source|null
     */
    private static function parse_youtube(string $input): ?source {
        if (preg_match(self::YOUTUBE_ID, $input)) {
            return new source(source::YOUTUBE, $input);
        }

        $url = self::https_url($input);
        if ($url === null || !in_array($url['host'], self::YOUTUBE_HOSTS, true)) {
            return null;
        }

        $id = null;
        if ($url['host'] === 'youtu.be' || $url['host'] === 'www.youtu.be') {
            if (preg_match('#^/([A-Za-z0-9_-]{11})$#', $url['path'], $matches)) {
                $id = $matches[1];
            }
        } else if ($url['path'] === '/watch') {
            parse_str($url['query'], $query);
            $candidate = $query['v'] ?? '';
            if (is_string($candidate) && preg_match(self::YOUTUBE_ID, $candidate)) {
                $id = $candidate;
            }
        } else if (preg_match('#^/(?:shorts|embed|live)/([A-Za-z0-9_-]{11})$#', $url['path'], $matches)) {
            $id = $matches[1];
        }

        return $id === null ? null : new source(source::YOUTUBE, $id);
    }

    /**
     * Parses a Vimeo video id or URL, with the optional unlisted hash.
     *
     * @param string $input The raw value, already screened for forbidden characters.
     * @return source|null
     */
    private static function parse_vimeo(string $input): ?source {
        if (preg_match('/^\d+$/', $input)) {
            return new source(source::VIMEO, $input);
        }

        $url = self::https_url($input);
        if ($url === null || !in_array($url['host'], self::VIMEO_HOSTS, true)) {
            return null;
        }

        if ($url['host'] === 'player.vimeo.com') {
            if (!preg_match('#^/video/(\d+)$#', $url['path'], $matches)) {
                return null;
            }
            $id = $matches[1];
            parse_str($url['query'], $query);
            $candidate = $query['h'] ?? '';
            if ($candidate === '') {
                return new source(source::VIMEO, $id);
            }
            if (!is_string($candidate) || !preg_match(self::VIMEO_HASH, $candidate)) {
                return null;
            }
            return new source(source::VIMEO, $id, $candidate);
        }

        if (preg_match('#^/(\d+)(?:/([A-Za-z0-9]{6,32}))?$#', $url['path'], $matches)) {
            return new source(source::VIMEO, $matches[1], $matches[2] ?? '');
        }

        return null;
    }

    /**
     * Splits an input that must be a plain https URL on a host without credentials.
     *
     * @param string $input The raw value, already screened for forbidden characters.
     * @return array{host: string, path: string, query: string}|null Null when the input is not such a URL.
     */
    private static function https_url(string $input): ?array {
        $parts = parse_url($input);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        if (($parts['scheme'] ?? '') !== 'https') {
            return null;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!preg_match(self::HOST, $host)) {
            return null;
        }

        return [
            'host' => $host,
            'path' => $parts['path'] ?? '',
            'query' => $parts['query'] ?? '',
        ];
    }
}
