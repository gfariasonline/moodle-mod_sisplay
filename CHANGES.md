# Changelog

## 0.4.0 (alpha)

- Migration from SuperVideo, per course: new "SIS Play migration" screen (capabilities `mod/sisplay:migrate` and `moodle/course:manageactivities`), review and report, queued per-learner conversion of progress, completion and grades.
- References to the original activity (restrictions, completion and badge criteria, grade item) are repointed; the original is only hidden, never deleted.
- Undo with exact restoration of the previous state, confirmation when progress exists only in the new activity, and orphan handling.
- New progress field `legacygrade`: a migrated grade is never lowered by later recalculation.
- Privacy: the migration ledger (executor and learner ids in reports) is declared, exported and anonymised or removed on erasure.
- Not migratable: OTTFlix, Panda, Google Drive, `http` links and embeds, uploads without a file. Autoplay and markers are discarded with a warning.

## 0.3.0 (alpha)

- Moodle App support: course module handler, app template and tracking script (see README).
- The activity form detects the video duration (YouTube, Vimeo, direct links) and saves it, so a teacher no longer has to open the activity first.
- Fix: changing the video of an activity no longer keeps the duration of the previous video.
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

Not yet available: Moodle app rendering (`db/mobile.php`), Behat scenarios, form-time duration preview.
