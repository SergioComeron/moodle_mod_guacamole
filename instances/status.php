<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * AJAX endpoint that returns whether the user's VM is ready to open.
 *
 * Ready means GCP reports RUNNING and the guest-OS wait has elapsed. Until then
 * the computer stays in loading so view.php keeps hiding the open button.
 *
 * @package    mod_guacamole
 * @copyright  2019 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(dirname(dirname(dirname(dirname(__FILE__)))) . '/config.php');
require_once(dirname(dirname(__FILE__)) . '/lib.php');
require_once(dirname(dirname(__FILE__)) . '/locallib.php');

global $CFG, $DB, $USER;
require_once($CFG->dirroot . '/mod/guacamole/instances/lib.php');

$id      = optional_param('id', 0, PARAM_INT);
$cm      = get_coursemodule_from_id('guacamole', $id, 0, false, MUST_EXIST);
$course  = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$userid  = optional_param('usr', 0, PARAM_INT);

require_login($course, true, $cm);
require_capability('mod/guacamole:view', context_module::instance($cm->id));
require_sesskey();

if ($userid !== (int)$USER->id) {
    echo json_encode(['ready' => false, 'status' => 'forbidden']);
    exit;
}

// Release the session lock before the GCP instance status lookup.
\core\session\manager::write_close();

$imageid = optional_param('img', 0, PARAM_INT);
$image   = $DB->get_record('guacamole_images', ['id' => $imageid]);
$user    = $DB->get_record('user', ['id' => $userid]);

$computername = strtolower($image->cloudimage . '-' . $image->id . '-' . $user->id);
$guacamolecomputer = $DB->get_record('guacamole_computers', ['imageid' => $imageid, 'userid' => $userid]);

try {
    $gcpstatus = getinstancestatus($computername);
} catch (Throwable $e) {
    if ($guacamolecomputer) {
        guacamole_mark_computer_start_failed($guacamolecomputer);
    }
    echo json_encode([
        'ready' => false,
        'error' => $e->getMessage(),
        'status' => 'error',
        'message' => get_string('guacamoleautherror', 'mod_guacamole'),
    ]);
    exit;
}

$messages = [
    'PROVISIONING' => get_string('vm_staging', 'guacamole'),
    'STAGING'      => get_string('vm_staging', 'guacamole'),
    'RUNNING'      => get_string('vm_running', 'guacamole'),
    'STOPPING'     => get_string('vm_preparing', 'guacamole'),
    'TERMINATED'   => get_string('vm_preparing', 'guacamole'),
    ''             => get_string('vm_preparing', 'guacamole'),
];
$message = $messages[$gcpstatus] ?? get_string('vm_preparing', 'guacamole');

$computer = $guacamolecomputer ?: null;
$result = guacamole_apply_status_poll($computer, (string) $gcpstatus);

if ($result->ready) {
    echo json_encode(['ready' => true, 'message' => get_string('vm_ready', 'guacamole')]);
} else if ($result->timedout) {
    $laststatus = $gcpstatus !== '' ? $gcpstatus : 'UNKNOWN';
    echo json_encode([
        'ready' => false,
        'error' => get_string('vm_starttimeout', 'guacamole', $laststatus),
        'status' => 'vm_starttimeout',
        'message' => get_string('vm_starttimeout', 'guacamole', $laststatus),
    ]);
} else if ($result->failed) {
    echo json_encode([
        'ready' => false,
        'error' => get_string('vm_startfailed', 'guacamole', $gcpstatus),
        'status' => $gcpstatus,
        'message' => get_string('vm_startfailed', 'guacamole', $gcpstatus),
    ]);
} else {
    echo json_encode(['ready' => false, 'status' => $gcpstatus, 'message' => $message]);
}
