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
}
