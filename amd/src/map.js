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

/**
 * Draws the watched-intervals bar.
 *
 * @module     mod_sisplay/map
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Normalises an interval given as {start, end} or [start, end].
 *
 * @param {Object|Array} interval The interval.
 * @returns {{start: number, end: number}}
 */
const toPair = (interval) => Array.isArray(interval)
    ? {start: Number(interval[0]), end: Number(interval[1])}
    : {start: Number(interval.start), end: Number(interval.end)};

/**
 * Renders the intervals into the container, replacing its content.
 *
 * @param {HTMLElement} container The map container.
 * @param {Array} intervals The watched intervals, in milliseconds.
 * @param {number} durationms The video duration in milliseconds; nothing is drawn when not positive.
 */
export const render = (container, intervals, durationms) => {
    container.replaceChildren();
    if (!(durationms > 0)) {
        return;
    }

    intervals.map(toPair).forEach(({start, end}) => {
        if (!(end > start)) {
            return;
        }
        const from = Math.min(100, Math.max(0, start / durationms * 100));
        const to = Math.min(100, Math.max(0, end / durationms * 100));
        const bar = document.createElement('span');
        bar.className = 'mod_sisplay-map-segment';
        bar.style.left = from + '%';
        bar.style.width = (to - from) + '%';
        container.appendChild(bar);
    });
};

/**
 * Renders every map in the page that carries its data in attributes (teacher report).
 */
export const init = () => {
    document.querySelectorAll('[data-region="sisplay-map"]').forEach((container) => {
        let intervals = [];
        try {
            intervals = JSON.parse(container.dataset.intervals || '[]');
        } catch (e) {
            intervals = [];
        }
        render(container, intervals, parseInt(container.dataset.durationms, 10) || 0);
    });
};
