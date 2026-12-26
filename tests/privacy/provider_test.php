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
 * Privacy provider tests for mod_guacamole.
 *
 * @package    mod_guacamole
 * @copyright  2026 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_guacamole\privacy;

use context_module;
use context_system;
use context_user;
use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\database_table;
use core_privacy\local\metadata\types\external_location;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

defined('MOODLE_INTERNAL') || die();

/**
 * Privacy provider tests class.
 *
 * @package    mod_guacamole
 * @copyright  2026 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_guacamole\privacy\provider
 */
final class provider_test extends \core_privacy\tests\provider_testcase {
    /** @var \stdClass Course used across tests. */
    private $course;

    /** @var \stdClass First disk image. */
    private $image;

    /** @var \stdClass Second disk image. */
    private $otherimage;

    /** @var \stdClass First guacamole activity, sharing $image with $sharedactivity. */
    private $activity;

    /** @var \stdClass Second guacamole activity using the same imageid. */
    private $sharedactivity;

    /** @var \stdClass Student who owns computer records. */
    private $student;

    /** @var \stdClass Another student whose records must be left intact. */
    private $otherstudent;

    /**
     * {@inheritdoc}
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->image = $this->create_image('lab-image');
        $this->otherimage = $this->create_image('other-image');

        $plugingenerator = $generator->get_plugin_generator('mod_guacamole');
        $this->activity = $plugingenerator->create_instance([
            'course' => $this->course->id,
            'imageid' => $this->image->id,
        ]);
        $this->sharedactivity = $plugingenerator->create_instance([
            'course' => $this->course->id,
            'imageid' => $this->image->id,
        ]);

        $this->student = $generator->create_and_enrol($this->course, 'student');
        $this->otherstudent = $generator->create_and_enrol($this->course, 'student');
    }

    /**
     * Metadata describes computer records and the two external services.
     */
    public function test_get_metadata(): void {
        $collection = new collection('mod_guacamole');
        $collection = provider::get_metadata($collection);
        $items = $collection->get_collection();
        $this->assertCount(3, $items);

        $byname = [];
        foreach ($items as $item) {
            $byname[$item->get_name()] = $item;
        }

        $this->assertArrayHasKey('guacamole_computers', $byname);
        $this->assertInstanceOf(database_table::class, $byname['guacamole_computers']);
        $fields = $byname['guacamole_computers']->get_privacy_fields();
        foreach (
            [
                'imageid',
                'userid',
                'cloudimage',
                'guaidconnection',
                'state',
                'timecreated',
                'timelaststart',
                'timelaststop',
                'minutestoshutdown',
                'daystodelete',
                'timetodelete',
                'root',
            ] as $field
        ) {
            $this->assertArrayHasKey($field, $fields);
            $this->assertTrue(get_string_manager()->string_exists($fields[$field], 'guacamole'));
        }
        $this->assertTrue(get_string_manager()->string_exists(
            $byname['guacamole_computers']->get_summary(),
            'guacamole'
        ));

        $this->assertArrayHasKey('guacamole_server', $byname);
        $this->assertInstanceOf(external_location::class, $byname['guacamole_server']);
        $guacamoleserverfields = $byname['guacamole_server']->get_privacy_fields();
        $this->assertArrayHasKey('username', $guacamoleserverfields);
        $this->assertTrue(get_string_manager()->string_exists(
            $guacamoleserverfields['username'],
            'guacamole'
        ));
        $this->assertTrue(get_string_manager()->string_exists(
            $byname['guacamole_server']->get_summary(),
            'guacamole'
        ));

        $this->assertArrayHasKey('google_cloud', $byname);
        $this->assertInstanceOf(external_location::class, $byname['google_cloud']);
        $googlefields = $byname['google_cloud']->get_privacy_fields();
        $this->assertArrayHasKey('userid', $googlefields);
        $this->assertArrayHasKey('instancename', $googlefields);
        $this->assertTrue(get_string_manager()->string_exists($googlefields['userid'], 'guacamole'));
        $this->assertTrue(get_string_manager()->string_exists($googlefields['instancename'], 'guacamole'));
        $this->assertTrue(get_string_manager()->string_exists(
            $byname['google_cloud']->get_summary(),
            'guacamole'
        ));
    }

    /**
     * A user with computers is found in their own user context only.
     */
    public function test_get_contexts_for_userid(): void {
        $this->create_computer($this->student->id, $this->image->id, 'lab-image');
        $this->create_computer($this->otherstudent->id, $this->image->id, 'lab-image');

        $contextlist = provider::get_contexts_for_userid($this->student->id);
        $this->assertCount(1, $contextlist);
        $this->assertEquals(
            context_user::instance($this->student->id)->id,
            $contextlist->current()->id
        );

        $empty = provider::get_contexts_for_userid($this->getDataGenerator()->create_user()->id);
        $this->assertCount(0, $empty);
    }

    /**
     * Shared image ids do not attach computer data to module contexts.
     */
    public function test_get_contexts_for_userid_ignores_shared_module_contexts(): void {
        $this->create_computer($this->student->id, $this->image->id, 'lab-image');

        $contextids = provider::get_contexts_for_userid($this->student->id)->get_contextids();
        $cm = get_coursemodule_from_instance('guacamole', $this->activity->id);
        $sharedcm = get_coursemodule_from_instance('guacamole', $this->sharedactivity->id);

        $this->assertNotContains(context_module::instance($cm->id)->id, $contextids);
        $this->assertNotContains(context_module::instance($sharedcm->id)->id, $contextids);
        $this->assertNotContains(context_system::instance()->id, $contextids);
    }

    /**
     * Userlist discovery returns the owner of computers in that user context.
     */
    public function test_get_users_in_context(): void {
        $this->create_computer($this->student->id, $this->image->id, 'lab-image');
        $this->create_computer($this->otherstudent->id, $this->image->id, 'lab-image');

        $userlist = new userlist(context_user::instance($this->student->id), 'mod_guacamole');
        provider::get_users_in_context($userlist);
        $this->assertEquals([(int) $this->student->id], array_map('intval', $userlist->get_userids()));

        $emptyuser = $this->getDataGenerator()->create_user();
        $emptyuserlist = new userlist(context_user::instance($emptyuser->id), 'mod_guacamole');
        provider::get_users_in_context($emptyuserlist);
        $this->assertCount(0, $emptyuserlist->get_userids());
    }

    /**
     * Module and system contexts do not list computer owners.
     */
    public function test_get_users_in_context_ignores_module_and_system_contexts(): void {
        $this->create_computer($this->student->id, $this->image->id, 'lab-image');
        $cm = get_coursemodule_from_instance('guacamole', $this->activity->id);

        $modulelist = new userlist(context_module::instance($cm->id), 'mod_guacamole');
        provider::get_users_in_context($modulelist);
        $this->assertCount(0, $modulelist->get_userids());

        $systemlist = new userlist(context_system::instance(), 'mod_guacamole');
        provider::get_users_in_context($systemlist);
        $this->assertCount(0, $systemlist->get_userids());
    }

    /**
     * Export writes every computer belonging to the user in the user context.
     */
    public function test_export_user_data(): void {
        $computer = $this->create_computer($this->student->id, $this->image->id, 'lab-image');
        $othercomputer = $this->create_computer($this->student->id, $this->otherimage->id, 'other-image');
        $this->create_computer($this->otherstudent->id, $this->image->id, 'lab-image');

        $usercontext = context_user::instance($this->student->id);
        $this->export_context_data_for_user($this->student->id, $usercontext, 'mod_guacamole');

        $writer = writer::with_context($usercontext);
        $this->assertTrue($writer->has_any_data());

        $exported = $writer->get_data([
            get_string('privacy:path:computers', 'guacamole'),
            get_string('privacy:path:computer', 'guacamole', $computer->id),
        ]);
        $this->assertEquals($this->student->id, $exported->userid);
        $this->assertEquals($this->image->id, $exported->imageid);
        $this->assertEquals('lab-image', $exported->cloudimage);
        $this->assertEquals('started', $exported->state);
        $this->assertEquals(
            strtolower('lab-image-' . $this->image->id . '-' . $this->student->id),
            $exported->instancename
        );

        $exportedother = $writer->get_data([
            get_string('privacy:path:computers', 'guacamole'),
            get_string('privacy:path:computer', 'guacamole', $othercomputer->id),
        ]);
        $this->assertEquals($this->otherimage->id, $exportedother->imageid);

        $otherwriter = writer::with_context(context_user::instance($this->otherstudent->id));
        $this->assertFalse($otherwriter->has_any_data());
    }

    /**
     * Export ignores module contexts even when two activities share an image.
     */
    public function test_export_user_data_ignores_module_context(): void {
        $this->create_computer($this->student->id, $this->image->id, 'lab-image');
        $cm = get_coursemodule_from_instance('guacamole', $this->activity->id);
        $modulecontext = context_module::instance($cm->id);

        $this->export_context_data_for_user($this->student->id, $modulecontext, 'mod_guacamole');
        $this->assertFalse(writer::with_context($modulecontext)->has_any_data());
    }

    /**
     * Deleting a user context removes only that user's computers.
     */
    public function test_delete_data_for_user(): void {
        global $DB;

        $this->create_computer($this->student->id, $this->image->id, 'lab-image');
        $this->create_computer($this->student->id, $this->otherimage->id, 'other-image');
        $this->create_computer($this->otherstudent->id, $this->image->id, 'lab-image');

        $contextlist = new approved_contextlist(
            $this->student,
            'mod_guacamole',
            [context_user::instance($this->student->id)->id]
        );
        provider::delete_data_for_user($contextlist);

        $this->assertEquals(0, $DB->count_records('guacamole_computers', ['userid' => $this->student->id]));
        $this->assertEquals(1, $DB->count_records('guacamole_computers', ['userid' => $this->otherstudent->id]));
    }

    /**
     * Deleting a module context leaves shared computer records untouched.
     */
    public function test_delete_data_for_user_ignores_module_context(): void {
        global $DB;

        $this->create_computer($this->student->id, $this->image->id, 'lab-image');
        $cm = get_coursemodule_from_instance('guacamole', $this->activity->id);

        $contextlist = new approved_contextlist(
            $this->student,
            'mod_guacamole',
            [context_module::instance($cm->id)->id]
        );
        provider::delete_data_for_user($contextlist);

        $this->assertEquals(1, $DB->count_records('guacamole_computers', ['userid' => $this->student->id]));
    }

    /**
     * Deleting all users in a user context removes only that user's computers.
     */
    public function test_delete_data_for_all_users_in_context(): void {
        global $DB;

        $this->create_computer($this->student->id, $this->image->id, 'lab-image');
        $this->create_computer($this->otherstudent->id, $this->image->id, 'lab-image');

        provider::delete_data_for_all_users_in_context(context_user::instance($this->student->id));

        $this->assertEquals(0, $DB->count_records('guacamole_computers', ['userid' => $this->student->id]));
        $this->assertEquals(1, $DB->count_records('guacamole_computers', ['userid' => $this->otherstudent->id]));
    }

    /**
     * Deleting all users in a module context does not remove shared computers.
     */
    public function test_delete_data_for_all_users_in_module_context_keeps_computers(): void {
        global $DB;

        $this->create_computer($this->student->id, $this->image->id, 'lab-image');
        $this->create_computer($this->otherstudent->id, $this->image->id, 'lab-image');
        $cm = get_coursemodule_from_instance('guacamole', $this->activity->id);

        provider::delete_data_for_all_users_in_context(context_module::instance($cm->id));

        $this->assertEquals(2, $DB->count_records('guacamole_computers'));
    }

    /**
     * Deleting selected users in a user context removes only that owner.
     */
    public function test_delete_data_for_users(): void {
        global $DB;

        $this->create_computer($this->student->id, $this->image->id, 'lab-image');
        $this->create_computer($this->otherstudent->id, $this->image->id, 'lab-image');

        $userlist = new approved_userlist(
            context_user::instance($this->student->id),
            'mod_guacamole',
            [$this->student->id, $this->otherstudent->id]
        );
        provider::delete_data_for_users($userlist);

        $this->assertEquals(0, $DB->count_records('guacamole_computers', ['userid' => $this->student->id]));
        $this->assertEquals(1, $DB->count_records('guacamole_computers', ['userid' => $this->otherstudent->id]));
    }

    /**
     * Creates a guacamole_images record.
     *
     * @param string $cloudimage Cloud image name.
     * @return \stdClass Inserted image record.
     */
    private function create_image(string $cloudimage): \stdClass {
        global $DB;

        $image = (object) [
            'name' => $cloudimage,
            'guaidconnection' => '1',
            'cloudimage' => $cloudimage,
            'defaultminutestoshutdown' => 60,
            'defaultdaystodelete' => 7,
            'maxnuminstances' => 5,
            'active' => 1,
        ];
        $image->id = $DB->insert_record('guacamole_images', $image);

        return $image;
    }

    /**
     * Inserts a guacamole_computers record for a user and image.
     *
     * @param int $userid Moodle user id.
     * @param int $imageid Image id.
     * @param string $cloudimage Cloud image name.
     * @return \stdClass Inserted computer record.
     */
    private function create_computer(int $userid, int $imageid, string $cloudimage): \stdClass {
        global $CFG, $DB;

        $now = time();
        $computer = (object) [
            'imageid' => $imageid,
            'userid' => $userid,
            'cloudimage' => $cloudimage,
            'guaidconnection' => 'conn-' . $userid . '-' . $imageid,
            'state' => 'started',
            'timecreated' => $now,
            'timelaststart' => $now,
            'timelaststop' => 0,
            'minutestoshutdown' => 60,
            'daystodelete' => 7,
            'timetodelete' => $now + (7 * DAYSECS),
            'root' => $CFG->wwwroot,
        ];
        $computer->id = $DB->insert_record('guacamole_computers', $computer);

        return $computer;
    }
}
