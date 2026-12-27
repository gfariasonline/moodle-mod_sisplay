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
 * Upgrade steps for SIS Play.
 *
 * @package    mod_sisplay
 * @copyright  2026 GFARIAS
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Executes the upgrade steps up to the current version.
 *
 * @param int $oldversion The version being upgraded from.
 * @return bool
 */
function xmldb_sisplay_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026110200) {
        $table = new xmldb_table('sisplay');

        $field = new xmldb_field('playersize', XMLDB_TYPE_CHAR, '5', null, XMLDB_NOTNULL, null, '16:9', 'blockseek');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('showcontrols', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1', 'playersize');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026110200, 'sisplay');
    }

    if ($oldversion < 2026110500) {
        $table = new xmldb_table('sisplay_progress');

        $field = new xmldb_field('legacygrade', XMLDB_TYPE_NUMBER, '5, 2', null, null, null, null, 'legacycompleted');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_mod_savepoint(true, 2026110500, 'sisplay');
    }

    if ($oldversion < 2026110600) {
        $table = new xmldb_table('sisplay_migration');

        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('oldcmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('oldinstance', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('newcmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('newinstance', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('state', XMLDB_TYPE_CHAR, '12', null, XMLDB_NOTNULL, null, 'planned');
        $table->add_field('reason', XMLDB_TYPE_CHAR, '40', null, null, null, null);
        $table->add_field('snapshot', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('report', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');

        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('course', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
        $table->add_index('oldcmid', XMLDB_INDEX_UNIQUE, ['oldcmid']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_mod_savepoint(true, 2026110600, 'sisplay');
    }

    if ($oldversion < 2026110700) {
        // New capability mod/sisplay:migrate and the navigation callback; nothing else to change.
        upgrade_mod_savepoint(true, 2026110700, 'sisplay');
    }

    if ($oldversion < 2026110900) {
        // 0.5.1: no schema change; the editing capability checks and the privacy declarations changed in code.
        upgrade_mod_savepoint(true, 2026110900, 'sisplay');
    }

    if ($oldversion < 2026120800) {
        // 0.5.2: no schema change; supported versions declared and packaging files added.
        upgrade_mod_savepoint(true, 2026120800, 'sisplay');
    }

    if ($oldversion < 2026122700) {
        // 0.5.3: no schema change; Moodle 5.0 added to the test matrix.
        upgrade_mod_savepoint(true, 2026122700, 'sisplay');
    }

    return true;
}
