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

/**
 * Loads a packaged UMD bundle as a plain script, so it sets its global instead of registering as an AMD module.
 *
 * @module     mod_sisplay/script_loader
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const loaded = {};

/**
 * Loads the script once.
 *
 * @param {string} url The packaged script URL.
 * @returns {Promise}
 */
export const load = (url) => {
    if (!loaded[url]) {
        loaded[url] = new Promise((resolve, reject) => {
            const previous = window.define;
            window.define = undefined;
            const script = document.createElement('script');
            script.src = url;
            script.onload = () => {
                window.define = previous;
                resolve();
            };
            script.onerror = () => {
                window.define = previous;
                reject(new Error('Script failed to load: ' + url));
            };
            document.head.appendChild(script);
        });
    }
    return loaded[url];
};
