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
 * Accumulates watched segments and sends them to the server in batches.
 *
 * @module     mod_sisplay/tracker
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Config from 'core/config';

const SEND_INTERVAL = 10000;
const MAX_SEGMENTS = 50;
const MERGE_GAP = 1000;
const MIN_SEGMENT = 250;

/**
 * Creates a random id accepted as a batch id (alphanumeric, at most 36 characters).
 *
 * @returns {string}
 */
const newBatchId = () => {
    const bytes = new Uint8Array(12);
    window.crypto.getRandomValues(bytes);
    return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
};

/**
 * Creates a tracker for one activity.
 *
 * @param {number} cmid The course module id.
 * @param {Object} callbacks Optional: onSaved(result) after each accepted batch.
 * @returns {{add: Function, flush: Function, start: Function, stop: Function}}
 */
export const create = (cmid, callbacks = {}) => {
    let pending = [];
    let inflight = null;
    let timer = null;
    let position = 0;

    /**
     * Adds a watched stretch, merging it with the previous one when contiguous.
     *
     * @param {number} startms Start in milliseconds.
     * @param {number} endms End in milliseconds.
     */
    const add = (startms, endms) => {
        const start = Math.round(startms);
        const end = Math.round(endms);
        if (!(end > start)) {
            return;
        }
        position = end;
        const last = pending[pending.length - 1];
        if (last && start <= last.end + MERGE_GAP && start >= last.start) {
            last.end = Math.max(last.end, end);
            return;
        }
        pending.push({start, end});
    };

    /**
     * Takes the next batch: the failed one first (same id, so a retry cannot count twice), else the pending segments.
     *
     * @returns {Object|null}
     */
    const nextBatch = () => {
        if (inflight) {
            return inflight;
        }
        const segments = pending.splice(0, MAX_SEGMENTS).filter((s) => s.end - s.start >= MIN_SEGMENT);
        if (segments.length === 0) {
            return null;
        }
        inflight = {batchid: newBatchId(), segments};
        return inflight;
    };

    /**
     * Sends what is pending. On failure the batch is kept and retried on the next cycle.
     *
     * @param {string} reason Why: interval, pause, ended, hidden, pagehide.
     * @returns {Promise}
     */
    const flush = async(reason = 'interval') => {
        const batch = nextBatch();
        if (!batch) {
            return;
        }
        const args = {cmid, batchid: batch.batchid, segments: batch.segments, positionms: Math.round(position)};

        if (reason === 'pagehide' || reason === 'hidden') {
            // The page may be gone before an ajax call completes; keepalive lets the request outlive it.
            const url = Config.wwwroot + '/lib/ajax/service.php?sesskey=' + encodeURIComponent(Config.sesskey)
                + '&info=mod_sisplay_save_progress';
            try {
                const response = await window.fetch(url, {
                    method: 'POST',
                    keepalive: true,
                    credentials: 'same-origin',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify([{index: 0, methodname: 'mod_sisplay_save_progress', args}]),
                });
                if (response.ok) {
                    inflight = null;
                }
            } catch (e) {
                // Kept in flight: it is sent again, with the same id, if the page stays alive.
            }
            return;
        }

        try {
            const result = await Ajax.call([{methodname: 'mod_sisplay_save_progress', args}], true, false)[0];
            inflight = null;
            if (callbacks.onSaved) {
                callbacks.onSaved(result);
            }
        } catch (e) {
            // Segments stay in flight and go out again on the next cycle.
        }
    };

    return {
        add,
        flush,
        start: () => {
            if (timer === null) {
                timer = window.setInterval(() => flush('interval'), SEND_INTERVAL);
            }
        },
        stop: () => {
            if (timer !== null) {
                window.clearInterval(timer);
                timer = null;
            }
        },
    };
};
