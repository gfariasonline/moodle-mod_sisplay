# Changelog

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
