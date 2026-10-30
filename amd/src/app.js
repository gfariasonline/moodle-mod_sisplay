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
 * Entry point of the learner view: connects the player of the source to the progress tracker.
 *
 * @module     mod_sisplay/app
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import {get_string as getString} from 'core/str';
import Notification from 'core/notification';
import {create as createTracker} from 'mod_sisplay/tracker';
import {render as renderMap} from 'mod_sisplay/map';

const ADAPTERS = {
    youtube: () => import('mod_sisplay/player_youtube'),
    vimeo: () => import('mod_sisplay/player_vimeo'),
    upload: () => import('mod_sisplay/player_html5'),
    link: () => import('mod_sisplay/player_html5'),
};

// The longest gap between two position reports that still counts as continuous playback (scaled by the rate).
const MAX_GAP = 2000;
// Resuming this close to the end restarts from the beginning instead.
const END_MARGIN = 2000;

/**
 * Merges overlapping or touching intervals.
 *
 * @param {Array} list Intervals as {start, end}.
 * @returns {Array}
 */
const merge = (list) => {
    const sorted = list.map((i) => ({start: i.start, end: i.end})).sort((a, b) => a.start - b.start);
    const out = [];
    sorted.forEach((interval) => {
        const last = out[out.length - 1];
        if (last && interval.start <= last.end) {
            last.end = Math.max(last.end, interval.end);
        } else {
            out.push(interval);
        }
    });
    return out;
};

/**
 * Initialises tracking for the activity of the page.
 *
 * @param {number} cmid The course module id.
 * @param {Object} options sourcetype, ishls, blockseek, canset, durationstate, libs.
 */
export const init = async(cmid, options) => {
    const region = document.querySelector('[data-region="sisplay-player"]');
    const loadAdapter = ADAPTERS[options.sourcetype];
    if (!region || !loadAdapter) {
        return;
    }

    try {
        const [state, label, adapterModule] = await Promise.all([
            Ajax.call([{methodname: 'mod_sisplay_get_state', args: {cmid}}])[0],
            getString('watchedmap', 'mod_sisplay'),
            loadAdapter(),
        ]);

        let intervals = merge(state.intervals);
        let durationms = state.durationms;
        let maxWatched = intervals.reduce((max, i) => Math.max(max, i.end), 0);
        let lastms = null;
        let playing = false;

        const mapContainer = document.createElement('div');
        mapContainer.className = 'mod_sisplay-map';
        mapContainer.setAttribute('data-region', 'sisplay-map');
        mapContainer.setAttribute('role', 'img');
        mapContainer.setAttribute('aria-label', label);
        region.insertAdjacentElement('afterend', mapContainer);
        const redraw = () => renderMap(mapContainer, intervals, durationms);
        redraw();

        const tracker = createTracker(cmid, {onSaved: redraw});
        let adapter = null;

        const credit = (ms) => {
            if (lastms !== null) {
                const delta = ms - lastms;
                if (delta > 0 && delta <= MAX_GAP * (adapter ? adapter.rate() : 1)) {
                    tracker.add(lastms, ms);
                    intervals = merge(intervals.concat([{start: Math.round(lastms), end: Math.round(ms)}]));
                    maxWatched = Math.max(maxWatched, ms);
                } else if (options.blockseek && ms > maxWatched + MAX_GAP && adapter) {
                    // Jumped past what was watched: bring the learner back (interface only; the server credits nothing for it).
                    adapter.seekTo(maxWatched);
                    ms = maxWatched;
                }
            }
            lastms = ms;
        };

        const handlers = {
            onPlay: (ms) => {
                playing = true;
                lastms = ms;
                tracker.start();
            },
            onTime: (ms) => {
                if (playing) {
                    credit(ms);
                }
            },
            onPause: (ms) => {
                if (playing) {
                    credit(ms);
                }
                playing = false;
                tracker.flush('pause');
                redraw();
            },
            onEnded: (ms) => {
                if (playing) {
                    credit(ms);
                }
                playing = false;
                tracker.flush('ended');
                redraw();
            },
            onSeeking: (ms) => {
                if (options.blockseek && ms > maxWatched + MAX_GAP && adapter) {
                    adapter.seekTo(maxWatched);
                    lastms = maxWatched;
                    return;
                }
                lastms = ms;
            },
        };

        adapter = await adapterModule.create(region, options, handlers);

        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'hidden') {
                tracker.flush('hidden');
            }
        });
        window.addEventListener('pagehide', () => tracker.flush('pagehide'));

        const measured = await adapter.duration();
        if (measured > 0) {
            if (!(durationms > 0)) {
                durationms = measured;
                redraw();
            }
            if (options.canset && options.durationstate !== 'verified') {
                const result = await Ajax.call([{
                    methodname: 'mod_sisplay_set_duration',
                    args: {cmid, durationms: measured},
                }])[0];
                durationms = result.durationms;
                redraw();
            }
            if (state.positionms > 0 && state.positionms < durationms - END_MARGIN) {
                adapter.seekTo(state.positionms);
            }
        }
    } catch (error) {
        Notification.exception(error);
    }
};
