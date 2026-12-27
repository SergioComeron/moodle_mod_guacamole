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
 * AJAX handler that creates or resumes a VM and returns the Guacamole URL.
 *
 * @package    mod_guacamole
 * @copyright  2019 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(dirname(dirname(dirname(dirname(__FILE__)))) . '/config.php');
require_once(dirname(dirname(__FILE__)) . '/lib.php');
require_once(dirname(dirname(__FILE__)) . '/locallib.php');

global $CFG, $DB;
require_once($CFG->dirroot . '/mod/guacamole/instances/lib.php');

$id         = optional_param('id', 0, PARAM_INT);
$cm         = get_coursemodule_from_id('guacamole', $id, 0, false, MUST_EXIST);
$gu         = optional_param('gu', 0, PARAM_INT);
$course     = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$imageid    = optional_param('img', 0, PARAM_INT);
$computerid = optional_param('comp', 0, PARAM_INT);
$userid     = optional_param('usr', 0, PARAM_INT);

require_login($course, true, $cm);
require_capability('mod/guacamole:view', context_module::instance($cm->id));
require_sesskey();

if ($userid !== (int)$USER->id) {
    throw new moodle_exception('accessdenied', 'admin');
}
if ($gu && $gu !== (int) $cm->instance) {
    throw new moodle_exception('invalidcoursemodule');
}

$PAGE->set_url('/mod/guacamole/start.php');

// Release the session lock before long-running GCP and Guacamole API calls.
\core\session\manager::write_close();

// CreateInstance() and startinstance() return as soon as GCP accepts the request.
set_time_limit(0);

$claimedcomputer = null;
$user = null;
$image = null;

try {
    $user      = $DB->get_record('user', ['id' => $userid]);
    $guacamole = $DB->get_record('guacamole', ['id' => $gu]);
    $image     = $DB->get_record('guacamole_images', ['id' => $imageid]);
    $guacuser  = guacamole_resolve_username($user);

    $guacamolecomputer = null;
    if ($computerid == 0) {
        $computername      = $image->cloudimage . '-' . $image->id . '-' . $user->id;
        $guacamolecomputer = $DB->get_record('guacamole_computers', ['imageid' => $imageid, 'userid' => $userid]);
        if ($guacamolecomputer != null && $guacamolecomputer->cloudimage != $image->cloudimage) {
            $guacamolecomputer->state = 'deleting';
            $DB->update_record('guacamole_computers', $guacamolecomputer);
            stopinstance($guacamolecomputer->cloudimage . '-' . $guacamolecomputer->imageid . '-' . $guacamolecomputer->userid);
            $DB->delete_records('guacamole_computers', ['imageid' => $guacamolecomputer->imageid, 'userid' => $guacamolecomputer->userid]);
            $guacamolecomputer = null;
        }
    } else {
        $guacamolecomputer = $DB->get_record('guacamole_computers', ['id' => $computerid]);
        $computername      = $guacamolecomputer->cloudimage . '-' . $image->id . '-' . $user->id;
    }

    if ($guacamolecomputer && $guacamolecomputer->state === 'creating' && !guacamole_creating_is_stale($guacamolecomputer)) {
        guacamole_emit_creation_inprogress();
        exit;
    }

    $oldstate = null;
    $justcreated = false;
    $recovery = null;
    $preservestart = false;
    $gcpstatus = '';
    $diskexists = existDisk($computername);
    if ($diskexists == false) {
        // Claim the unique (imageid, userid) row BEFORE calling GCP so a concurrent
        // duplicate request cannot create the same instance.
        $claim = guacamole_claim_computer_creation($image, $user, $guacamole);
        if (!empty($claim->inprogress) || empty($claim->claimed)) {
            guacamole_emit_creation_inprogress();
            exit;
        }

        $claimedcomputer = $claim->record;
        $oldstate        = 'stopped';
        $timecreated     = time();

        createInstance($image->id, $user->id);
        $computername  = strtolower($computername);
        crearUsuario($guacuser);
        $guaidconnection = crearConexion($image->id, $user->id, $computername);
        if (empty($guaidconnection)) {
            $guaidconnection = obtenerIdInstanciaGuacamole($computername);
        }
        darPermiso($guaidconnection, $guacuser);

        $guacamolecomputer = guacamole_finish_computer_creation($claimedcomputer, $guaidconnection);
        $guacamolecomputer->timecreated = $claimedcomputer->timecreated ?: $timecreated;
        $claimedcomputer = null;
        $justcreated = true;
    } else {
        $timestarted   = time();
        $computername  = strtolower($computername);
        $guacamolecomputer = $DB->get_record('guacamole_computers', ['imageid' => $image->id, 'userid' => $user->id]);

        if (!$guacamolecomputer) {
            // Disk exists in GCP but DB record is missing — recreate it.
            $guacamolecomputer = guacamole_new_computer_record($image, $user, $guacamole, 'stopped', $timestarted);
            try {
                $guacamolecomputer->id = $DB->insert_record('guacamole_computers', $guacamolecomputer);
            } catch (dml_exception $e) {
                $guacamolecomputer = $DB->get_record('guacamole_computers', ['imageid' => $image->id, 'userid' => $user->id]);
                if (!$guacamolecomputer) {
                    throw $e;
                }
                if ($guacamolecomputer->state === 'creating' && !guacamole_creating_is_stale($guacamolecomputer)) {
                    guacamole_emit_creation_inprogress();
                    exit;
                }
            }
        }

        $oldstate = $guacamolecomputer->state;
        if ($oldstate === 'creating' && !guacamole_creating_is_stale($guacamolecomputer)) {
            guacamole_emit_creation_inprogress();
            exit;
        }
        if (!empty($guacamolecomputer->guaidconnection)) {
            $guaidconnection = $guacamolecomputer->guaidconnection;
        } else {
            $guaidconnection = crearConexion($image->id, $user->id, $computername);
            if (empty($guaidconnection)) {
                $guaidconnection = obtenerIdInstanciaGuacamole($computername);
            }
        }

        if ($oldstate === 'loading') {
            $gcpstatus = getInstanceStatus($computername);
            $recovery = guacamole_loading_recovery_action($gcpstatus, $guacamolecomputer);
            $preservestart = guacamole_loading_should_preserve_timelaststart($guacamolecomputer, $recovery);
        }

        $guacamolecomputer->state          = ($oldstate === 'started') ? 'started' : 'loading';
        if (!$preservestart) {
            $guacamolecomputer->timelaststart = $timestarted;
        }
        $guacamolecomputer->guaidconnection = $guaidconnection;
        if ($guacamole->daystodelete > $guacamolecomputer->daystodelete) {
            $guacamolecomputer->daystodelete = $guacamole->daystodelete;
        }
        $guacamolecomputer->timetodelete = $timestarted + ($guacamolecomputer->daystodelete * 60 * 60 * 24);
        if ($guacamole->minutestoshutdown > $guacamolecomputer->minutestoshutdown) {
            $guacamolecomputer->minutestoshutdown = $guacamole->minutestoshutdown;
        }
        crearUsuario($guacuser);
        if ($oldstate != 'started') {
            darPermiso($guacamolecomputer->guaidconnection, $guacuser);
        }
        $DB->update_record('guacamole_computers', $guacamolecomputer);
    }

    $type     = 'c';
    $database = 'mysql';
    $str      = $guaidconnection . "\0" . $type . "\0" . $database;
    $urlg     = $CFG->guacamole_domain . '/guacamole/#/client/' . base64_encode($str);

    if ($justcreated) {
        // Insert already boots the new VM. Do not wait for existInstance() and do
        // not call startinstance(); status.php polls until RUNNING.
        $isnew = true;
        $guacamolecomputer = $DB->get_record('guacamole_computers', ['id' => $guacamolecomputer->id], '*', MUST_EXIST);
        $guacamolecomputer->state = 'loading';
        $guacamolecomputer->timelaststart = time();
        $DB->update_record('guacamole_computers', $guacamolecomputer);
        $waitsecs = max(1, guacamole_guest_os_wait_secs($guacamolecomputer));
    } else {
        if ($oldstate !== 'loading') {
            $gcpstatus = getInstanceStatus($computername);
        }

        // Determine wait time: new VM needs full wait, restart half, already started = 0.
        $instanceexists = ($gcpstatus !== '');
        $isnew = ($oldstate === 'stopped' && !$instanceexists);
        $guacamolecomputer = $DB->get_record('guacamole_computers', ['id' => $guacamolecomputer->id], '*', MUST_EXIST);
        if ($oldstate === 'started' && $gcpstatus === 'RUNNING') {
            $waitsecs = 0;
        } else {
            $waitsecs = guacamole_guest_os_wait_secs($guacamolecomputer);
        }

        if ($oldstate === 'started' && $gcpstatus === 'RUNNING') {
            // Already started and GCP still reports RUNNING: start.php can redirect at once.
            $waitsecs = 0;
        } else if ($recovery === 'enter' || $recovery === 'poll' || $gcpstatus === 'RUNNING') {
            // Keep loading until status.php confirms RUNNING and the guest-OS wait.
            // status.php is the single source of truth, including when view.php polls
            // after the start tab was closed.
            $guacamolecomputer->state = 'loading';
            $DB->update_record('guacamole_computers', $guacamolecomputer);
            if ($waitsecs <= 0) {
                $waitsecs = 1;
            }
        } else {
            $needstart = ($oldstate !== 'started') || ($gcpstatus !== 'RUNNING');
            if ($oldstate === 'started' && $needstart) {
                // WaitSecs is 0 for an already-started VM, so start.php redirects without
                // polling status.php. Re-check GCP here so a stale DB started flag cannot
                // skip verification.
                $guacamolecomputer->state = 'loading';
                $DB->update_record('guacamole_computers', $guacamolecomputer);
                $waitsecs = guacamole_guest_os_wait_secs($guacamolecomputer);
            }

            if ($needstart) {
                $startnow = in_array($gcpstatus, ['TERMINATED', 'STOPPED', 'SUSPENDED'], true);
                $alreadycomingup = guacamole_gcp_status_is_starting($gcpstatus)
                    || in_array($gcpstatus, ['STOPPING', 'SUSPENDING'], true);

                if ($alreadycomingup) {
                    // Instance exists and is already starting; poll instead of starting again.
                    $guacamolecomputer->state = 'loading';
                    $DB->update_record('guacamole_computers', $guacamolecomputer);
                } else if ($startnow || $instanceexists) {
                    startinstance($computername);
                } else {
                    // Disk exists but VM was deleted from GCP (e.g. manual deletion from console).
                    // Recreate the VM from the existing disk and refresh the Guacamole connection.
                    $claim = guacamole_claim_computer_creation($image, $user, $guacamole);
                    if (!empty($claim->inprogress) || empty($claim->claimed)) {
                        guacamole_emit_creation_inprogress();
                        exit;
                    }
                    $claimedcomputer = $claim->record;

                    if (!empty($guaidconnection)) {
                        eliminarConexion($guaidconnection);
                    }
                    createInstance($image->id, $user->id);
                    $guaidconnection = crearConexion($image->id, $user->id, $computername);
                    if (empty($guaidconnection)) {
                        $guaidconnection = obtenerIdInstanciaGuacamole($computername);
                    }
                    darPermiso($guaidconnection, $guacuser);
                    $guacamolecomputer = guacamole_finish_computer_creation($claimedcomputer, $guaidconnection);
                    $claimedcomputer = null;
                    $str  = $guaidconnection . "\0" . $type . "\0" . $database;
                    $urlg = $CFG->guacamole_domain . '/guacamole/#/client/' . base64_encode($str);
                    $isnew = true;
                    $waitsecs = guacamole_guest_os_wait_secs($guacamolecomputer);
                }

                // Leave the computer in loading and return immediately. start.php polls
                // instances/status.php until GCP reports RUNNING and the guest-OS wait
                // measured from timelaststart has elapsed.
                $guacamolecomputer = $DB->get_record('guacamole_computers', ['id' => $guacamolecomputer->id], '*', MUST_EXIST);
                $guacamolecomputer->state = 'loading';
                if (!$preservestart) {
                    $guacamolecomputer->timelaststart = time();
                }
                $DB->update_record('guacamole_computers', $guacamolecomputer);
                $waitsecs = guacamole_guest_os_wait_secs($guacamolecomputer);
                if ($waitsecs <= 0) {
                    // Start.php only polls status.php when waitSecs > 0.
                    $waitsecs = 1;
                }
            }
        }
    }

    $varr             = [];
    $varr['urlG']     = $urlg;
    $varr['isNew']    = $isnew;
    $varr['waitSecs'] = $waitsecs;
    echo json_encode($varr);
} catch (Throwable $e) {
    if ($claimedcomputer) {
        $diskexists = false;
        try {
            $failname = '';
            if (!empty($image) && !empty($user)) {
                $failname = strtolower($image->cloudimage . '-' . $image->id . '-' . $user->id);
                $diskexists = existDisk($failname);
            }
        } catch (Throwable $diskcheckerror) {
            $diskexists = false;
        }
        guacamole_abort_computer_creation($claimedcomputer, $diskexists);
    } else if (!empty($guacamolecomputer) && !empty($guacamolecomputer->id)) {
        guacamole_mark_computer_start_failed($guacamolecomputer);
    }
    http_response_code(200);
    echo json_encode(['error' => get_class($e) . ': ' . $e->getMessage()]);
}
