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
 * Adapter for the native video element, with hls.js for m3u8 where the browser has no native HLS.
 *
 * @module     mod_sisplay/player_html5
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {load} from 'mod_sisplay/script_loader';

/**
 * Connects to the video element of the region.
 *
 * @param {HTMLElement} region The player region.
 * @param {Object} options Page options (ishls, libs).
 * @param {Object} handlers The app handlers: onTime, onPlay, onPause, onEnded, onSeeking.
 * @returns {Promise<Object>} The adapter: duration(), position(), seekTo(ms), rate().
 */
export const create = async(region, options, handlers) => {
    const video = region.querySelector('[data-region="sisplay-video"]');

    if (options.ishls && !video.canPlayType('application/vnd.apple.mpegurl') && options.libs.hls) {
        const url = video.querySelector('source').getAttribute('src');
        await load(options.libs.hls);
        const hls = new window.Hls();
        hls.loadSource(url);
        hls.attachMedia(video);
    }

    if (!options.showcontrols) {
        // Without the native controls the learner needs a way to start and stop the video.
        video.addEventListener('click', () => (video.paused ? video.play() : video.pause()));
    }

    video.addEventListener('timeupdate', () => handlers.onTime(video.currentTime * 1000));
    video.addEventListener('play', () => handlers.onPlay(video.currentTime * 1000));
    video.addEventListener('pause', () => handlers.onPause(video.currentTime * 1000));
    video.addEventListener('ended', () => handlers.onEnded(video.currentTime * 1000));
    video.addEventListener('seeking', () => handlers.onSeeking(video.currentTime * 1000));

    return {
        duration: () => new Promise((resolve) => {
            if (Number.isFinite(video.duration) && video.duration > 0) {
                resolve(video.duration * 1000);
                return;
            }
            video.addEventListener('loadedmetadata', () => resolve(Number.isFinite(video.duration) ? video.duration * 1000 : 0),
                {once: true});
        }),
        position: () => video.currentTime * 1000,
        seekTo: (ms) => {
            video.currentTime = ms / 1000;
        },
        rate: () => video.playbackRate || 1,
    };
};
