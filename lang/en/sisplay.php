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
$string['invalidsource'] = 'This is not a valid address or id for the selected video source. Direct links and embeds must use https.';
$string['maxspeedfactor'] = 'Maximum playback speed factor';
$string['maxspeedfactor_desc'] = 'The server accepts at most this many seconds of watched video for each second elapsed since the previous report (plus a small allowance). Higher values tolerate faster playback and slow networks but make forged progress easier.';
$string['mobileembednote'] = 'This video is shown for viewing only; its progress cannot be tracked.';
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
$string['privacy:metadata:external:videoid'] = 'The identifier of the video that is played.';
$string['privacy:metadata:external:vimeo'] = 'When a Vimeo video is played, the browser contacts Vimeo, which receives the learner IP address and the video identifier.';
$string['privacy:metadata:external:youtube'] = 'When a YouTube video is played, the browser contacts YouTube, which receives the learner IP address and the video identifier.';
$string['privacy:metadata:sisplay_progress'] = 'The plugin stores how much of each video a learner has watched.';
$string['privacy:metadata:sisplay_progress:intervals'] = 'The merged watched intervals, in milliseconds.';
$string['privacy:metadata:sisplay_progress:lastbeat'] = 'The clock reading of the last accepted batch.';
$string['privacy:metadata:sisplay_progress:lastpositionms'] = 'The last playback position, used to resume.';
$string['privacy:metadata:sisplay_progress:origin'] = 'Whether the progress was tracked here or migrated.';
$string['privacy:metadata:sisplay_progress:percent'] = 'The watched percentage.';
$string['privacy:metadata:sisplay_progress:timecreated'] = 'When the progress row was created.';
$string['privacy:metadata:sisplay_progress:timemodified'] = 'When the progress row was last updated.';
$string['privacy:metadata:sisplay_progress:userid'] = 'The learner the progress belongs to.';
$string['privacy:metadata:sisplay_progress:watchedms'] = 'The total watched milliseconds.';
$string['progresslocktimeout'] = 'Your progress could not be saved at this moment because the activity is busy. Please try again shortly.';
$string['report'] = 'Viewing report';
$string['reportbacktolist'] = 'Back to the list';
$string['reportcompleted'] = 'Completed';
$string['reportdetail'] = 'Detail';
$string['reportdownloadcsv'] = 'Download the report as CSV';
$string['reportlastbeat'] = 'Last report';
$string['reportmapend'] = 'End (ms)';
$string['reportmaplabel'] = 'Watched intervals (the map is drawn when scripting is available).';
$string['reportmapstart'] = 'Start (ms)';
$string['reportnointervals'] = 'No progress recorded yet.';
$string['reportorigin'] = 'Origin';
$string['reportpercent'] = 'Watched %';
$string['reportposition'] = 'Last position';
$string['reporttitle'] = 'Viewing report';
$string['reportuser'] = 'Learner';
$string['reportviewdetail'] = 'View';
$string['reportwatched'] = 'Watched time';
$string['resetprogress'] = 'Delete the viewing progress';
$string['scalesnotsupported'] = 'Scales are not supported. Use a point value.';
$string['showcontrols'] = 'Show player controls';
$string['showcontrols_help'] = 'When disabled, the video element hides its controls and a click plays or pauses it. For YouTube and Vimeo the player is asked to hide its controls; Vimeo only honours this for some accounts.';
$string['sisplay:addinstance'] = 'Add a new SIS Play activity';
$string['sisplay:view'] = 'View SIS Play activities';
$string['sisplay:viewreports'] = 'View the viewing reports of SIS Play activities';
$string['sourceblocked'] = 'Videos from this domain are not allowed on this site.';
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
