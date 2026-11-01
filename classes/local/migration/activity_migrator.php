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

namespace mod_sisplay\local\migration;

use cm_info;
use stdClass;

/**
 * Creates the SIS Play activity that replaces an original supervideo activity.
 *
 * The original is never deleted: it is hidden, and gives its idnumber to the new activity, only after
 * its previous state is stored in the ledger snapshot. Every step is idempotent, so a run that stopped
 * halfway can be repeated.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class activity_migrator {
    /**
     * Test seam: called inside the creation transaction, after the course module and the ledger link exist.
     *
     * Internal, tests only (phpcs rejects an @internal tag on a property): it proves that a failure at
     * that point leaves no orphan module behind.
     *
     * @var \Closure|null
     */
    public static ?\Closure $aftercreatehook = null;

    /**
     * Creates the new activity of a candidate, or returns the one already created.
     *
     * @param stdClass $candidate An item of {@see detector::list_candidates()}.
     * @param int $migrationid The ledger row id of the original course module.
     * @return cm_info The new activity.
     */
    public static function create_activity(stdClass $candidate, int $migrationid): cm_info {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/sisplay/lib.php');

        if (empty($candidate->mapping->migratable)) {
            throw new \coding_exception('The activity cannot be migrated: ' . $candidate->mapping->reason);
        }
        $row = $DB->get_record('sisplay_migration', ['id' => $migrationid], '*', MUST_EXIST);
        // The candidate may be stale: always work from the stored original.
        $old = $DB->get_record('course_modules', ['id' => $row->oldcmid], '*', MUST_EXIST);
        $supervideo = $DB->get_record('supervideo', ['id' => $old->instance], '*', MUST_EXIST);
        $course = get_course($old->course);

        // The state before any change; a key already stored is kept, so a rerun cannot overwrite it.
        ledger::add_snapshot($migrationid, 'visible', (int) $old->visible);
        ledger::add_snapshot($migrationid, 'visibleold', (int) $old->visibleold);
        ledger::add_snapshot($migrationid, 'visibleoncoursepage', (int) $old->visibleoncoursepage);
        ledger::add_snapshot($migrationid, 'idnumber', (string) $old->idnumber);
        $gradeitem = self::get_original_grade_item($old, $supervideo);
        ledger::add_snapshot($migrationid, 'gradeitemid', $gradeitem ? (int) $gradeitem->id : null);
        ledger::add_snapshot($migrationid, 'gradeitemidnumber', $gradeitem ? $gradeitem->idnumber : null);
        // Read before the original is hidden below: hiding it hides its grade item too.
        ledger::add_snapshot($migrationid, 'gradeitemhidden', $gradeitem ? (int) $gradeitem->hidden : null);
        $snapshot = ledger::get_snapshot($migrationid);

        $newcmid = 0;
        if ($row->newcmid && self::is_valid_new_cm((int) $row->newcmid, (int) $old->course)) {
            $newcmid = (int) $row->newcmid;
        } else {
            $newcmid = self::create_linked_cm($course, $old, $supervideo, $candidate->mapping, $snapshot, $migrationid);
        }

        $new = $DB->get_record('course_modules', ['id' => $newcmid], '*', MUST_EXIST);
        // Written once: also covers a run that stopped after the creation was committed.
        ledger::add_snapshot($migrationid, 'newavailability', $new->availability);
        self::copy_files($old, $supervideo, $new);
        self::copy_tags($old, $new);
        self::copy_competencies($old, $new);

        // The original gives up its idnumber and is hidden only now that everything else is in place.
        self::set_original_idnumber($old, $supervideo, '');
        if ((string) $snapshot['idnumber'] !== '') {
            set_coursemodule_idnumber($newcmid, $snapshot['idnumber']);
        }
        self::ensure_new_grade_item($new, $snapshot, $gradeitem);
        set_coursemodule_visible($old->id, 0);

        return get_fast_modinfo($course->id)->get_cm($newcmid);
    }

    /**
     * Whether a stored new course module id still is a usable SIS Play module of the course.
     *
     * @param int $cmid The course module id stored in the ledger.
     * @param int $courseid The course id.
     * @return bool
     */
    private static function is_valid_new_cm(int $cmid, int $courseid): bool {
        global $DB;

        $sql = "SELECT cm.id
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                 WHERE cm.id = :id AND cm.course = :course AND cm.deletioninprogress = 0";

        return $DB->record_exists_sql($sql, ['modname' => 'sisplay', 'id' => $cmid, 'course' => $courseid]);
    }

    /**
     * Creates the module, links it in the ledger and places it, all or nothing.
     *
     * A failure rolls everything back, so no orphan module is left for a rerun to duplicate.
     *
     * @param stdClass $course The course.
     * @param stdClass $old The original course module.
     * @param stdClass $supervideo The original instance.
     * @param stdClass $mapping The source_mapper result.
     * @param array $snapshot The stored state of the original.
     * @param int $migrationid The ledger row id.
     * @return int The new course module id.
     */
    private static function create_linked_cm(
        stdClass $course,
        stdClass $old,
        stdClass $supervideo,
        stdClass $mapping,
        array $snapshot,
        int $migrationid
    ): int {
        global $DB;

        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                // Inside the transaction: if the creation fails the original keeps its idnumber.
                self::set_original_idnumber($old, $supervideo, '');
                $newcmid = self::add_activity($course, $old, $supervideo, $mapping, $snapshot);
                $new = $DB->get_record('course_modules', ['id' => $newcmid], '*', MUST_EXIST);
                $DB->update_record('sisplay_migration', (object) [
                    'id' => $migrationid,
                    'oldinstance' => $old->instance,
                    'newcmid' => $newcmid,
                    'newinstance' => $new->instance,
                    'timemodified' => time(),
                ]);
                // Same restrictions as the original, so a video that was restricted is not exposed.
                $DB->set_field('course_modules', 'availability', $old->availability, ['id' => $newcmid]);
                ledger::add_snapshot($migrationid, 'newavailability', $old->availability);
                self::place_after($new, $old);
                if (self::$aftercreatehook) {
                    (self::$aftercreatehook)($newcmid);
                }
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        } catch (\Throwable $e) {
            // The rollback removed the module: forget what the course cache learned about it.
            rebuild_course_cache($course->id, true);
            throw $e;
        }
        rebuild_course_cache($course->id, true);

        return $newcmid;
    }

    /**
     * Adds the new course module and instance.
     *
     * @param stdClass $course The course.
     * @param stdClass $old The original course module.
     * @param stdClass $supervideo The original instance.
     * @param stdClass $mapping The source_mapper result.
     * @param array $snapshot The stored state of the original.
     * @return int The new course module id.
     */
    private static function add_activity(
        stdClass $course,
        stdClass $old,
        stdClass $supervideo,
        stdClass $mapping,
        array $snapshot
    ): int {
        global $DB;

        $sectionnumber = $DB->get_field('course_sections', 'section', ['id' => $old->section], MUST_EXIST);
        $durations = $DB->get_fieldset_select('supervideo_view', 'duration', 'cm_id = ?', [$old->id]);
        [$durationms, $durationstate] = source_mapper::provisional_duration($durations);

        $data = (object) [
            'modulename' => 'sisplay',
            'module' => $DB->get_field('modules', 'id', ['name' => 'sisplay'], MUST_EXIST),
            'course' => $course->id,
            'section' => $sectionnumber,
            'name' => $supervideo->name,
            'intro' => (string) $supervideo->intro,
            'introformat' => (int) $supervideo->introformat,
            'visible' => (int) $snapshot['visible'],
            'visibleoncoursepage' => (int) $snapshot['visibleoncoursepage'],
            'cmidnumber' => (string) $snapshot['idnumber'],
            'groupmode' => (int) $old->groupmode,
            'groupingid' => (int) $old->groupingid,
            'availabilityconditionsjson' => null,
            'completion' => (int) $old->completion,
            'completionview' => (int) $old->completionview,
            'completionexpected' => (int) $old->completionexpected,
            'sourcetype' => $mapping->sourcetype,
            'sourceref' => $mapping->sourceref,
            'sourcehash' => $mapping->sourcehash,
            'playersize' => $mapping->playersize,
            'showcontrols' => $mapping->showcontrols,
            'grade' => $mapping->grade,
            'completionpercent' => max(0, min(100, (int) $supervideo->completionpercent)),
            'durationms' => $durationms,
            'durationstate' => $durationstate,
        ];
        // Completion by grade is a core rule that sisplay supports; it needs a grade item in the new activity.
        if ($old->completiongradeitemnumber !== null && $mapping->grade > 0) {
            $data->completionusegrade = 1;
            $data->completionpassgrade = (int) $old->completionpassgrade;
        }
        $moduleinfo = add_moduleinfo($data, $course);

        return (int) $moduleinfo->coursemodule;
    }

    /**
     * Creates the grade item of a graded new activity now, instead of at its first grade, so that the repointing finds
     * it, even when no learner has a grade. It takes over the idnumber of the original grade item (which already gave
     * it up), its passing grade scaled to the new maximum, and the visibility the original item had before the
     * original was hidden. Idempotent: a rerun finds the item and leaves it as it is.
     *
     * @param stdClass $new The new course module.
     * @param array $snapshot The stored state of the original.
     * @param stdClass|null $original The original grade item (id, idnumber, hidden, gradepass, grademax), if any.
     */
    private static function ensure_new_grade_item(stdClass $new, array $snapshot, ?stdClass $original): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');

        $sisplay = $DB->get_record('sisplay', ['id' => $new->instance], '*', MUST_EXIST);
        if (empty($sisplay->grade) || $sisplay->grade <= 0) {
            return;
        }
        $params = [
            'courseid' => $new->course, 'itemtype' => 'mod', 'itemmodule' => 'sisplay',
            'iteminstance' => $new->instance, 'itemnumber' => 0,
        ];
        if (\grade_item::fetch($params)) {
            return;
        }
        $idnumber = (string) ($snapshot['gradeitemidnumber'] ?? '');
        if ($idnumber === '') {
            $idnumber = (string) ($snapshot['idnumber'] ?? '');
        }
        if ($idnumber !== '') {
            $sisplay->cmidnumber = $idnumber;
        }
        sisplay_grade_item_update($sisplay);

        $item = \grade_item::fetch($params);
        if (!$item) {
            return;
        }
        $item->hidden = self::new_grade_item_hidden($snapshot);
        if ($original && (float) $original->grademax > 0 && (float) $original->gradepass > 0) {
            $item->gradepass = min(
                (float) $item->grademax,
                (float) $original->gradepass * (float) $item->grademax / (float) $original->grademax
            );
        }
        $item->update('mod_sisplay');
    }

    /**
     * The visibility of the new grade item: the one of the original grade item before the original was hidden.
     *
     * Without that value (no original item, or a snapshot written before it was stored) the visibility of the original
     * module before the hiding decides.
     *
     * @param array $snapshot The stored state of the original.
     * @return int The value of grade_items.hidden.
     */
    public static function new_grade_item_hidden(array $snapshot): int {
        if (isset($snapshot['gradeitemhidden'])) {
            return (int) $snapshot['gradeitemhidden'];
        }

        return (int) ($snapshot['visible'] ?? 1) ? 0 : 1;
    }

    /**
     * Moves the new module to the position right after the original one.
     *
     * @param stdClass $new The new course module.
     * @param stdClass $old The original course module.
     */
    private static function place_after(stdClass $new, stdClass $old): void {
        global $DB;

        $section = $DB->get_record('course_sections', ['id' => $old->section], '*', MUST_EXIST);
        $sequence = array_values(array_filter(explode(',', (string) $section->sequence)));
        $position = array_search((string) $old->id, $sequence);
        if ($position === false || (string) $new->section !== (string) $old->section) {
            // The original is not in the section sequence (inconsistent data): keep the end-of-section position.
            return;
        }
        // There is no lock on the sequence: a migration is an administrative action run on one course at a time.
        // The sequence is edited directly: both modules are in the same section, so nothing else changes,
        // and moveto_module() is deprecated in Moodle 5.2 and needs the original in the course cache.
        $sequence = array_values(array_diff($sequence, [(string) $new->id]));
        $position = array_search((string) $old->id, $sequence);
        array_splice($sequence, $position + 1, 0, [(string) $new->id]);
        $DB->set_field('course_sections', 'sequence', implode(',', $sequence), ['id' => $section->id]);
        rebuild_course_cache($old->course, true);
    }

    /**
     * The grade item of the original activity, if it has one.
     *
     * @param stdClass $old The original course module.
     * @param stdClass $supervideo The original instance.
     * @return stdClass|null
     */
    private static function get_original_grade_item(stdClass $old, stdClass $supervideo): ?stdClass {
        global $DB;

        $item = $DB->get_record('grade_items', [
            'courseid' => $old->course,
            'itemtype' => 'mod',
            'itemmodule' => 'supervideo',
            'iteminstance' => $supervideo->id,
            'itemnumber' => 0,
        ], 'id, idnumber, hidden, gradepass, grademax');

        return $item ?: null;
    }

    /**
     * Sets the idnumber of the original module and of its grade item.
     *
     * @param stdClass $old The original course module.
     * @param stdClass $supervideo The original instance.
     * @param string $idnumber The new idnumber.
     */
    private static function set_original_idnumber(stdClass $old, stdClass $supervideo, string $idnumber): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');

        set_coursemodule_idnumber($old->id, $idnumber);
        $item = \grade_item::fetch([
            'courseid' => $old->course, 'itemtype' => 'mod', 'itemmodule' => 'supervideo',
            'iteminstance' => $supervideo->id, 'itemnumber' => 0,
        ]);
        $value = $idnumber === '' ? null : $idnumber;
        if ($item && $item->idnumber !== $value) {
            $item->idnumber = $value;
            $item->update('mod_sisplay');
        }
    }

    /**
     * Copies the uploaded video and the files of the description, when the new area is still empty.
     *
     * @param stdClass $old The original course module.
     * @param stdClass $supervideo The original instance.
     * @param stdClass $new The new course module.
     */
    private static function copy_files(stdClass $old, stdClass $supervideo, stdClass $new): void {
        global $DB;

        $storage = get_file_storage();
        $oldcontext = \context_module::instance($old->id);
        $newcontext = \context_module::instance($new->id);

        $areas = [['content', $supervideo->id, 0], ['intro', 0, 0]];
        foreach ($areas as [$area, $olditem, $newitem]) {
            // Per file, so a run that stopped halfway is completed by the next one; directories are skipped.
            foreach ($storage->get_area_files($oldcontext->id, 'mod_supervideo', $area, $olditem, 'id', false) as $file) {
                if (
                    $storage->file_exists(
                        $newcontext->id,
                        'mod_sisplay',
                        $area,
                        $newitem,
                        $file->get_filepath(),
                        $file->get_filename()
                    )
                ) {
                    continue;
                }
                $storage->create_file_from_storedfile([
                    'contextid' => $newcontext->id,
                    'component' => 'mod_sisplay',
                    'filearea' => $area,
                    'itemid' => $newitem,
                ], $file);
            }
        }

        $sisplay = $DB->get_record('sisplay', ['id' => $new->instance], '*', MUST_EXIST);
        $sisplay->coursemodule = $new->id;
        sisplay_sync_source_hash($sisplay);
    }

    /**
     * Copies the tags of the original module.
     *
     * @param stdClass $old The original course module.
     * @param stdClass $new The new course module.
     */
    private static function copy_tags(stdClass $old, stdClass $new): void {
        if (!\core_tag_tag::is_enabled('core', 'course_modules')) {
            return;
        }
        $tags = \core_tag_tag::get_item_tags_array('core', 'course_modules', $old->id);
        if ($tags) {
            $context = \context_module::instance($new->id);
            \core_tag_tag::set_item_tags('core', 'course_modules', $new->id, $context, array_values($tags));
        }
    }

    /**
     * Copies the competencies linked to the original module.
     *
     * @param stdClass $old The original course module.
     * @param stdClass $new The new course module.
     */
    private static function copy_competencies(stdClass $old, stdClass $new): void {
        if (!\core_competency\api::is_enabled()) {
            return;
        }
        $existing = [];
        foreach (\core_competency\api::list_course_module_competencies($new->id) as $link) {
            $existing[$link['competency']->get('id')] = true;
        }
        // The persistent is read directly: the original module may not be known to the course cache.
        $links = \core_competency\course_module_competency::get_records(['cmid' => $old->id], 'sortorder');
        foreach ($links as $link) {
            $competencyid = (int) $link->get('competencyid');
            if (isset($existing[$competencyid])) {
                continue;
            }
            \core_competency\api::add_competency_to_course_module($new->id, $competencyid);
            $outcome = (int) $link->get('ruleoutcome');
            if ($outcome === \core_competency\course_module_competency::OUTCOME_NONE) {
                continue;
            }
            foreach (\core_competency\api::list_course_module_competencies($new->id) as $item) {
                if ($item['competency']->get('id') == $competencyid) {
                    \core_competency\api::set_course_module_competency_ruleoutcome($item['coursemodulecompetency'], $outcome);
                }
            }
        }
    }
}
