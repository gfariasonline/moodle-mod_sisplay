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
 * Measures the duration of the video chosen in the activity form, so it is saved with the activity.
 *
 * It only fills two hidden fields (durationms, durationmeasured); the server decides what to keep. When the
 * duration cannot be measured here (uploads, embeds, blocked players, network), the activity is saved without
 * it and the duration is set the first time a teacher opens the activity.
 *
 * @module     mod_sisplay/preview_duration
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {get_strings as getStrings} from 'core/str';
import {load} from 'mod_sisplay/script_loader';

const YT_API_URL = 'https://www.youtube.com/iframe_api';
const TIMEOUT = 15000;
const DEBOUNCE = 700;
const YOUTUBE_ID = /^[A-Za-z0-9_-]{11}$/;

/**
 * Reads a YouTube id, or an address that carries one.
 *
 * @param {string} value The typed value.
 * @returns {Object|null}
 */
const parseYouTube = (value) => {
    if (YOUTUBE_ID.test(value)) {
        return {kind: 'youtube', id: value};
    }
    try {
        const url = new URL(value);
        const parts = url.pathname.split('/');
        let id = '';
        if (url.hostname === 'youtu.be') {
            id = parts[1] || '';
        } else if (/(^|\.)youtube(-nocookie)?\.com$/.test(url.hostname)) {
            id = url.searchParams.get('v') || (['embed', 'shorts', 'live', 'v'].includes(parts[1]) ? parts[2] || '' : '');
        }
        return YOUTUBE_ID.test(id) ? {kind: 'youtube', id} : null;
    } catch (e) {
        return null;
    }
};

/**
 * Reads a Vimeo id, or an address that carries one (and the unlisted hash, when present).
 *
 * @param {string} value The typed value.
 * @returns {Object|null}
 */
const parseVimeo = (value) => {
    if (/^\d+$/.test(value)) {
        return {kind: 'vimeo', id: value, hash: ''};
    }
    try {
        const url = new URL(value);
        const match = url.pathname.match(/\/(\d+)(?:\/([0-9a-f]+))?/i);
        if (!/(^|\.)vimeo\.com$/.test(url.hostname) || !match) {
            return null;
        }
        return {kind: 'vimeo', id: match[1], hash: match[2] || url.searchParams.get('h') || ''};
    } catch (e) {
        return null;
    }
};

/**
 * Reads a direct https link to a media file.
 *
 * @param {string} value The typed value.
 * @returns {Object|null}
 */
const parseLink = (value) => {
    try {
        const url = new URL(value);
        return url.protocol === 'https:' ? {kind: 'media', url: url.href, hls: /\.m3u8$/i.test(url.pathname)} : null;
    } catch (e) {
        return null;
    }
};

/**
 * Reads what the teacher typed into something the matching player can load; null when it is not measurable.
 *
 * @param {string} type The source type.
 * @param {string} raw The typed value.
 * @returns {Object|null}
 */
export const parseSource = (type, raw) => {
    const value = raw.trim();
    const parsers = {youtube: parseYouTube, vimeo: parseVimeo, link: parseLink};

    return value !== '' && parsers[type] ? parsers[type](value) : null;
};

/**
 * Rejects when the promise does not settle in time.
 *
 * @param {Promise} promise The work.
 * @returns {Promise}
 */
const withTimeout = (promise) => Promise.race([
    promise,
    new Promise((resolve, reject) => window.setTimeout(() => reject(new Error('timeout')), TIMEOUT)),
]);

/**
 * Loads the YouTube iframe API from the official address, once.
 *
 * @returns {Promise}
 */
const loadYouTubeApi = () => {
    if (window.YT && window.YT.Player) {
        return Promise.resolve();
    }
    return new Promise((resolve, reject) => {
        const previous = window.onYouTubeIframeAPIReady;
        window.onYouTubeIframeAPIReady = () => {
            if (previous) {
                previous();
            }
            resolve();
        };
        const script = document.createElement('script');
        script.src = YT_API_URL;
        script.onerror = () => reject(new Error('YouTube API failed to load'));
        document.head.appendChild(script);
    });
};

/**
 * Measures the duration with the player of the source.
 *
 * @param {Object} source The parsed source.
 * @param {Object} libs The packaged library URLs.
 * @param {HTMLElement} holder An off-screen element to build the player in.
 * @param {Function[]} cleanups Receives the functions that dispose of what was built.
 * @returns {Promise<number>} The duration in milliseconds.
 */
const measure = async(source, libs, holder, cleanups) => {
    if (source.kind === 'youtube') {
        await loadYouTubeApi();
        const target = document.createElement('div');
        holder.appendChild(target);
        return new Promise((resolve, reject) => {
            const player = new window.YT.Player(target, {
                videoId: source.id,
                events: {
                    onReady: () => resolve(Math.round(player.getDuration() * 1000)),
                    onError: () => reject(new Error('YouTube error')),
                },
            });
            cleanups.push(() => player.destroy());
        });
    }

    if (source.kind === 'vimeo') {
        await load(libs.vimeo);
        const config = source.hash
            ? {url: 'https://vimeo.com/' + source.id + '/' + source.hash}
            : {id: parseInt(source.id, 10)};
        const player = new window.Vimeo.Player(holder, config);
        cleanups.push(() => player.destroy());
        return Math.round(await player.getDuration() * 1000);
    }

    const video = document.createElement('video');
    video.preload = 'metadata';
    video.muted = true;
    holder.appendChild(video);
    if (source.hls && !video.canPlayType('application/vnd.apple.mpegurl')) {
        await load(libs.hls);
        const hls = new window.Hls();
        hls.loadSource(source.url);
        hls.attachMedia(video);
        cleanups.push(() => hls.destroy());
    } else {
        video.src = source.url;
    }
    return new Promise((resolve, reject) => {
        video.addEventListener('loadedmetadata', () => {
            resolve(Number.isFinite(video.duration) ? Math.round(video.duration * 1000) : 0);
        }, {once: true});
        video.addEventListener('error', () => reject(new Error('media error')), {once: true});
    });
};

/**
 * Formats milliseconds as h:mm:ss or m:ss.
 *
 * @param {number} ms Milliseconds.
 * @returns {string}
 */
const format = (ms) => {
    const total = Math.round(ms / 1000);
    const h = Math.floor(total / 3600);
    const m = Math.floor((total % 3600) / 60);
    const s = String(total % 60).padStart(2, '0');
    return h > 0 ? h + ':' + String(m).padStart(2, '0') + ':' + s : m + ':' + s;
};

/**
 * Wires the form.
 *
 * @param {Object} libs The packaged library URLs (hls, vimeo).
 */
export const init = async(libs) => {
    const typeField = document.getElementById('id_sourcetype');
    const refField = document.getElementById('id_sourceref');
    const msField = document.querySelector('input[name="durationms"]');
    const measuredField = document.querySelector('input[name="durationmeasured"]');
    const status = document.querySelector('[data-region="sisplay-duration-status"]');
    if (!typeField || !refField || !msField || !measuredField || !status) {
        return;
    }

    const [measuring, detected, failed, notAvailable] = await getStrings([
        {key: 'durationpreview_measuring', component: 'mod_sisplay'},
        {key: 'durationpreview_detected', component: 'mod_sisplay', param: '{{DURATION}}'},
        {key: 'durationpreview_failed', component: 'mod_sisplay'},
        {key: 'durationpreview_na', component: 'mod_sisplay'},
    ]);

    let run = 0;
    let timer = null;
    let cleanups = [];

    const dispose = () => {
        cleanups.forEach((fn) => {
            try {
                fn();
            } catch (e) {
                // Nothing left to clean.
            }
        });
        cleanups = [];
    };

    const set = (ms, text) => {
        msField.value = ms > 0 ? String(ms) : '0';
        measuredField.value = ms > 0 ? '1' : '0';
        status.textContent = text;
    };

    const update = async() => {
        const mine = ++run;
        dispose();
        const source = parseSource(typeField.value, refField.value);
        if (!source) {
            set(0, notAvailable);
            return;
        }
        set(0, measuring);

        const holder = document.createElement('div');
        holder.style.cssText = 'position:absolute;left:-9999px;width:320px;height:180px;overflow:hidden';
        holder.setAttribute('aria-hidden', 'true');
        document.body.appendChild(holder);
        try {
            const ms = await withTimeout(measure(source, libs, holder, cleanups));
            if (mine === run) {
                set(ms, ms > 0 ? detected.replace('{{DURATION}}', format(ms)) : failed);
            }
        } catch (e) {
            if (mine === run) {
                set(0, failed);
            }
        } finally {
            dispose();
            holder.remove();
        }
    };

    const schedule = () => {
        window.clearTimeout(timer);
        timer = window.setTimeout(update, DEBOUNCE);
    };
    typeField.addEventListener('change', schedule);
    refField.addEventListener('input', schedule);
    refField.addEventListener('change', schedule);

    // An existing activity keeps its verified duration; only measure when there is none yet.
    if (parseInt(msField.value, 10) > 0) {
        status.textContent = detected.replace('{{DURATION}}', format(parseInt(msField.value, 10)));
    } else {
        update();
    }
};
