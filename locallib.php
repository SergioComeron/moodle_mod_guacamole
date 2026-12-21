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
