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

global $CFG;
require_once(__DIR__ . '/../../fixtures/supervideo_schema.php');
require_once($CFG->dirroot . '/mod/sisplay/lib.php');

/**
 * Tests for the course menu item of the migration.
 *
 * @package    mod_sisplay
 * @category   test
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     ::mod_sisplay_extend_navigation_course
 */
final class navigation_test extends \advanced_testcase {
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
     * Runs the callback for a user and tells whether the menu item was added.
     *
     * @param \stdClass $course The course.
     * @param \stdClass $user The user.
     * @return bool
     */
    private function menu_item_added(\stdClass $course, \stdClass $user): bool {
        $this->setUser($user);
        $node = new \navigation_node(['text' => 'Course administration', 'type' => \navigation_node::TYPE_COURSE]);
        mod_sisplay_extend_navigation_course($node, $course, \context_course::instance($course->id));
        $item = $node->find('mod_sisplay_migrate', null);

        return $item !== false && $item->action instanceof \moodle_url
            && strpos($item->action->out(false), '/mod/sisplay/migrate.php') !== false;
    }

    /**
     * Creates a course with a supervideo activity and a user with the role in it.
     *
     * @param string $role The role short name.
     * @return \stdClass[] The course and the user.
     */
    private function course_with_user(string $role): array {
        $course = $this->getDataGenerator()->create_course();
        supervideo_schema::add_activity($course);
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course->id, $role);

        return [$course, $user];
    }

    /**
     * A teacher without the capability does not see the item.
     */
    public function test_menu_item_hidden_without_capability(): void {
        $this->resetAfterTest();
        supervideo_schema::install();
        [$course, $user] = $this->course_with_user('teacher');
        $this->assertFalse($this->menu_item_added($course, $user));
    }

    /**
     * Without the supervideo tables the item is not offered.
     */
    public function test_menu_item_hidden_without_supervideo_tables(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course->id, 'editingteacher');
        $this->assertFalse($this->menu_item_added($course, $user));
    }

    /**
     * A course without supervideo activities does not get the item.
     */
    public function test_menu_item_hidden_when_course_has_no_supervideo(): void {
        $this->resetAfterTest();
        supervideo_schema::install();
        $other = $this->getDataGenerator()->create_course();
        supervideo_schema::add_activity($other);
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course->id, 'editingteacher');
        $this->assertFalse($this->menu_item_added($course, $user));
    }

    /**
     * An editing teacher sees the item (the callback only reads the course and its context).
     */
    public function test_menu_item_shown_for_editing_teacher(): void {
        $this->resetAfterTest();
        supervideo_schema::install();
        [$course, $user] = $this->course_with_user('editingteacher');
        $this->assertTrue($this->menu_item_added($course, $user));
    }

    /**
     * An editing teacher who cannot manage activities in the course does not see the item.
     */
    public function test_menu_item_hidden_without_managing_activities(): void {
        global $DB;
        $this->resetAfterTest();
        supervideo_schema::install();
        [$course, $user] = $this->course_with_user('editingteacher');
        $role = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('moodle/course:manageactivities', CAP_PROHIBIT, $role, \context_course::instance($course->id)->id);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertFalse($this->menu_item_added($course, $user));
    }

    /**
     * The capability is a data loss one, granted to editing teachers and managers only.
     */
    public function test_capability_definition(): void {
        global $DB;

        $this->resetAfterTest();
        $capability = get_capability_info('mod/sisplay:migrate');
        $this->assertNotEmpty($capability);
        $this->assertSame(RISK_DATALOSS, (int) $capability->riskbitmask & RISK_DATALOSS);
        $system = \context_system::instance()->id;
        $granted = [];
        foreach ($DB->get_records('role', null, '', 'id, archetype') as $role) {
            $permission = $DB->get_field(
                'role_capabilities',
                'permission',
                ['roleid' => $role->id, 'capability' => 'mod/sisplay:migrate', 'contextid' => $system]
            );
            if ($permission !== false && (int) $permission === CAP_ALLOW) {
                $granted[] = $role->archetype;
            }
        }
        sort($granted);
        $this->assertSame(['editingteacher', 'manager'], $granted);
    }
}
