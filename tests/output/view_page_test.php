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
 * Tests for the guacamole activity view page renderable.
 *
 * @package    mod_guacamole
 * @copyright  2026 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_guacamole\output;

/**
 * Tests for view_page::export_for_template().
 *
 * @covers \mod_guacamole\output\view_page
 */
final class view_page_test extends \advanced_testcase {
    /** @var int Fixed timestamp used for remaining-time assertions. */
    private const NOW = 1700000000;

    /** @var \stdClass Activity record. */
    private $guacamole;

    /** @var \stdClass Course module stand-in. */
    private $cm;

    /** @var \stdClass Image record. */
    private $image;

    /** @var \stdClass Student user. */
    private $student;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        require_once(__DIR__ . '/../../locallib.php');

        $course = $this->getDataGenerator()->create_course();
        $this->student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($this->student);

        $this->guacamole = (object) [
            'id' => 11,
            'name' => 'Lab',
            'course' => $course->id,
            'imageid' => 7,
        ];
        $this->cm = (object) [
            'id' => 21,
            'course' => $course->id,
        ];
        $this->image = (object) [
            'id' => 7,
            'name' => 'Ubuntu lab',
            'cloudimage' => 'ubuntu-base',
            'maxnuminstances' => 5,
            'active' => 1,
        ];
    }

    /**
     * No machine yet: create button, free slots, and no machine card.
     */
    public function test_export_no_machine_shows_create_button_and_slots(): void {
        $data = $this->export_page(null, null, 3);

        $this->assertFalse($data['hasalert']);
        $this->assertTrue($data['hascreatebutton']);
        $this->assertTrue($data['showslots']);
        $this->assertFalse($data['hasmachine']);
        $this->assertTrue($data['hasactions']);
        $this->assertSame(get_string('createandstart', 'guacamole'), $data['createlabel']);
        $this->assertSame(
            get_string('freeslotsavailable', 'guacamole', (object) ['available' => 3, 'max' => 5]),
            $data['slotslabel']
        );
        $this->assertSame($this->expected_url(0), $data['createurl']);
    }

    /**
     * Running machine: details, Open button, userdate() values, remaining times.
     */
    public function test_export_running_machine_shows_details_and_open_button(): void {
        $computer = $this->make_computer('started');
        $data = $this->export_page($computer, $computer, 4);

        $this->assertTrue($data['hasmachine']);
        $this->assertFalse($data['hascreatebutton']);
        $this->assertFalse($data['hasoutdated']);
        $this->assertTrue($data['hasactions']);
        $this->assertTrue($data['machine']['hasbutton']);
        $this->assertFalse($data['shouldpoll']);
        $this->assertSame(get_string('openvirtualmachine', 'guacamole'), $data['machine']['buttonlabel']);
        $this->assertSame($this->expected_url((int) $computer->id), $data['machine']['buttonurl']);

        $values = $this->row_values($data['machine']['rows']);
        $this->assertSame(userdate(self::NOW - 3600), $values[get_string('datecreation', 'guacamole')]);
        $this->assertSame(userdate(self::NOW - 600), $values[get_string('laststart', 'guacamole')]);
        $this->assertSame(userdate(self::NOW + 86400), $values[get_string('datetodelete', 'guacamole')]);
        $this->assertSame('ubuntu-base', $values[get_string('imagename', 'guacamole')]);
        $this->assertSame(get_string('overviewrunning', 'guacamole'), $values[get_string('state', 'guacamole')]);
        $this->assertSame(format_time(86400), $values[get_string('timeremainingdelete', 'guacamole')]);
        $this->assertSame(format_time(3000), $values[get_string('timeremainingshutdown', 'guacamole')]);
    }

    /**
     * Stopped machine on the same base image: details and Start button.
     */
    public function test_export_stopped_same_image_shows_start_button(): void {
        $computer = $this->make_computer('stopped');
        $data = $this->export_page($computer, null, 2);

        $this->assertTrue($data['hasmachine']);
        $this->assertFalse($data['hasoutdated']);
        $this->assertTrue($data['machine']['hasbutton']);
        $this->assertFalse($data['shouldpoll']);
        $this->assertSame(get_string('start', 'guacamole'), $data['machine']['buttonlabel']);
        $this->assertSame($this->expected_url((int) $computer->id), $data['machine']['buttonurl']);

        $values = $this->row_values($data['machine']['rows']);
        $this->assertSame(get_string('overviewstopped', 'guacamole'), $values[get_string('state', 'guacamole')]);
        $this->assertArrayNotHasKey(get_string('timeremainingshutdown', 'guacamole'), $values);
        $this->assertSame(userdate(self::NOW - 3600), $values[get_string('datecreation', 'guacamole')]);
    }

    /**
     * Stopped machine with a newer base image: existing card plus recreate notice.
     */
    public function test_export_stopped_outdated_base_image_shows_recreate_notice(): void {
        $computer = $this->make_computer('stopped');
        $computer->cloudimage = 'ubuntu-old';
        $data = $this->export_page($computer, null, 2);

        $this->assertTrue($data['hasmachine']);
        $this->assertTrue($data['hasoutdated']);
        $this->assertSame(get_string('start', 'guacamole'), $data['machine']['buttonlabel']);
        $this->assertSame(get_string('outdatedbaseimage', 'guacamole'), $data['outdated']['badge']);
        $this->assertSame(get_string('machinenewbaseimage', 'guacamole'), $data['outdated']['message']);
        $this->assertSame(get_string('youcandeleteifyouwish', 'guacamole'), $data['outdated']['detail']);
        $this->assertSame(get_string('createnewdeleting', 'guacamole'), $data['outdated']['createlabel']);
        $this->assertSame($this->expected_url(0), $data['outdated']['createurl']);
        $this->assertTrue($data['hasactions']);
    }

    /**
     * Deleting machine: blocking alert and no action buttons.
     */
    public function test_export_deleting_machine_shows_alert(): void {
        $computer = $this->make_computer('deleting');
        $data = $this->export_page($computer, null, 2);

        $this->assertTrue($data['hasalert']);
        $this->assertSame(get_string('ondeleting', 'guacamole'), $data['alertmessage']);
        $this->assertFalse($data['hasmachine']);
        $this->assertFalse($data['hasactions']);
        $this->assertFalse($data['hascreatebutton']);
        $this->assertFalse($data['shouldpoll']);
    }

    /**
     * Creating machine: metadata card, spinner alert, no action or recreate button, polling on.
     */
    public function test_export_creating_machine_hides_buttons_and_enables_polling(): void {
        $computer = $this->make_computer('creating');
        $computer->cloudimage = 'ubuntu-old';
        $data = $this->export_page($computer, null, 0);

        $this->assert_transitional_export($data, 'creating', true);
        $this->assertSame(get_string('viewcreating', 'guacamole'), $data['machine']['statusmessage']);
        $values = $this->row_values($data['machine']['rows']);
        $this->assertSame(get_string('overviewloading', 'guacamole'), $values[get_string('state', 'guacamole')]);
        $this->assert_rendered_transitional_html($computer, null, true, get_string('viewcreating', 'guacamole'));
    }

    /**
     * Loading machine: metadata card, spinner alert, no action or recreate button, polling on.
     */
    public function test_export_loading_machine_hides_buttons_and_enables_polling(): void {
        $computer = $this->make_computer('loading');
        $computer->cloudimage = 'ubuntu-old';
        $data = $this->export_page($computer, null, 2);

        $this->assert_transitional_export($data, 'loading', true);
        $this->assertSame(get_string('viewloading', 'guacamole'), $data['machine']['statusmessage']);
        $this->assert_rendered_transitional_html($computer, null, true, get_string('viewloading', 'guacamole'));
    }

    /**
     * Loading during the guest-OS wait still hides the open button and keeps polling.
     */
    public function test_export_loading_during_guest_wait_hides_open_button(): void {
        global $CFG;

        $CFG->guacamole_seconds_wait = 50;
        $computer = $this->make_computer('loading');
        $computer->timecreated = self::NOW - 10;
        $computer->timelaststart = self::NOW - 10;
        $computer->timelaststop = 0;
        $data = $this->export_page($computer, null, 2);

        $this->assertFalse(guacamole_guest_os_is_ready($computer, self::NOW, 50));
        $this->assert_transitional_export($data, 'loading', true);
        $this->assertFalse($data['hasactions']);
        $this->assertFalse($data['machine']['hasbutton']);
        $this->assertSame(get_string('viewloading', 'guacamole'), $data['machine']['statusmessage']);
        $this->assertSame(guacamole_status_poll_timeout_ms(), $data['poll']['timeoutms']);
        $this->assertSame((GUACAMOLE_RUNNING_TIMEOUT_SECS + 50 + 30) * 1000, $data['poll']['timeoutms']);
        $this->assert_rendered_transitional_html($computer, null, true, get_string('viewloading', 'guacamole'));
        $values = $this->row_values($data['machine']['rows']);
        $this->assertSame(get_string('overviewloading', 'guacamole'), $values[get_string('state', 'guacamole')]);
        $this->assertNotSame(get_string('overviewrunning', 'guacamole'), $values[get_string('state', 'guacamole')]);
    }

    /**
     * Shutdown machine: warning alert, no action button, and no status polling.
     */
    public function test_export_shutdown_machine_hides_buttons_without_polling(): void {
        $computer = $this->make_computer('shutdown');
        $computer->cloudimage = 'ubuntu-old';
        $data = $this->export_page($computer, null, 2);

        $this->assert_transitional_export($data, 'shutdown', false);
        $this->assertSame(get_string('viewshutdown', 'guacamole'), $data['machine']['statusmessage']);
        $this->assertSame('alert-warning', $data['machine']['statusalertclass']);
        $this->assertFalse($data['machine']['hasspinner']);
        $this->assert_rendered_transitional_html($computer, null, false, get_string('viewshutdown', 'guacamole'));
    }

    /**
     * Deactivated image: blocking alert when no machine is running.
     */
    public function test_export_deactivated_image_shows_alert(): void {
        $this->image->active = 0;
        $data = $this->export_page(null, null, 3);

        $this->assertTrue($data['hasalert']);
        $this->assertSame(get_string('machinedesactivated', 'guacamole'), $data['alertmessage']);
        $this->assertFalse($data['hascreatebutton']);
        $this->assertFalse($data['hasactions']);
    }

    /**
     * No slots available: blocking alert and remaining slot count.
     */
    public function test_export_no_slots_available_shows_alert(): void {
        $computer = $this->make_computer('stopped');
        $data = $this->export_page($computer, null, 0);

        $this->assertTrue($data['hasalert']);
        $this->assertSame(get_string('noavailable', 'guacamole'), $data['alertmessage']);
        $this->assertTrue($data['showslots']);
        $this->assertFalse($data['hasmachine']);
        $this->assertFalse($data['hasactions']);
        $this->assertSame(
            get_string('freeslotsavailable', 'guacamole', (object) ['available' => 0, 'max' => 5]),
            $data['slotslabel']
        );
    }

    /**
     * Dates in the export match Moodle userdate() for the current user.
     */
    public function test_export_dates_use_userdate(): void {
        $computer = $this->make_computer('started');
        $computer->timecreated = 1690000000;
        $computer->timelaststart = 1690003600;
        $computer->timetodelete = 1690500000;
        $data = $this->export_page($computer, $computer, 1);

        $values = $this->row_values($data['machine']['rows']);
        $this->assertSame(userdate(1690000000), $values[get_string('datecreation', 'guacamole')]);
        $this->assertSame(userdate(1690003600), $values[get_string('laststart', 'guacamole')]);
        $this->assertSame(userdate(1690500000), $values[get_string('datetodelete', 'guacamole')]);
        $this->assertStringNotContainsString('d-m-Y', $values[get_string('datecreation', 'guacamole')]);
    }

    /**
     * Admin help is omitted when empty and rendered with format_text() when present.
     */
    public function test_export_help_rendering(): void {
        $empty = $this->export_page(null, null, 3, '');
        $this->assertFalse($empty['hashelp']);
        $this->assertSame('', $empty['helphtml']);

        $help = '<p>Use the <strong>Guacamole</strong> disk.</p>';
        $data = $this->export_page(null, null, 3, $help);
        $this->assertTrue($data['hashelp']);
        $this->assertSame(format_text($help, FORMAT_HTML), $data['helphtml']);
        $this->assertSame(get_string('help', 'guacamole'), $data['helptitle']);
        $this->assertStringContainsString('Guacamole', $data['helphtml']);
    }

    /**
     * Assert shared export flags for creating, loading or shutdown computers.
     *
     * @param array $data Exported template context.
     * @param string $state Computer state.
     * @param bool $shouldpoll Whether status polling should be enabled.
     */
    private function assert_transitional_export(array $data, string $state, bool $shouldpoll): void {
        global $CFG;

        $this->assertTrue($data['hasmachine']);
        $this->assertFalse($data['hasactions']);
        $this->assertFalse($data['hascreatebutton']);
        $this->assertFalse($data['hasoutdated']);
        $this->assertFalse($data['machine']['hasbutton']);
        $this->assertSame('', $data['machine']['buttonurl']);
        $this->assertSame('', $data['machine']['buttonlabel']);
        $this->assertTrue($data['machine']['hasstatus']);
        $this->assertSame($shouldpoll, $data['shouldpoll']);

        if ($shouldpoll) {
            $this->assertTrue($data['machine']['hasspinner']);
            $this->assertSame('alert-info', $data['machine']['statusalertclass']);
            $this->assertIsArray($data['poll']);
            $this->assertSame($CFG->wwwroot . '/mod/guacamole/instances/status.php', $data['poll']['statusurl']);
            $this->assertSame((int) $this->cm->id, $data['poll']['cmid']);
            $this->assertSame((int) $this->image->id, $data['poll']['imageid']);
            $this->assertSame((int) $this->student->id, $data['poll']['userid']);
            $this->assertSame(sesskey(), $data['poll']['sesskey']);
            $this->assertSame(5000, $data['poll']['intervalms']);
            $this->assertSame(guacamole_status_poll_timeout_ms(), $data['poll']['timeoutms']);
        } else {
            $this->assertNull($data['poll']);
        }

        $page = $this->make_page($this->make_computer($state), null, 2);
        $this->assertFalse($page->has_action_buttons());
        $this->assertSame($shouldpoll, $page->should_poll_status());
        $this->assertSame($shouldpoll, $page->needs_javascript());
    }

    /**
     * Render the view page and assert that no action button is present.
     *
     * @param \stdClass $computer User computer.
     * @param \stdClass|null $started Started computer.
     * @param bool $shouldpoll Whether the poll metadata node should be rendered.
     * @param string $message Expected status message.
     */
    private function assert_rendered_transitional_html(
        \stdClass $computer,
        ?\stdClass $started,
        bool $shouldpoll,
        string $message
    ): void {
        global $PAGE;

        $html = $PAGE->get_renderer('mod_guacamole')->render($this->make_page($computer, $started, 2));

        $this->assertStringNotContainsString('btn-primary', $html);
        $this->assertStringNotContainsString('button2', $html);
        $this->assertStringNotContainsString(get_string('start', 'guacamole'), $html);
        $this->assertStringNotContainsString(get_string('openvirtualmachine', 'guacamole'), $html);
        $this->assertStringNotContainsString(get_string('createnewdeleting', 'guacamole'), $html);
        $this->assertStringContainsString($message, $html);
        $this->assertStringContainsString('alert', $html);

        if ($shouldpoll) {
            $this->assertStringContainsString('spinner-border', $html);
            $this->assertStringContainsString('alert-info', $html);
            $this->assertStringContainsString('id="guacamole-view-status-poll"', $html);
            $this->assertStringContainsString('data-cmid="' . (int) $this->cm->id . '"', $html);
            $this->assertStringContainsString('data-imageid="' . (int) $this->image->id . '"', $html);
            $this->assertStringContainsString('data-userid="' . (int) $this->student->id . '"', $html);
            $this->assertStringContainsString('data-sesskey="' . sesskey() . '"', $html);
        } else {
            $this->assertStringContainsString('alert-warning', $html);
            $this->assertStringNotContainsString('spinner-border', $html);
            $this->assertStringNotContainsString('guacamole-view-status-poll', $html);
        }
    }

    /**
     * Export a view page for the current fixture.
     *
     * @param \stdClass|null $computer User computer.
     * @param \stdClass|null $started Started computer.
     * @param int $available Remaining slots.
     * @param string $help Admin help HTML.
     * @return array
     */
    private function export_page(?\stdClass $computer, ?\stdClass $started, int $available, string $help = ''): array {
        global $PAGE;

        return $this->make_page($computer, $started, $available, $help)
            ->export_for_template($PAGE->get_renderer('core'));
    }

    /**
     * Build a view page renderable for the current fixture.
     *
     * @param \stdClass|null $computer User computer.
     * @param \stdClass|null $started Started computer.
     * @param int $available Remaining slots.
     * @param string $help Admin help HTML.
     * @return view_page
     */
    private function make_page(
        ?\stdClass $computer,
        ?\stdClass $started,
        int $available,
        string $help = ''
    ): view_page {
        return new view_page(
            $this->guacamole,
            $this->cm,
            $this->image,
            $computer,
            $started,
            $available,
            (int) $this->student->id,
            $help,
            self::NOW
        );
    }

    /**
     * Build a computer record for the current student and image.
     *
     * @param string $state Computer state.
     * @return \stdClass
     */
    private function make_computer(string $state): \stdClass {
        return (object) [
            'id' => 31,
            'imageid' => $this->image->id,
            'userid' => $this->student->id,
            'cloudimage' => $this->image->cloudimage,
            'state' => $state,
            'timecreated' => self::NOW - 3600,
            'timelaststart' => self::NOW - 600,
            'timetodelete' => self::NOW + 86400,
            'minutestoshutdown' => 60,
        ];
    }

    /**
     * Index exported definition-list rows by label.
     *
     * @param array $rows Exported rows.
     * @return array
     */
    private function row_values(array $rows): array {
        $values = [];
        foreach ($rows as $row) {
            $values[$row['label']] = $row['value'];
        }
        return $values;
    }

    /**
     * Expected start URL for a computer id.
     *
     * @param int $computerid Computer id, or 0 to create.
     * @return string
     */
    private function expected_url(int $computerid): string {
        return './instances/start.php?img=7&usr=' . $this->student->id . '&id=21&gu=11&comp=' . $computerid;
    }
}
