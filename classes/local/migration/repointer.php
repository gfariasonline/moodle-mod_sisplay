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

use stdClass;

/**
 * Repoints the references to an original activity (restrictions, completion criteria, badges, grades) to the new one.
 *
 * Only references TO the original activity are changed and nothing is deleted. The complete previous state is saved
 * in the ledger snapshot, in the same transaction and before the first write, so a failure while saving it writes
 * nothing. The snapshot also keeps the availability JSON written by the repointing, which lets {@see self::restore()}
 * tell a restriction that was edited by hand since then.
 *
 * Snapshot keys: repoint_cm_availability_before/after, repoint_section_availability_before/after (maps of id to JSON,
 * "after" only for the ones that changed), repoint_criteria (rows of course_completion_criteria), repoint_badgeparams
 * (rows of badge_criteria_param) and repoint_gradeitems (fields of the old and of the new grade item).
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class repointer {
    /** @var \Closure|null Internal test hook, called just before the transaction commits. */
    public static ?\Closure $beforecommithook = null;

    /** @var string[] Grade item fields kept in the snapshot. */
    private const GRADE_FIELDS = [
        'id', 'categoryid', 'aggregationcoef', 'aggregationcoef2', 'weightoverride', 'hidden', 'itemnumber', 'sortorder',
    ];

    /**
     * Saves the snapshot and repoints every reference from the original activity to the new one.
     *
     * The call is idempotent: once a run finished, the snapshot holds the key "repointed" and later calls write nothing
     * but a "repeated_call" warning in the report, and return the summary of the first run. References to the original
     * that were added AFTER the first run are therefore not repointed. Inheritance of category, weights and flags always
     * uses the values of the old grade item kept in the snapshot, never the current ones.
     *
     * @param stdClass $migration The ledger row (id, courseid, oldcmid, newcmid, oldinstance, newinstance).
     * @return array Summary: availability (cms and sections changed), criteria, badgeparams, gradeitems, links, roleoverrides.
     */
    public function snapshot_and_repoint(stdClass $migration): array {
        global $DB;

        $this->load_libraries();
        if (empty($migration->newcmid)) {
            throw new \coding_exception('The new activity must exist before repointing');
        }
        $courseid = (int) $migration->courseid;
        $id = (int) $migration->id;

        $snapshot = ledger::get_snapshot($id);
        if (isset($snapshot['repointed'])) {
            $report = ledger::get_report($id);
            $codes = array_column($report['warnings'] ?? [], 'code');
            if (!in_array('repeated_call', $codes, true)) {
                ledger::add_report($id, 'warnings', [[
                    'code' => 'repeated_call',
                    'message' => 'The repointing already ran; references added to the original afterwards were not repointed.',
                ]]);
            }

            return $snapshot['repointed'];
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            $summary = $this->do_repoint($migration);
            if (self::$beforecommithook !== null) {
                (self::$beforecommithook)();
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        } finally {
            $this->refresh_caches($courseid);
        }

        return $summary;
    }

    /**
     * Does the work of {@see self::snapshot_and_repoint()} inside its transaction.
     *
     * @param stdClass $migration The ledger row.
     * @return array The summary.
     */
    private function do_repoint(stdClass $migration): array {
        global $DB;

        $courseid = (int) $migration->courseid;
        $oldcmid = (int) $migration->oldcmid;
        $newcmid = (int) $migration->newcmid;
        $id = (int) $migration->id;

        $cmbefore = $this->availability_map('course_modules', $courseid);
        $sectionbefore = $this->availability_map('course_sections', $courseid);
        $criteria = $this->find_criteria($courseid, $oldcmid);
        $params = $this->find_badge_params($oldcmid);

        // Everything is saved before the first write.
        ledger::add_snapshot($id, 'repoint_cm_availability_before', $cmbefore);
        ledger::add_snapshot($id, 'repoint_section_availability_before', $sectionbefore);
        ledger::add_snapshot($id, 'repoint_criteria', array_values($criteria));
        ledger::add_snapshot($id, 'repoint_badgeparams', array_values($params));
        ledger::add_snapshot($id, 'repoint_gradeitems', $this->find_grade_items($migration));
        // The values of the old grade item come from the snapshot, never from the database.
        $gradeitems = ledger::get_snapshot($id)['repoint_gradeitems'];
        $both = !empty($gradeitems['old']) && !empty($gradeitems['new']);

        rebuild_course_cache($courseid, true);
        \core_availability\info::update_dependency_id_across_course($courseid, 'course_modules', $oldcmid, $newcmid);
        if ($both) {
            \core_availability\info::update_dependency_id_across_course(
                $courseid,
                'grade_items',
                $gradeitems['old']['id'],
                $gradeitems['new']['id']
            );
        }
        $cmafter = $this->changed($cmbefore, $this->availability_map('course_modules', $courseid));
        $sectionafter = $this->changed($sectionbefore, $this->availability_map('course_sections', $courseid));
        ledger::add_snapshot($id, 'repoint_cm_availability_after', $cmafter);
        ledger::add_snapshot($id, 'repoint_section_availability_after', $sectionafter);

        foreach ($criteria as $row) {
            $DB->update_record('course_completion_criteria', (object) [
                'id' => $row->id,
                'module' => 'sisplay',
                'moduleinstance' => $newcmid,
            ]);
        }
        foreach ($params as $row) {
            $DB->update_record('badge_criteria_param', $this->repointed_param($row, $oldcmid, $newcmid));
        }

        $warnings = [];
        if ($both) {
            $newhidden = activity_migrator::new_grade_item_hidden(ledger::get_snapshot($id));
            $warnings = $this->move_grade_item($gradeitems, $newhidden);
            ledger::add_snapshot($id, 'repoint_gradeitems_after', [
                'old' => $this->read_grade_fields((int) $gradeitems['old']['id']),
                'new' => $this->read_grade_fields((int) $gradeitems['new']['id']),
            ]);
        } else if (!empty($gradeitems['old']) || !empty($gradeitems['new'])) {
            $warnings[] = [
                'code' => 'single_gradeitem',
                'message' => 'Only one of the two grade items exists, so grades and grade restrictions were not repointed.',
            ];
        }
        $links = $this->find_links($courseid, $oldcmid);
        $overrides = $this->find_role_overrides($oldcmid);
        ledger::set_report($id, 'links', $links);
        ledger::set_report($id, 'roleoverrides', $overrides);
        ledger::set_report($id, 'warnings', $warnings);

        $summary = [
            'availability' => ['cms' => array_keys($cmafter), 'sections' => array_keys($sectionafter)],
            'criteria' => count($criteria),
            'badgeparams' => count($params),
            'gradeitems' => $both && !$warnings,
            'links' => count($links),
            'roleoverrides' => count($overrides),
        ];
        ledger::add_snapshot($id, 'repointed', $summary);

        return $summary;
    }

    /**
     * Puts back what the snapshot keeps. An item changed by someone since the repointing is not written.
     *
     * @param stdClass $migration The ledger row.
     * @return array restored (whether a snapshot existed) and conflicts (list of type, id and reason).
     */
    public function restore(stdClass $migration): array {
        global $DB;

        $this->load_libraries();
        $snapshot = ledger::get_snapshot((int) $migration->id);
        if (!array_key_exists('repoint_cm_availability_before', $snapshot)) {
            return ['restored' => false, 'conflicts' => []];
        }
        $courseid = (int) $migration->courseid;
        $oldcmid = (int) $migration->oldcmid;
        $newcmid = (int) $migration->newcmid;
        $conflicts = [];

        $transaction = $DB->start_delegated_transaction();
        try {
            $tables = ['cm' => 'course_modules', 'section' => 'course_sections'];
            $keys = ['cm' => 'repoint_cm_availability', 'section' => 'repoint_section_availability'];
            foreach ($tables as $type => $table) {
                $before = $snapshot[$keys[$type] . '_before'] ?? [];
                foreach ($snapshot[$keys[$type] . '_after'] ?? [] as $rowid => $after) {
                    $current = $DB->get_field($table, 'availability', ['id' => $rowid], IGNORE_MISSING);
                    if ($current === false) {
                        $conflicts[] = ['type' => $type, 'id' => (int) $rowid, 'reason' => 'missing'];
                    } else if ($current !== $after) {
                        $conflicts[] = ['type' => $type, 'id' => (int) $rowid, 'reason' => 'edited'];
                    } else {
                        $DB->set_field($table, 'availability', $before[$rowid] ?? null, ['id' => $rowid]);
                    }
                }
            }
            foreach ($snapshot['repoint_criteria'] ?? [] as $row) {
                $current = $DB->get_record('course_completion_criteria', ['id' => $row['id']]);
                if (!$current || $current->module !== 'sisplay' || (int) $current->moduleinstance !== $newcmid) {
                    $conflicts[] = ['type' => 'criterion', 'id' => (int) $row['id'], 'reason' => $current ? 'edited' : 'missing'];
                    continue;
                }
                $DB->update_record('course_completion_criteria', (object) [
                    'id' => $row['id'],
                    'module' => $row['module'],
                    'moduleinstance' => $row['moduleinstance'],
                ]);
            }
            foreach ($snapshot['repoint_badgeparams'] ?? [] as $row) {
                $expected = $this->repointed_param((object) $row, $oldcmid, $newcmid);
                $current = $DB->get_record('badge_criteria_param', ['id' => $row['id']]);
                if (!$current || $current->name !== $expected->name || (string) $current->value !== (string) $expected->value) {
                    $conflicts[] = ['type' => 'badgeparam', 'id' => (int) $row['id'], 'reason' => $current ? 'edited' : 'missing'];
                    continue;
                }
                $DB->update_record('badge_criteria_param', (object) [
                    'id' => $row['id'], 'name' => $row['name'], 'value' => $row['value'],
                ]);
            }
            $items = $snapshot['repoint_gradeitems'] ?? [];
            $itemsafter = $snapshot['repoint_gradeitems_after'] ?? [];
            if (!empty($items['old']) && !empty($items['new']) && $itemsafter) {
                foreach (['new', 'old'] as $side) {
                    $fields = $items[$side];
                    $item = \grade_item::fetch(['id' => $fields['id']]);
                    if (!$item) {
                        $conflicts[] = ['type' => 'gradeitem', 'id' => (int) $fields['id'], 'reason' => 'missing'];
                    } else if (!$this->grade_fields_equal($this->read_grade_fields((int) $fields['id']), $itemsafter[$side])) {
                        $conflicts[] = ['type' => 'gradeitem', 'id' => (int) $fields['id'], 'reason' => 'edited'];
                    } else {
                        $this->apply_grade_fields($item, $fields);
                    }
                }
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        } finally {
            $this->refresh_caches($courseid);
        }

        return ['restored' => true, 'conflicts' => $conflicts];
    }

    /**
     * Loads the core libraries that define the constants and classes used here.
     */
    private function load_libraries(): void {
        global $CFG;

        require_once($CFG->libdir . '/gradelib.php');
        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->dirroot . '/lib/badgeslib.php');
    }

    /**
     * The availability JSON of all modules or sections of the course.
     *
     * @param string $table course_modules or course_sections.
     * @param int $courseid The course.
     * @return array Map of id to JSON (null when empty).
     */
    private function availability_map(string $table, int $courseid): array {
        global $DB;

        $map = [];
        foreach ($DB->get_records($table, ['course' => $courseid], 'id', 'id, availability') as $row) {
            $map[(int) $row->id] = $row->availability;
        }

        return $map;
    }

    /**
     * The entries of the second map whose value differs from the first.
     *
     * @param array $before Map before.
     * @param array $after Map after.
     * @return array The changed entries, with the "after" value.
     */
    private function changed(array $before, array $after): array {
        $changed = [];
        foreach ($after as $id => $json) {
            if (array_key_exists($id, $before) && $before[$id] !== $json) {
                $changed[$id] = $json;
            }
        }

        return $changed;
    }

    /**
     * The activity completion criteria of the course that point to the original.
     *
     * @param int $courseid The course.
     * @param int $oldcmid The original course module.
     * @return array Rows (id, module, moduleinstance) keyed by id.
     */
    private function find_criteria(int $courseid, int $oldcmid): array {
        global $DB;

        $rows = $DB->get_records('course_completion_criteria', [
            'course' => $courseid,
            'criteriatype' => COMPLETION_CRITERIA_TYPE_ACTIVITY,
            'module' => 'supervideo',
            'moduleinstance' => $oldcmid,
        ], 'id', 'id, module, moduleinstance');
        $result = [];
        foreach ($rows as $row) {
            $result[$row->id] = $row;
        }

        return $result;
    }

    /**
     * The badge criteria parameters that name the original module.
     *
     * @param int $oldcmid The original course module.
     * @return array Rows (id, critid, name, value) keyed by id.
     */
    private function find_badge_params(int $oldcmid): array {
        global $DB;

        return $DB->get_records_sql(
            "SELECT p.id, p.critid, p.name, p.value
               FROM {badge_criteria_param} p
               JOIN {badge_criteria} c ON c.id = p.critid
              WHERE c.criteriatype = :type AND (p.name = :module OR p.name = :bydate)
           ORDER BY p.id",
            [
                'type' => BADGE_CRITERIA_TYPE_ACTIVITY,
                'module' => 'module_' . $oldcmid,
                'bydate' => 'bydate_' . $oldcmid,
            ]
        );
    }

    /**
     * The new content of a badge parameter row: module_ changes name and value, bydate_ only the name.
     *
     * @param stdClass $row The parameter row as it was.
     * @param int $oldcmid The original course module.
     * @param int $newcmid The new course module.
     * @return stdClass The row to write.
     */
    private function repointed_param(stdClass $row, int $oldcmid, int $newcmid): stdClass {
        $new = (object) ['id' => $row->id, 'name' => $row->name, 'value' => $row->value];
        if ($row->name === 'module_' . $oldcmid) {
            $new->name = 'module_' . $newcmid;
            $new->value = $newcmid;
        } else if ($row->name === 'bydate_' . $oldcmid) {
            $new->name = 'bydate_' . $newcmid;
        }

        return $new;
    }

    /**
     * The grade fields of the old and of the new grade item (null for one that does not exist).
     *
     * @param stdClass $migration The ledger row.
     * @return array Keys old and new.
     */
    private function find_grade_items(stdClass $migration): array {
        global $DB;

        $find = function (string $module, int $instance) use ($DB, $migration): ?array {
            $row = $DB->get_record('grade_items', [
                'courseid' => $migration->courseid,
                'itemtype' => 'mod',
                'itemmodule' => $module,
                'iteminstance' => $instance,
                'itemnumber' => 0,
            ], implode(', ', self::GRADE_FIELDS));

            return $row ? (array) $row : null;
        };

        return [
            'old' => $find('supervideo', (int) $migration->oldinstance),
            'new' => $find('sisplay', (int) $migration->newinstance),
        ];
    }

    /**
     * Reads the snapshot fields of a grade item from the database.
     *
     * @param int $itemid The grade item.
     * @return array The fields.
     */
    private function read_grade_fields(int $itemid): array {
        global $DB;

        return (array) $DB->get_record('grade_items', ['id' => $itemid], implode(', ', self::GRADE_FIELDS), MUST_EXIST);
    }

    /**
     * Whether two field maps agree on category, extra credit, hidden and weights.
     *
     * The automatic weight (aggregationcoef2 without weightoverride) is recalculated by the core and is not compared.
     *
     * @param array $current The current fields.
     * @param array $expected The fields written by the repointing.
     * @return bool
     */
    private function grade_fields_equal(array $current, array $expected): bool {
        $names = ['categoryid', 'aggregationcoef', 'weightoverride', 'hidden'];
        if ((int) $expected['weightoverride'] !== 0) {
            $names[] = 'aggregationcoef2';
        }
        foreach ($names as $name) {
            if (abs((float) $current[$name] - (float) $expected[$name]) > 0.00001) {
                return false;
            }
        }

        return true;
    }

    /**
     * Takes the old grade item out of the course total and gives its place to the new one.
     *
     * The new item gets category and weights of the old one as saved in the snapshot. Its visibility is the one the old
     * item had before the original was hidden (the snapshot of the repointing is taken after that). The old item is removed
     * from the aggregation only where the core allows it without deleting anything: Natural (weight overridden to 0)
     * and Weighted mean of grades (weight 0). For any other method the old item keeps counting, and a warning says so.
     * It is always hidden.
     *
     * @param array $items Old and new field maps from the snapshot.
     * @param int $newhidden The visibility for the new item.
     * @return array Warnings for the report.
     */
    private function move_grade_item(array $items, int $newhidden): array {
        $new = \grade_item::fetch(['id' => $items['new']['id']]);
        $old = \grade_item::fetch(['id' => $items['old']['id']]);
        if (!$new || !$old) {
            return [];
        }
        $this->apply_grade_fields($new, [
            'categoryid' => (int) $items['old']['categoryid'],
            'aggregationcoef' => $items['old']['aggregationcoef'],
            'aggregationcoef2' => $items['old']['aggregationcoef2'],
            'weightoverride' => $items['old']['weightoverride'],
            'hidden' => $newhidden,
        ]);

        $category = \grade_category::fetch(['id' => $items['old']['categoryid']]);
        $aggregation = $category ? (int) $category->aggregation : -1;
        $fields = ['hidden' => $items['old']['hidden'] ?: 1];
        $warnings = [];
        if ($aggregation === GRADE_AGGREGATE_SUM) {
            $fields += ['aggregationcoef' => 0, 'aggregationcoef2' => 0, 'weightoverride' => 1];
        } else if ($aggregation === GRADE_AGGREGATE_WEIGHTED_MEAN) {
            $fields += ['aggregationcoef' => 0];
        } else {
            $warnings[] = [
                'code' => 'gradeitem_still_counts',
                'message' => 'The aggregation method of the category cannot exclude the old grade item without deleting it: '
                    . 'it was only hidden and still counts in the course total. The teacher should review the gradebook.',
            ];
        }
        $this->apply_grade_fields($old, $fields);

        return $warnings;
    }

    /**
     * Sets the aggregation fields and category of a grade item and saves it.
     *
     * @param \grade_item $item The grade item.
     * @param array $fields Values for categoryid, aggregationcoef, aggregationcoef2, weightoverride and hidden.
     */
    private function apply_grade_fields(\grade_item $item, array $fields): void {
        if (isset($fields['categoryid']) && (int) $item->categoryid !== (int) $fields['categoryid']) {
            $item->set_parent((int) $fields['categoryid'], false);
        }
        foreach (['aggregationcoef', 'aggregationcoef2', 'weightoverride', 'hidden'] as $name) {
            if (array_key_exists($name, $fields)) {
                $item->$name = $fields[$name];
            }
        }
        $item->update('mod_sisplay');
    }

    /**
     * Rebuilds the course cache and clears the course completion cache.
     *
     * With an outer transaction open the caches are cleared at the end of the request instead, so they are never
     * rebuilt from data that is not committed yet.
     *
     * @param int $courseid The course.
     */
    private function refresh_caches(int $courseid): void {
        global $DB;

        if ($DB->is_transaction_started()) {
            \core_shutdown_manager::register_function([self::class, 'clear_caches'], [$courseid]);
            return;
        }
        self::clear_caches($courseid);
    }

    /**
     * Rebuilds the course cache and clears the course completion cache.
     *
     * @param int $courseid The course.
     */
    public static function clear_caches(int $courseid): void {
        rebuild_course_cache($courseid, true);
        \cache::make('core', 'coursecompletion')->purge();
    }

    /**
     * Lists the course texts that link to the original activity. Nothing is rewritten.
     *
     * @param int $courseid The course.
     * @param int $oldcmid The original course module.
     * @return array Entries with module, cmid (or sectionid) and field.
     */
    private function find_links(int $courseid, int $oldcmid): array {
        global $DB;

        $needle = 'mod/supervideo/view.php?';
        $pattern = '~mod/supervideo/view\.php\?(?:\w+=\w*(?:&amp;|&))*id=' . $oldcmid . '(?!\d)~';
        $manager = $DB->get_manager();
        $entries = [];

        $cms = $DB->get_records_sql(
            "SELECT cm.id, cm.instance, m.name AS modname
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module
              WHERE cm.course = :course AND cm.deletioninprogress = 0
           ORDER BY cm.id",
            ['course' => $courseid]
        );
        $bymodule = [];
        foreach ($cms as $cm) {
            $bymodule[$cm->modname][$cm->instance] = $cm->id;
        }
        foreach ($bymodule as $modname => $instances) {
            foreach (['intro', 'content'] as $field) {
                if (
                    !$manager->table_exists($modname)
                    || !$manager->field_exists($modname, $field)
                ) {
                    continue;
                }
                $rows = $DB->get_records_select(
                    $modname,
                    'course = :course AND ' . $DB->sql_like($field, ':needle'),
                    ['course' => $courseid, 'needle' => '%' . $DB->sql_like_escape($needle) . '%'],
                    'id',
                    "id, $field"
                );
                foreach ($rows as $row) {
                    if (isset($instances[$row->id]) && preg_match($pattern, (string) $row->$field)) {
                        $entries[] = ['module' => $modname, 'cmid' => (int) $instances[$row->id], 'field' => $field];
                    }
                }
            }
        }
        $sections = $DB->get_records_select(
            'course_sections',
            'course = :course AND ' . $DB->sql_like('summary', ':needle'),
            ['course' => $courseid, 'needle' => '%' . $DB->sql_like_escape($needle) . '%'],
            'id',
            'id, summary'
        );
        foreach ($sections as $section) {
            if (preg_match($pattern, (string) $section->summary)) {
                $entries[] = ['module' => 'section', 'sectionid' => (int) $section->id, 'field' => 'summary'];
            }
        }

        return $entries;
    }

    /**
     * Lists the role overrides defined in the context of the original activity. They are not copied or removed.
     *
     * @param int $oldcmid The original course module.
     * @return array Entries with roleid, capability and permission.
     */
    private function find_role_overrides(int $oldcmid): array {
        global $DB;

        $context = \context_module::instance($oldcmid, IGNORE_MISSING);
        if (!$context) {
            return [];
        }
        $entries = [];
        $rows = $DB->get_records('role_capabilities', ['contextid' => $context->id], 'id', 'id, roleid, capability, permission');
        foreach ($rows as $row) {
            $entries[] = [
                'roleid' => (int) $row->roleid,
                'capability' => $row->capability,
                'permission' => (int) $row->permission,
            ];
        }

        return $entries;
    }
}
