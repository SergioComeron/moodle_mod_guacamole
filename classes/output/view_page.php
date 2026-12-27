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
 * Renderable for the guacamole activity view page.
 *
 * @package    mod_guacamole
 * @copyright  2026 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_guacamole\output;

use renderable;
use renderer_base;
use templatable;

/**
 * Activity view page data for the Mustache template.
 *
 * @package    mod_guacamole
 * @copyright  2026 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class view_page implements renderable, templatable {
    /** @var \stdClass Activity instance. */
    private \stdClass $guacamole;

    /** @var \stdClass|\cm_info Course module. */
    private object $cm;

    /** @var \stdClass Disk image assigned to the activity. */
    private \stdClass $image;

    /** @var \stdClass|null Computer assigned to the current user, if any. */
    private ?\stdClass $computer;

    /** @var \stdClass|null Computer currently started by the current user, if any. */
    private ?\stdClass $startedcomputer;

    /** @var int Remaining lab slots for this image. */
    private int $instancesavailable;

    /** @var int Current user id. */
    private int $userid;

    /** @var string Admin help HTML from plugin settings. */
    private string $help;

    /** @var int Unix timestamp used for remaining-time calculations. */
    private int $now;

    /**
     * Constructor.
     *
     * @param \stdClass $guacamole Activity record.
     * @param \stdClass|\cm_info $cm Course module.
     * @param \stdClass $image Image record.
     * @param \stdClass|null $computer User computer record, or null.
     * @param \stdClass|null $startedcomputer Started computer record, or null.
     * @param int $instancesavailable Remaining slots for the image.
     * @param int $userid Current user id.
     * @param string $help Admin help HTML.
     * @param int|null $now Unix timestamp, or null to use the current time.
     */
    public function __construct(
        \stdClass $guacamole,
        object $cm,
        \stdClass $image,
        ?\stdClass $computer,
        ?\stdClass $startedcomputer,
        int $instancesavailable,
        int $userid,
        string $help = '',
        ?int $now = null
    ) {
        $this->guacamole = $guacamole;
        $this->cm = $cm;
        $this->image = $image;
        $this->computer = $computer;
        $this->startedcomputer = $startedcomputer;
        $this->instancesavailable = $instancesavailable;
        $this->userid = $userid;
        $this->help = $help;
        $this->now = $now ?? time();
    }

    /**
     * Whether the page exposes a start, open or recreate button.
     *
     * @return bool
     */
    public function has_action_buttons(): bool {
        $data = $this->export_for_template_data();
        return !empty($data['hasactions']);
    }

    /**
     * Whether the page should poll instances/status.php until the VM is ready.
     *
     * @return bool
     */
    public function should_poll_status(): bool {
        $data = $this->export_for_template_data();
        return !empty($data['shouldpoll']);
    }

    /**
     * Whether view.php should load the AMD module for buttons or status polling.
     *
     * @return bool
     */
    public function needs_javascript(): bool {
        return $this->has_action_buttons() || $this->should_poll_status();
    }

    /**
     * Export this data so it can be used as the context for a mustache template.
     *
     * @param renderer_base $output The renderer.
     * @return array|\stdClass
     */
    public function export_for_template(renderer_base $output) {
        return $this->export_for_template_data();
    }

    /**
     * Build the template context.
     *
     * @return array
     */
    private function export_for_template_data(): array {
        $helphtml = $this->format_help();
        $context = [
            'hasalert' => false,
            'alertclass' => 'alert-danger',
            'alertmessage' => '',
            'showslots' => false,
            'slotslabel' => '',
            'hasmachine' => false,
            'machine' => null,
            'hascreatebutton' => false,
            'createurl' => '',
            'createlabel' => get_string('createandstart', 'guacamole'),
            'hasoutdated' => false,
            'outdated' => null,
            'hashelp' => $helphtml !== '',
            'helptitle' => get_string('help', 'guacamole'),
            'helphtml' => $helphtml,
            'hasactions' => false,
            'shouldpoll' => false,
            'poll' => null,
            'openinnewtab' => get_string('openinnewtab', 'guacamole'),
            'closelabel' => get_string('closebuttontitle', 'moodle'),
        ];

        if ($this->startedcomputer !== null && $this->startedcomputer->state !== 'deleting') {
            $context['hasmachine'] = true;
            $context['machine'] = $this->export_machine(
                $this->startedcomputer,
                get_string('openvirtualmachine', 'guacamole'),
                (int) $this->startedcomputer->id,
                true
            );
            $context['hasactions'] = true;
            return $context;
        }

        if ($this->startedcomputer !== null && $this->startedcomputer->state === 'deleting') {
            return $this->with_alert($context, get_string('ondeleting', 'guacamole'), 'alert-warning');
        }

        // The started-computer lookup only returns a started row, so creating,
        // loading and shutdown must be handled from $this->computer before slot checks.
        if ($this->computer !== null && $this->computer->state === 'deleting') {
            return $this->with_alert($context, get_string('ondeleting', 'guacamole'), 'alert-warning');
        }

        if ($this->computer !== null && in_array($this->computer->state, ['creating', 'loading'], true)) {
            return $this->export_transitional_state($context, $this->computer);
        }

        if ($this->computer !== null && $this->computer->state === 'shutdown') {
            return $this->export_transitional_state($context, $this->computer);
        }

        if ($this->instancesavailable <= 0) {
            $context['showslots'] = true;
            $context['slotslabel'] = $this->slots_label();
            return $this->with_alert($context, get_string('noavailable', 'guacamole'), 'alert-danger');
        }

        if ($this->computer === null) {
            if ((int) $this->image->active === 1) {
                $context['showslots'] = true;
                $context['slotslabel'] = $this->slots_label();
                $context['hascreatebutton'] = true;
                $context['createurl'] = $this->start_url(0);
                $context['hasactions'] = true;
                return $context;
            }
            return $this->with_alert($context, get_string('machinedesactivated', 'guacamole'), 'alert-danger');
        }

        if ((int) $this->image->active !== 1) {
            return $this->with_alert($context, get_string('machinedesactivated', 'guacamole'), 'alert-danger');
        }

        $context['hasmachine'] = true;
        $context['machine'] = $this->export_machine(
            $this->computer,
            get_string('start', 'guacamole'),
            (int) $this->computer->id,
            true
        );
        $context['hasactions'] = true;

        if ($this->image->cloudimage !== $this->computer->cloudimage) {
            $context['hasoutdated'] = true;
            $context['outdated'] = [
                'badge' => get_string('outdatedbaseimage', 'guacamole'),
                'title' => get_string('notice', 'guacamole'),
                'message' => get_string('machinenewbaseimage', 'guacamole'),
                'detail' => get_string('youcandeleteifyouwish', 'guacamole'),
                'createurl' => $this->start_url(0),
                'createlabel' => get_string('createnewdeleting', 'guacamole'),
            ];
        }

        return $context;
    }

    /**
     * Export a creating, loading or shutdown computer with no action button.
     *
     * @param array $context Current template context.
     * @param \stdClass $computer Computer record in a transitional state.
     * @return array
     */
    private function export_transitional_state(array $context, \stdClass $computer): array {
        $state = (string) $computer->state;
        $creatingorloading = in_array($state, ['creating', 'loading'], true);

        $machine = $this->export_machine($computer, '', (int) $computer->id, false);
        $machine['hasstatus'] = true;
        $machine['hasspinner'] = $creatingorloading;
        $machine['statusalertclass'] = $creatingorloading ? 'alert-info' : 'alert-warning';
        $machine['statusmessage'] = $this->transitional_message($state);

        $context['hasmachine'] = true;
        $context['machine'] = $machine;
        $context['hasactions'] = false;
        $context['hasoutdated'] = false;
        $context['hascreatebutton'] = false;

        if ($creatingorloading) {
            $context['shouldpoll'] = true;
            $context['poll'] = $this->export_poll_config();
        }

        return $context;
    }

    /**
     * Status message for a creating, loading or shutdown computer.
     *
     * @param string $state Computer state.
     * @return string
     */
    private function transitional_message(string $state): string {
        return match ($state) {
            'creating' => get_string('viewcreating', 'guacamole'),
            'loading' => get_string('viewloading', 'guacamole'),
            default => get_string('viewshutdown', 'guacamole'),
        };
    }

    /**
     * Client poll settings for instances/status.php.
     *
     * @return array
     */
    private function export_poll_config(): array {
        global $CFG;

        require_once(__DIR__ . '/../../locallib.php');

        return [
            'statusurl' => $CFG->wwwroot . '/mod/guacamole/instances/status.php',
            'cmid' => (int) $this->cm->id,
            'imageid' => (int) $this->image->id,
            'userid' => $this->userid,
            'sesskey' => sesskey(),
            'intervalms' => 5000,
            'timeoutms' => (GUACAMOLE_RUNNING_TIMEOUT_SECS + 30) * 1000,
        ];
    }

    /**
     * Attach an alert to the template context.
     *
     * @param array $context Current context.
     * @param string $message Alert text.
     * @param string $alertclass Bootstrap alert class.
     * @return array
     */
    private function with_alert(array $context, string $message, string $alertclass): array {
        $context['hasalert'] = true;
        $context['alertclass'] = $alertclass;
        $context['alertmessage'] = $message;
        return $context;
    }

    /**
     * Export machine details and the primary action button.
     *
     * @param \stdClass $computer Computer record.
     * @param string $buttonlabel Primary button label.
     * @param int $computerid Computer id used in the start URL.
     * @param bool $hasbutton Whether the primary action button is shown.
     * @return array
     */
    private function export_machine(
        \stdClass $computer,
        string $buttonlabel,
        int $computerid,
        bool $hasbutton
    ): array {
        $rows = [
            [
                'label' => get_string('datecreation', 'guacamole'),
                'value' => $this->format_date((int) $computer->timecreated),
            ],
            [
                'label' => get_string('laststart', 'guacamole'),
                'value' => $this->format_date((int) $computer->timelaststart),
            ],
            [
                'label' => get_string('datetodelete', 'guacamole'),
                'value' => $this->format_date((int) $computer->timetodelete),
            ],
            [
                'label' => get_string('imagename', 'guacamole'),
                'value' => $computer->cloudimage,
            ],
            [
                'label' => get_string('state', 'guacamole'),
                'value' => $this->state_label((string) $computer->state),
            ],
        ];

        $deleteremaining = $this->remaining_label((int) $computer->timetodelete);
        if ($deleteremaining !== null) {
            $rows[] = [
                'label' => get_string('timeremainingdelete', 'guacamole'),
                'value' => $deleteremaining,
            ];
        }

        if ($this->should_show_shutdown_remaining($computer)) {
            $shutdowntime = (int) $computer->timelaststart + ((int) $computer->minutestoshutdown * 60);
            $shutdownremaining = $this->remaining_label($shutdowntime);
            if ($shutdownremaining !== null) {
                $rows[] = [
                    'label' => get_string('timeremainingshutdown', 'guacamole'),
                    'value' => $shutdownremaining,
                ];
            }
        }

        return [
            'rows' => $rows,
            'hasbutton' => $hasbutton,
            'buttonurl' => $hasbutton ? $this->start_url($computerid) : '',
            'buttonlabel' => $buttonlabel,
            'hasstatus' => false,
            'hasspinner' => false,
            'statusalertclass' => '',
            'statusmessage' => '',
        ];
    }

    /**
     * Whether remaining shutdown time is relevant for this computer.
     *
     * @param \stdClass $computer Computer record.
     * @return bool
     */
    private function should_show_shutdown_remaining(\stdClass $computer): bool {
        if ((int) $computer->minutestoshutdown <= 0 || (int) $computer->timelaststart <= 0) {
            return false;
        }
        return in_array($computer->state, ['started', 'loading', 'creating', 'shutdown'], true);
    }

    /**
     * Format a remaining duration, or null when the target time is not set.
     *
     * @param int $until Target Unix timestamp.
     * @return string|null
     */
    private function remaining_label(int $until): ?string {
        if ($until <= 0) {
            return null;
        }
        $seconds = max(0, $until - $this->now);
        return format_time($seconds);
    }

    /**
     * Format a Unix timestamp with the current user's date settings.
     *
     * @param int $timestamp Unix timestamp.
     * @return string
     */
    private function format_date(int $timestamp): string {
        if ($timestamp <= 0) {
            return get_string('none');
        }
        return userdate($timestamp);
    }

    /**
     * Human-readable computer state. Normal states stay plain text.
     *
     * @param string $state Stored computer state.
     * @return string
     */
    private function state_label(string $state): string {
        return match ($state) {
            'started' => get_string('overviewrunning', 'guacamole'),
            'stopped' => get_string('overviewstopped', 'guacamole'),
            'loading', 'creating' => get_string('overviewloading', 'guacamole'),
            'shutdown' => get_string('overviewstopping', 'guacamole'),
            'deleting' => get_string('overviewdeleting', 'guacamole'),
            default => $state,
        };
    }

    /**
     * Label showing remaining slots out of the image maximum.
     *
     * @return string
     */
    private function slots_label(): string {
        return get_string('freeslotsavailable', 'guacamole', (object) [
            'available' => $this->instancesavailable,
            'max' => (int) $this->image->maxnuminstances,
        ]);
    }

    /**
     * Relative start URL used by the view page buttons.
     *
     * @param int $computerid Computer id, or 0 to create a new computer.
     * @return string
     */
    private function start_url(int $computerid): string {
        return './instances/start.php?img=' . (int) $this->image->id
            . '&usr=' . $this->userid
            . '&id=' . (int) $this->cm->id
            . '&gu=' . (int) $this->guacamole->id
            . '&comp=' . $computerid;
    }

    /**
     * Format admin help HTML when it is not empty.
     *
     * @return string
     */
    private function format_help(): string {
        $help = trim($this->help);
        if ($help === '') {
            return '';
        }
        return format_text($help, FORMAT_HTML);
    }
}
