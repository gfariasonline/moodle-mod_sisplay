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

use core\chart_bar;
use core\chart_pie;
use core\chart_series;
use html_writer;

/**
 * Builds the mustache contexts of the report summary cards and the core charts of the viewing report.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class overview {
    /** @var string The colour of the retention curve (the Moodle primary blue). */
    private const COLOR_PRIMARY = '#0f6cbf';

    /** @var string[] The colours of the status chart: not started, in progress, completed. */
    private const STATUS_COLORS = ['#ced4da', '#0f6cbf', '#357a32'];

    /**
     * The context of the summary cards template.
     *
     * @param array $summary The result of aggregator::summary.
     * @return array
     */
    public static function summary_context(array $summary): array {
        return [
            'enrolled' => $summary['enrolled'],
            'opened' => $summary['opened'],
            'enrolledlabel' => get_string('reportofenrolled', 'mod_sisplay', $summary['enrolled']),
            'completionenabled' => $summary['completionenabled'],
            'completed' => $summary['completed'] ?? 0,
            'completedpercent' => format_float((float) ($summary['completedpercent'] ?? 0), 0),
            'averagepercent' => format_float((float) $summary['averagepercent'], 1),
            'timelabel' => $summary['watchedms'] > 0 ? format_time(intdiv($summary['watchedms'], 1000)) : '-',
        ];
    }

    /**
     * The core doughnut chart of the learners by status.
     *
     * @param array $summary The result of aggregator::summary.
     * @return chart_pie|null Null when there is no learner.
     */
    public static function status_chart(array $summary): ?chart_pie {
        $counts = $summary['statuscounts'];
        $labels = [
            get_string('reportstatusnotstarted', 'mod_sisplay'),
            get_string('reportstatusinprogress', 'mod_sisplay'),
        ];
        $values = [(int) $counts['notstarted'], (int) $counts['inprogress']];
        $colors = [self::STATUS_COLORS[0], self::STATUS_COLORS[1]];
        if ($summary['completionenabled']) {
            $labels[] = get_string('reportstatuscompleted', 'mod_sisplay');
            $values[] = (int) $counts['completed'];
            $colors[] = self::STATUS_COLORS[2];
        }
        $total = array_sum($values);
        if ($total === 0) {
            return null;
        }
        foreach ($labels as $index => $label) {
            $labels[$index] = get_string('reportstatuslabel', 'mod_sisplay', (object) [
                'label' => $label,
                'count' => $values[$index],
                'percent' => format_float(100 * $values[$index] / $total, 0),
            ]);
        }

        $series = new chart_series(get_string('reportstatus', 'mod_sisplay'), $values);
        $series->set_colors($colors);
        $chart = new chart_pie();
        $chart->set_doughnut(true);
        $chart->add_series($series);
        $chart->set_labels($labels);

        return $chart;
    }

    /**
     * The context of the status chart template.
     *
     * @param array $summary The result of aggregator::summary.
     * @return array
     */
    public static function status_context(array $summary): array {
        global $OUTPUT;

        $chart = self::status_chart($summary);

        return [
            'hasdata' => $chart !== null,
            'nodata' => get_string('reportretentionnolearners', 'mod_sisplay'),
            'chart' => $chart ? $OUTPUT->render($chart) : '',
        ];
    }

    /**
     * The core bar chart of the learners that watched each part of the video.
     *
     * @param array $retention The result of aggregator::retention.
     * @return chart_bar|null Null when the duration is unknown or there is no learner.
     */
    public static function retention_chart(array $retention): ?chart_bar {
        $learners = (int) $retention['learners'];
        $buckets = (int) $retention['buckets'];
        if ($buckets === 0 || $learners === 0) {
            return null;
        }

        $percentages = array_map(
            static fn(int $value): float => round(100 * $value / $learners, 1),
            $retention['values']
        );
        $labels = [];
        for ($i = 0; $i < $buckets; $i++) {
            $labels[] = self::format_clock(intdiv($i * $retention['durationms'], $buckets * 1000));
        }

        $series = new chart_series(get_string('reportretentionseries', 'mod_sisplay'), $percentages);
        $series->set_color(self::COLOR_PRIMARY);
        $chart = new chart_bar();
        $chart->add_series($series);
        $chart->set_labels($labels);
        $chart->set_legend_options(['display' => false]);
        $yaxis = $chart->get_yaxis(0, true);
        $yaxis->set_min(0);
        $yaxis->set_max(100);
        $yaxis->set_label(get_string('reportretentionyaxis', 'mod_sisplay'));

        return $chart;
    }

    /**
     * The context of the retention template.
     *
     * @param array $retention The result of aggregator::retention.
     * @return array
     */
    public static function retention_context(array $retention): array {
        global $OUTPUT;

        $learners = (int) $retention['learners'];
        $chart = self::retention_chart($retention);

        return [
            'hascurve' => $chart !== null,
            'nocurve' => get_string(
                (int) $retention['buckets'] === 0 ? 'reportretentionnoduration' : 'reportretentionnolearners',
                'mod_sisplay'
            ),
            'caption' => get_string('reportretentioncaption', 'mod_sisplay', $learners),
            'rangelabel' => $retention['durationms'] > 0
                ? get_string('reportretentionrange', 'mod_sisplay', format_time(intdiv($retention['durationms'], 1000)))
                : '',
            'chart' => $chart ? $OUTPUT->render($chart) : '',
        ];
    }

    /**
     * The card with the retention chart, or the reason there is none.
     *
     * @param array $retention The result of aggregator::retention.
     * @return string HTML
     */
    public static function retention_card(array $retention): string {
        $context = self::retention_context($retention);
        $body = $context['hascurve']
            ? $context['chart'] . html_writer::tag(
                'p',
                s($context['caption'] . ' ' . $context['rangelabel']),
                ['class' => 'small text-muted mb-0']
            )
            : html_writer::tag('p', s($context['nocurve']), ['class' => 'text-muted mb-0']);

        return self::card(get_string('reportretention', 'mod_sisplay'), $body, 'mod_sisplay-report-retention');
    }

    /**
     * The card with the status chart, or the reason there is none.
     *
     * @param array $summary The result of aggregator::summary.
     * @return string HTML
     */
    public static function status_card(array $summary): string {
        $context = self::status_context($summary);
        $body = $context['hasdata']
            ? $context['chart']
            : html_writer::tag('p', s($context['nodata']), ['class' => 'text-muted mb-0']);

        return self::card(get_string('reportstatus', 'mod_sisplay'), $body, 'mod_sisplay-report-status');
    }

    /**
     * Wraps a chart in a card. The body is HTML already produced by the core chart renderer or escaped here.
     *
     * @param string $title The card title.
     * @param string $body The card body HTML.
     * @param string $class An extra class.
     * @return string HTML
     */
    private static function card(string $title, string $body, string $class): string {
        return html_writer::div(
            html_writer::div(html_writer::tag('h4', s($title), ['class' => 'h5 card-title']) . $body, 'card-body'),
            'card h-100 shadow-sm ' . $class
        );
    }

    /**
     * Formats a number of seconds as m:ss.
     *
     * @param int $seconds The seconds.
     * @return string
     */
    private static function format_clock(int $seconds): string {
        return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }
}
