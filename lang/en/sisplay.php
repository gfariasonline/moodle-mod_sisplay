<?php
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * English strings for the SIS Play module.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['blockeddomains'] = 'Blocked domains';
$string['blockeddomains_desc'] = 'Videos hosted on these domains, and on their subdomains, cannot be added to an activity. Enter one domain per line.';
$string['blockseek'] = 'Prevent skipping ahead';
$string['blockseek_help'] = 'When enabled, the player does not let the learner jump beyond the point already watched. This is only enforced in the player: the percentage watched is always computed by the server.';
$string['completiondetail:percent'] = 'Watch {$a}% of the video';
$string['completionpercent'] = 'Required percentage watched';
$string['completionpercent_help'] = 'The percentage of the video that the learner must have watched to complete the activity. Enter 0 to set no requirement.';
$string['completionpercentenabled'] = 'Require watched percentage';
$string['completionpercentrange'] = 'The percentage must be between 1 and 100.';
$string['durationpreview'] = 'Video duration';
$string['durationpreview_detected'] = 'Detected: {$a}. It will be saved with the activity.';
$string['durationpreview_failed'] = 'The duration could not be detected here. It will be set when you first open the activity.';
$string['durationpreview_measuring'] = 'Detecting the duration…';
$string['durationpreview_na'] = 'The duration will be set when you first open the activity.';
$string['embedhostnotallowed'] = 'A generic embed cannot point to this site, to localhost or to an IP address.';
$string['invalidsource'] = 'This is not a valid address or id for the selected video source. Direct links and embeds must use https.';
$string['maxspeedfactor'] = 'Maximum playback speed factor';
$string['maxspeedfactor_desc'] = 'The server accepts at most this many seconds of watched video for each second elapsed since the previous report (plus a small allowance). Higher values tolerate faster playback and slow networks but make forged progress easier.';
$string['migratealready'] = 'Already migrated';
$string['migratebeing'] = 'Being migrated';
$string['migratecolactivity'] = 'Activity';
$string['migratecolselect'] = 'Select';
$string['migratecolsource'] = 'Source';
$string['migratecolstate'] = 'Status';
$string['migratecolwhat'] = 'What happens';
$string['migrateconfirm'] = 'Confirm the migration';
$string['migrateconfirmbutton'] = 'Migrate';
$string['migrateconfirmtext'] = 'A SIS Play activity will be created for each activity below, with the progress, grades and completion of the learners. The original activity is hidden, not deleted, and you can undo the migration later. The work runs in the background.';
$string['migratedwarning_autoplaydiscarded'] = 'Autoplay is not supported by SIS Play and was discarded.';
$string['migratedwarning_markersdiscarded'] = 'Markers are not supported by SIS Play and were discarded.';
$string['migrateentryerror'] = '{$a->reason}: {$a->message}';
$string['migrateentryorphan'] = 'Course module {$a->cmid}: {$a->reason}';
$string['migrateentryuser'] = 'User {$a->userid}: {$a->detail}';
$string['migrateerrors'] = 'Errors';
$string['migratefailedlabel'] = 'Migration failed';
$string['migratefromsupervideo'] = 'Migrate from SuperVideo';
$string['migrateintro'] = 'Select the SuperVideo activities of this course to migrate to SIS Play. Activities that cannot be migrated are listed with the reason and stay as they are.';
$string['migratenoactivities'] = 'This course has no SuperVideo activities.';
$string['migratenotconfirmed'] = 'The migration was not confirmed and nothing was changed.';
$string['migratenothingselected'] = 'Select at least one activity that can be migrated.';
$string['migrateopennew'] = 'Open the SIS Play activity';
$string['migrateorphan_deletefailed'] = 'the new module could not be removed yet; undo again to retry';
$string['migrateorphan_manualcleanup'] = 'the new module must be removed by hand';
$string['migrateorphans'] = 'Modules left by an undo';
$string['migratequeued'] = 'The migration was queued and runs in the background. Reload this page to follow the status.';
$string['migratereason_blockeddomain'] = 'The video domain is blocked on this site.';
$string['migratereason_driveunsupported'] = 'Google Drive videos are not supported by SIS Play.';
$string['migratereason_insecureurl'] = 'Insecure address: only https is accepted.';
$string['migratereason_invalidsource'] = 'The video address or id is not valid.';
$string['migratereason_missingfile'] = 'The uploaded video file is missing from the file storage.';
$string['migratereason_ottflixunsupported'] = 'OTTFlix videos are not supported by SIS Play.';
$string['migratereason_pandaunsupported'] = 'Panda videos are not supported by SIS Play.';
$string['migratereason_unknownorigin'] = 'The video source is not recognised.';
$string['migratereportfor'] = 'Report of {$a}';
$string['migrateselected'] = 'Migrate selected activities';
$string['migratetablecaption'] = 'SuperVideo activities of the course';
$string['migratetask'] = 'Migrate the original video activities of a course';
$string['migrateunavailable'] = 'The SuperVideo plugin is not installed in a version this migration understands, so there is nothing to migrate.';
$string['migrateundo'] = 'Undo';
$string['migrateundoconfirm'] = 'The original activity will be shown again, the references will go back to it and the SIS Play activity will be removed. Undo this migration?';
$string['migrateundofailed'] = 'The migration could not be undone. Nothing was changed; see the report for details.';
$string['migrateundolocked'] = 'The migration is running or being undone. Try again in a moment.';
$string['migrateundoloss'] = '{$a} learner(s) have viewing progress that exists only in the SIS Play activity. It will be lost if you undo the migration. Undo anyway?';
$string['migrateundone'] = 'The migration was undone.';
$string['migrateundonothing'] = 'There is nothing to undo for this activity.';
$string['migrateundopartial'] = 'The migration was undone, but the SIS Play module could not be removed yet. Undo again to retry; see the report.';
$string['migrateunknownresult'] = 'The action ended with an unexpected result. Nothing more was done; check the report.';
$string['migratewarning_autoplaydiscarded'] = 'Autoplay is not supported by SIS Play and will be discarded.';
$string['migratewarning_gradeitem_still_counts'] = 'The grade item of the original activity still counts in the course total.';
$string['migratewarning_markersdiscarded'] = 'Markers are not supported by SIS Play and will be discarded.';
$string['migratewarning_repeated_call'] = 'The references were already repointed; ones added to the original afterwards were not.';
$string['migratewarning_single_gradeitem'] = 'Only one of the two activities has a grade item, so grades were not moved.';
$string['migratewillmigrate'] = 'Will be migrated';
$string['migratewillnot'] = 'Will not be migrated';
$string['migrationstate_done'] = 'Migrated';
$string['migrationstate_failed'] = 'Failed';
$string['migrationstate_planned'] = 'Planned';
$string['migrationstate_running'] = 'Running';
$string['migrationstate_skipped'] = 'Not migrated';
$string['migrationstate_undone'] = 'Undone';
$string['mobileembednote'] = 'This video is shown for viewing only; its progress cannot be tracked.';
$string['mobileerror_media'] = 'Media element error';
$string['mobileerror_start'] = 'Could not start the player';
$string['mobileerror_unknown'] = 'unknown';
$string['mobileerror_vimeo'] = 'Vimeo player error';
$string['mobileerror_youtube'] = 'YouTube player error';
$string['mobileplayererror'] = 'The video could not be started. Pull down to refresh the page and try again.';
$string['modulename'] = 'SIS Play';
$string['modulename_help'] = 'The SIS Play activity plays a video from YouTube, Vimeo, an uploaded file or a direct link, and records how much of it each learner has actually watched. The activity can be completed and graded from the percentage watched.';
$string['modulenameplural'] = 'SIS Play';
$string['nosisplays'] = 'There are no SIS Play activities in this course.';
$string['novideo'] = 'There is no video to play yet.';
$string['origin_migrated'] = 'Migrated';
$string['origin_tracked'] = 'Tracked';
$string['playersize'] = 'Player size';
$string['pluginadministration'] = 'SIS Play administration';
$string['pluginname'] = 'SIS Play';
$string['privacy:metadata:external:ip'] = 'The IP address of the learner, sent by the browser when the video is played.';
$string['privacy:metadata:external:referrer'] = 'The address of the page where the video is embedded, sent by the browser when the video is played.';
$string['privacy:metadata:external:thirdparty'] = 'When a video is played from a direct link, an m3u8 stream or a generic embed, the browser of the learner contacts the host of that video, which receives the learner IP address and the address of the page (referrer).';
$string['privacy:metadata:external:videoid'] = 'The identifier of the video that is played.';
$string['privacy:metadata:external:vimeo'] = 'When a Vimeo video is played, the browser contacts Vimeo, which receives the learner IP address, the address of the page and the video identifier.';
$string['privacy:metadata:external:youtube'] = 'When a YouTube video is played, the browser contacts YouTube, which provides the iframe API script and receives the learner IP address, the address of the page and the video identifier.';
$string['privacy:metadata:sisplay_migration'] = 'The plugin keeps a ledger of the course migrations, including who ran each one.';
$string['privacy:metadata:sisplay_migration:courseid'] = 'The course that was migrated.';
$string['privacy:metadata:sisplay_migration:newcmid'] = 'The course module created by the migration.';
$string['privacy:metadata:sisplay_migration:newinstance'] = 'The activity created by the migration.';
$string['privacy:metadata:sisplay_migration:oldcmid'] = 'The original course module that was migrated.';
$string['privacy:metadata:sisplay_migration:oldinstance'] = 'The original activity that was migrated.';
$string['privacy:metadata:sisplay_migration:reason'] = 'Why the migration was skipped or failed, if it was.';
$string['privacy:metadata:sisplay_migration:report'] = 'The migration report, which lists the ids of learners that need review or failed.';
$string['privacy:metadata:sisplay_migration:snapshot'] = 'The state of the original activity before the migration, used to undo it.';
$string['privacy:metadata:sisplay_migration:state'] = 'The state of the migration.';
$string['privacy:metadata:sisplay_migration:timecreated'] = 'When the migration was planned.';
$string['privacy:metadata:sisplay_migration:timemodified'] = 'When the migration was last updated.';
$string['privacy:metadata:sisplay_migration:userid'] = 'The user who ran the migration.';
$string['privacy:metadata:sisplay_progress'] = 'The plugin stores how much of each video a learner has watched.';
$string['privacy:metadata:sisplay_progress:batchids'] = 'The identifiers of the most recent progress batches, used to ignore repeated reports.';
$string['privacy:metadata:sisplay_progress:intervals'] = 'The merged watched intervals, in milliseconds.';
$string['privacy:metadata:sisplay_progress:lastbeat'] = 'The clock reading of the last accepted batch.';
$string['privacy:metadata:sisplay_progress:lastpositionms'] = 'The last playback position, used to resume.';
$string['privacy:metadata:sisplay_progress:legacycompleted'] = 'Whether the learner had completed the original activity before a migration.';
$string['privacy:metadata:sisplay_progress:legacygrade'] = 'The grade inherited from the original activity, if any.';
$string['privacy:metadata:sisplay_progress:origin'] = 'Whether the progress was tracked here or migrated.';
$string['privacy:metadata:sisplay_progress:percent'] = 'The watched percentage.';
$string['privacy:metadata:sisplay_progress:timecreated'] = 'When the progress row was created.';
$string['privacy:metadata:sisplay_progress:timemodified'] = 'When the progress row was last updated.';
$string['privacy:metadata:sisplay_progress:userid'] = 'The learner the progress belongs to.';
$string['privacy:metadata:sisplay_progress:watchedms'] = 'The total watched milliseconds.';
$string['progresslocktimeout'] = 'Your progress could not be saved at this moment because the activity is busy. Please try again shortly.';
$string['report'] = 'Reports';
$string['reportaverage'] = 'Average watched';
$string['reportbacktolist'] = 'Back to the list';
$string['reportcardsnote'] = 'The summary cards and the retention curve follow the group filter only; the table also follows the status filter.';
$string['reportcompleted'] = 'Completed';
$string['reportdetail'] = 'Detail';
$string['reportdownloadcsv'] = 'Download the report as CSV';
$string['reportfailedusers'] = 'Learners that could not be migrated';
$string['reportlastbeat'] = 'Last report';
$string['reportlinks'] = 'Links to the original activity';
$string['reportmapend'] = 'End (ms)';
$string['reportmaplabel'] = 'Watched intervals (the map is drawn when scripting is available).';
$string['reportmapstart'] = 'Start (ms)';
$string['reportmigrated'] = 'Learners migrated';
$string['reportnointervals'] = 'No progress recorded yet.';
$string['reportnotmigratable'] = 'Activities that cannot be migrated';
$string['reportofenrolled'] = 'of {$a} enrolled';
$string['reportopened'] = 'Opened the video';
$string['reportorigin'] = 'Origin';
$string['reportpercent'] = 'Watched %';
$string['reportposition'] = 'Last position';
$string['reportretention'] = 'Retention: how many learners watched each part of the video';
$string['reportretentionaria'] = 'Retention curve: {$a->first}% of the learners watched the start of the video and {$a->last}% the end; the lowest point is {$a->min}%.';
$string['reportretentioncaption'] = 'Percentage of the {$a} learners that watched each part of the video, from the start (left) to the end (right)';
$string['reportretentionnoduration'] = 'The retention curve needs the video duration, which is not known yet.';
$string['reportretentionnolearners'] = 'There are no learners to draw the retention curve for.';
$string['reportretentionrange'] = '(video length: {$a})';
$string['reportretentionseries'] = 'Learners who watched this part (%)';
$string['reportretentionyaxis'] = '% of the learners';
$string['reportreview'] = 'Learners to review';
$string['reportroleoverrides'] = 'Role overrides on the original activity';
$string['reportstatus'] = 'Status';
$string['reportstatusall'] = 'All';
$string['reportstatuscompleted'] = 'Completed';
$string['reportstatusinprogress'] = 'In progress';
$string['reportstatuslabel'] = '{$a->label}: {$a->count} ({$a->percent}%)';
$string['reportstatusnotstarted'] = 'Not started';
$string['reporttitle'] = 'Viewing report';
$string['reporttotaltime'] = 'Total watched time';
$string['reportuser'] = 'Learner';
$string['reportviewdetail'] = 'View';
$string['reportwarnings'] = 'Warnings';
$string['reportwatched'] = 'Watched time';
$string['resetprogress'] = 'Delete the viewing progress';
$string['scalesnotsupported'] = 'Scales are not supported. Use a point value.';
$string['showcontrols'] = 'Show player controls';
$string['showcontrols_help'] = 'When disabled, the video element hides its controls and a click plays or pauses it. For YouTube and Vimeo the player is asked to hide its controls; Vimeo only honours this for some accounts.';
$string['sisplay:addinstance'] = 'Add a new SIS Play activity';
$string['sisplay:migrate'] = 'Migrate SuperVideo activities to SIS Play';
$string['sisplay:view'] = 'View SIS Play activities';
$string['sisplay:viewreports'] = 'View the viewing reports of SIS Play activities';
$string['sourceblocked'] = 'Videos from this domain are not allowed on this site.';
$string['sourceblockedplayer'] = 'The domain of this video has been blocked by the site administrator, so it cannot be played.';
$string['sourcefile'] = 'Video file';
$string['sourcefile_required'] = 'Upload one video file.';
$string['sourceref'] = 'Video URL or id';
$string['sourceref_help'] = 'The address of the video, or its id for YouTube and Vimeo. Direct links and embeds must use https.';
$string['sourceref_required'] = 'Enter the video URL or id.';
$string['sourcetype'] = 'Video source';
$string['sourcetype_embed'] = 'Generic embed (view only, not tracked)';
$string['sourcetype_link'] = 'Direct link (mp4 or m3u8)';
$string['sourcetype_upload'] = 'Uploaded file';
$string['sourcetype_vimeo'] = 'Vimeo';
$string['sourcetype_youtube'] = 'YouTube';
$string['toomanysegments'] = 'Too many video segments in one request. The limit is {$a}.';
$string['videosection'] = 'Video';
$string['watchedmap'] = 'Watched parts of the video';
