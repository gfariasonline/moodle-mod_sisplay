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

namespace mod_sisplay\output;

use mod_sisplay\local\migration\detector;
use mod_sisplay\local\migration\engine;
use mod_sisplay\local\migration\ledger;
use renderable;
use renderer_base;
use stdClass;
use templatable;

/**
 * The data of the migration screen: the activities of the course, what happens to each, and the reports.
 *
 * Names go through format_string without escaping (the template escapes them once); the text of the original
 * plugin is never output as HTML.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class migration_page implements renderable, templatable {
    /** @var stdClass The course. */
    private stdClass $course;

    /**
     * Creates the page.
     *
     * @param stdClass $course The course.
     */
    public function __construct(stdClass $course) {
        $this->course = $course;
    }

    /**
     * The entries of the original activities of the course.
     *
     * @return stdClass[]
     */
    public function candidates(): array {
        return $this->export_candidates();
    }

    /**
     * Exports the data for the template.
     *
     * @param renderer_base $output The renderer.
     * @return stdClass
     */
    public function export_for_template(renderer_base $output): stdClass {
        $unavailable = !detector::is_available();
        $candidates = $unavailable ? [] : $this->export_candidates();

        return (object) [
            'courseid' => (int) $this->course->id,
            'unavailable' => $unavailable,
            'hascandidates' => !empty($candidates),
            'hasselectable' => (bool) array_filter($candidates, static fn($candidate) => $candidate->selectable),
            'candidates' => $candidates,
            'actionurl' => (new \moodle_url('/mod/sisplay/migrate.php'))->out(false),
            'sesskey' => sesskey(),
        ];
    }

    /**
     * Builds the entry of each original activity.
     *
     * @return stdClass[]
     */
    private function export_candidates(): array {
        global $DB;

        if (!detector::is_available()) {
            return [];
        }
        $rows = $DB->get_records('sisplay_migration', ['courseid' => $this->course->id], '', 'oldcmid, id, state, newcmid');
        $context = \context_course::instance($this->course->id);
        $list = [];
        foreach (detector::list_candidates((int) $this->course->id) as $candidate) {
            $row = $rows[$candidate->cm->id] ?? null;
            $state = $row->state ?? '';
            $mapping = $candidate->mapping;
            $reportdata = $row ? $this->export_report((int) $row->id) : null;
            $orphans = $reportdata ? !empty($reportdata->orphans) : false;
            $newcmid = (int) ($row->newcmid ?? 0);
            $list[] = (object) [
                'cmid' => (int) $candidate->cm->id,
                'name' => format_string($candidate->supervideo->name, true, ['context' => $context, 'escape' => false]),
                'sourcelabel' => (string) $candidate->supervideo->origem,
                'migratable' => (bool) $mapping->migratable,
                'selectable' => $mapping->migratable && !in_array($state, [ledger::DONE, ledger::RUNNING], true),
                'reasontext' => $mapping->migratable ? '' : $this->reason_text((string) $mapping->reason),
                'whatlabel' => $this->what_label((bool) $mapping->migratable, $state),
                'whatclass' => $this->what_class($state),
                'warnings' => array_map(
                    fn($code) => (object) ['text' => $this->warning_text((string) $code, $state === ledger::DONE)],
                    $mapping->warnings
                ),
                'hasstate' => $row !== null,
                'statelabel' => $row ? get_string('migrationstate_' . $row->state, 'mod_sisplay') : '',
                'newurl' => $newcmid && $state === ledger::DONE
                    ? (new \moodle_url('/mod/sisplay/view.php', ['id' => $newcmid]))->out(false) : '',
                'migrationid' => $row ? (int) $row->id : 0,
                'canundo' => $row && (
                    $state === ledger::DONE
                    || ($state === ledger::FAILED && $newcmid > 0)
                    || ($state === ledger::UNDONE && $orphans)
                ),
                'hasreport' => $reportdata !== null && $reportdata->hascontent,
                'report' => $reportdata,
            ];
        }

        return $list;
    }

    /**
     * Builds the report of a migration from the engine.
     *
     * @param int $migrationid The ledger row id.
     * @return stdClass
     */
    private function export_report(int $migrationid): stdClass {
        $report = engine::report($migrationid);
        $user = fn(array $item, string $detail) => (object) [
            'text' => get_string(
                'migrateentryuser',
                'mod_sisplay',
                ['userid' => (int) ($item['userid'] ?? 0), 'detail' => $detail]
            ),
        ];
        $result = (object) [
            'migrated' => $report['migrated'],
            'review' => array_map(
                fn($item) => $user($item, implode(', ', array_map('strval', (array) ($item['reasons'] ?? [])))),
                $report['review']
            ),
            'notmigratable' => array_map(
                fn($item) => (object) ['text' => $this->reason_text((string) ($item['reason'] ?? ''))],
                $report['notmigratable']
            ),
            'warnings' => array_map(
                fn($item) => (object) ['text' => $this->report_warning_text($item)],
                $report['warnings']
            ),
            'linkscount' => count($report['links']),
            'roleoverridescount' => count($report['roleoverrides']),
            'failedusers' => array_map(
                fn($item) => $user($item, (string) ($item['reason'] ?? '')),
                $report['failedusers']
            ),
            'errors' => array_map(
                fn($item) => (object) ['text' => get_string('migrateentryerror', 'mod_sisplay', [
                    'reason' => (string) ($item['reason'] ?? ''),
                    'message' => (string) ($item['message'] ?? ''),
                ])],
                $report['errors']
            ),
            'orphans' => array_map(
                fn($item) => (object) ['text' => get_string('migrateentryorphan', 'mod_sisplay', [
                    'cmid' => (int) ($item['cmid'] ?? 0),
                    'reason' => $this->orphan_text((string) ($item['reason'] ?? '')),
                ])],
                $report['orphans']
            ),
        ];
        $result->hasreview = !empty($result->review);
        $result->hasnotmigratable = !empty($result->notmigratable);
        $result->haswarnings = !empty($result->warnings);
        $result->hasfailedusers = !empty($result->failedusers);
        $result->haserrors = !empty($result->errors);
        $result->hasorphans = !empty($result->orphans);
        $result->haslinks = $result->linkscount > 0;
        $result->hasroleoverrides = $result->roleoverridescount > 0;
        $result->hascontent = $result->migrated > 0 || $result->hasreview || $result->hasnotmigratable
            || $result->haswarnings || $result->hasfailedusers || $result->haserrors || $result->hasorphans
            || $result->haslinks || $result->hasroleoverrides;

        return $result;
    }

    /**
     * The text of a reason an activity cannot be migrated.
     *
     * @param string $code The reason code of the mapping.
     * @return string
     */
    private function reason_text(string $code): string {
        return $this->string_or_code('migratereason_', $code);
    }

    /**
     * The badge text of the "what happens" column: what will happen, or what already did.
     *
     * @param bool $migratable Whether the mapping allows the migration.
     * @param string $state The ledger state, or an empty string when there is no row.
     * @return string
     */
    private function what_label(bool $migratable, string $state): string {
        if (!$migratable) {
            return get_string('migratewillnot', 'mod_sisplay');
        }
        $names = [
            ledger::DONE => 'migratealready',
            ledger::RUNNING => 'migratebeing',
            ledger::FAILED => 'migratefailedlabel',
        ];

        return get_string($names[$state] ?? 'migratewillmigrate', 'mod_sisplay');
    }

    /**
     * The badge colour of the "what happens" column.
     *
     * @param string $state The ledger state, or an empty string when there is no row.
     * @return string
     */
    private function what_class(string $state): string {
        return [ledger::FAILED => 'danger', ledger::RUNNING => 'info'][$state] ?? 'success';
    }

    /**
     * The text of a warning of the mapping (a discarded setting), in the past once the migration is done.
     *
     * @param string $code The warning code.
     * @param bool $done Whether the activity was already migrated.
     * @return string
     */
    private function warning_text(string $code, bool $done = false): string {
        if ($done && get_string_manager()->string_exists('migratedwarning_' . $code, 'mod_sisplay')) {
            return get_string('migratedwarning_' . $code, 'mod_sisplay');
        }

        return $this->string_or_code('migratewarning_', $code);
    }

    /**
     * The text of a warning of the report, which has a code and the English message.
     *
     * @param array $item The report entry.
     * @return string
     */
    private function report_warning_text(array $item): string {
        $code = (string) ($item['code'] ?? '');
        if (get_string_manager()->string_exists('migratewarning_' . $code, 'mod_sisplay')) {
            return get_string('migratewarning_' . $code, 'mod_sisplay');
        }

        return (string) ($item['message'] ?? $code);
    }

    /**
     * The text of the reason of an orphan entry.
     *
     * @param string $code The reason code.
     * @return string
     */
    private function orphan_text(string $code): string {
        return $this->string_or_code('migrateorphan_', $code);
    }

    /**
     * A language string by prefix and code, or the code itself when there is none.
     *
     * @param string $prefix The prefix of the string name.
     * @param string $code The code.
     * @return string
     */
    private function string_or_code(string $prefix, string $code): string {
        if ($code !== '' && get_string_manager()->string_exists($prefix . $code, 'mod_sisplay')) {
            return get_string($prefix . $code, 'mod_sisplay');
        }

        return $code;
    }
}
