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
 * Adapter for the YouTube iframe API (loaded from the official address, the only external script).
 *
 * @module     mod_sisplay/player_youtube
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const API_URL = 'https://www.youtube.com/iframe_api';
const POLL_MS = 500;

let apiPromise = null;

/**
 * Loads the iframe API once.
 *
 * @returns {Promise}
 */
const loadApi = () => {
    if (apiPromise) {
        return apiPromise;
    }
    apiPromise = new Promise((resolve, reject) => {
        if (window.YT && window.YT.Player) {
            resolve();
            return;
        }
        const previous = window.onYouTubeIframeAPIReady;
        window.onYouTubeIframeAPIReady = () => {
            if (previous) {
                previous();
            }
            resolve();
        };
        const script = document.createElement('script');
        script.src = API_URL;
        script.onerror = () => reject(new Error('YouTube API failed to load'));
        document.head.appendChild(script);
    });
    return apiPromise;
};

/**
 * Connects to the YouTube iframe of the region.
 *
 * @param {HTMLElement} region The player region.
 * @param {Object} options Page options.
 * @param {Object} handlers The app handlers: onTime, onPlay, onPause, onEnded, onSeeking.
 * @returns {Promise<Object>} The adapter: duration(), position(), seekTo(ms), rate().
 */
export const create = async(region, options, handlers) => {
    await loadApi();
    const iframe = region.querySelector('[data-region="sisplay-iframe"]');

    return new Promise((resolve) => {
        let poller = null;
        const player = new window.YT.Player(iframe, {
            events: {
                onReady: () => resolve({
                    duration: () => Promise.resolve(Math.round(player.getDuration() * 1000)),
                    position: () => player.getCurrentTime() * 1000,
                    seekTo: (ms) => player.seekTo(ms / 1000, true),
                    rate: () => player.getPlaybackRate() || 1,
                }),
                onStateChange: (event) => {
                    const states = window.YT.PlayerState;
                    const now = player.getCurrentTime() * 1000;
                    if (event.data === states.PLAYING) {
                        handlers.onPlay(now);
                        if (poller === null) {
                            poller = window.setInterval(() => handlers.onTime(player.getCurrentTime() * 1000), POLL_MS);
                        }
                        return;
                    }
                    if (poller !== null) {
                        window.clearInterval(poller);
                        poller = null;
                    }
                    if (event.data === states.ENDED) {
                        handlers.onEnded(now);
                    } else if (event.data === states.PAUSED) {
                        handlers.onPause(now);
                    }
                },
            },
        });
    });
};
