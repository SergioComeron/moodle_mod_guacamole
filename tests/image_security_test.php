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
 * Security tests for guacamole image management.
 *
 * @package    mod_guacamole
 * @copyright  2026 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_guacamole;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/guacamole/locallib.php');

/**
 * Tests authentication, capability, sesskey and XSS protections for image management.
 *
 * @covers ::guacamole_require_manage_images_access
 * @covers ::guacamole_prepare_image_record
 * @covers ::guacamole_save_image
 * @covers ::guacamole_delete_image
 * @covers ::guacamole_format_image_name
 */
final class image_security_test extends \advanced_testcase {
    /**
     * @var \stdClass Course used across tests.
     */
    private $course;

    /**
     * @var \context_course Course context.
     */
    private $coursecontext;

    /**
     * @var \stdClass Existing image record.
     */
    private $image;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $this->course = $this->getDataGenerator()->create_course();
        $this->coursecontext = \context_course::instance($this->course->id);

        global $DB;
        $this->image = new \stdClass();
        $this->image->name = 'Secure image';
        $this->image->guaidconnection = '1';
        $this->image->cloudimage = 'secure-image';
        $this->image->defaultminutestoshutdown = 60;
        $this->image->defaultdaystodelete = 7;
        $this->image->maxnuminstances = 5;
        $this->image->active = 1;
        $this->image->id = $DB->insert_record('guacamole_images', $this->image);
    }

    /**
     * Builds sample form data for image create/update tests.
     *
     * @param string $name Image name.
     * @return \stdClass
     */
    private function sample_form_data(string $name = 'New image'): \stdClass {
        $data = new \stdClass();
        $data->name = $name;
        $data->guaidconnection = '2';
        $data->cloudimage = 'new-image';
        $data->defaultminutestoshutdown = 30;
        $data->defaultdaystodelete = 3;
        $data->maxnuminstances = 2;
        $data->active = 1;
        return $data;
    }

    /**
     * Unauthenticated users cannot manage images.
     */
    public function test_unauthenticated_user_cannot_manage_images(): void {
        $this->setUser();

        $this->expectException(\moodle_exception::class);
        guacamole_require_manage_images_access(0);
    }

    /**
     * Guest users cannot manage images.
     */
    public function test_guest_user_cannot_manage_images(): void {
        $this->setGuestUser();

        $this->expectException(\moodle_exception::class);
        guacamole_require_manage_images_access(0);
    }

    /**
     * Authenticated students without manageimages cannot create images.
     */
    public function test_student_cannot_create_image(): void {
        global $DB;

        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);

        $this->assertFalse(has_capability('mod/guacamole:manageimages', $this->coursecontext));

        $before = $DB->count_records('guacamole_images');
        try {
            guacamole_save_image($this->sample_form_data(), $this->coursecontext);
            $this->fail('Students must not be able to create images.');
        } catch (\required_capability_exception $e) {
            $this->assertSame($before, $DB->count_records('guacamole_images'));
        }
    }

    /**
     * Authenticated students without manageimages cannot update images.
     */
    public function test_student_cannot_update_image(): void {
        global $DB;

        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);

        try {
            guacamole_save_image($this->sample_form_data('Hacked'), $this->coursecontext, $this->image->id);
            $this->fail('Students must not be able to update images.');
        } catch (\required_capability_exception $e) {
            $saved = $DB->get_record('guacamole_images', ['id' => $this->image->id], '*', MUST_EXIST);
            $this->assertSame('Secure image', $saved->name);
        }
    }

    /**
     * Authenticated students without manageimages cannot delete images.
     */
    public function test_student_cannot_delete_image(): void {
        global $DB;

        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);

        try {
            guacamole_delete_image($this->image->id, $this->coursecontext, sesskey());
            $this->fail('Students must not be able to delete images.');
        } catch (\required_capability_exception $e) {
            $this->assertTrue($DB->record_exists('guacamole_images', ['id' => $this->image->id]));
        }
    }

    /**
     * Teachers with manageimages can create, update and delete images.
     */
    public function test_teacher_with_capability_can_manage_images(): void {
        global $DB;

        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($teacher);

        $this->assertTrue(has_capability('mod/guacamole:manageimages', $this->coursecontext));

        $newid = guacamole_save_image($this->sample_form_data('Teacher image'), $this->coursecontext);
        $this->assertTrue($DB->record_exists('guacamole_images', ['id' => $newid]));

        guacamole_save_image($this->sample_form_data('Teacher image updated'), $this->coursecontext, $newid);
        $updated = $DB->get_record('guacamole_images', ['id' => $newid], '*', MUST_EXIST);
        $this->assertSame('Teacher image updated', $updated->name);

        guacamole_delete_image($newid, $this->coursecontext, sesskey());
        $this->assertFalse($DB->record_exists('guacamole_images', ['id' => $newid]));
    }

    /**
     * Delete rejects a missing sesskey.
     */
    public function test_delete_rejects_missing_sesskey(): void {
        global $DB;

        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($teacher);

        try {
            guacamole_delete_image($this->image->id, $this->coursecontext, '');
            $this->fail('Delete must reject a missing sesskey.');
        } catch (\moodle_exception $e) {
            $this->assertTrue($DB->record_exists('guacamole_images', ['id' => $this->image->id]));
        }
    }

    /**
     * Delete rejects an invalid sesskey.
     */
    public function test_delete_rejects_invalid_sesskey(): void {
        global $DB;

        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($teacher);

        try {
            guacamole_delete_image($this->image->id, $this->coursecontext, 'invalidsesskeyvalue');
            $this->fail('Delete must reject an invalid sesskey.');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidsesskey', $e->errorcode);
            $this->assertTrue($DB->record_exists('guacamole_images', ['id' => $this->image->id]));
        }
    }

    /**
     * PARAM_TEXT sanitises HTML and script payloads in image names.
     *
     * @dataProvider image_name_payload_provider
     * @param string $payload Raw image name.
     */
    public function test_param_text_sanitises_image_name_payloads(string $payload): void {
        $cleaned = clean_param($payload, PARAM_TEXT);
        $record = guacamole_prepare_image_record($this->sample_form_data($payload));

        $this->assertSame($cleaned, $record->name);
        $this->assertStringNotContainsString('<script>', $record->name);
        $this->assertStringNotContainsString('<img', $record->name);
        $this->assertStringNotContainsString('onerror', $record->name);
    }

    /**
     * Image names are escaped before HTML output.
     *
     * @dataProvider image_name_payload_provider
     * @param string $payload Raw image name.
     */
    public function test_image_name_is_escaped_on_output(string $payload): void {
        $escaped = guacamole_format_image_name($payload);

        $this->assertSame(s($payload), $escaped);
        $this->assertStringNotContainsString('<script>', $escaped);
        $this->assertStringNotContainsString('<img', $escaped);
        $this->assertStringContainsString('&lt;', $escaped);
    }

    /**
     * Saving an image stores the PARAM_TEXT-cleaned name.
     */
    public function test_save_image_stores_sanitised_name(): void {
        global $DB;

        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($teacher);

        $payload = '<script>alert(1)</script>';
        $id = guacamole_save_image($this->sample_form_data($payload), $this->coursecontext);
        $saved = $DB->get_record('guacamole_images', ['id' => $id], '*', MUST_EXIST);

        $this->assertSame(clean_param($payload, PARAM_TEXT), $saved->name);
        $this->assertStringNotContainsString('<script>', $saved->name);
    }

    /**
     * XSS payloads used by sanitisation and escaping tests.
     *
     * @return array[]
     */
    public static function image_name_payload_provider(): array {
        return [
            'script tag' => ['<script>alert(1)</script>'],
            'image onerror' => ['<img src=x onerror=alert(1)>'],
        ];
    }
}
