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
 * Guacamole activity overview integration for Moodle 5.0+.
 *
 * @package    mod_guacamole
 * @copyright  2026 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_guacamole\courseformat;

use cm_info;
use core\output\action_link;
use core\output\local\properties\button;
use core\output\local\properties\text_align;
use core\url;
use core_courseformat\local\overview\overviewitem;

/**
 * Course overview information for a guacamole activity.
 *
 * Uses only local database records so the Activities overview stays fast.
 *
 * @package    mod_guacamole
 * @copyright  2026 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class overview extends \core_courseformat\activityoverviewbase {
    /** @var \stdClass|null Cached guacamole instance record. */
    private ?\stdClass $guacamole = null;

    /** @var \stdClass|null|false Cached image record, false when missing. */
    private \stdClass|null|false $image = null;

    /** @var \stdClass|null|false Cached computer record for the current user, false when missing. */
    private \stdClass|null|false $computer = null;

    /**
     * Constructor.
     *
     * @param cm_info $cm The course module information.
     */
    public function __construct(cm_info $cm) {
        global $CFG;
        require_once($CFG->dirroot . '/mod/guacamole/lib.php');
        parent::__construct($cm);
    }

    #[\Override]
    public function get_extra_overview_items(): array {
        $items = [
            'image' => $this->get_image_overview(),
        ];

        $opendate = $this->get_opendate_overview();
        if ($opendate !== null) {
            $items['timeopen'] = $opendate;
        }

        if ($this->is_manager()) {
            $items['instances'] = $this->get_instances_overview();
        } else {
            $items['computerstate'] = $this->get_computer_state_overview();
        }

        return $items;
    }

    #[\Override]
    public function get_actions_overview(): ?overviewitem {
        global $USER;

        $guacamole = $this->get_guacamole();
        $image = $this->get_image();
        $computer = $this->get_computer();
        $label = get_string('view');
        $url = new url('/mod/guacamole/view.php', ['id' => $this->cm->id]);
        $attributes = ['class' => button::SECONDARY_OUTLINE->classes()];

        if ($image && $computer && $computer->state === 'started') {
            $label = get_string('openvirtualmachine', 'guacamole');
            $url = $this->get_start_url($guacamole, $image, (int) $computer->id, (int) $USER->id);
            $attributes['target'] = '_blank';
            $attributes['rel'] = 'noopener';
        } else if ($this->can_start_existing_computer($image, $computer)) {
            $label = get_string('start', 'guacamole');
            $url = $this->get_start_url($guacamole, $image, (int) $computer->id, (int) $USER->id);
            $attributes['target'] = '_blank';
            $attributes['rel'] = 'noopener';
        } else if ($this->can_create_computer($image, $computer)) {
            $label = get_string('createandstart', 'guacamole');
            $url = $this->get_start_url($guacamole, $image, 0, (int) $USER->id);
            $attributes['target'] = '_blank';
            $attributes['rel'] = 'noopener';
        }

        $content = new action_link(
            url: $url,
            text: $label,
            attributes: $attributes,
        );

        return new overviewitem(
            name: get_string('actions'),
            value: $label,
            content: $content,
            textalign: text_align::CENTER,
        );
    }

    /**
     * Image name overview item, visible to every user who can view the activity.
     *
     * @return overviewitem
     */
    private function get_image_overview(): overviewitem {
        $image = $this->get_image();
        if (!$image) {
            return new overviewitem(
                name: get_string('image', 'guacamole'),
                value: null,
                content: '-',
            );
        }

        $name = format_string($image->name);
        $content = $name;
        if ((int) $image->active !== 1) {
            $content .= ' ' . \html_writer::span(
                get_string('overviewimageinactive', 'guacamole'),
                'badge bg-warning text-dark'
            );
        }

        return new overviewitem(
            name: get_string('image', 'guacamole'),
            value: $name,
            content: $content,
        );
    }

    /**
     * Open date overview item, shown only when the activity has a start time.
     *
     * @return overviewitem|null
     */
    private function get_opendate_overview(): ?overviewitem {
        $guacamole = $this->get_guacamole();
        if ((int) $guacamole->timeopen <= 0) {
            return null;
        }

        return new overviewitem(
            name: get_string('overviewopendate', 'guacamole'),
            value: (int) $guacamole->timeopen,
            content: userdate($guacamole->timeopen),
        );
    }

    /**
     * Current user's computer state for students.
     *
     * @return overviewitem
     */
    private function get_computer_state_overview(): overviewitem {
        $computer = $this->get_computer();
        [$value, $label, $badgeclass] = $this->describe_computer_state($computer);

        $content = \html_writer::span($label, 'badge ' . $badgeclass);
        if ($computer) {
            if (!empty($computer->timelaststart) && in_array($computer->state, ['started', 'stopped', 'shutdown'], true)) {
                $content .= \html_writer::div(
                    get_string('laststart', 'guacamole') . ': ' . userdate($computer->timelaststart),
                    'small text-muted mt-1'
                );
            }
            if (!empty($computer->timetodelete) && $computer->state !== 'deleting') {
                $content .= \html_writer::div(
                    get_string('datetodelete', 'guacamole') . ': ' . userdate($computer->timetodelete),
                    'small text-muted'
                );
            } else if ($computer->state === 'deleting' && !empty($computer->timetodelete)) {
                $content .= \html_writer::div(
                    get_string('datetodelete', 'guacamole') . ': ' . userdate($computer->timetodelete),
                    'small text-muted mt-1'
                );
            }
        }

        return new overviewitem(
            name: get_string('overviewcomputerstate', 'guacamole'),
            value: $value,
            content: $content,
        );
    }

    /**
     * Active instances versus capacity for teachers and managers.
     *
     * @return overviewitem
     */
    private function get_instances_overview(): overviewitem {
        $image = $this->get_image();
        $used = 0;
        $max = 0;
        if ($image) {
            $used = getComputersUsed($image->id);
            $max = (int) $image->maxnuminstances;
        }

        $count = get_string('overviewinstancescount', 'guacamole', (object) [
            'used' => $used,
            'max' => $max,
        ]);
        $atcapacity = $max > 0 && $used >= $max;
        $alertcount = $atcapacity ? 1 : 0;
        $alertlabel = $atcapacity ? get_string('overviewatcapacity', 'guacamole') : '';

        $content = $count;
        if ($atcapacity) {
            $content .= ' ' . \html_writer::span(
                get_string('overviewatcapacity', 'guacamole'),
                'badge bg-danger'
            );
        }

        return new overviewitem(
            name: get_string('overviewactiveinstances', 'guacamole'),
            value: $count,
            content: $content,
            textalign: text_align::CENTER,
            alertcount: $alertcount,
            alertlabel: $alertlabel,
        );
    }

    /**
     * Whether the current user manages images or can add the activity.
     *
     * @return bool
     */
    private function is_manager(): bool {
        return has_capability('mod/guacamole:manageimages', $this->context)
            || has_capability('mod/guacamole:addinstance', $this->context);
    }

    /**
     * Whether a stopped computer can be started from the overview.
     *
     * @param \stdClass|null $image Image record.
     * @param \stdClass|null $computer Computer record.
     * @return bool
     */
    private function can_start_existing_computer(?\stdClass $image, ?\stdClass $computer): bool {
        if (!$image || !$computer) {
            return false;
        }
        if ((int) $image->active !== 1) {
            return false;
        }
        if ($computer->state !== 'stopped') {
            return false;
        }
        if ($image->cloudimage !== $computer->cloudimage) {
            return false;
        }
        return $this->get_available_capacity($image) > 0;
    }

    /**
     * Whether a new computer can be created from the overview.
     *
     * @param \stdClass|null $image Image record.
     * @param \stdClass|null $computer Computer record.
     * @return bool
     */
    private function can_create_computer(?\stdClass $image, ?\stdClass $computer): bool {
        if (!$image || $computer) {
            return false;
        }
        if ((int) $image->active !== 1) {
            return false;
        }
        return $this->get_available_capacity($image) > 0;
    }

    /**
     * Remaining instance slots for an image.
     *
     * @param \stdClass $image Image record.
     * @return int
     */
    private function get_available_capacity(\stdClass $image): int {
        return (int) $image->maxnuminstances - getComputersUsed($image->id);
    }

    /**
     * Build the start.php URL used by the activity view page.
     *
     * @param \stdClass $guacamole Activity record.
     * @param \stdClass $image Image record.
     * @param int $computerid Computer id, or 0 to create a new computer.
     * @param int $userid Current user id.
     * @return url
     */
    private function get_start_url(\stdClass $guacamole, \stdClass $image, int $computerid, int $userid): url {
        return new url('/mod/guacamole/instances/start.php', [
            'img' => $image->id,
            'usr' => $userid,
            'id' => $this->cm->id,
            'gu' => $guacamole->id,
            'comp' => $computerid,
        ]);
    }

    /**
     * Map a computer record to overview value, label and badge class.
     *
     * @param \stdClass|null $computer Computer record.
     * @return array{0: string, 1: string, 2: string}
     */
    private function describe_computer_state(?\stdClass $computer): array {
        if (!$computer) {
            return [
                'notstarted',
                get_string('overviewnotstarted', 'guacamole'),
                'bg-secondary',
            ];
        }

        return match ($computer->state) {
            'started' => [
                'started',
                get_string('overviewrunning', 'guacamole'),
                'bg-success',
            ],
            'loading', 'creating' => [
                $computer->state,
                get_string('overviewloading', 'guacamole'),
                'bg-warning text-dark',
            ],
            'stopped' => [
                'stopped',
                get_string('overviewstopped', 'guacamole'),
                'bg-secondary',
            ],
            'deleting' => [
                'deleting',
                get_string('overviewdeleting', 'guacamole'),
                'bg-danger',
            ],
            'shutdown' => [
                'shutdown',
                get_string('overviewstopping', 'guacamole'),
                'bg-warning text-dark',
            ],
            default => [
                (string) $computer->state,
                s($computer->state),
                'bg-secondary',
            ],
        };
    }

    /**
     * Load the guacamole activity record.
     *
     * @return \stdClass
     */
    private function get_guacamole(): \stdClass {
        global $DB;
        if ($this->guacamole === null) {
            $this->guacamole = $DB->get_record('guacamole', ['id' => $this->cm->instance], '*', MUST_EXIST);
        }
        return $this->guacamole;
    }

    /**
     * Load the image assigned to this activity.
     *
     * @return \stdClass|null
     */
    private function get_image(): ?\stdClass {
        global $DB;
        if ($this->image === null) {
            $guacamole = $this->get_guacamole();
            $record = $DB->get_record('guacamole_images', ['id' => $guacamole->imageid]);
            $this->image = $record ?: false;
        }
        return $this->image ?: null;
    }

    /**
     * Load the current user's computer for this activity image.
     *
     * @return \stdClass|null
     */
    private function get_computer(): ?\stdClass {
        global $DB, $USER;
        if ($this->computer === null) {
            $guacamole = $this->get_guacamole();
            $record = $DB->get_record('guacamole_computers', [
                'userid' => $USER->id,
                'imageid' => $guacamole->imageid,
            ]);
            $this->computer = $record ?: false;
        }
        return $this->computer ?: null;
    }
}
