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
 * Unit tests for GCP RUNNING verification before a VM is marked started.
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
 * Tests for waiting on GCP RUNNING and applying the resulting computer state.
 *
 * @covers ::guacamole_wait_for_instance_running
 * @covers ::guacamole_confirm_computer_running
 * @covers ::guacamole_mark_computer_started
 * @covers ::guacamole_mark_computer_start_failed
 * @covers ::guacamole_gcp_status_is_terminal
 * @covers ::guacamole_computer_start_timed_out
 * @covers ::guacamole_apply_status_poll
 * @covers ::guacamole_guest_os_wait_secs
 * @covers ::guacamole_guest_os_is_ready
 * @covers ::guacamole_computer_boot_is_new
 * @covers ::guacamole_status_poll_timeout_ms
 */
final class instance_status_test extends \advanced_testcase {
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
     * Inserts a loading computer row for the given user.
     *
     * @param \stdClass $user Moodle user.
     * @return \stdClass Stored computer record.
     */
    private function create_loading_computer(\stdClass $user): \stdClass {
        global $DB;

        $record = guacamole_new_computer_record($this->image, $user, $this->guacamole, 'loading', time());
        $record->id = $DB->insert_record('guacamole_computers', $record);
        return $record;
    }

    /**
     * Returns a no-op sleeper and a mutable clock for bounded wait tests.
     *
     * @return array{0: callable, 1: callable, 2: \stdClass}
     */
    private function fake_time(): array {
        $timer = (object) ['now' => 1000, 'slept' => 0];
        $clock = static function () use ($timer): int {
            return $timer->now;
        };
        $sleeper = static function (int $seconds) use ($timer): void {
            $timer->slept += $seconds;
            $timer->now += $seconds;
        };
        return [$sleeper, $clock, $timer];
    }

    /**
     * An instance that is already RUNNING is accepted on the first poll.
     */
    public function test_immediate_running_marks_started(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $computer = $this->create_loading_computer($user);
        [$sleeper, $clock, $timer] = $this->fake_time();

        $updated = guacamole_confirm_computer_running(
            $computer,
            static function (): string {
                return 'RUNNING';
            },
            30,
            3,
            $sleeper,
            $clock
        );

        $stored = $DB->get_record('guacamole_computers', ['id' => $computer->id], '*', MUST_EXIST);
        $this->assertEquals('started', $updated->state);
        $this->assertEquals('started', $stored->state);
        $this->assertEquals(0, $timer->slept);
    }

    /**
     * RUNNING after transitional GCP states still marks the computer started.
     */
    public function test_running_after_retries_marks_started(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $computer = $this->create_loading_computer($user);
        [$sleeper, $clock, $timer] = $this->fake_time();
        $calls = 0;

        $updated = guacamole_confirm_computer_running(
            $computer,
            static function () use (&$calls): string {
                $calls++;
                return $calls < 3 ? 'STAGING' : 'RUNNING';
            },
            30,
            3,
            $sleeper,
            $clock
        );

        $stored = $DB->get_record('guacamole_computers', ['id' => $computer->id], '*', MUST_EXIST);
        $this->assertEquals(3, $calls);
        $this->assertEquals('started', $updated->state);
        $this->assertEquals('started', $stored->state);
        $this->assertEquals(6, $timer->slept);
    }

    /**
     * A timeout without RUNNING must not mark the computer started.
     */
    public function test_timeout_without_running_does_not_mark_started(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $computer = $this->create_loading_computer($user);
        [$sleeper, $clock] = $this->fake_time();

        try {
            guacamole_confirm_computer_running(
                $computer,
                static function (): string {
                    return 'STAGING';
                },
                6,
                3,
                $sleeper,
                $clock
            );
            $this->fail('Expected timeout while waiting for RUNNING');
        } catch (\moodle_exception $e) {
            $this->assertEquals('vm_starttimeout', $e->errorcode);
        }

        $stored = $DB->get_record('guacamole_computers', ['id' => $computer->id], '*', MUST_EXIST);
        $this->assertEquals('stopped', $stored->state);
        $this->assertNotEquals('started', $stored->state);
    }

    /**
     * A terminal GCP state fails immediately and does not mark started.
     */
    public function test_terminal_status_does_not_mark_started(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $computer = $this->create_loading_computer($user);
        [$sleeper, $clock, $timer] = $this->fake_time();

        $this->assertTrue(guacamole_gcp_status_is_terminal('STOPPING'));
        $this->assertTrue(guacamole_gcp_status_is_terminal('TERMINATED'));
        $this->assertTrue(guacamole_gcp_status_is_terminal('STOPPED'));

        try {
            guacamole_confirm_computer_running(
                $computer,
                static function (): string {
                    return 'STOPPING';
                },
                30,
                3,
                $sleeper,
                $clock
            );
            $this->fail('Expected terminal GCP status to fail verification');
        } catch (\moodle_exception $e) {
            $this->assertEquals('vm_startfailed', $e->errorcode);
        }

        $stored = $DB->get_record('guacamole_computers', ['id' => $computer->id], '*', MUST_EXIST);
        $this->assertEquals('stopped', $stored->state);
        $this->assertEquals(0, $timer->slept);
    }

    /**
     * A GCP API exception fails verification and does not mark started.
     */
    public function test_gcp_api_exception_does_not_mark_started(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $computer = $this->create_loading_computer($user);
        [$sleeper, $clock] = $this->fake_time();

        try {
            guacamole_confirm_computer_running(
                $computer,
                static function (): string {
                    throw new \Exception('Compute API unavailable');
                },
                30,
                3,
                $sleeper,
                $clock
            );
            $this->fail('Expected GCP API exception to fail verification');
        } catch (\moodle_exception $e) {
            $this->assertEquals('gcperror', $e->errorcode);
        }

        $stored = $DB->get_record('guacamole_computers', ['id' => $computer->id], '*', MUST_EXIST);
        $this->assertEquals('stopped', $stored->state);
        $this->assertNotEquals('started', $stored->state);
    }

    /**
     * A loading computer times out only after GUACAMOLE_RUNNING_TIMEOUT_SECS.
     */
    public function test_loading_timeout_uses_timelaststart(): void {
        $user = $this->getDataGenerator()->create_user();
        $computer = $this->create_loading_computer($user);
        $computer->timelaststart = 1000;

        $this->assertFalse(guacamole_computer_start_timed_out($computer, 1000 + GUACAMOLE_RUNNING_TIMEOUT_SECS - 1));
        $this->assertTrue(guacamole_computer_start_timed_out($computer, 1000 + GUACAMOLE_RUNNING_TIMEOUT_SECS));

        $computer->state = 'started';
        $this->assertFalse(guacamole_computer_start_timed_out($computer, 1000 + GUACAMOLE_RUNNING_TIMEOUT_SECS + 10));
    }

    /**
     * Asynchronous polling leaves a loading computer unchanged while GCP is still starting.
     */
    public function test_status_poll_keeps_loading_during_provisioning(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $computer = $this->create_loading_computer($user);
        $computer->timelaststart = 1000;

        foreach (['PROVISIONING', 'STAGING', ''] as $status) {
            $result = guacamole_apply_status_poll($computer, $status, 1010);
            $this->assertFalse($result->ready);
            $this->assertFalse($result->failed);
            $this->assertFalse($result->timedout);
            $this->assertEquals($status, $result->status);
        }

        $stored = $DB->get_record('guacamole_computers', ['id' => $computer->id], '*', MUST_EXIST);
        $this->assertEquals('loading', $stored->state);
    }

    /**
     * Asynchronous polling marks the computer started after GCP reports RUNNING
     * when the guest-OS wait is disabled.
     */
    public function test_status_poll_running_marks_started(): void {
        global $CFG, $DB;

        $CFG->guacamole_seconds_wait = 0;
        $user = $this->getDataGenerator()->create_user();
        $computer = $this->create_loading_computer($user);

        $staging = guacamole_apply_status_poll($computer, 'STAGING', time());
        $this->assertFalse($staging->ready);
        $this->assertEquals('loading', $DB->get_field('guacamole_computers', 'state', ['id' => $computer->id]));

        $result = guacamole_apply_status_poll($computer, 'RUNNING', time());
        $stored = $DB->get_record('guacamole_computers', ['id' => $computer->id], '*', MUST_EXIST);

        $this->assertTrue($result->ready);
        $this->assertFalse($result->failed);
        $this->assertEquals('started', $result->computer->state);
        $this->assertEquals('started', $stored->state);
    }

    /**
     * Asynchronous polling keeps loading when TERMINATED is observed just after start.
     */
    public function test_status_poll_terminated_during_grace_keeps_loading(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $computer = $this->create_loading_computer($user);
        $computer->timelaststart = 1000;
        $DB->update_record('guacamole_computers', $computer);

        $result = guacamole_apply_status_poll($computer, 'TERMINATED', 1000 + GUACAMOLE_START_GRACE_SECS - 1);
        $stored = $DB->get_record('guacamole_computers', ['id' => $computer->id], '*', MUST_EXIST);

        $this->assertFalse($result->ready);
        $this->assertFalse($result->failed);
        $this->assertFalse($result->timedout);
        $this->assertEquals('loading', $stored->state);
    }

    /**
     * Asynchronous polling fails on a terminal GCP state after the start grace window.
     */
    public function test_status_poll_terminal_marks_failed(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $computer = $this->create_loading_computer($user);
        $computer->timelaststart = 1000;
        $DB->update_record('guacamole_computers', $computer);

        $result = guacamole_apply_status_poll($computer, 'TERMINATED', 1000 + GUACAMOLE_START_GRACE_SECS);
        $stored = $DB->get_record('guacamole_computers', ['id' => $computer->id], '*', MUST_EXIST);

        $this->assertFalse($result->ready);
        $this->assertTrue($result->failed);
        $this->assertFalse($result->timedout);
        $this->assertEquals('stopped', $stored->state);
        $this->assertNotEquals('started', $stored->state);
    }

    /**
     * Asynchronous polling times out a loading computer that never reaches RUNNING.
     */
    public function test_status_poll_timeout_marks_failed(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $computer = $this->create_loading_computer($user);
        $computer->timelaststart = 1000;
        $DB->update_record('guacamole_computers', $computer);

        $result = guacamole_apply_status_poll(
            $computer,
            'STAGING',
            1000 + GUACAMOLE_RUNNING_TIMEOUT_SECS
        );
        $stored = $DB->get_record('guacamole_computers', ['id' => $computer->id], '*', MUST_EXIST);

        $this->assertFalse($result->ready);
        $this->assertTrue($result->failed);
        $this->assertTrue($result->timedout);
        $this->assertEquals('stopped', $stored->state);
        $this->assertNotEquals('started', $stored->state);
    }

    /**
     * RUNNING still wins if the timeout window has already elapsed.
     */
    public function test_status_poll_running_after_timeout_window_marks_started(): void {
        global $CFG, $DB;

        $CFG->guacamole_seconds_wait = 0;
        $user = $this->getDataGenerator()->create_user();
        $computer = $this->create_loading_computer($user);
        $computer->timelaststart = 1000;
        $DB->update_record('guacamole_computers', $computer);

        $result = guacamole_apply_status_poll(
            $computer,
            'RUNNING',
            1000 + GUACAMOLE_RUNNING_TIMEOUT_SECS + 5
        );
        $stored = $DB->get_record('guacamole_computers', ['id' => $computer->id], '*', MUST_EXIST);

        $this->assertTrue($result->ready);
        $this->assertFalse($result->timedout);
        $this->assertEquals('started', $stored->state);
    }

    /**
     * RUNNING before the guest-OS wait elapses keeps the computer loading.
     */
    public function test_status_poll_running_before_guest_wait_keeps_loading(): void {
        global $CFG, $DB;

        $CFG->guacamole_seconds_wait = 50;
        $user = $this->getDataGenerator()->create_user();
        $computer = $this->create_loading_computer($user);
        $computer->timecreated = 1000;
        $computer->timelaststart = 1000;
        $computer->timelaststop = 0;
        $DB->update_record('guacamole_computers', $computer);

        $result = guacamole_apply_status_poll($computer, 'RUNNING', 1049);
        $stored = $DB->get_record('guacamole_computers', ['id' => $computer->id], '*', MUST_EXIST);

        $this->assertFalse($result->ready);
        $this->assertFalse($result->failed);
        $this->assertFalse($result->timedout);
        $this->assertEquals('RUNNING', $result->status);
        $this->assertEquals('loading', $stored->state);
        $this->assertNotEquals('started', $stored->state);
    }

    /**
     * RUNNING after the guest-OS wait elapses marks the computer started.
     */
    public function test_status_poll_running_after_guest_wait_marks_started(): void {
        global $CFG, $DB;

        $CFG->guacamole_seconds_wait = 50;
        $user = $this->getDataGenerator()->create_user();
        $computer = $this->create_loading_computer($user);
        $computer->timecreated = 1000;
        $computer->timelaststart = 1000;
        $computer->timelaststop = 0;
        $DB->update_record('guacamole_computers', $computer);

        $result = guacamole_apply_status_poll($computer, 'RUNNING', 1050);
        $stored = $DB->get_record('guacamole_computers', ['id' => $computer->id], '*', MUST_EXIST);

        $this->assertTrue($result->ready);
        $this->assertFalse($result->failed);
        $this->assertEquals('started', $result->computer->state);
        $this->assertEquals('started', $stored->state);
    }

    /**
     * A new VM uses the full guest-OS wait, a restart uses half, and a non-positive setting uses zero.
     */
    public function test_guest_os_wait_full_half_and_zero(): void {
        $user = $this->getDataGenerator()->create_user();
        $newcomputer = $this->create_loading_computer($user);
        $newcomputer->timecreated = 1000;
        $newcomputer->timelaststart = 1000;
        $newcomputer->timelaststop = 0;
        $newcomputer->state = 'loading';

        $restart = clone $newcomputer;
        $restart->timecreated = 100;
        $restart->timelaststart = 1000;
        $restart->timelaststop = 900;

        $this->assertTrue(guacamole_computer_boot_is_new($newcomputer));
        $this->assertFalse(guacamole_computer_boot_is_new($restart));
        $this->assertSame(50, guacamole_guest_os_wait_secs($newcomputer, 50));
        $this->assertSame(25, guacamole_guest_os_wait_secs($restart, 50));
        $this->assertSame(0, guacamole_guest_os_wait_secs($newcomputer, 0));
        $this->assertSame(0, guacamole_guest_os_wait_secs($restart, -5));
        $this->assertFalse(guacamole_guest_os_is_ready($newcomputer, 1049, 50));
        $this->assertTrue(guacamole_guest_os_is_ready($newcomputer, 1050, 50));
        $this->assertFalse(guacamole_guest_os_is_ready($restart, 1024, 50));
        $this->assertTrue(guacamole_guest_os_is_ready($restart, 1025, 50));
        $this->assertTrue(guacamole_guest_os_is_ready($newcomputer, 1000, 0));
    }

    /**
     * A restart stays loading until the half wait elapses, then becomes started.
     */
    public function test_status_poll_restart_uses_half_guest_wait(): void {
        global $CFG, $DB;

        $CFG->guacamole_seconds_wait = 50;
        $user = $this->getDataGenerator()->create_user();
        $computer = $this->create_loading_computer($user);
        $computer->timecreated = 100;
        $computer->timelaststart = 1000;
        $computer->timelaststop = 900;
        $DB->update_record('guacamole_computers', $computer);

        $pending = guacamole_apply_status_poll($computer, 'RUNNING', 1024);
        $this->assertFalse($pending->ready);
        $this->assertEquals('loading', $DB->get_field('guacamole_computers', 'state', ['id' => $computer->id]));

        $ready = guacamole_apply_status_poll($computer, 'RUNNING', 1025);
        $stored = $DB->get_record('guacamole_computers', ['id' => $computer->id], '*', MUST_EXIST);
        $this->assertTrue($ready->ready);
        $this->assertEquals('started', $stored->state);
    }

    /**
     * A non-positive guacamole_seconds_wait marks RUNNING computers started immediately.
     */
    public function test_status_poll_zero_guest_wait_marks_started(): void {
        global $CFG, $DB;

        $CFG->guacamole_seconds_wait = 0;
        $user = $this->getDataGenerator()->create_user();
        $computer = $this->create_loading_computer($user);
        $computer->timelaststart = 1000;
        $DB->update_record('guacamole_computers', $computer);

        $result = guacamole_apply_status_poll($computer, 'RUNNING', 1000);
        $stored = $DB->get_record('guacamole_computers', ['id' => $computer->id], '*', MUST_EXIST);

        $this->assertTrue($result->ready);
        $this->assertEquals('started', $stored->state);
    }

    /**
     * Client poll timeout includes the configured guest-OS wait.
     */
    public function test_status_poll_timeout_includes_guest_wait(): void {
        $this->assertSame(
            (GUACAMOLE_RUNNING_TIMEOUT_SECS + 50 + 30) * 1000,
            guacamole_status_poll_timeout_ms(50)
        );
        $this->assertSame(
            (GUACAMOLE_RUNNING_TIMEOUT_SECS + 30) * 1000,
            guacamole_status_poll_timeout_ms(0)
        );
    }
}
