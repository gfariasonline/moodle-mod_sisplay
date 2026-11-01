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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../fixtures/supervideo_schema.php');

/**
 * Tests for the detection of the original supervideo activities.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\local\migration\detector
 */
final class detector_test extends \advanced_testcase {
    /**
     * Drops the supervideo tables created by the test, before the data reset.
     */
    protected function tearDown(): void {
        try {
            supervideo_schema::uninstall();
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Without the supervideo tables the migration is not available.
     */
    public function test_detector_false_without_the_tables(): void {
        $this->resetAfterTest();
        $this->assertFalse(detector::is_available());
    }

    /**
     * With every table and column present the migration is available.
     */
    public function test_detector_true_with_the_tables(): void {
        $this->resetAfterTest();
        supervideo_schema::install();
        $this->assertTrue(detector::is_available());
    }

    /**
     * A missing column makes the detector report the migration as unavailable.
     */
    public function test_detector_false_when_a_column_is_missing(): void {
        $this->resetAfterTest();
        supervideo_schema::install();
        $this->assertTrue(detector::is_available());

        // Real table without one column.
        supervideo_schema::drop_column('supervideo_view', 'map');
        $this->assertFalse(detector::is_available());
    }

    /**
     * The detector asks the database manager for each required column (mocked manager).
     */
    public function test_detector_false_when_manager_reports_a_missing_column(): void {
        $this->resetAfterTest();
        $manager = $this->createMock(\database_manager::class);
        $manager->method('table_exists')->willReturn(true);
        $manager->method('field_exists')->willReturnCallback(
            fn($table, $field) => !(($table instanceof \xmldb_table ? $table->getName() : $table) === 'supervideo'
                && ($field instanceof \xmldb_field ? $field->getName() : $field) === 'videourl')
        );
        $this->assertFalse(detector::is_available($manager));

        $all = $this->createMock(\database_manager::class);
        $all->method('table_exists')->willReturn(true);
        $all->method('field_exists')->willReturn(true);
        $this->assertTrue(detector::is_available($all));
    }

    /**
     * Candidates carry the mapping, and the ones that cannot migrate say why.
     */
    public function test_list_candidates_marks_non_migratable_with_reason(): void {
        $this->resetAfterTest();
        supervideo_schema::install();
        $course = $this->getDataGenerator()->create_course(['numsections' => 2]);
        $good = supervideo_schema::add_activity($course, ['name' => 'Good']);
        $drive = supervideo_schema::add_activity($course, ['name' => 'Drive', 'origem' => 'drive', 'videourl' => 'abc']);
        $nofile = supervideo_schema::add_activity($course, ['name' => 'Upload', 'origem' => 'upload', 'videourl' => '']);
        $withfile = supervideo_schema::add_activity($course, ['name' => 'Upload ok', 'origem' => 'upload', 'videourl' => '']);
        supervideo_schema::add_file($withfile);
        $other = $this->getDataGenerator()->create_course();
        supervideo_schema::add_activity($other, ['name' => 'Elsewhere']);

        $candidates = detector::list_candidates($course->id);

        $this->assertCount(4, $candidates);
        $byname = [];
        foreach ($candidates as $candidate) {
            $byname[$candidate->supervideo->name] = $candidate;
        }
        $this->assertEquals($good->id, $byname['Good']->cm->id);
        $this->assertTrue($byname['Good']->mapping->migratable);
        $this->assertSame('youtube', $byname['Good']->mapping->sourcetype);
        $this->assertFalse($byname['Drive']->mapping->migratable);
        $this->assertSame('driveunsupported', $byname['Drive']->mapping->reason);
        $this->assertFalse($byname['Upload']->mapping->migratable);
        $this->assertSame('missingfile', $byname['Upload']->mapping->reason);
        $this->assertTrue($byname['Upload ok']->mapping->migratable);
        $this->assertSame('upload', $byname['Upload ok']->mapping->sourcetype);
        $this->assertSame(ledger::PLANNED, $byname['Good']->state);

        ledger::set_state(ledger::plan($course->id, $good->id)->id, ledger::DONE);
        $again = detector::list_candidates($course->id);
        foreach ($again as $candidate) {
            $expected = $candidate->cm->id == $good->id ? ledger::DONE : ledger::PLANNED;
            $this->assertSame($expected, $candidate->state);
        }
    }

    /**
     * Without the supervideo tables there are no candidates.
     */
    public function test_list_candidates_empty_when_unavailable(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->assertSame([], detector::list_candidates($course->id));
    }
}
