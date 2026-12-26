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
 * Script to manage guacamole disk images.
 *
 * @package    mod_guacamole
 * @copyright  2019 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/tablelib.php');
require_once($CFG->dirroot . '/mod/guacamole/locallib.php');

require_login();

$returnurl = optional_param('returnurl', '', PARAM_LOCALURL);
$courseid = optional_param('courseid', 0, PARAM_INT);
$deleteimageid = optional_param('deleteimageid', 0, PARAM_INT);

if ($courseid == SITEID) {
    $courseid = 0;
}
if ($courseid) {
    $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
    require_login($course);
}

$context = guacamole_require_manage_images_access($courseid);

$urlparams = [];
if ($courseid) {
    $urlparams['courseid'] = $courseid;
}
if ($returnurl) {
    $urlparams['returnurl'] = $returnurl;
}
$baseurl = new moodle_url('/mod/guacamole/manageimages.php', $urlparams);
$PAGE->set_url($baseurl);
$PAGE->set_context($context);

if ($deleteimageid) {
    require_sesskey();
    guacamole_delete_image($deleteimageid, $context, sesskey());
    redirect($PAGE->url, get_string('imagedeleted', 'guacamole'));
}

$images = $DB->get_records_select('guacamole_images', null, null, $DB->sql_order_by_text('name'));

$strmanage = get_string('manageimages', 'guacamole');

$PAGE->set_pagelayout('standard');
$PAGE->set_title($strmanage);
$PAGE->set_heading($strmanage);

$manageimages = new moodle_url('/mod/guacamole/manageimages.php', $urlparams);
$PAGE->navbar->add(get_string('mod', 'guacamole'));
$PAGE->navbar->add(get_string('modulename', 'guacamole'));
$PAGE->navbar->add(get_string('manageimages', 'guacamole'), $manageimages);
echo $OUTPUT->header();

$table = new flexible_table('guacamole-display-images');

$table->define_columns(['images', 'actions']);
$table->define_headers([get_string('image', 'guacamole'), get_string('actions', 'moodle')]);
$table->define_baseurl($baseurl);

$table->setup();

foreach ($images as $image) {
    $imageinfo = '<div class="title">' . guacamole_format_image_name($image->name) . '</div>';

    $editurl = new moodle_url('/mod/guacamole/editimage.php', array_merge($urlparams, ['imageid' => $image->id]));
    $editaction = $OUTPUT->action_icon($editurl, new pix_icon('t/edit', get_string('edit')));

    $deleteurl = new moodle_url('/mod/guacamole/manageimages.php', array_merge($urlparams, [
        'deleteimageid' => $image->id,
        'sesskey' => sesskey(),
    ]));
    $deleteicon = new pix_icon('t/delete', get_string('delete'));
    $deleteaction = $OUTPUT->action_icon(
        $deleteurl,
        $deleteicon,
        new confirm_action(get_string('deleteimageconfirm', 'guacamole'))
    );

    $imageicons = $editaction . ' ' . $deleteaction;

    $table->add_data([$imageinfo, $imageicons]);
}

$table->print_html();

$addurl = new moodle_url('/mod/guacamole/editimage.php', $urlparams);
echo '<div class="actionbuttons">' . $OUTPUT->single_button($addurl, get_string('addnewimage', 'guacamole'), 'get') . '</div>';

if ($returnurl) {
    echo '<div class="backlink">' . html_writer::link($returnurl, get_string('back')) . '</div>';
}

echo $OUTPUT->footer();
