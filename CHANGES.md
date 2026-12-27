# Changelog

## 0.5.3 (stable)

- Moodle 5.0 added to the automated tests (4.5, 5.0, 5.1, 5.2 and 5.3, with MariaDB and PostgreSQL).
- Version 2026122700 with an empty upgrade step.

## 0.5.2 (stable)

- Declares the supported Moodle versions (`$plugin->supported`, 4.5 to 5.3).
- Publishing to the camp registry: `.camp/listing.yml`, screenshots and a release workflow; `.gitattributes` keeps development files out of the release ZIP.
- Repository: GPL v3 `LICENSE` file; the README notes the platform the Moodle App support was tested on.
- Version 2026120800 with an empty upgrade step.

## 0.5.1 (stable)

- Fix: restoring a backup with user data no longer fails or collides when a learner is not part of the restore; that progress row is skipped.
- Privacy: all columns of the progress table and of the migration ledger are declared and exported (dates as readable dates); the generic external location for direct links, m3u8 and embeds (IP address and referrer) is declared, and YouTube is declared as also providing the iframe API script.
- Setting the duration (web service and the "can set" option of the player) now requires `moodle/course:manageactivities` instead of `mod/sisplay:addinstance`.
- Generic embed: the site's own host, `localhost` (and its subdomains) and IP addresses are rejected, with a specific message in the form. Direct links are unchanged. Embeds stored before this change are no longer shown.
- The domain blocklist now also applies when an activity is shown (web and Moodle App): an existing activity whose domain was blocked later does not play and shows a message.
- Fix: loading the HLS and Vimeo scripts at the same time could leave the global AMD `define` in the wrong state; the loader now counts the loads in progress. `amd/build` rebuilt.
- Moodle App: the diagnostic messages of the player come translated from the server, the description files are returned to the app, and a message is shown when the video cannot be played; the add-on style version was raised.
- Deleting an activity keeps the migration ledger row that points to it on purpose, so that the migration can still be undone (covered by a test).
- Version 2026110900 with an empty upgrade step.
- Documentation: web service functions of the Moodle App, blocklist and embed rules.

## 0.5.0 (stable)

- The viewing report is now a "Reports" tab of the activity: summary cards (learners who opened the video, completed, average watched, total watched time), two core charts (retention: how many learners watched each part of the video; learners by status) and the table by learner.
- New status filter (not started, in progress, completed) next to the group filter; the CSV export follows both filters. Without completion tracking the completed column, card and filter are hidden.
- Web service: `mod_sisplay_get_report_summary`, `mod_sisplay_get_report_learners` and `mod_sisplay_get_report_retention`, for any external service (they need `mod/sisplay:viewreports` and respect separate groups).
- Brazilian Portuguese translation (`lang/pt_br`).
- Fix: learners without a group were shown to a teacher restricted to groups who belongs to none, the learner detail page ignored groups and suspended enrolments, and learners who completed by grade were not counted as completed.
- Fix: the report table class could not be loaded on Moodle 4.5 (method name clash with the core table).

## 0.4.0 (alpha)

- Migration from SuperVideo, per course: new "SIS Play migration" screen (capabilities `mod/sisplay:migrate` and `moodle/course:manageactivities`), review and report, queued per-learner conversion of progress, completion and grades.
- References to the original activity (restrictions, completion and badge criteria, grade item) are repointed; the original is only hidden, never deleted.
- Undo with exact restoration of the previous state, confirmation when progress exists only in the new activity, and orphan handling.
- New progress field `legacygrade`: a migrated grade is never lowered by later recalculation.
- Privacy: the migration ledger (executor and learner ids in reports) is declared, exported and anonymised or removed on erasure.
- Not migratable: OTTFlix, Panda, Google Drive, `http` links and embeds, uploads without a file. Autoplay and markers are discarded with a warning.

## 0.3.0 (alpha)

- The activity form detects the video duration (YouTube, Vimeo, direct links) and saves it, so a teacher no longer has to open the activity first.
- Fix: changing the video of an activity no longer keeps the duration of the previous video.

## 0.2.0 (alpha)

- Moodle App support: course module handler, app template and tracking script (see README).
- Fix: the app script accepts options that the app already parsed.

## 0.1.1 (alpha)

- Fix: setting the duration (teacher's first visit) now also updates the completion state of learners who had already watched enough.
- New settings: player size (16:9, 4:3, 21:9, 1:1) and show player controls (click plays or pauses when hidden).
- Fix: progress batches no longer leave 1 ms gaps; the tracker uses the logged-in ajax endpoint.

## 0.1.0 (alpha)

- Video activity with five sources: YouTube, Vimeo (including unlisted links with hash), uploaded file, direct link (mp4 and m3u8) and generic embed (display only).
- Server-verified progress: the browser reports watched intervals; the server merges them, limits credit by elapsed time and ignores repeated batches.
- Completion rule "watch at least N percent" and optional grade (percentage times maximum grade).
- Teacher report with group filter, paging, CSV export and per-learner interval map.
- Backup and restore, course reset, privacy provider.
- Packaged hls.js 1.7.4 and Vimeo Player SDK 2.30.4.
