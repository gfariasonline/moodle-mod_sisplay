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

// Several scripts may load at the same time (for example HLS and Vimeo). The global define is hidden while at
// least one of them is loading and put back, once, when the last one has finished.
let pendingLoads = 0;
let savedDefine;

/**
 * Hides the global AMD define while a script loads, counting the loads in progress.
 */
const hideDefine = () => {
    if (pendingLoads === 0) {
        savedDefine = window.define;
        window.define = undefined;
    }
    pendingLoads++;
};

/**
 * Counts a finished load and gives the original define back after the last one.
 */
const restoreDefine = () => {
    pendingLoads--;
    if (pendingLoads === 0) {
        window.define = savedDefine;
        savedDefine = undefined;
    }
};

/**
 * Loads the script once.
 *
 * @param {string} url The packaged script URL.
 * @returns {Promise}
 */
export const load = (url) => {
    if (!loaded[url]) {
        loaded[url] = new Promise((resolve, reject) => {
            hideDefine();
            const script = document.createElement('script');
            script.src = url;
            script.onload = () => {
                restoreDefine();
                resolve();
            };
            script.onerror = () => {
                restoreDefine();
                reject(new Error('Script failed to load: ' + url));
            };
            document.head.appendChild(script);
        });
    }
    return loaded[url];
};
