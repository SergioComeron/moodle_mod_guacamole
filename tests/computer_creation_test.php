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
 * Unit tests for the computer-creation mutex helpers.
 *
 * @package    mod_guacamole
 * @copyright  2026 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_guacamole;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/guacamole/locallib.php');

/**
 * Tests for claiming, aborting and deduplicating guacamole_computers rows.
 *
 * @covers ::guacamole_claim_computer_creation
 * @covers ::guacamole_abort_computer_creation
 * @covers ::guacamole_finish_computer_creation
 * @covers ::guacamole_deduplicate_computer_records
 * @covers ::guacamole_creating_is_stale
 */
final class computer_creation_test extends \advanced_testcase {
    /**
     * @var \stdClass Image record.
     */
    private $image;

    /**
     * @var \stdClass Activity-like record with shutdown/delete settings.
     */
    private $guacamole;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        global $DB;
        $image = new \stdClass();
        $image->name = 'Test image';
        $image->guaidconnection = '1';
        $image->cloudimage = 'test-image';
        $image->defaultminutestoshutdown = 30;
        $image->defaultdaystodelete = 3;
        $image->maxnuminstances = 5;
        $image->active = 1;
        $image->id = $DB->insert_record('guacamole_images', $image);
        $this->image = $image;

        $guacamole = new \stdClass();
        $guacamole->minutestoshutdown = 30;
        $guacamole->daystodelete = 3;
        $this->guacamole = $guacamole;
    }

    /**
     * The first claim inserts a creating row; a second claim sees it in progress.
     */
    public function test_second_claim_detects_creation_in_progress(): void {
        $user = $this->getDataGenerator()->create_user();

        $first = guacamole_claim_computer_creation($this->image, $user, $this->guacamole);
        $this->assertTrue($first->claimed);
        $this->assertFalse($first->inprogress);
        $this->assertEquals('creating', $first->record->state);

        $second = guacamole_claim_computer_creation($this->image, $user, $this->guacamole);
        $this->assertFalse($second->claimed);
        $this->assertTrue($second->inprogress);
        $this->assertEquals($first->record->id, $second->record->id);
    }

    /**
     * The unique (imageid, userid) key rejects a duplicate insert.
     */
    public function test_unique_userid_imageid_rejects_duplicate_insert(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $now = time();
        $record = guacamole_new_computer_record($this->image, $user, $this->guacamole, 'creating', $now);
        $DB->insert_record('guacamole_computers', $record);

        $this->expectException(\dml_exception::class);
        $DB->insert_record('guacamole_computers', $record);
    }

    /**
     * Aborting a failed creation deletes the creating row when no disk exists.
     */
    public function test_abort_without_disk_deletes_creating_record(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $claim = guacamole_claim_computer_creation($this->image, $user, $this->guacamole);

        guacamole_abort_computer_creation($claim->record, false);

        $this->assertFalse($DB->record_exists('guacamole_computers', ['id' => $claim->record->id]));

        $retry = guacamole_claim_computer_creation($this->image, $user, $this->guacamole);
        $this->assertTrue($retry->claimed);
        $this->assertEquals('creating', $retry->record->state);
    }

    /**
     * Aborting a failed creation keeps the row as stopped when the disk exists.
     */
    public function test_abort_with_disk_marks_record_stopped(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $claim = guacamole_claim_computer_creation($this->image, $user, $this->guacamole);

        guacamole_abort_computer_creation($claim->record, true);

        $stored = $DB->get_record('guacamole_computers', ['id' => $claim->record->id], '*', MUST_EXIST);
        $this->assertEquals('stopped', $stored->state);
    }

    /**
     * A successful claim can be finished into the loading state.
     */
    public function test_finish_creation_sets_loading_state(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $claim = guacamole_claim_computer_creation($this->image, $user, $this->guacamole);

        $finished = guacamole_finish_computer_creation($claim->record, '42');
        $stored = $DB->get_record('guacamole_computers', ['id' => $claim->record->id], '*', MUST_EXIST);

        $this->assertEquals('loading', $finished->state);
        $this->assertEquals('loading', $stored->state);
        $this->assertEquals('42', $stored->guaidconnection);
    }

    /**
     * A stale creating row can be reclaimed by a later request.
     */
    public function test_stale_creating_record_can_be_reclaimed(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $claim = guacamole_claim_computer_creation($this->image, $user, $this->guacamole);
        $claim->record->timelaststart = time() - GUACAMOLE_CREATING_STALE_SECS - 1;
        $DB->update_record('guacamole_computers', $claim->record);

        $this->assertTrue(guacamole_creating_is_stale($claim->record));

        $reclaim = guacamole_claim_computer_creation($this->image, $user, $this->guacamole);
        $this->assertTrue($reclaim->claimed);
        $this->assertFalse($reclaim->inprogress);
        $this->assertEquals('creating', $reclaim->record->state);
        $this->assertGreaterThan($claim->record->timelaststart, $reclaim->record->timelaststart);
    }

    /**
     * Deduplication keeps one row per (userid, imageid) so the unique key can be added.
     */
    public function test_deduplicate_computer_records_keeps_preferred_row(): void {
        global $DB;

        $dbman = $DB->get_manager();
        $table = new \xmldb_table('guacamole_computers');
        $key = new \xmldb_key('imageuser', XMLDB_KEY_UNIQUE, ['imageid', 'userid']);
        if ($dbman->find_key_name($table, $key)) {
            $dbman->drop_key($table, $key);
        }

        $user = $this->getDataGenerator()->create_user();
        $now = time();
        $base = guacamole_new_computer_record($this->image, $user, $this->guacamole, 'stopped', $now - 100);
        $stoppedid = $DB->insert_record('guacamole_computers', $base);

        $started = clone $base;
        $started->state = 'started';
        $started->timelaststart = $now;
        $startedid = $DB->insert_record('guacamole_computers', $started);

        $removed = guacamole_deduplicate_computer_records();
        $remaining = $DB->get_records('guacamole_computers', [
            'userid' => $user->id,
            'imageid' => $this->image->id,
        ]);

        $this->assertEquals(1, $removed);
        $this->assertCount(1, $remaining);
        $kept = reset($remaining);
        $this->assertEquals($startedid, $kept->id);
        $this->assertEquals('started', $kept->state);
        $this->assertFalse($DB->record_exists('guacamole_computers', ['id' => $stoppedid]));

        if (!$dbman->find_key_name($table, $key)) {
            $dbman->add_key($table, $key);
        }
    }
}
