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

use advanced_testcase;

/**
 * Tests for the report page building blocks: summary and retention contexts, templates and table columns.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\report\overview
 * @covers     \mod_sisplay\report\table
 */
final class report_page_test extends advanced_testcase {
    /**
     * The summary template shows the numbers and escapes text values.
     */
    public function test_summary_template_renders_values_escaped(): void {
        global $PAGE;
        $this->resetAfterTest();
        $context = overview::summary_context([
            'enrolled' => 50,
            'opened' => 42,
            'completed' => 31,
            'completedpercent' => 62.0,
            'averagepercent' => 74.0,
            'watchedms' => 3600000,
            'completionenabled' => true,
        ]);
        $context['enrolledlabel'] = '<script>alert(1)</script>';

        $html = $PAGE->get_renderer('core')->render_from_template('mod_sisplay/report_summary', $context);

        $this->assertStringContainsString('42', $html);
        $this->assertStringContainsString('31', $html);
        $this->assertStringContainsString('74.0%', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    /**
     * Without completion there is no completed card.
     */
    public function test_summary_hides_completed_card_without_completion(): void {
        global $PAGE;
        $this->resetAfterTest();
        $context = overview::summary_context([
            'enrolled' => 3, 'opened' => 1, 'completed' => null, 'completedpercent' => null,
            'averagepercent' => 10.0, 'watchedms' => 0, 'completionenabled' => false,
            'statuscounts' => ['notstarted' => 2, 'inprogress' => 1, 'completed' => 0],
        ]);

        $html = $PAGE->get_renderer('core')->render_from_template('mod_sisplay/report_summary', $context);

        $this->assertStringNotContainsString(get_string('reportcompleted', 'mod_sisplay'), $html);
    }

    /**
     * The retention chart is a core bar chart with the percentage of learners per part, and the template shows it.
     */
    public function test_retention_chart_and_template_draw_the_curve(): void {
        $this->resetAfterTest();
        $retention = ['durationms' => 100000, 'buckets' => 2, 'learners' => 4, 'values' => [4, 2]];

        $chart = overview::retention_chart($retention);

        $this->assertInstanceOf(\core\chart_bar::class, $chart);
        $this->assertSame([100.0, 50.0], $chart->get_series()[0]->get_values());
        $this->assertSame(['0:00', '0:50'], $chart->get_labels());
        $this->assertSame(100, $chart->get_yaxis(0)->get_max());
        $context = overview::retention_context($retention);
        $this->assertTrue($context['hascurve']);
        $html = overview::retention_card($retention);
        $this->assertStringContainsString('chart-area', $html);
        $this->assertStringContainsString('card-title', $html);
    }

    /**
     * The status chart counts the learners by status, and has no completed slice without completion.
     */
    public function test_status_chart_is_a_core_doughnut(): void {
        $this->resetAfterTest();
        $summary = [
            'completionenabled' => true,
            'statuscounts' => ['notstarted' => 3, 'inprogress' => 2, 'completed' => 1],
        ];

        $chart = overview::status_chart($summary);
        $without = overview::status_chart(['completionenabled' => false] + $summary);

        $this->assertInstanceOf(\core\chart_pie::class, $chart);
        $this->assertTrue($chart->get_doughnut());
        $this->assertSame([3, 2, 1], $chart->get_series()[0]->get_values());
        $this->assertCount(3, $chart->get_labels());
        $expected = [];
        foreach ([['notstarted', 3, '50'], ['inprogress', 2, '33'], ['completed', 1, '17']] as [$key, $count, $percent]) {
            $expected[] = get_string('reportstatuslabel', 'mod_sisplay', (object) [
                'label' => get_string('reportstatus' . $key, 'mod_sisplay'),
                'count' => $count,
                'percent' => $percent,
            ]);
        }
        $this->assertSame($expected, $chart->get_labels());
        $this->assertSame([3, 2], $without->get_series()[0]->get_values());
        $this->assertCount(2, $without->get_labels());
        $this->assertStringContainsString('chart-area', overview::status_card($summary));

        $empty = [
            'completionenabled' => true,
            'statuscounts' => ['notstarted' => 0, 'inprogress' => 0, 'completed' => 0],
        ];
        $this->assertNull(overview::status_chart($empty));
        $this->assertFalse(overview::status_context($empty)['hasdata']);
    }

    /**
     * Without a known duration or without learners there is a message instead of a curve.
     */
    public function test_retention_template_hides_curve_without_duration(): void {
        $this->resetAfterTest();
        $noduration = overview::retention_context(['durationms' => 0, 'buckets' => 0, 'learners' => 3, 'values' => []]);
        $nolearners = overview::retention_context(['durationms' => 60000, 'buckets' => 50, 'learners' => 0, 'values' => []]);

        $this->assertFalse($noduration['hascurve']);
        $this->assertFalse($nolearners['hascurve']);
        $html = overview::retention_card(['durationms' => 0, 'buckets' => 0, 'learners' => 3, 'values' => []]);
        $this->assertStringNotContainsString('chart-area', $html);
        $this->assertStringContainsString(get_string('reportretentionnoduration', 'mod_sisplay'), $html);
    }

    /**
     * The table has no completed column without completion tracking, and headers match the cells.
     */
    public function test_table_hides_completed_column_without_completion(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('sisplay', ['course' => $course->id]);
        $cm = get_fast_modinfo($course)->get_cm($activity->cmid);
        $row = [
            'userid' => 5, 'fullname' => 'Jane Doe', 'percent' => 50.0, 'watchedms' => 1000, 'lastpositionms' => 500,
            'completed' => 0, 'origin' => 'tracked', 'lastbeat' => 0, 'status' => 'inprogress',
        ];

        $with = table::headers(true);
        $without = table::headers(false);

        $this->assertCount(count($with) - 1, $without);
        $this->assertNotContains(get_string('reportcompleted', 'mod_sisplay'), $without);
        $this->assertCount(count($with), table::format_cells($cm, $row, true));
        $this->assertCount(count($without), table::format_cells($cm, $row, false));
        $this->assertSame(count($without), count(table::columns(false)));
    }
}
