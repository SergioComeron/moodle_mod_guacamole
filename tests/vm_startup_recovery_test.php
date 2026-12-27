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
 * Unit tests for VM start blocking, loading recovery, and non-blocking GCP helpers.
 *
 * @package    mod_guacamole
 * @copyright  2026 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_guacamole;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/guacamole/locallib.php');
require_once($CFG->dirroot . '/mod/guacamole/instances/lib.php');

/**
 * Tests for start.php state blocking and load.php loading recovery.
 *
 * @covers ::guacamole_computer_start_is_blocked
 * @covers ::guacamole_user_holds_instance_slot
 * @covers ::guacamole_loading_recovery_action
 * @covers ::guacamole_loading_should_preserve_timelaststart
 * @covers ::guacamole_guest_os_is_ready
 * @covers ::guacamole_start_in_grace_period
 * @covers ::guacamole_boot_disk_initialize_params
 * @covers ::guacamole_persistent_boot_disk
 * @covers ::createinstance
 * @covers ::startinstance
 */
final class vm_startup_recovery_test extends \advanced_testcase {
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

        global $CFG, $DB;
        $CFG->guacamole_project_cloud = 'test-project';
        $CFG->guacamole_zone_cloud = 'europe-west1-b';
        $CFG->guacamole_disk_type = 'pd-ssd';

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
     * Builds a computer record in the given state.
     *
     * @param string $state Computer state.
     * @param int $timelaststart Last start timestamp.
     * @return \stdClass
     */
    private function computer(string $state, int $timelaststart = 1000): \stdClass {
        $user = $this->getDataGenerator()->create_user();
        return guacamole_new_computer_record($this->image, $user, $this->guacamole, $state, $timelaststart);
    }

    /**
     * Only deleting and shutdown block a new start attempt.
     *
     * @dataProvider start_block_provider
     * @param string|null $state Computer state, or null when no row exists.
     * @param bool $blocked Expected blocking result.
     */
    public function test_start_blocking_states(?string $state, bool $blocked): void {
        $computer = $state === null ? null : $this->computer($state);
        $this->assertSame($blocked, guacamole_computer_start_is_blocked($computer));
    }

    /**
     * Data provider for start blocking.
     *
     * @return array[]
     */
    public static function start_block_provider(): array {
        return [
            'null' => [null, false],
            'stopped' => ['stopped', false],
            'started' => ['started', false],
            'loading' => ['loading', false],
            'creating' => ['creating', false],
            'deleting' => ['deleting', true],
            'shutdown' => ['shutdown', true],
        ];
    }

    /**
     * A student whose VM is loading or creating still occupies a lab slot.
     */
    public function test_user_holds_slot_while_loading_or_creating(): void {
        $this->assertTrue(guacamole_user_holds_instance_slot($this->computer('loading')));
        $this->assertTrue(guacamole_user_holds_instance_slot($this->computer('creating')));
        $this->assertTrue(guacamole_user_holds_instance_slot($this->computer('started')));
        $this->assertFalse(guacamole_user_holds_instance_slot($this->computer('stopped')));
        $this->assertFalse(guacamole_user_holds_instance_slot(null));
    }

    /**
     * Loading recovery maps each GCP status to the matching load.php action.
     *
     * @dataProvider loading_recovery_provider
     * @param string $gcpstatus GCP status string.
     * @param int $timelaststart Last start timestamp.
     * @param string $expected Expected recovery action.
     */
    public function test_loading_recovery_actions(string $gcpstatus, int $timelaststart, string $expected): void {
        global $CFG;

        $CFG->guacamole_seconds_wait = 0;
        $computer = $this->computer('loading', $timelaststart);
        $this->assertSame(
            $expected,
            guacamole_loading_recovery_action($gcpstatus, $computer, 1000 + 10)
        );
    }

    /**
     * Data provider for loading recovery.
     *
     * @return array[]
     */
    public static function loading_recovery_provider(): array {
        $fresh = 1000;
        $timedout = 1000 + 10 - GUACAMOLE_RUNNING_TIMEOUT_SECS;

        return [
            'running' => ['RUNNING', $fresh, 'enter'],
            'provisioning' => ['PROVISIONING', $fresh, 'poll'],
            'staging' => ['STAGING', $fresh, 'poll'],
            'repairing' => ['REPAIRING', $fresh, 'poll'],
            'terminated' => ['TERMINATED', $fresh, 'start'],
            'stopped' => ['STOPPED', $fresh, 'start'],
            'suspended' => ['SUSPENDED', $fresh, 'start'],
            'missing fresh' => ['', $fresh, 'poll'],
            'missing timed out' => ['', $timedout, 'recreate'],
        ];
    }

    /**
     * An in-progress loading poll keeps timelaststart so the RUNNING timeout still applies.
     */
    public function test_loading_poll_preserves_timelaststart_until_timeout(): void {
        $computer = $this->computer('loading', 1000);

        $this->assertTrue(guacamole_loading_should_preserve_timelaststart($computer, 'poll', 1010));
        $this->assertFalse(
            guacamole_loading_should_preserve_timelaststart(
                $computer,
                'poll',
                1000 + GUACAMOLE_RUNNING_TIMEOUT_SECS
            )
        );
        $this->assertTrue(guacamole_loading_should_preserve_timelaststart($computer, 'enter', 1010));
        $this->assertFalse(guacamole_loading_should_preserve_timelaststart($computer, 'start', 1010));
        $this->assertFalse(guacamole_loading_should_preserve_timelaststart($computer, 'recreate', 1010));
    }

    /**
     * RUNNING keeps polling while the guest-OS wait is still in progress.
     */
    public function test_loading_recovery_running_waits_for_guest_os(): void {
        global $CFG;

        $CFG->guacamole_seconds_wait = 50;
        $computer = $this->computer('loading', 1000);

        $this->assertSame('poll', guacamole_loading_recovery_action('RUNNING', $computer, 1010));
        $this->assertSame('enter', guacamole_loading_recovery_action('RUNNING', $computer, 1050));
    }

    /**
     * TERMINATED is ignored only during the post-start grace window.
     */
    public function test_start_grace_period(): void {
        $computer = $this->computer('loading', 1000);

        $this->assertTrue(guacamole_start_in_grace_period($computer, 1000 + GUACAMOLE_START_GRACE_SECS - 1));
        $this->assertFalse(guacamole_start_in_grace_period($computer, 1000 + GUACAMOLE_START_GRACE_SECS));

        $computer->state = 'started';
        $this->assertFalse(guacamole_start_in_grace_period($computer, 1010));
    }

    /**
     * A new boot disk is created from the lab image with a stable disk name.
     */
    public function test_initialize_params_create_named_persistent_disk(): void {
        $params = guacamole_boot_disk_initialize_params('lab-1-2', 'test-image');

        $this->assertSame('lab-1-2', $params->getDiskName());
        $this->assertSame(
            'https://www.googleapis.com/compute/v1/projects/test-project/global/images/test-image',
            $params->getSourceImage()
        );
        $this->assertSame(
            'projects/test-project/zones/europe-west1-b/diskTypes/pd-ssd',
            $params->getDiskType()
        );
    }

    /**
     * Boot disks keep autoDelete disabled so the persistent disk survives instance deletion.
     */
    public function test_persistent_boot_disk_disables_autodelete(): void {
        $fromimage = guacamole_persistent_boot_disk(
            null,
            guacamole_boot_disk_initialize_params('lab-1-2', 'test-image')
        );
        $this->assertFalse($fromimage->getAutoDelete());
        $this->assertTrue((bool) $fromimage->getBoot());
        $this->assertSame('lab-1-2', $fromimage->getInitializeParams()->getDiskName());

        $existing = guacamole_persistent_boot_disk(
            'https://www.googleapis.com/compute/v1/projects/test-project/zones/europe-west1-b/disks/lab-1-2'
        );
        $this->assertFalse($existing->getAutoDelete());
        $this->assertSame(
            'https://www.googleapis.com/compute/v1/projects/test-project/zones/europe-west1-b/disks/lab-1-2',
            $existing->getSource()
        );
    }

    /**
     * VM create and start no longer wait for the zone operation to finish.
     */
    public function test_create_and_start_are_non_blocking(): void {
        $create = new \ReflectionFunction('createinstance');
        $start = new \ReflectionFunction('startinstance');
        $delete = new \ReflectionFunction('deleteinstance');

        $createsrc = $this->function_source($create);
        $startsrc = $this->function_source($start);
        $deletesrc = $this->function_source($delete);

        $this->assertStringNotContainsString('waitForZoneOperationCompletion', $createsrc);
        $this->assertStringNotContainsString('waitforzoneoperationcompletion', strtolower($createsrc));
        $this->assertStringNotContainsString('disks->insert', $createsrc);
        $this->assertStringContainsString('instances->insert', $createsrc);
        $this->assertStringContainsString('guacamole_boot_disk_initialize_params', $createsrc);

        $this->assertStringNotContainsString('waitForZoneOperationCompletion', $startsrc);
        $this->assertStringContainsString('instances->start', $startsrc);

        $this->assertStringContainsString('waitForZoneOperationCompletion', $deletesrc);
    }

    /**
     * Returns the source of a loaded function.
     *
     * @param \ReflectionFunction $function Function reflection.
     * @return string
     */
    private function function_source(\ReflectionFunction $function): string {
        $file = $function->getFileName();
        $lines = file($file);
        return implode('', array_slice(
            $lines,
            $function->getStartLine() - 1,
            $function->getEndLine() - $function->getStartLine() + 1
        ));
    }
}
