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
 * Privacy Subsystem implementation for mod_guacamole.
 *
 * Computer records are keyed by (imageid, userid), not by activity instance.
 * Several guacamole activities can share the same imageid, and deleting an
 * activity does not delete those computers. Mapping personal data to
 * CONTEXT_MODULE via guacamole.imageid would therefore export the same
 * computer in every activity that uses the image, and deleting one module
 * context would destroy a VM still used by another activity. The user
 * context is the Moodle context that owns this data.
 *
 * @package    mod_guacamole
 * @copyright  2026 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_guacamole\privacy;

use context;
use context_user;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

defined('MOODLE_INTERNAL') || die();

/**
 * Privacy provider for Guacamole virtual lab computers and external services.
 *
 * @package    mod_guacamole
 * @copyright  2026 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /**
     * Returns metadata about the personal data stored or sent by this plugin.
     *
     * The guacamole and guacamole_images tables hold activity and disk-image
     * configuration only. The jsonfile stored-file area holds the Google Cloud
     * service-account key, which is not personal user data. No user
     * preferences are stored. There is no ip column on guacamole_computers.
     *
     * @param collection $collection The initialised collection to add items to.
     * @return collection The updated collection of metadata items.
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(
            'guacamole_computers',
            [
                'imageid' => 'privacy:metadata:guacamole_computers:imageid',
                'userid' => 'privacy:metadata:guacamole_computers:userid',
                'cloudimage' => 'privacy:metadata:guacamole_computers:cloudimage',
                'guaidconnection' => 'privacy:metadata:guacamole_computers:guaidconnection',
                'state' => 'privacy:metadata:guacamole_computers:state',
                'timecreated' => 'privacy:metadata:guacamole_computers:timecreated',
                'timelaststart' => 'privacy:metadata:guacamole_computers:timelaststart',
                'timelaststop' => 'privacy:metadata:guacamole_computers:timelaststop',
                'minutestoshutdown' => 'privacy:metadata:guacamole_computers:minutestoshutdown',
                'daystodelete' => 'privacy:metadata:guacamole_computers:daystodelete',
                'timetodelete' => 'privacy:metadata:guacamole_computers:timetodelete',
                'root' => 'privacy:metadata:guacamole_computers:root',
            ],
            'privacy:metadata:guacamole_computers'
        );

        $collection->add_external_location_link(
            'guacamole_server',
            [
                'username' => 'privacy:metadata:guacamole_server:username',
            ],
            'privacy:metadata:guacamole_server'
        );

        $collection->add_external_location_link(
            'google_cloud',
            [
                'userid' => 'privacy:metadata:google_cloud:userid',
                'instancename' => 'privacy:metadata:google_cloud:instancename',
            ],
            'privacy:metadata:google_cloud'
        );

        return $collection;
    }

    /**
     * Get the list of contexts that contain user information for the specified user.
     *
     * @param int $userid The user to search.
     * @return contextlist The contextlist containing the list of contexts used in this plugin.
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();

        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {guacamole_computers} gc ON gc.userid = ctx.instanceid
                 WHERE ctx.contextlevel = :contextlevel
                   AND gc.userid = :userid";
        $contextlist->add_from_sql($sql, [
            'contextlevel' => CONTEXT_USER,
            'userid' => $userid,
        ]);

        return $contextlist;
    }

    /**
     * Get the list of users who have data within a context.
     *
     * @param userlist $userlist The userlist containing the list of users who have data in this context/plugin combination.
     */
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();

        if (!$context instanceof context_user) {
            return;
        }

        $sql = "SELECT gc.userid
                  FROM {guacamole_computers} gc
                 WHERE gc.userid = :userid";
        $userlist->add_from_sql('userid', $sql, ['userid' => $context->instanceid]);
    }

    /**
     * Export all user data for the specified user, in the specified contexts.
     *
     * @param approved_contextlist $contextlist The approved contexts to export information for.
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;

        if (empty($contextlist->count())) {
            return;
        }

        $user = $contextlist->get_user();

        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof context_user || (int) $context->instanceid !== (int) $user->id) {
                continue;
            }

            $computers = $DB->get_records('guacamole_computers', ['userid' => $user->id], 'id ASC');
            foreach ($computers as $computer) {
                $path = [
                    get_string('privacy:path:computers', 'guacamole'),
                    get_string('privacy:path:computer', 'guacamole', $computer->id),
                ];
                writer::with_context($context)->export_data($path, (object) [
                    'imageid' => $computer->imageid,
                    'userid' => $computer->userid,
                    'cloudimage' => $computer->cloudimage,
                    'guaidconnection' => $computer->guaidconnection,
                    'state' => $computer->state,
                    'timecreated' => transform::datetime($computer->timecreated),
                    'timelaststart' => transform::datetime($computer->timelaststart),
                    'timelaststop' => transform::datetime($computer->timelaststop),
                    'minutestoshutdown' => $computer->minutestoshutdown,
                    'daystodelete' => $computer->daystodelete,
                    'timetodelete' => transform::datetime($computer->timetodelete),
                    'root' => $computer->root,
                    'instancename' => self::instance_name($computer),
                ]);
            }
        }
    }

    /**
     * Delete all data for all users in the specified context.
     *
     * Module and system contexts are ignored: computers are not owned by an
     * activity, and wiping every computer from the system context would remove
     * machines that still belong to other users' ongoing labs.
     *
     * @param context $context The context to delete in.
     */
    public static function delete_data_for_all_users_in_context(context $context): void {
        if (!$context instanceof context_user) {
            return;
        }

        self::delete_computers_for_users([(int) $context->instanceid]);
    }

    /**
     * Delete all user data for the specified user, in the specified contexts.
     *
     * @param approved_contextlist $contextlist The approved contexts and user information to delete information for.
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        if (empty($contextlist->count())) {
            return;
        }

        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof context_user && (int) $context->instanceid === $userid) {
                self::delete_computers_for_users([$userid]);
                return;
            }
        }
    }

    /**
     * Delete multiple users within a single context.
     *
     * @param approved_userlist $userlist The approved context and user information to delete information for.
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        $context = $userlist->get_context();

        if (!$context instanceof context_user) {
            return;
        }

        $userids = array_map('intval', $userlist->get_userids());
        if (!in_array((int) $context->instanceid, $userids, true)) {
            return;
        }

        self::delete_computers_for_users([(int) $context->instanceid]);
    }

    /**
     * Deletes guacamole_computers rows for the given user ids.
     *
     * Local records are removed immediately. Google Cloud instances and
     * Guacamole connections are external; they are not contacted here because
     * privacy requests must succeed without those services being reachable.
     *
     * @param int[] $userids User ids whose computer records should be deleted.
     */
    protected static function delete_computers_for_users(array $userids): void {
        global $DB;

        $userids = array_values(array_filter(array_map('intval', $userids)));
        if (empty($userids)) {
            return;
        }

        [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $DB->delete_records_select('guacamole_computers', "userid $insql", $inparams);
    }

    /**
     * Builds the Google Cloud instance and disk name used for a computer.
     *
     * @param \stdClass $computer The guacamole_computers record.
     * @return string Lowercased instance name including the Moodle user id.
     */
    protected static function instance_name(\stdClass $computer): string {
        return strtolower($computer->cloudimage . '-' . $computer->imageid . '-' . $computer->userid);
    }
}
