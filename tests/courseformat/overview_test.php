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
 * Tests for the guacamole course overview integration.
 *
 * @package    mod_guacamole
 * @copyright  2026 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_guacamole\courseformat;

/**
 * Tests for Moodle 5.0+ Activities overview items and actions.
 *
 * @covers \mod_guacamole\courseformat\overview
 */
final class overview_test extends \advanced_testcase {
    /** @var \stdClass Course used across tests. */
    private $course;

    /** @var \stdClass Image record used across tests. */
    private $image;

    /** @var \stdClass Student user. */
    private $student;

    /** @var \stdClass Teacher user. */
    private $teacher;

    /** @var \stdClass Manager user. */
    private $manager;

    /** @var \stdClass Activity record. */
    private $activity;

    /** @var \cm_info Course module info. */
    private $cm;

    protected function setUp(): void {
        parent::setUp();

        if (!class_exists(\core_courseformat\activityoverviewbase::class)) {
            $this->markTestSkipped('Course overview API requires Moodle 5.0+.');
        }

        $this->resetAfterTest();
        $this->course = $this->getDataGenerator()->create_course();
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->manager = $this->getDataGenerator()->create_and_enrol($this->course, 'manager');
        $this->image = $this->create_image();
        $this->activity = $this->getDataGenerator()->create_module('guacamole', [
            'course' => $this->course->id,
            'imageid' => $this->image->id,
            'minutestoshutdown' => 60,
            'daystodelete' => 7,
            'timeopen' => 0,
        ]);
        $this->cm = get_fast_modinfo($this->course)->get_cm($this->activity->cmid);
    }

    /**
     * Students see the image name, escaped, and an inactive badge when needed.
     */
    public function test_image_overview_for_everyone_and_inactive_badge(): void {
        global $DB;

        $this->image->name = 'Lab <script>alert(1)</script>';
        $DB->update_record('guacamole_images', $this->image);
        get_fast_modinfo($this->course, 0, true);
        $this->cm = get_fast_modinfo($this->course)->get_cm($this->activity->cmid);

        $this->setUser($this->student);
        $items = $this->get_overview()->get_extra_overview_items();
        $this->assertArrayHasKey('image', $items);
        $this->assertEquals(get_string('image', 'guacamole'), $items['image']->get_name());
        $this->assertStringNotContainsString('<script>', $items['image']->get_content());
        $this->assertStringContainsString('Lab', $items['image']->get_content());
        $this->assertStringNotContainsString(get_string('overviewimageinactive', 'guacamole'), $items['image']->get_content());

        $this->image->active = 0;
        $DB->update_record('guacamole_images', $this->image);

        $items = $this->get_overview()->get_extra_overview_items();
        $this->assertStringContainsString(get_string('overviewimageinactive', 'guacamole'), $items['image']->get_content());
        $this->assertStringContainsString('badge', $items['image']->get_content());
    }

    /**
     * Open date is shown only when timeopen is set.
     */
    public function test_open_date_overview_when_timeopen_set(): void {
        global $DB;

        $this->setUser($this->student);
        $items = $this->get_overview()->get_extra_overview_items();
        $this->assertArrayNotHasKey('timeopen', $items);
        $this->assertNull($this->get_overview()->get_due_date_overview());

        $timeopen = time() + DAYSECS;
        $DB->set_field('guacamole', 'timeopen', $timeopen, ['id' => $this->activity->id]);
        get_fast_modinfo($this->course, 0, true);
        $this->cm = get_fast_modinfo($this->course)->get_cm($this->activity->cmid);

        $items = $this->get_overview()->get_extra_overview_items();
        $this->assertArrayHasKey('timeopen', $items);
        $this->assertEquals(get_string('overviewopendate', 'guacamole'), $items['timeopen']->get_name());
        $this->assertEquals($timeopen, $items['timeopen']->get_value());
        $this->assertEquals(userdate($timeopen), $items['timeopen']->get_content());
    }

    /**
     * Users see their own computer state, including the empty "not started" case.
     *
     * @dataProvider computer_state_provider
     * @param string|null $state Computer state, or null when no record exists.
     * @param string $expectedvalue Overview value.
     * @param string $expectedstring Language string identifier for the badge.
     */
    public function test_student_computer_state(?string $state, string $expectedvalue, string $expectedstring): void {
        if ($state !== null) {
            $this->create_computer($this->student->id, $state);
        }

        $this->setUser($this->student);
        $this->assert_personal_computer_state($state, $expectedvalue, $expectedstring);
    }

    /**
     * Computer state cases shown in the overview.
     *
     * @return array
     */
    public static function computer_state_provider(): array {
        return [
            'no_computer' => [null, 'notstarted', 'overviewnotstarted'],
            'started' => ['started', 'started', 'overviewrunning'],
            'loading' => ['loading', 'loading', 'overviewloading'],
            'creating' => ['creating', 'creating', 'overviewloading'],
            'stopped' => ['stopped', 'stopped', 'overviewstopped'],
            'deleting' => ['deleting', 'deleting', 'overviewdeleting'],
        ];
    }

    /**
     * Teachers and managers see the same personal computer state column as students.
     *
     * @dataProvider privileged_user_computer_state_provider
     * @param string $role User role: teacher, manager, or admin.
     * @param string|null $state Computer state, or null when no record exists.
     * @param string $expectedvalue Overview value.
     * @param string $expectedstring Language string identifier for the badge.
     */
    public function test_privileged_users_see_personal_computer_state(
        string $role,
        ?string $state,
        string $expectedvalue,
        string $expectedstring
    ): void {
        $this->create_computer($this->student->id, 'started');
        $user = $this->get_privileged_user($role);
        if ($state !== null) {
            $this->create_computer($user->id, $state);
        }

        $this->setUser($user);
        $this->assert_personal_computer_state($state, $expectedvalue, $expectedstring);
    }

    /**
     * Privileged users and computer state combinations.
     *
     * @return array
     */
    public static function privileged_user_computer_state_provider(): array {
        $cases = [];
        foreach (['teacher', 'manager', 'admin'] as $role) {
            foreach (self::computer_state_provider() as $name => $statecase) {
                $cases[$role . '_' . $name] = array_merge([$role], $statecase);
            }
        }
        return $cases;
    }

    /**
     * Running computers get an Open virtual machine action in a new tab.
     */
    public function test_action_open_when_computer_running(): void {
        $computer = $this->create_computer($this->student->id, 'started');
        $this->setUser($this->student);

        $item = $this->get_overview()->get_actions_overview();
        $this->assertEquals(get_string('openvirtualmachine', 'guacamole'), $item->get_value());
        $this->assert_start_action($item, (int) $computer->id);
    }

    /**
     * Stopped computers get a Start action when the image is usable.
     */
    public function test_action_start_when_computer_stopped(): void {
        $computer = $this->create_computer($this->student->id, 'stopped');
        $this->setUser($this->student);

        $item = $this->get_overview()->get_actions_overview();
        $this->assertEquals(get_string('start', 'guacamole'), $item->get_value());
        $this->assert_start_action($item, (int) $computer->id);
    }

    /**
     * Students without a computer get Create and start.
     */
    public function test_action_create_and_start_when_no_computer(): void {
        $this->setUser($this->student);

        $item = $this->get_overview()->get_actions_overview();
        $this->assertEquals(get_string('createandstart', 'guacamole'), $item->get_value());
        $this->assert_start_action($item, 0);
    }

    /**
     * Teachers without their own computer get the same Create and start action as students.
     */
    public function test_teacher_action_create_and_start_when_no_computer(): void {
        $this->create_computer($this->student->id, 'started');
        $this->setUser($this->teacher);

        $item = $this->get_overview()->get_actions_overview();
        $this->assertEquals(get_string('createandstart', 'guacamole'), $item->get_value());
        $this->assert_start_action($item, 0, (int) $this->teacher->id);
    }

    /**
     * Blocked cases fall back to the activity view page in the same tab.
     *
     * @dataProvider fallback_action_provider
     * @param string $case Scenario name.
     */
    public function test_action_falls_back_to_view(string $case): void {
        global $DB;

        switch ($case) {
            case 'inactive':
                $this->image->active = 0;
                $DB->update_record('guacamole_images', $this->image);
                break;
            case 'full':
                $this->image->maxnuminstances = 1;
                $DB->update_record('guacamole_images', $this->image);
                $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
                $this->create_computer($other->id, 'started');
                break;
            case 'deleting':
                $this->create_computer($this->student->id, 'deleting');
                break;
            case 'loading':
                $this->create_computer($this->student->id, 'loading');
                break;
            case 'creating':
                $this->create_computer($this->student->id, 'creating');
                break;
            case 'mismatch':
                $this->create_computer($this->student->id, 'stopped', 'old-image');
                break;
        }

        $this->setUser($this->student);
        $item = $this->get_overview()->get_actions_overview();
        $this->assertEquals(get_string('view'), $item->get_value());

        $content = $item->get_content();
        $this->assertInstanceOf(\core\output\action_link::class, $content);
        $this->assertStringContainsString('/mod/guacamole/view.php', $content->url->out(false));
        $this->assertEquals($this->cm->id, $content->url->get_param('id'));
        $this->assertArrayNotHasKey('target', $content->attributes);
        $this->assertStringContainsString('btn', $content->attributes['class']);
    }

    /**
     * Fallback action scenarios.
     *
     * @return array
     */
    public static function fallback_action_provider(): array {
        return [
            'inactive_image' => ['inactive'],
            'full_capacity' => ['full'],
            'deleting' => ['deleting'],
            'loading' => ['loading'],
            'creating' => ['creating'],
            'mismatched_cloudimage' => ['mismatch'],
        ];
    }

    /**
     * Return the overview instance for the current course module.
     *
     * @return object
     */
    private function get_overview() {
        return \core_courseformat\local\overview\overviewfactory::create($this->cm);
    }

    /**
     * Return a teacher, manager, or admin user.
     *
     * @param string $role Role name.
     * @return \stdClass
     */
    private function get_privileged_user(string $role): \stdClass {
        if ($role === 'admin') {
            return get_admin();
        }
        if ($role === 'manager') {
            return $this->manager;
        }
        return $this->teacher;
    }

    /**
     * Assert the current user sees their own computer state column.
     *
     * @param string|null $state Computer state, or null when no record exists.
     * @param string $expectedvalue Overview value.
     * @param string $expectedstring Language string identifier for the badge.
     */
    private function assert_personal_computer_state(?string $state, string $expectedvalue, string $expectedstring): void {
        $items = $this->get_overview()->get_extra_overview_items();
        $this->assertArrayHasKey('computerstate', $items);
        $this->assertArrayNotHasKey('instances', $items);
        $this->assertEquals(get_string('overviewcomputerstate', 'guacamole'), $items['computerstate']->get_name());
        $this->assertEquals($expectedvalue, $items['computerstate']->get_value());
        $this->assertStringContainsString(get_string($expectedstring, 'guacamole'), $items['computerstate']->get_content());
        $this->assertStringContainsString('badge', $items['computerstate']->get_content());

        if ($state === 'started' || $state === 'stopped') {
            $this->assertStringContainsString(get_string('laststart', 'guacamole'), $items['computerstate']->get_content());
            $this->assertStringContainsString(get_string('datetodelete', 'guacamole'), $items['computerstate']->get_content());
        }
        if ($state === 'deleting') {
            $this->assertStringContainsString(get_string('datetodelete', 'guacamole'), $items['computerstate']->get_content());
        }
    }

    /**
     * Create a guacamole image record.
     *
     * @param array $overrides Field overrides.
     * @return \stdClass
     */
    private function create_image(array $overrides = []): \stdClass {
        global $DB;

        $image = (object) array_merge([
            'name' => 'Test image',
            'guaidconnection' => '1',
            'cloudimage' => 'test-image',
            'defaultminutestoshutdown' => 60,
            'defaultdaystodelete' => 7,
            'maxnuminstances' => 5,
            'active' => 1,
        ], $overrides);
        $image->id = $DB->insert_record('guacamole_images', $image);
        return $image;
    }

    /**
     * Create a computer record for a user.
     *
     * @param int $userid User id.
     * @param string $state Computer state.
     * @param string|null $cloudimage Cloud image name.
     * @return \stdClass
     */
    private function create_computer(int $userid, string $state, ?string $cloudimage = null): \stdClass {
        global $DB;

        $now = time();
        $computer = (object) [
            'imageid' => $this->image->id,
            'userid' => $userid,
            'cloudimage' => $cloudimage ?? $this->image->cloudimage,
            'guaidconnection' => '1',
            'state' => $state,
            'timecreated' => $now,
            'timelaststart' => $now,
            'timelaststop' => $state === 'stopped' ? $now : 0,
            'minutestoshutdown' => 60,
            'daystodelete' => 7,
            'timetodelete' => $now + (7 * DAYSECS),
            'root' => 'http://localhost',
        ];
        $computer->id = $DB->insert_record('guacamole_computers', $computer);
        return $computer;
    }

    /**
     * Assert a start.php action link opened in a new tab.
     *
     * @param \core_courseformat\local\overview\overviewitem $item Overview item.
     * @param int $computerid Expected computer id.
     * @param int|null $userid Expected user id, defaulting to the student.
     */
    private function assert_start_action($item, int $computerid, ?int $userid = null): void {
        $content = $item->get_content();
        $this->assertInstanceOf(\core\output\action_link::class, $content);
        $this->assertStringContainsString('/mod/guacamole/instances/start.php', $content->url->out(false));
        $this->assertEquals($this->image->id, $content->url->get_param('img'));
        $this->assertEquals($userid ?? $this->student->id, $content->url->get_param('usr'));
        $this->assertEquals($this->cm->id, $content->url->get_param('id'));
        $this->assertEquals($this->activity->id, $content->url->get_param('gu'));
        $this->assertEquals($computerid, $content->url->get_param('comp'));
        $this->assertEquals('_blank', $content->attributes['target']);
        $this->assertEquals('noopener', $content->attributes['rel']);
        $this->assertStringContainsString('btn', $content->attributes['class']);
    }
}
