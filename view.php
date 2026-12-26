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
 * Prints a particular instance of guacamole
 *
 * You can have a rather longer description of the file as well,
 * if you like, and it can span multiple lines.
 *
 * @package    mod_guacamole
 * @copyright  2019 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(dirname(dirname(dirname(__FILE__))) . '/config.php');
require_once(dirname(__FILE__) . '/lib.php');
require_once(dirname(__FILE__) . '/locallib.php');
require_once(__DIR__ . '/instances/lib.php');


global $USER, $CFG;

$id = optional_param('id', 0, PARAM_INT);
$n  = optional_param('n', 0, PARAM_INT);
if ($id) {
    $cm         = get_coursemodule_from_id('guacamole', $id, 0, false, MUST_EXIST);
    $course     = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
    $guacamole  = $DB->get_record('guacamole', ['id' => $cm->instance], '*', MUST_EXIST);
} else if ($n) {
    $guacamole  = $DB->get_record('guacamole', ['id' => $n], '*', MUST_EXIST);
    $course     = $DB->get_record('course', ['id' => $guacamole->course], '*', MUST_EXIST);
    $cm         = get_coursemodule_from_instance('guacamole', $guacamole->id, $course->id, false, MUST_EXIST);
} else {
    throw new moodle_exception('invalidparameter', 'debug', '', 'You must specify a course_module ID or an instance ID');
}

require_login($course, true, $cm);
require_capability('mod/guacamole:view', context_module::instance($cm->id));

$event = \mod_guacamole\event\course_module_viewed::create([
    'objectid' => $PAGE->cm->instance,
    'context' => $PAGE->context,
]);
$event->add_record_snapshot('course', $PAGE->course);
$event->add_record_snapshot($PAGE->cm->modname, $guacamole);
$event->trigger();

$PAGE->set_url('/mod/guacamole/view.php', ['id' => $cm->id]);
$PAGE->set_title(format_string($guacamole->name));
$PAGE->set_heading(format_string($course->fullname));

echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($guacamole->name));
if ($guacamole->intro) {
    echo $OUTPUT->box(format_module_intro('guacamole', $guacamole, $cm->id), 'generalbox mod_introbox', 'guacamoleintro');
}

$imageid = $guacamole->imageid;
$userid = $USER->id;

$guacamoleimage = $DB->get_record('guacamole_images', ['id' => $imageid], '*', MUST_EXIST);
$instancesavailables = $guacamoleimage->maxnuminstances - getComputersUsed($imageid);
$computerstarted = computerStartedByUser($userid, $imageid);
$guacamolecomputer = $DB->get_record('guacamole_computers', [
    'userid' => $userid,
    'imageid' => $guacamoleimage->id,
]);
if ($guacamolecomputer === false) {
    $guacamolecomputer = null;
}

$viewpage = new \mod_guacamole\output\view_page(
    $guacamole,
    $cm,
    $guacamoleimage,
    $guacamolecomputer,
    $computerstarted,
    (int) $instancesavailables,
    (int) $userid,
    (string) ($CFG->guacamole_help ?? '')
);

$renderer = $PAGE->get_renderer('mod_guacamole');
echo $renderer->render($viewpage);

if ($viewpage->has_action_buttons()) {
    $PAGE->requires->js_call_amd('mod_guacamole/view', 'init');
}

echo $OUTPUT->footer();
