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
 * Internal library of functions for module guacamole
 *
 * All the guacamole specific functions, needed to implement the module
 * logic, should go here. Never include this file from your lib.php!
 *
 * @package    mod_guacamole
 * @copyright  2019 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/** Seconds after which a 'creating' computer record is treated as abandoned. */
define('GUACAMOLE_CREATING_STALE_SECS', 1800);

/** Maximum seconds to wait for a GCP instance to reach RUNNING after start/create. */
define('GUACAMOLE_RUNNING_TIMEOUT_SECS', 180);

/** Seconds between GCP instance status polls while waiting for RUNNING. */
define('GUACAMOLE_RUNNING_POLL_SECS', 3);

/**
 * Seconds after a non-blocking start/create during which TERMINATED or STOPPED
 * still mean the VM is coming up, not that startup has failed.
 */
define('GUACAMOLE_START_GRACE_SECS', 45);

/**
 * Seconds after creation during which a never-stopped computer is treated as a
 * new VM boot. Covers GCP create plus Guacamole setup before the loading wait.
 */
define('GUACAMOLE_NEW_COMPUTER_WINDOW_SECS', 1800);

/**
 * Builds a guacamole_computers record for a user and image.
 *
 * @param stdClass $image The guacamole_images record.
 * @param stdClass $user The Moodle user record.
 * @param stdClass $guacamole The guacamole activity record.
 * @param string $state Initial computer state.
 * @param int $now Unix timestamp used for created/start/delete fields.
 * @return stdClass Unsaved computer record.
 */
function guacamole_new_computer_record(
    stdClass $image,
    stdClass $user,
    stdClass $guacamole,
    string $state,
    int $now
): stdClass {
    global $CFG;

    $record = new stdClass();
    $record->imageid = $image->id;
    $record->userid = $user->id;
    $record->cloudimage = $image->cloudimage;
    $record->guaidconnection = '';
    $record->state = $state;
    $record->timecreated = $now;
    $record->timelaststart = $now;
    $record->timelaststop = 0;
    $record->minutestoshutdown = $guacamole->minutestoshutdown;
    $record->daystodelete = $guacamole->daystodelete;
    $record->timetodelete = $now + ($guacamole->daystodelete * 60 * 60 * 24);
    $record->root = $CFG->wwwroot;

    return $record;
}

/**
 * Returns whether a creating record is old enough to be treated as abandoned.
 *
 * @param stdClass $computer The guacamole_computers record.
 * @param int|null $now Unix timestamp, or null to use the current time.
 * @return bool
 */
function guacamole_creating_is_stale(stdClass $computer, ?int $now = null): bool {
    $now = $now ?? time();
    return $computer->state === 'creating'
        && (int) $computer->timelaststart < ($now - GUACAMOLE_CREATING_STALE_SECS);
}

/**
 * Returns whether start.php should refuse to launch this computer.
 *
 * Only deleting and shutdown are hard blocks. loading and creating are resumed
 * through load.php so a timed-out tab or a refresh cannot lock the student out.
 *
 * @param stdClass|null $computer The guacamole_computers record, if one exists.
 * @return bool
 */
function guacamole_computer_start_is_blocked(?stdClass $computer): bool {
    if ($computer === null) {
        return false;
    }

    return in_array($computer->state, ['deleting', 'shutdown'], true);
}

/**
 * Returns whether the user already occupies a lab slot with this computer.
 *
 * Used by start.php so a student whose VM is loading or creating can reopen the
 * start tab even when the lab is otherwise at capacity.
 *
 * @param stdClass|null $computer The guacamole_computers record, if one exists.
 * @return bool
 */
function guacamole_user_holds_instance_slot(?stdClass $computer): bool {
    if ($computer === null) {
        return false;
    }

    return in_array($computer->state, ['started', 'loading', 'creating'], true);
}

/**
 * Returns whether a GCP status means the instance is still coming up.
 *
 * @param string $gcpstatus GCP instance status string.
 * @return bool
 */
function guacamole_gcp_status_is_starting(string $gcpstatus): bool {
    return in_array($gcpstatus, ['PROVISIONING', 'STAGING', 'REPAIRING'], true);
}

/**
 * Chooses how load.php should recover a computer whose DB state is loading.
 *
 * RUNNING lets the student enter only after the guest-OS readiness wait has
 * elapsed; otherwise load.php keeps polling. PROVISIONING/STAGING keep polling
 * without calling startinstance() again. TERMINATED/STOPPED/SUSPENDED request a
 * new non-blocking start. A missing instance is treated as still appearing when
 * the current loading attempt is inside GUACAMOLE_RUNNING_TIMEOUT_SECS, and as
 * a disk-only recreation after that timeout.
 *
 * @param string $gcpstatus Current GCP instance status, or '' if the VM is missing.
 * @param stdClass $computer The guacamole_computers record.
 * @param int|null $now Unix timestamp, or null to use the current time.
 * @return string One of enter, poll, start, recreate.
 */
function guacamole_loading_recovery_action(string $gcpstatus, stdClass $computer, ?int $now = null): string {
    if ($gcpstatus === 'RUNNING') {
        return guacamole_guest_os_is_ready($computer, $now) ? 'enter' : 'poll';
    }

    if (
        guacamole_gcp_status_is_starting($gcpstatus)
            || in_array($gcpstatus, ['STOPPING', 'SUSPENDING'], true)
    ) {
        return 'poll';
    }

    if ($gcpstatus === '') {
        return guacamole_computer_start_timed_out($computer, $now) ? 'recreate' : 'poll';
    }

    return 'start';
}

/**
 * Returns whether a loading recovery should keep the existing timelaststart.
 *
 * Preserving the timestamp keeps GUACAMOLE_RUNNING_TIMEOUT_SECS as a bound on a
 * VM that is already starting, and keeps the guest-OS wait measured from the
 * original start. A timed-out loading row, or a new start/recreate, refreshes
 * the timestamp so the student gets a full wait window.
 *
 * @param stdClass $computer The guacamole_computers record.
 * @param string $action Recovery action from guacamole_loading_recovery_action().
 * @param int|null $now Unix timestamp, or null to use the current time.
 * @return bool
 */
function guacamole_loading_should_preserve_timelaststart(
    stdClass $computer,
    string $action,
    ?int $now = null
): bool {
    if ($computer->state !== 'loading' || !in_array($action, ['poll', 'enter'], true)) {
        return false;
    }

    return !guacamole_computer_start_timed_out($computer, $now);
}

/**
 * Returns whether a loading computer is still inside the post-start grace window.
 *
 * startinstance() and createinstance() return before GCP leaves TERMINATED or
 * before the new instance is visible. status.php must keep polling during this
 * window instead of treating those observations as a failed start.
 *
 * @param stdClass|null $computer The guacamole_computers record, if one exists.
 * @param int|null $now Unix timestamp, or null to use the current time.
 * @param int|null $gracesecs Grace period in seconds, or null for the default.
 * @return bool
 */
function guacamole_start_in_grace_period(
    ?stdClass $computer,
    ?int $now = null,
    ?int $gracesecs = null
): bool {
    if (!$computer || $computer->state !== 'loading') {
        return false;
    }

    $started = (int) ($computer->timelaststart ?? 0);
    if ($started <= 0) {
        return false;
    }

    $now = $now ?? time();
    $gracesecs = $gracesecs ?? GUACAMOLE_START_GRACE_SECS;

    return $started > ($now - max(0, $gracesecs));
}

/**
 * Returns the configured guest-OS readiness wait in seconds.
 *
 * @param int|null $configuredwait Configured wait, or null to read $CFG->guacamole_seconds_wait.
 * @return int Zero when the setting is missing or not positive.
 */
function guacamole_configured_seconds_wait(?int $configuredwait = null): int {
    global $CFG;

    if ($configuredwait === null) {
        $configuredwait = (int) ($CFG->guacamole_seconds_wait ?? 0);
    }

    return max(0, $configuredwait);
}

/**
 * Returns whether this computer start is a first boot rather than a restart.
 *
 * A restart is identified by a previous stop, or by a last-start timestamp that
 * is clearly later than creation. A never-stopped computer whose last start is
 * still close to creation is treated as new, including the window needed for
 * GCP create and Guacamole setup.
 *
 * @param stdClass $computer The guacamole_computers record.
 * @return bool
 */
function guacamole_computer_boot_is_new(stdClass $computer): bool {
    if ((int) ($computer->timelaststop ?? 0) > 0) {
        return false;
    }

    $created = (int) ($computer->timecreated ?? 0);
    $started = (int) ($computer->timelaststart ?? 0);
    if ($created <= 0 || $started <= 0) {
        return true;
    }

    return ($started - $created) <= GUACAMOLE_NEW_COMPUTER_WINDOW_SECS;
}

/**
 * Returns the guest-OS readiness wait for a computer that is starting.
 *
 * New VMs wait the full guacamole_seconds_wait value. Restarts wait half of
 * that value. The wait is zero when the setting is missing or not positive, or
 * when the computer is already started.
 *
 * @param stdClass|null $computer The guacamole_computers record, if one exists.
 * @param int|null $configuredwait Configured wait, or null to read the plugin setting.
 * @return int Seconds to wait after timelaststart before the VM is ready.
 */
function guacamole_guest_os_wait_secs(?stdClass $computer, ?int $configuredwait = null): int {
    $configuredwait = guacamole_configured_seconds_wait($configuredwait);
    if ($configuredwait <= 0 || $computer === null) {
        return 0;
    }

    if (($computer->state ?? '') === 'started') {
        return 0;
    }

    if (guacamole_computer_boot_is_new($computer)) {
        return $configuredwait;
    }

    return (int) ($configuredwait / 2);
}

/**
 * Returns whether the guest-OS readiness wait has elapsed since timelaststart.
 *
 * @param stdClass|null $computer The guacamole_computers record, if one exists.
 * @param int|null $now Unix timestamp, or null to use the current time.
 * @param int|null $configuredwait Configured wait, or null to read the plugin setting.
 * @return bool
 */
function guacamole_guest_os_is_ready(
    ?stdClass $computer,
    ?int $now = null,
    ?int $configuredwait = null
): bool {
    $waitsecs = guacamole_guest_os_wait_secs($computer, $configuredwait);
    if ($waitsecs <= 0 || $computer === null) {
        return true;
    }

    $started = (int) ($computer->timelaststart ?? 0);
    if ($started <= 0) {
        return true;
    }

    $now = $now ?? time();
    return $now >= ($started + $waitsecs);
}

/**
 * Client-side status poll timeout covering GCP RUNNING plus the guest-OS wait.
 *
 * @param int|null $configuredwait Configured wait, or null to read the plugin setting.
 * @return int Timeout in milliseconds, including a 30-second client buffer.
 */
function guacamole_status_poll_timeout_ms(?int $configuredwait = null): int {
    $waitsecs = guacamole_configured_seconds_wait($configuredwait);
    return (GUACAMOLE_RUNNING_TIMEOUT_SECS + $waitsecs + 30) * 1000;
}

/**
 * Emits the in-progress JSON payload used when another request holds the creation mutex.
 *
 * @return void
 */
function guacamole_emit_creation_inprogress(): void {
    http_response_code(200);
    echo json_encode([
        'inProgress' => true,
        'error' => get_string('vm_creationinprogress', 'guacamole'),
    ]);
}

/**
 * Claims exclusive rights to create a computer for this user and image.
 *
 * Inserts a guacamole_computers row in state 'creating' before any GCP call.
 * The unique (imageid, userid) key makes a concurrent duplicate INSERT fail,
 * so only one request proceeds to createInstance(). If a row already exists,
 * a non-stale 'creating' state means another request is in progress; any other
 * state is reclaimed under a row lock.
 *
 * @param stdClass $image The guacamole_images record.
 * @param stdClass $user The Moodle user record.
 * @param stdClass $guacamole The guacamole activity record.
 * @return stdClass Object with claimed (bool), inprogress (bool) and record (?stdClass).
 */
function guacamole_claim_computer_creation(stdClass $image, stdClass $user, stdClass $guacamole): stdClass {
    global $DB;

    $result = (object) [
        'claimed' => false,
        'inprogress' => false,
        'record' => null,
    ];

    $now = time();
    $existing = $DB->get_record('guacamole_computers', [
        'imageid' => $image->id,
        'userid' => $user->id,
    ]);

    if (!$existing) {
        $record = guacamole_new_computer_record($image, $user, $guacamole, 'creating', $now);
        try {
            $record->id = $DB->insert_record('guacamole_computers', $record);
            $result->claimed = true;
            $result->record = $record;
            return $result;
        } catch (dml_exception $e) {
            $existing = $DB->get_record('guacamole_computers', [
                'imageid' => $image->id,
                'userid' => $user->id,
            ]);
            if (!$existing) {
                throw $e;
            }
        }
    }

    $result->record = $existing;
    if ($existing->state === 'creating' && !guacamole_creating_is_stale($existing, $now)) {
        $result->inprogress = true;
        return $result;
    }

    $transaction = $DB->start_delegated_transaction();
    try {
        $locked = $DB->get_record_sql(
            'SELECT * FROM {guacamole_computers} WHERE id = ? FOR UPDATE',
            [$existing->id],
            MUST_EXIST
        );
        if ($locked->state === 'creating' && !guacamole_creating_is_stale($locked, $now)) {
            $transaction->allow_commit();
            $result->record = $locked;
            $result->inprogress = true;
            return $result;
        }

        $locked->state = 'creating';
        $locked->timelaststart = $now;
        $locked->cloudimage = $image->cloudimage;
        $DB->update_record('guacamole_computers', $locked);
        $transaction->allow_commit();

        $result->claimed = true;
        $result->record = $locked;
        return $result;
    } catch (Throwable $e) {
        $transaction->rollback($e);
    }

    return $result;
}

/**
 * Marks a claimed computer as loading after GCP creation succeeded.
 *
 * @param stdClass $computer The claimed guacamole_computers record.
 * @param string|int|null $guaidconnection Guacamole connection identifier.
 * @return stdClass Updated computer record.
 */
function guacamole_finish_computer_creation(stdClass $computer, $guaidconnection): stdClass {
    global $DB;

    $computer->state = 'loading';
    $computer->guaidconnection = $guaidconnection;
    $DB->update_record('guacamole_computers', $computer);

    return $computer;
}

/**
 * Releases a creating claim after GCP or later setup failed.
 *
 * If the persistent disk exists, the row is kept as stopped so the user can retry.
 * Otherwise the creating row is deleted so the unique mutex is freed.
 *
 * @param stdClass $computer The claimed guacamole_computers record.
 * @param bool $diskexists Whether the GCP disk currently exists.
 */
function guacamole_abort_computer_creation(stdClass $computer, bool $diskexists): void {
    global $DB;

    $current = $DB->get_record('guacamole_computers', ['id' => $computer->id]);
    if (!$current || $current->state !== 'creating') {
        return;
    }

    if ($diskexists) {
        $current->state = 'stopped';
        $current->timelaststop = time();
        $DB->update_record('guacamole_computers', $current);
        return;
    }

    $DB->delete_records('guacamole_computers', ['id' => $current->id]);
}

/**
 * Returns whether a GCP instance status is a terminal non-running state.
 *
 * STOPPING and SUSPENDING mean the VM is leaving (or never entering) RUNNING.
 * STOPPED, TERMINATED and SUSPENDED are treated as terminal once the post-start
 * grace window has elapsed: after a non-blocking start/create they can still
 * appear briefly while GCP accepts the operation.
 *
 * @param string $status GCP instance status string.
 * @return bool
 */
function guacamole_gcp_status_is_terminal(string $status): bool {
    return in_array($status, ['TERMINATED', 'STOPPED', 'STOPPING', 'SUSPENDED', 'SUSPENDING'], true);
}

/**
 * Returns whether a loading computer has waited too long for GCP RUNNING.
 *
 * The timeout is measured from timelaststart, which load.php refreshes when it
 * hands RUNNING confirmation to instances/status.php. Only rows still in
 * 'loading' can time out; started, stopped and other states are left alone.
 *
 * @param stdClass $computer The guacamole_computers record.
 * @param int|null $now Unix timestamp, or null to use the current time.
 * @param int|null $timeoutsecs Maximum seconds to wait, or null for the default timeout.
 * @return bool
 */
function guacamole_computer_start_timed_out(
    stdClass $computer,
    ?int $now = null,
    ?int $timeoutsecs = null
): bool {
    if ($computer->state !== 'loading') {
        return false;
    }

    $started = (int) ($computer->timelaststart ?? 0);
    if ($started <= 0) {
        return false;
    }

    $now = $now ?? time();
    $timeoutsecs = $timeoutsecs ?? GUACAMOLE_RUNNING_TIMEOUT_SECS;

    return $started <= ($now - max(0, $timeoutsecs));
}

/**
 * Applies one GCP status observation to a computer that is starting.
 *
 * Used by instances/status.php so readiness confirmation happens asynchronously
 * after load.php returns. RUNNING marks the computer started only after the
 * guest-OS wait measured from timelaststart has elapsed. Until then the row
 * stays in loading so view.php keeps hiding the open button. Terminal GCP
 * states, or a loading row that exceeded GUACAMOLE_RUNNING_TIMEOUT_SECS while
 * still waiting for RUNNING, mark the computer stopped. Transitional states
 * leave the row in loading.
 *
 * @param stdClass|null $computer The guacamole_computers record, if one exists.
 * @param string $gcpstatus Current GCP instance status string.
 * @param int|null $now Unix timestamp, or null to use the current time.
 * @param int|null $timeoutsecs Maximum seconds to wait, or null for the default timeout.
 * @param int|null $configuredwait Configured guest-OS wait, or null to read the plugin setting.
 * @return stdClass Result with ready, failed, timedout, status and computer.
 */
function guacamole_apply_status_poll(
    ?stdClass $computer,
    string $gcpstatus,
    ?int $now = null,
    ?int $timeoutsecs = null,
    ?int $configuredwait = null
): stdClass {
    $result = (object) [
        'ready' => false,
        'failed' => false,
        'timedout' => false,
        'status' => $gcpstatus,
        'computer' => $computer,
    ];

    if ($gcpstatus === 'RUNNING') {
        if ($computer && $computer->state === 'loading' && !guacamole_guest_os_is_ready($computer, $now, $configuredwait)) {
            return $result;
        }
        if ($computer && $computer->state !== 'started') {
            $result->computer = guacamole_mark_computer_started($computer);
        }
        $result->ready = true;
        return $result;
    }

    if (guacamole_gcp_status_is_terminal($gcpstatus)) {
        // Non-blocking start/create can still report TERMINATED or STOPPED for a
        // short time. Keep polling during the grace window instead of failing.
        if (guacamole_start_in_grace_period($computer, $now)) {
            return $result;
        }
        if ($computer) {
            $result->computer = guacamole_mark_computer_start_failed($computer);
        }
        $result->failed = true;
        return $result;
    }

    if ($computer && guacamole_computer_start_timed_out($computer, $now, $timeoutsecs)) {
        $result->computer = guacamole_mark_computer_start_failed($computer);
        $result->failed = true;
        $result->timedout = true;
        return $result;
    }

    return $result;
}

/**
 * Polls a GCP status provider until the instance is RUNNING.
 *
 * Retries while the instance is still starting (PROVISIONING, STAGING, REPAIRING
 * or not yet visible). Fails immediately on a terminal non-running state or when
 * the status provider throws. Does not change the computer database state.
 *
 * Kept for callers and tests that still need a synchronous wait. The HTTP start
 * path in instances/load.php no longer blocks on this poll: it leaves the
 * computer in loading and lets instances/status.php confirm RUNNING.
 *
 * The Guacamole readiness delay ($CFG->guacamole_seconds_wait) is independent
 * of this poll. instances/status.php applies that delay after RUNNING before
 * marking the computer started.
 *
 * @param callable $statusprovider Callback returning the current GCP status string.
 * @param int|null $timeoutsecs Maximum seconds to wait, or null for the default timeout.
 * @param int|null $intervalsecs Seconds between polls, or null for the default interval.
 * @param callable|null $sleeper Optional sleeper used by tests; defaults to sleep().
 * @param callable|null $clock Optional clock returning a Unix timestamp; defaults to time().
 * @return string Always RUNNING on success.
 * @throws moodle_exception If the instance reaches a terminal state, the API fails, or the wait times out.
 */
function guacamole_wait_for_instance_running(
    callable $statusprovider,
    ?int $timeoutsecs = null,
    ?int $intervalsecs = null,
    ?callable $sleeper = null,
    ?callable $clock = null
): string {
    $timeoutsecs = $timeoutsecs ?? GUACAMOLE_RUNNING_TIMEOUT_SECS;
    $intervalsecs = $intervalsecs ?? GUACAMOLE_RUNNING_POLL_SECS;
    $sleeper = $sleeper ?? static function (int $seconds): void {
        if ($seconds > 0) {
            sleep($seconds);
        }
    };
    $clock = $clock ?? static function (): int {
        return time();
    };

    $deadline = $clock() + max(0, $timeoutsecs);
    $laststatus = '';

    while (true) {
        try {
            $laststatus = (string) $statusprovider();
        } catch (Throwable $e) {
            throw new moodle_exception('gcperror', 'mod_guacamole', '', $e->getMessage());
        }

        if ($laststatus === 'RUNNING') {
            return 'RUNNING';
        }

        if (guacamole_gcp_status_is_terminal($laststatus)) {
            throw new moodle_exception('vm_startfailed', 'mod_guacamole', '', $laststatus);
        }

        $now = $clock();
        if ($now >= $deadline) {
            throw new moodle_exception(
                'vm_starttimeout',
                'mod_guacamole',
                '',
                $laststatus !== '' ? $laststatus : 'UNKNOWN'
            );
        }

        $sleeper(min($intervalsecs, max(0, $deadline - $now)));
    }
}

/**
 * Marks a computer as started after GCP has confirmed RUNNING.
 *
 * @param stdClass $computer The guacamole_computers record.
 * @return stdClass Updated computer record.
 */
function guacamole_mark_computer_started(stdClass $computer): stdClass {
    global $DB;

    $current = $DB->get_record('guacamole_computers', ['id' => $computer->id], '*', MUST_EXIST);
    if ($current->state !== 'started') {
        $current->state = 'started';
        $DB->update_record('guacamole_computers', $current);
    }

    $computer->state = 'started';
    return $current;
}

/**
 * Moves a computer to stopped after a failed start or GCP verification.
 *
 * Leaves deleting/shutdown rows unchanged. Used when the instance never reaches
 * RUNNING, enters a terminal GCP state, or the Compute API returns an error.
 *
 * @param stdClass $computer The guacamole_computers record.
 * @return stdClass|null Updated record, or null if the row no longer exists.
 */
function guacamole_mark_computer_start_failed(stdClass $computer): ?stdClass {
    global $DB;

    $current = $DB->get_record('guacamole_computers', ['id' => $computer->id]);
    if (!$current) {
        return null;
    }

    if (in_array($current->state, ['deleting', 'shutdown'], true)) {
        return $current;
    }

    $current->state = 'stopped';
    $current->timelaststop = time();
    $DB->update_record('guacamole_computers', $current);
    $computer->state = 'stopped';

    return $current;
}

/**
 * Waits until GCP reports RUNNING, then marks the computer started.
 *
 * On timeout, a terminal GCP state, or an API error the computer is moved to
 * stopped and the exception is rethrown so the caller can surface a clean error.
 * The computer is never marked started unless the wait returns RUNNING.
 *
 * Kept for callers and tests that still need a synchronous confirmation.
 * instances/load.php does not call this helper: it returns while the computer
 * is still loading, and instances/status.php marks the row started after RUNNING.
 *
 * @param stdClass $computer The guacamole_computers record.
 * @param callable $statusprovider Callback returning the current GCP status string.
 * @param int|null $timeoutsecs Maximum seconds to wait, or null for the default timeout.
 * @param int|null $intervalsecs Seconds between polls, or null for the default interval.
 * @param callable|null $sleeper Optional sleeper used by tests; defaults to sleep().
 * @param callable|null $clock Optional clock returning a Unix timestamp; defaults to time().
 * @return stdClass Computer record in the started state.
 * @throws moodle_exception If RUNNING is not confirmed.
 */
function guacamole_confirm_computer_running(
    stdClass $computer,
    callable $statusprovider,
    ?int $timeoutsecs = null,
    ?int $intervalsecs = null,
    ?callable $sleeper = null,
    ?callable $clock = null
): stdClass {
    try {
        guacamole_wait_for_instance_running(
            $statusprovider,
            $timeoutsecs,
            $intervalsecs,
            $sleeper,
            $clock
        );
    } catch (Throwable $e) {
        guacamole_mark_computer_start_failed($computer);
        throw $e;
    }

    return guacamole_mark_computer_started($computer);
}

/**
 * Removes duplicate guacamole_computers rows that share the same userid and imageid.
 *
 * Keeps one row per pair: preferred states first, then the most recently started,
 * then the highest id. Used by upgrade before ensuring the unique key exists.
 *
 * @return int Number of deleted rows.
 */
function guacamole_deduplicate_computer_records(): int {
    global $DB;

    $duplicates = $DB->get_records_sql(
        "SELECT MIN(id) AS id, userid, imageid
           FROM {guacamole_computers}
       GROUP BY userid, imageid
         HAVING COUNT(1) > 1"
    );

    $removed = 0;
    $rank = [
        'started' => 1,
        'loading' => 2,
        'creating' => 3,
        'shutdown' => 4,
        'stopped' => 5,
        'deleting' => 6,
    ];

    foreach ($duplicates as $duplicate) {
        $rows = $DB->get_records(
            'guacamole_computers',
            ['userid' => $duplicate->userid, 'imageid' => $duplicate->imageid]
        );
        $keep = null;
        foreach ($rows as $row) {
            if ($keep === null) {
                $keep = $row;
                continue;
            }
            $keeprank = $rank[$keep->state] ?? 99;
            $rowrank = $rank[$row->state] ?? 99;
            if ($rowrank < $keeprank) {
                $keep = $row;
                continue;
            }
            if ($rowrank > $keeprank) {
                continue;
            }
            if ((int) $row->timelaststart > (int) $keep->timelaststart) {
                $keep = $row;
                continue;
            }
            if (
                (int) $row->timelaststart === (int) $keep->timelaststart
                    && (int) $row->id > (int) $keep->id
            ) {
                $keep = $row;
            }
        }

        foreach ($rows as $row) {
            if ((int) $row->id !== (int) $keep->id) {
                $DB->delete_records('guacamole_computers', ['id' => $row->id]);
                $removed++;
            }
        }
    }

    return $removed;
}

/**
 * Creates or updates a calendar event linked to the guacamole activity.
 *
 * @param stdClass $guacamole The guacamole instance record.
 * @param int $cmid The course-module ID.
 */
function guacamole_update_calendar(stdClass $guacamole, $cmid) {
    global $DB, $CFG;

    require_once($CFG->dirroot . '/calendar/lib.php');

    $event = new stdClass();
    $event->eventtype = 'open';
    $event->type = CALENDAR_EVENT_TYPE_STANDARD;

    if ($event->id = $DB->get_field('event', 'id', ['modulename' => 'guacamole', 'instance' => $guacamole->id, 'eventtype' => $event->eventtype])) {
        if ((!empty($guacamole->timeopen)) && ($guacamole->timeopen > 0)) {
            $event->name = get_string('calendarstart', 'guacamole', $guacamole->name);
            $event->timestart = $guacamole->timeopen;
            $event->timesort = $guacamole->timeopen;
            $event->visible = instance_is_visible('guacamole', $guacamole);
            $event->timeduration = 0;

            $calendarevent = calendar_event::load($event->id);
            $calendarevent->update($event);
        } else {
            $calendarevent = calendar_event::load($event->id);
            $calendarevent->delete();
        }
    } else {
        if ((!empty($guacamole->timeopen)) && ($guacamole->timeopen > 0)) {
            $event->name = get_string('calendarstart', 'guacamole', $guacamole->name);
            $event->courseid = $guacamole->course;
            $event->groupid = 0;
            $event->userid = 0;
            $event->modulename = 'guacamole';
            $event->instance = $guacamole->id;
            $event->timestart = $guacamole->timeopen;
            $event->timesort = $guacamole->timeopen;
            $event->visible = instance_is_visible('guacamole', $guacamole);
            $event->timeduration = 0;

            calendar_event::create($event);
        }
    }
    return true;
}

/**
 * Requires a logged-in user with permission to manage guacamole images.
 *
 * When a course id is provided, login is required in that course context.
 * Otherwise the system context is used. The capability check runs before
 * callers read or write guacamole_images.
 *
 * @param int $courseid Course id, SITEID, or 0 for system context.
 * @return context Context used for the capability check.
 */
function guacamole_require_manage_images_access(int $courseid = 0): context {
    global $DB, $PAGE;

    if ($courseid === SITEID) {
        $courseid = 0;
    }

    if ($courseid) {
        $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        require_login($course);
        $PAGE->set_course($course);
        $context = context_course::instance($course->id);
    } else {
        require_login();
        $context = context_system::instance();
        $PAGE->set_context($context);
    }

    require_capability('mod/guacamole:manageimages', $context);

    return $context;
}

/**
 * Builds a sanitised guacamole_images record from submitted form data.
 *
 * @param stdClass $data Form data.
 * @return stdClass Record ready to insert or update.
 */
function guacamole_prepare_image_record(stdClass $data): stdClass {
    $record = new stdClass();
    $record->name = clean_param($data->name ?? '', PARAM_TEXT);
    $record->guaidconnection = clean_param((string) ($data->guaidconnection ?? ''), PARAM_TEXT);
    $record->cloudimage = clean_param($data->cloudimage ?? '', PARAM_TEXT);
    $record->active = empty($data->active) ? 0 : 1;
    $record->maxnuminstances = (int) ($data->maxnuminstances ?? 0);
    $record->defaultminutestoshutdown = (int) ($data->defaultminutestoshutdown ?? 0);
    $record->defaultdaystodelete = (int) ($data->defaultdaystodelete ?? 0);

    return $record;
}

/**
 * Inserts or updates a guacamole image after checking capability.
 *
 * @param stdClass $data Form data.
 * @param context $context Context for the capability check.
 * @param int $imageid Existing image id, or 0 to insert.
 * @return int Saved image id.
 */
function guacamole_save_image(stdClass $data, context $context, int $imageid = 0): int {
    global $DB;

    require_capability('mod/guacamole:manageimages', $context);

    $record = guacamole_prepare_image_record($data);

    if ($imageid) {
        $DB->get_record('guacamole_images', ['id' => $imageid], 'id', MUST_EXIST);
        $record->id = $imageid;
        $DB->update_record('guacamole_images', $record);
        return $imageid;
    }

    return (int) $DB->insert_record('guacamole_images', $record);
}

/**
 * Deletes a guacamole image after checking capability and sesskey.
 *
 * @param int $imageid Image id to delete.
 * @param context $context Context for the capability check.
 * @param string|null $sesskey Session key, or null to read it from the request.
 */
function guacamole_delete_image(int $imageid, context $context, ?string $sesskey = null): void {
    global $DB;

    require_capability('mod/guacamole:manageimages', $context);

    if ($sesskey === null || $sesskey === '') {
        require_sesskey();
    } else if (!confirm_sesskey($sesskey)) {
        throw new moodle_exception('invalidsesskey');
    }

    if ($imageid <= 0) {
        throw new moodle_exception('invalidrecord', 'error');
    }

    $DB->delete_records('guacamole_images', ['id' => $imageid]);
}

/**
 * Escapes an image name for HTML output.
 *
 * @param string|null $name Image name.
 * @return string Escaped name.
 */
function guacamole_format_image_name(?string $name): string {
    return s((string) $name);
}
