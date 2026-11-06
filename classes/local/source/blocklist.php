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
 * The administrator-configured list of domains whose videos are not allowed.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class blocklist {
    /**
     * Whether the URL is hosted on a blocked domain or on a subdomain of one.
     *
     * Values without a host, such as a bare video id, are never blocked; the caller decides
     * which URL represents the source (see the activity form for the provider domains).
     *
     * @param string $url The URL to check.
     * @return bool
     */
    public static function is_blocked(string $url): bool {
        $blocked = get_config('mod_sisplay', 'blockeddomains');
        if (empty($blocked)) {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return false;
        }
        $host = strtolower($host);

        foreach (explode("\n", str_replace("\r", '', $blocked)) as $line) {
            $domain = self::normalise_entry($line);
            if ($domain === '') {
                continue;
            }
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a validated source is hosted on a blocked domain.
     *
     * YouTube and Vimeo sources are checked against their canonical domains, so that blocking the domain also
     * blocks an activity that stores only the video id; uploads are never blocked.
     *
     * @param source $source The validated source.
     * @return bool
     */
    public static function is_source_blocked(source $source): bool {
        return self::is_blocked(match ($source->type) {
            source::YOUTUBE => 'https://www.youtube.com/',
            source::VIMEO => 'https://vimeo.com/',
            source::UPLOAD => '',
            default => $source->reference,
        });
    }

    /**
     * Reduces one configuration line to a lowercase host name, tolerating a scheme, a path and spaces.
     *
     * @param string $line One line of the blockeddomains setting.
     * @return string The domain to compare with, or an empty string when the line is not usable.
     */
    private static function normalise_entry(string $line): string {
        $entry = strtolower(trim($line));
        $entry = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $entry);
        $slash = strpos($entry, '/');
        if ($slash !== false) {
            $entry = substr($entry, 0, $slash);
        }
        if ($entry === '' || preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $entry) !== 1) {
            return '';
        }

        return $entry;
    }
}
