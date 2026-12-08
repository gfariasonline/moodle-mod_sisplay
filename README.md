# SIS Play (mod_sisplay)

**SIS Play** is a Moodle activity module that embeds a video and records how much of it each learner actually watched. A teacher can require a minimum percentage of the video for completion and for a grade, and can follow every learner in a report tab, also available through web services.

## Key Features

*   **Flexible video sources**: YouTube, Vimeo, an uploaded file, a direct mp4 or m3u8 (HLS) link, or a generic embed (shown only, not tracked).
*   **Watched map**: the browser reports the intervals that were played; the server merges them, so skipping ahead or replaying does not inflate progress. The learner sees a bar with the parts already watched.
*   **Resume playback**: the player returns to the point where the learner stopped.
*   **Completion by percentage**: set the percentage of the video required for the activity to be completed (0 disables the rule).
*   **Grade**: optionally grade the activity from the watched percentage; the grade goes to the gradebook.
*   **Playback control**: optionally block skipping ahead of the watched point and hide the player controls; choose the player size (16:9, 4:3, 21:9, 1:1).
*   **Reports tab**: summary cards, a retention chart, the learners by status and a table by learner, with filters, CSV download and the watched map of each learner.
*   **Web service**: the report data through three read-only functions (see below).
*   **Moodle app**: the activity opens and tracks progress in the official Moodle app (tested with Moodle App 5.2.1 on Android; see [Moodle app](#moodle-app)).
*   **Migration from SuperVideo**: converts SuperVideo activities and learner progress, with undo.
*   **Languages**: English and Brazilian Portuguese.

## How to Use It

### 1. Adding the activity

1. In your course, turn on **Edit mode**, click **Add an activity or resource** and choose **SIS Play**.
2. Enter a name and, in **Video source**, choose YouTube, Vimeo, an uploaded file, a direct link (mp4 or m3u8) or a generic embed, then enter the link or upload the file. When the video is a YouTube, Vimeo or direct link, the form detects its duration ("Detected: m:ss"); otherwise the duration is measured the first time a teacher opens the activity. Until it is known the percentage is zero and nothing completes.
3. Optionally choose **Player size**, tick **Prevent skipping ahead** and decide whether to **Show player controls**.

### 2. Setting up completion and grade

1. In **Activity completion**, set **Completion tracking** to *Show activity as complete when conditions are met*, tick **Require watched percentage** and enter the **Required percentage watched** (for example `80`; 0 sets no requirement).
2. To grade the activity, set the maximum grade in the **Grade** section. The grade follows the watched percentage and goes to the gradebook.
3. Save. The activity completes for each learner when the percentage is reached.

### 3. Accessing the reports

As a user with the capability `mod/sisplay:viewreports` (teachers and managers by default), open the activity and click **Reports** in its tabs. See [Reports](#reports).

## What the plugin verifies, and what it does not

The server merges the intervals per learner, limits the credit of each report by the time elapsed since the previous one (times `maxspeedfactor`, default 2.5), ignores repeated batches and keeps one row per learner and activity.

It does **not** promise:

- It cannot prove a person was paying attention, or stop a determined user who plays the video without watching it. Progress is plausible, not proven.
- "Block skipping ahead" works in the player interface only; the server does not enforce it.
- Generic embeds are displayed only and are not tracked.

## Reports

Users with `mod/sisplay:viewreports` see a **Reports** tab in the activity:

- **Summary cards**: learners who opened the video, who completed it, the average watched percentage and the total watched time.
- **Retention chart**: the share of the learners that watched each part of the video, calculated from the watched intervals (a part counts for a learner when at least half of it was watched). It needs the video duration.
- **Status chart**: the learners that have not started, are in progress or completed.
- **Table by learner**: watched percentage, watched time, last position, completion, origin and last report. Click a learner to see the map of the watched intervals.
- **Filters and export**: filter by group (respecting separate groups) and by status (not started, in progress, completed) and download the result as CSV. The cards and charts follow the group filter; the table and the CSV follow both filters.

Only active enrolments that can view the activity are counted (so teachers who can view it are counted too). If the activity has no completion tracking, the completed column, card and filter are not shown. A learner counts as completed when Moodle marks the activity as complete, including by passing grade.

## Web service

The report data is available through three read-only functions, for any external service you create under *Site administration > Server > Web services > External services* (add the functions to the service and create a token for a user). They are not part of the Moodle app service. The caller needs `mod/sisplay:viewreports` in the activity, and the same rules of the Reports tab apply: active enrolments only, and separate groups are respected, so a teacher restricted to their groups gets nothing for another group.

| Function | Parameters | Returns |
|---|---|---|
| `mod_sisplay_get_report_summary` | `cmid`, `groupid` (0 = all) | `enrolled`, `opened`, `completionenabled`, `completed`, `completedpercent`, `averagepercent`, `watchedms` |
| `mod_sisplay_get_report_learners` | `cmid`, `groupid`, `status` (`all`, `notstarted`, `inprogress`, `completed`), `page`, `perpage` (1 to 100, default 20) | `learners[]` (`userid`, `fullname`, `percent`, `watchedms`, `lastpositionms`, `completed`, `origin`, `lastbeat`, `status`), `total`, `page`, `perpage`, `completionenabled` |
| `mod_sisplay_get_report_retention` | `cmid`, `groupid` | `durationms`, `buckets`, `learners`, `values[]` (the learners that watched each part; empty when the duration is unknown) |

Notes: `cmid` is the course module id of the SIS Play activity; `watchedms` and `lastpositionms` are in milliseconds and `lastbeat` is a Unix time in seconds (0 if none). `completed` is returned only when the activity has completion tracking, and the `completed` status filter is rejected otherwise. Example (REST):

```
https://your-moodle/webservice/rest/server.php?wstoken=TOKEN&moodlewsrestformat=json
    &wsfunction=mod_sisplay_get_report_learners&cmid=123&status=inprogress&page=0&perpage=50
```

## Global settings

Administrators find the settings under *Site administration > Plugins > Activity modules > SIS Play*: the speed factor (the maximum seconds of video credited per second elapsed between two reports) and the domain blocklist. The blocklist applies to every source type (for YouTube and Vimeo it blocks `youtube.com` and `vimeo.com`), both when an activity is saved and when it is shown: an existing activity whose domain was added to the list later no longer plays the video and shows a message instead. For a generic embed, the site's own host, `localhost` (and its subdomains) and IP addresses are always refused. Direct links are not subject to that rule. Teachers choose the player options, the required percentage and the grade in each activity.

## Moodle app

SIS Play ships a Moodle App add-on (`db/mobile.php`), so the activity opens and tracks progress in the official app without any extra plugin. Learners see the player and the watched map; progress is sent as batches of watched segments, and what is still pending is sent when the app goes to the background or the learner leaves the page.

- Tested: Moodle App 5.2.1 on Android (emulator) with YouTube, Vimeo, uploaded or direct mp4 and HLS (m3u8).
- YouTube and Vimeo are created with the providers' SDKs inside the page (the app rewrites iframe URLs and would break them); a generic embed is shown but not tracked.
- HLS uses the packaged hls.js, which needs the video host to allow cross-origin requests (CORS). Playback may be slow on emulators.
- The add-on uses four web service functions, which are part of the official Moodle mobile service (`db/services.php`, so no extra service is needed for the app):

| Function | Parameters | What it does | Capability |
|---|---|---|---|
| `mod_sisplay_save_progress` | `cmid`, `batchid`, `segments[]` (`start`, `end`), `positionms` | Records a batch of watched segments for the current user; returns `percent`, `accepted`, `completed`, `positionms`. | `mod/sisplay:view` |
| `mod_sisplay_get_state` | `cmid` | Returns the progress of the current user: `intervals[]`, `percent`, `positionms`, `durationms`, `durationstate`. | `mod/sisplay:view` |
| `mod_sisplay_set_duration` | `cmid`, `durationms` | Stores the verified duration measured by the player of a teacher. | `moodle/course:manageactivities` |
| `mod_sisplay_view_sisplay` | `cmid` | Triggers the course module viewed event and updates the completion "viewed" state; returns `status`, `warnings`. | `mod/sisplay:view` |

- A site whose address is `localhost` does not work in the app. After you change the add-on, the app may keep serving the old version until its cache is cleared; raise `version.php` when you change it.

## Requirements

Moodle 4.5 or later (tested up to 5.3), PHP as required by that Moodle version.

## Installation

Copy the plugin to `mod/sisplay` (or `public/mod/sisplay` on Moodle 5.1+), then visit *Site administration > Notifications*. To use the web service, enable web services and create an external service with the functions above.

## Third-party libraries

Packaged and listed in `thirdpartylibs.xml`; nothing is loaded from a CDN except the YouTube iframe API.

- hls.js 1.7.4 (Apache-2.0)
- Vimeo Player SDK 2.30.4 (MIT)

## Migrating from SuperVideo

Teachers with the capabilities `mod/sisplay:migrate` (editing teachers and managers by default; it carries the data loss risk flag) and `moodle/course:manageactivities` get a "SIS Play migration" item in the course menu when the course has SuperVideo activities. The plugin only reads the SuperVideo tables; it never changes SuperVideo data.

**What is migrated**

- Per activity: a new SIS Play activity with the same name, section, position, source, completion rules and grade settings. The original activity is hidden (its visibility is the only thing changed on it) and **is never deleted**.
- Learner progress: converted to watched intervals (origin "migrated"), with the completion state and the grade the learner already had.
- References to the original activity (availability restrictions of other activities and sections, course completion criteria, badge criteria) are pointed at the new one. The previous state is stored so that it can be restored exactly.

**What is not migrated**

- Sources that SIS Play does not support: OTTFlix, Panda Video, Google Drive, `http` (non-https) links and embeds, and uploaded files whose file is missing from storage. These activities are listed as not migratable, with the reason, and nothing is converted; the original stays untouched.
- Discarded with a warning in the report: the autoplay setting and markers.

**How progress is converted**

- The conversion is conservative. SuperVideo stores 100 percentage buckets (as a JSON list padded at index 0 or as an object), so each bucket becomes a watched interval of one hundredth of the duration. Keys outside the valid range are discarded, and a learner whose data looks inconsistent (very different durations between rows, or a suspicious map) is listed in a "needs review" section of the report and gets no credit instead of an inflated one.
- The duration is taken from the most frequent duration recorded by SuperVideo and marked as provisional until the first teacher visit or the player verifies it. If the recorded durations diverge a lot, the duration stays unknown.
- Legacy grade: the grade a learner had in the original activity is kept in the new `legacygrade` field. The final grade is the higher of that value and the calculated one, so a recalculation (for example once the duration is verified) never lowers a migrated grade or revokes a migrated completion.

**Undoing a migration**

The report page has an "Undo" button per migrated activity. It restores the references and the visibility from the stored snapshot and removes the new activity (the course recycle bin keeps a backup, when enabled). Limits:

- If learners have progress that exists only in the new activity (tracked after the migration), the undo shows the loss and requires an explicit confirmation; without it nothing is deleted. The original activity never receives the progress made in the new one.
- If the new activity cannot be removed (a locked or failing deletion), it is kept hidden, listed as an orphan in the report and the result is "partial"; a later undo retries it, or it can be removed manually (the report marks it as needing manual cleanup).
- Settings edited by hand after the migration are not detected, so review the references after an undo.

## Privacy

The plugin stores, per learner and activity, the watched intervals, watched time, percentage and last position. It implements the Moodle privacy API (export and deletion). The migration ledger stores the user who ran each migration (exported, and anonymised when that user is erased) and the ids of learners listed in a migration report (removed when the learner is erased). Migrated progress rows can carry an inherited `legacygrade`, which is exported and deleted with the rest of the progress.

Playing a YouTube or Vimeo video makes the learner's browser contact that service, which receives the learner's IP address, the address of the page and the video identifier; YouTube also provides the iframe API script. For direct links, m3u8 streams and generic embeds, the browser contacts the host of the video, which receives the IP address and the page address (declared as a generic external location). Besides the watched data, the export includes the creation and modification dates, the identifiers of the latest progress batches and whether the learner had completed the original activity before a migration. YouTube is loaded through `youtube-nocookie.com`. Declared in the privacy metadata.

## License

GPL v3 or later. Copyright 2026 GFARIAS.
