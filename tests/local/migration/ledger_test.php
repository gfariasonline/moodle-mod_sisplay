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

/**
 * Tests for the migration ledger.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_sisplay\local\migration\ledger
 */
final class ledger_test extends \advanced_testcase {
    /**
     * Planning the same original module twice returns the same row.
     */
    public function test_plan_is_idempotent_per_old_cm(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();

        $first = ledger::plan($course->id, 77);
        $second = ledger::plan($course->id, 77);

        $this->assertEquals($first->id, $second->id);
        $this->assertSame('planned', $second->state);
        $this->assertEquals(1, $DB->count_records('sisplay_migration'));
        $other = ledger::plan($course->id, 78);
        $this->assertNotEquals($first->id, $other->id);
    }

    /**
     * A snapshot key keeps the first value written.
     */
    public function test_snapshot_key_is_written_once(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $row = ledger::plan($course->id, 5);

        ledger::add_snapshot($row->id, 'availability', '{"a":1}');
        ledger::add_snapshot($row->id, 'availability', '{"a":2}');
        ledger::add_snapshot($row->id, 'visible', 1);

        $this->assertSame(['availability' => '{"a":1}', 'visible' => 1], ledger::get_snapshot($row->id));
    }

    /**
     * Clearing keys removes only those keys and lets them be written again.
     */
    public function test_clear_snapshot_keys_removes_only_given_keys(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $row = ledger::plan($course->id, 6);
        ledger::add_snapshot($row->id, 'visible', 1);
        ledger::add_snapshot($row->id, 'repointed', ['a' => 1]);
        ledger::add_snapshot($row->id, 'repoint_criteria', []);

        ledger::clear_snapshot_keys($row->id, ['repointed', 'repoint_criteria', 'missing']);

        $this->assertSame(['visible' => 1], ledger::get_snapshot($row->id));
        ledger::add_snapshot($row->id, 'repointed', ['a' => 2]);
        $this->assertSame(['visible' => 1, 'repointed' => ['a' => 2]], ledger::get_snapshot($row->id));
        // Clearing nothing, or from an empty snapshot, is harmless.
        ledger::clear_snapshot_keys($row->id, []);
        $other = ledger::plan($course->id, 7);
        ledger::clear_snapshot_keys($other->id, ['visible']);
        $this->assertSame([], ledger::get_snapshot($other->id));
    }

    /**
     * Report sections accumulate entries.
     */
    public function test_report_sections_accumulate(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $row = ledger::plan($course->id, 5);
        $this->assertSame([], ledger::get_report($row->id));

        ledger::add_report($row->id, 'review', ['one']);
        ledger::add_report($row->id, 'review', ['two']);
        ledger::add_report($row->id, 'warnings', ['w']);

        $this->assertSame(['review' => ['one', 'two'], 'warnings' => ['w']], ledger::get_report($row->id));
    }

    /**
     * State changes and reasons are recorded.
     */
    public function test_state_transitions_are_recorded(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $row = ledger::plan($course->id, 5);

        ledger::set_state($row->id, 'running');
        $this->assertSame('running', $DB->get_field('sisplay_migration', 'state', ['id' => $row->id]));

        ledger::set_state($row->id, 'skipped', 'http_url');
        $stored = $DB->get_record('sisplay_migration', ['id' => $row->id]);
        $this->assertSame('skipped', $stored->state);
        $this->assertSame('http_url', $stored->reason);
        $this->assertEquals(get_admin()->id, $stored->userid);

        $this->expectException(\coding_exception::class);
        ledger::set_state($row->id, 'bogus');
    }

    /**
     * A row that already exists (for example created by a concurrent call) is returned, not duplicated.
     */
    public function test_plan_returns_row_inserted_directly(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $now = time();
        $id = $DB->insert_record('sisplay_migration', (object) [
            'courseid' => $course->id, 'oldcmid' => 91, 'oldinstance' => 0, 'newcmid' => 0, 'newinstance' => 0,
            'state' => 'running', 'userid' => 0, 'timecreated' => $now, 'timemodified' => $now,
        ]);

        $row = ledger::plan($course->id, 91);

        $this->assertEquals($id, $row->id);
        $this->assertSame('running', $row->state);
        $this->assertEquals(1, $DB->count_records('sisplay_migration'));
    }

    /**
     * Corrupted stored JSON throws on read and on write, and is never overwritten.
     */
    public function test_corrupted_json_throws_and_is_not_overwritten(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $row = ledger::plan($course->id, 5);
        $DB->set_field('sisplay_migration', 'snapshot', '{broken', ['id' => $row->id]);
        $DB->set_field('sisplay_migration', 'report', '[not json', ['id' => $row->id]);

        $calls = [
            fn() => ledger::get_snapshot($row->id),
            fn() => ledger::get_report($row->id),
            fn() => ledger::add_snapshot($row->id, 'k', 1),
            fn() => ledger::add_report($row->id, 's', ['x']),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('Expected coding_exception');
            } catch (\coding_exception $e) {
                $this->assertStringContainsString('corrupted', $e->getMessage());
            }
        }
        $this->assertSame('{broken', $DB->get_field('sisplay_migration', 'snapshot', ['id' => $row->id]));
        $this->assertSame('[not json', $DB->get_field('sisplay_migration', 'report', ['id' => $row->id]));
    }

    /**
     * Values that cannot be encoded as JSON throw and nothing is stored.
     */
    public function test_invalid_utf8_throws_and_nothing_is_written(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $row = ledger::plan($course->id, 5);
        $bad = "\xB1\x31";

        try {
            ledger::add_snapshot($row->id, 'k', $bad);
            $this->fail('Expected coding_exception');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('encoded', $e->getMessage());
        }
        try {
            ledger::add_report($row->id, 's', [$bad]);
            $this->fail('Expected coding_exception');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('encoded', $e->getMessage());
        }
        $stored = $DB->get_record('sisplay_migration', ['id' => $row->id]);
        $this->assertNull($stored->snapshot);
        $this->assertNull($stored->report);
    }
}
