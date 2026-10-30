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
 * Adapter for the Vimeo player SDK (packaged with the plugin, never loaded from a CDN).
 *
 * @module     mod_sisplay/player_vimeo
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {load} from 'mod_sisplay/script_loader';

/**
 * Connects to the Vimeo iframe of the region.
 *
 * @param {HTMLElement} region The player region.
 * @param {Object} options Page options (libs).
 * @param {Object} handlers The app handlers: onTime, onPlay, onPause, onEnded, onSeeking.
 * @returns {Promise<Object>} The adapter: duration(), position(), seekTo(ms), rate().
 */
export const create = async(region, options, handlers) => {
    const iframe = region.querySelector('[data-region="sisplay-iframe"]');
    await load(options.libs.vimeo);
    const player = new window.Vimeo.Player(iframe);

    let position = 0;
    let rate = 1;
    player.on('timeupdate', (data) => {
        position = data.seconds * 1000;
        handlers.onTime(position);
    });
    player.on('play', (data) => handlers.onPlay(data.seconds * 1000));
    player.on('pause', (data) => handlers.onPause(data.seconds * 1000));
    player.on('ended', (data) => handlers.onEnded(data.seconds * 1000));
    player.on('seeked', (data) => handlers.onSeeking(data.seconds * 1000));
    player.on('playbackratechange', (data) => {
        rate = data.playbackRate;
    });

    return {
        duration: () => player.getDuration().then((seconds) => Math.round(seconds * 1000)),
        position: () => position,
        seekTo: (ms) => player.setCurrentTime(ms / 1000),
        rate: () => rate,
    };
};
