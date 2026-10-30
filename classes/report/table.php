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

namespace mod_sisplay\report;

use cm_info;
use flexible_table;
use html_writer;
use moodle_url;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/tablelib.php');

/**
 * The teacher viewing report table.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class table extends flexible_table {

    /** @var string[] The report columns, in display order. */
    public const COLUMNS = [
        'fullname',
        'percent',
        'watchedms',
        'lastpositionms',
        'completed',
        'origin',
        'lastbeat',
        'detail',
    ];

    /**
     * Constructor.
     *
     * @param cm_info $cm The activity course module.
     * @param int $groupid The selected group, or 0.
     */
    public function __construct(
        /** @var cm_info The activity course module. */
        protected readonly cm_info $cm,
        /** @var int The selected group, or 0. */
        protected readonly int $groupid
    ) {
        parent::__construct('mod_sisplay_report_' . $cm->id);
    }

    /**
     * Renders one page of the report.
     *
     * @param int $page The zero-based page number.
     * @param int $perpage The rows per page.
     */
    public function out(int $page, int $perpage): void {
        $data = data_provider::get_page($this->cm, $this->groupid, $page, $perpage);

        $baseurl = new moodle_url('/mod/sisplay/report.php', ['id' => $this->cm->id]);
        if ($this->groupid) {
            $baseurl->param('group', $this->groupid);
        }
        $this->define_baseurl($baseurl);
        $this->define_columns(self::COLUMNS);
        $this->define_headers(self::headers());
        $this->set_attribute('class', 'generaltable mod_sisplay_report');
        $this->pagesize($perpage, $data['total']);
        $this->setup();

        foreach ($data['rows'] as $row) {
            $this->add_data(self::format_row($this->cm, $row));
        }

        $this->finish_output();
    }

    /**
     * The localised column headers.
     *
     * @return string[]
     */
    public static function headers(): array {
        return [
            get_string('reportuser', 'mod_sisplay'),
            get_string('reportpercent', 'mod_sisplay'),
            get_string('reportwatched', 'mod_sisplay'),
            get_string('reportposition', 'mod_sisplay'),
            get_string('reportcompleted', 'mod_sisplay'),
            get_string('reportorigin', 'mod_sisplay'),
            get_string('reportlastbeat', 'mod_sisplay'),
            get_string('reportdetail', 'mod_sisplay'),
        ];
    }

    /**
     * Formats one data row for display.
     *
     * @param cm_info $cm The activity course module.
     * @param array $row The raw row from the data provider.
     * @return array The display cells.
     */
    public static function format_row(cm_info $cm, array $row): array {
        $detailurl = new moodle_url('/mod/sisplay/report.php', ['id' => $cm->id, 'userid' => $row['userid']]);

        return [
            format_string($row['fullname']),
            self::format_percent($row['percent']),
            self::format_ms($row['watchedms']),
            self::format_ms($row['lastpositionms']),
            $row['completed'] ? get_string('yes') : get_string('no'),
            $row['origin'] !== '' ? get_string('origin_' . $row['origin'], 'mod_sisplay') : '-',
            $row['lastbeat'] ? userdate(intdiv($row['lastbeat'], 1000)) : '-',
            html_writer::link($detailurl, get_string('reportviewdetail', 'mod_sisplay')),
        ];
    }

    /**
     * Formats a percentage for display.
     *
     * @param float $percent The percentage.
     * @return string
     */
    private static function format_percent(float $percent): string {
        return format_float($percent, 2, true, true) . '%';
    }

    /**
     * Formats a millisecond amount as a human-readable duration.
     *
     * @param int $ms The milliseconds.
     * @return string
     */
    private static function format_ms(int $ms): string {
        if ($ms <= 0) {
            return '-';
        }

        return format_time(intdiv($ms, 1000));
    }
}
