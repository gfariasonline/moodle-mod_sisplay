# SIS Play (mod_sisplay)

A Moodle video activity that records how much of the video each learner actually watched, and can complete the activity and grade it from that.

## Description

Learners watch a video from YouTube, Vimeo, an uploaded file, a direct mp4/m3u8 link, or a generic embed. While they watch, the browser reports the intervals played; the server merges them, so skipping ahead or replaying does not inflate progress. A teacher sets the percentage required for completion and can read a per-learner report.

What the server verifies: intervals are merged per learner, credit per report is limited by the time elapsed since the previous one (times `maxspeedfactor`, default 2.5), repeated batches are ignored, and one row exists per learner and activity.

What the plugin does **not** promise:

- It cannot prove a person was paying attention, or stop a determined user who plays the video without watching it. Progress is plausible, not proven.
- "Block skipping ahead" works in the player interface only; the server does not enforce it.
- Generic embeds are displayed only and are not tracked.
- The duration is measured by a player in the teacher's browser: in the activity form when the video is a YouTube, Vimeo or direct link (shown as "Detected: m:ss"), otherwise the first time a teacher opens the activity. Until it is known the percentage is zero and nothing completes; once it is set, learners' percentages, completion and grades are recomputed.
- Moodle app: see the section below. YouTube playback inside the iOS app was not verified (YouTube may refuse some embeds there); iOS was not tested at all.

## Moodle app

SIS Play ships a Moodle App add-on (`db/mobile.php`), so the activity opens and tracks progress in the official app without any extra plugin. Learners see the player and the watched map; progress is sent as batches of watched segments, and what is still pending is sent when the app goes to the background or the learner leaves the page.

- Tested: Moodle App 5.2.1 on Android (emulator) with YouTube, Vimeo, uploaded or direct mp4 and HLS (m3u8). Not tested: iOS, the app 5.1.x, a physical device, offline use.
- YouTube and Vimeo are created with the providers' SDKs inside the page (the app rewrites iframe URLs and would break them); a generic embed is shown but not tracked.
- HLS uses the packaged hls.js, which needs the video host to allow cross-origin requests (CORS). Playback may be slow on emulators.
- A site whose address is `localhost` does not work in the app. After you change the add-on, the app may keep serving the old version until its cache is cleared; raise `version.php` when you change it.

## Requirements

Moodle 4.5 or later (tested up to 5.3), PHP as required by that Moodle version.

## Installation

Copy the plugin to `mod/sisplay` (or `public/mod/sisplay` on Moodle 5.1+), then visit *Site administration > Notifications*. Settings are under *Site administration > Plugins > Activity modules > SIS Play* (speed factor and domain blocklist).

## Third-party libraries

Packaged and listed in `thirdpartylibs.xml`; nothing is loaded from a CDN except the YouTube iframe API.

- hls.js 1.7.4 (Apache-2.0)
- Vimeo Player SDK 2.30.4 (MIT)

## Privacy

The plugin stores, per learner and activity, the watched intervals, watched time, percentage and last position. It implements the Moodle privacy API (export and deletion).

Playing a YouTube or Vimeo video makes the learner's browser contact that service, which receives the learner's IP address and the video identifier. YouTube is loaded through `youtube-nocookie.com`. Declared in the privacy metadata.

## Development

Source in `amd/src`; rebuild with `npx grunt amd --root=mod/sisplay` from a Moodle checkout. Tests: `vendor/bin/phpunit --testsuite mod_sisplay_testsuite`.

## License

GPL v3 or later. Copyright 2026 GFARIAS.
