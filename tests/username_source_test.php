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
 * Unit tests for configurable Guacamole username resolution.
 *
 * @package    mod_guacamole
 * @copyright  2026 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_guacamole;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/guacamole/lib.php');
require_once($CFG->libdir . '/ddllib.php');
require_once($CFG->libdir . '/adminlib.php');

/**
 * Tests for guacamole_resolve_username(), guacamole_oidc_username() and OIDC settings.
 *
 * @covers ::guacamole_resolve_username
 * @covers ::guacamole_oidc_username
 * @covers ::guacamole_is_oidc_available
 * @covers \mod_guacamole\task\cron_task
 */
final class username_source_test extends \advanced_testcase {
    /**
     * @var bool Whether this test created a temporary auth_oidc_token table.
     */
    private $createdoidctable = false;

    /**
     * @var bool Whether auth_oidc_token already existed before the test.
     */
    private $oidctablepreexisted = false;

    /**
     * @var bool Whether this test created a stub auth_oidc plugin directory.
     */
    private $createdoidcplugin = false;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->createdoidctable = false;
        $this->createdoidcplugin = false;

        global $CFG, $DB;
        $this->oidctablepreexisted = $DB->get_manager()->table_exists('auth_oidc_token');
        unset($CFG->guacamole_username_source);
    }

    protected function tearDown(): void {
        $this->drop_temporary_oidc_table();
        $this->remove_stub_oidc_plugin();
        parent::tearDown();
    }

    /**
     * Default mode returns the Moodle username for a user object and a user id.
     */
    public function test_default_mode_returns_moodle_username(): void {
        global $CFG;

        $user = $this->getDataGenerator()->create_user(['username' => 'moodleuser']);

        $this->assertFalse(isset($CFG->guacamole_username_source));
        $this->assertSame('moodleuser', guacamole_resolve_username($user));
        $this->assertSame('moodleuser', guacamole_resolve_username((int) $user->id));
    }

    /**
     * Explicit username mode returns the Moodle username without auth_oidc_token.
     */
    public function test_username_mode_returns_moodle_username_without_oidc_table(): void {
        $this->drop_oidc_table_if_present();
        set_config('guacamole_username_source', 'username');

        $user = $this->getDataGenerator()->create_user(['username' => 'plainuser']);

        $this->assertSame('plainuser', guacamole_resolve_username($user));
        $this->assertSame('plainuser', guacamole_resolve_username((int) $user->id));
    }

    /**
     * The helper reports whether the auth_oidc plugin directory is present.
     */
    public function test_is_oidc_available_matches_plugin_directory(): void {
        $plugindir = \core_component::get_plugin_directory('auth', 'oidc');
        $this->assertSame($plugindir !== null, guacamole_is_oidc_available());

        $this->hide_oidc_plugin_if_present();
        $this->assertFalse(guacamole_is_oidc_available());
        $this->assertNull(\core_component::get_plugin_directory('auth', 'oidc'));

        $this->stub_oidc_plugin_if_missing();
        $this->assertTrue(guacamole_is_oidc_available());
        $this->assertNotNull(\core_component::get_plugin_directory('auth', 'oidc'));
    }

    /**
     * The username source setting is omitted when auth_oidc is not installed.
     */
    public function test_username_source_setting_hidden_when_oidc_unavailable(): void {
        $this->hide_oidc_plugin_if_present();

        $page = $this->load_guacamole_admin_settings();
        $settings = (array) $page->settings;
        $this->assertArrayNotHasKey('guacamole_username_source', $settings);
        $this->assertArrayHasKey('guacamole_user', $settings);
    }

    /**
     * The username source setting is shown when auth_oidc is installed.
     */
    public function test_username_source_setting_shown_when_oidc_available(): void {
        $this->stub_oidc_plugin_if_missing();

        $page = $this->load_guacamole_admin_settings();
        $settings = (array) $page->settings;
        $this->assertArrayHasKey('guacamole_username_source', $settings);
        $this->assertInstanceOf(\admin_setting_configselect::class, $settings['guacamole_username_source']);
    }

    /**
     * OIDC mode falls back to the Moodle username when auth_oidc is not installed.
     */
    public function test_oidc_mode_falls_back_when_plugin_missing(): void {
        $this->hide_oidc_plugin_if_present();
        $this->drop_oidc_table_if_present();
        set_config('guacamole_username_source', 'oidc');

        $user = $this->getDataGenerator()->create_user(['username' => 'fallbackuser']);

        $this->assertSame('fallbackuser', guacamole_resolve_username($user));
        $this->assertSame('fallbackuser', guacamole_resolve_username((int) $user->id));
    }

    /**
     * OIDC mode falls back when a leftover token table exists but auth_oidc is gone.
     */
    public function test_oidc_mode_falls_back_when_plugin_missing_but_table_exists(): void {
        $this->hide_oidc_plugin_if_present();
        $this->create_oidc_table_if_missing();
        set_config('guacamole_username_source', 'oidc');

        $user = $this->getDataGenerator()->create_user(['username' => 'leftoveruser']);
        $this->insert_oidc_token($user->id, 'entra@example.edu');

        $this->assertSame('leftoveruser', guacamole_resolve_username($user));
        $this->assertSame('leftoveruser', guacamole_resolve_username((int) $user->id));
    }

    /**
     * OIDC mode falls back to the Moodle username when the token table is missing.
     */
    public function test_oidc_mode_falls_back_when_token_table_missing(): void {
        $this->stub_oidc_plugin_if_missing();
        $this->drop_oidc_table_if_present();
        set_config('guacamole_username_source', 'oidc');

        $user = $this->getDataGenerator()->create_user(['username' => 'notableuser']);

        $this->assertSame('notableuser', guacamole_resolve_username($user));
        $this->assertSame('notableuser', guacamole_resolve_username((int) $user->id));

        try {
            guacamole_oidc_username((int) $user->id);
            $this->fail('Expected moodle_exception from guacamole_oidc_username().');
        } catch (\moodle_exception $e) {
            $this->assertSame('noidcusername', $e->errorcode);
        }
    }

    /**
     * OIDC mode returns the newest non-empty oidcusername and skips empty rows.
     */
    public function test_oidc_mode_returns_newest_non_empty_username(): void {
        global $DB;

        $this->stub_oidc_plugin_if_missing();
        $this->create_oidc_table_if_missing();
        set_config('guacamole_username_source', 'oidc');

        $user = $this->getDataGenerator()->create_user(['username' => 'moodleuser']);
        $other = $this->getDataGenerator()->create_user(['username' => 'otheruser']);

        $this->insert_oidc_token($other->id, 'other@example.edu');
        $this->insert_oidc_token($user->id, 'older@example.edu');
        $this->insert_oidc_token($user->id, '');
        $this->insert_oidc_token($user->id, 'newer@example.edu');
        $this->insert_oidc_token($user->id, '');

        $this->assertSame('newer@example.edu', guacamole_resolve_username($user));
        $this->assertSame('newer@example.edu', guacamole_resolve_username((int) $user->id));
        $this->assertSame('newer@example.edu', guacamole_oidc_username((int) $user->id));
        $this->assertTrue($DB->record_exists('auth_oidc_token', ['userid' => $user->id, 'oidcusername' => '']));
    }

    /**
     * OIDC mode throws when the user has no stored token.
     */
    public function test_oidc_mode_throws_when_user_has_no_token(): void {
        $this->stub_oidc_plugin_if_missing();
        $this->create_oidc_table_if_missing();
        set_config('guacamole_username_source', 'oidc');

        $user = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $this->insert_oidc_token($other->id, 'other@example.edu');

        try {
            guacamole_resolve_username((int) $user->id);
            $this->fail('Expected moodle_exception when the user has no OIDC token.');
        } catch (\moodle_exception $e) {
            $this->assertSame('noidcusername', $e->errorcode);
        }
    }

    /**
     * OIDC mode throws when every stored oidcusername for the user is empty.
     */
    public function test_oidc_mode_throws_when_all_usernames_are_empty(): void {
        $this->stub_oidc_plugin_if_missing();
        $this->create_oidc_table_if_missing();
        set_config('guacamole_username_source', 'oidc');

        $user = $this->getDataGenerator()->create_user();
        $this->insert_oidc_token($user->id, '');
        $this->insert_oidc_token($user->id, '');

        try {
            guacamole_oidc_username((int) $user->id);
            $this->fail('Expected moodle_exception when every oidcusername is empty.');
        } catch (\moodle_exception $e) {
            $this->assertSame('noidcusername', $e->errorcode);
        }
    }

    /**
     * When cron cannot resolve an OIDC username, the machine stays started for retry.
     */
    public function test_cron_leaves_started_machine_when_oidc_username_missing(): void {
        global $CFG, $DB;

        $this->stub_oidc_plugin_if_missing();
        $this->create_oidc_table_if_missing();
        set_config('guacamole_username_source', 'oidc');

        $user = $this->getDataGenerator()->create_user();
        $now = time();

        $image = new \stdClass();
        $image->name = 'Test image';
        $image->guaidconnection = '1';
        $image->cloudimage = 'test-image';
        $image->defaultminutestoshutdown = 30;
        $image->defaultdaystodelete = 3;
        $image->maxnuminstances = 5;
        $image->active = 1;
        $image->id = $DB->insert_record('guacamole_images', $image);

        $computer = new \stdClass();
        $computer->imageid = $image->id;
        $computer->userid = $user->id;
        $computer->cloudimage = 'test-image';
        $computer->guaidconnection = '42';
        $computer->state = 'started';
        $computer->timecreated = $now - 7200;
        $computer->timelaststart = $now - 7200;
        $computer->timelaststop = 0;
        $computer->minutestoshutdown = 30;
        $computer->daystodelete = 3;
        $computer->timetodelete = $now + 3 * 86400;
        $computer->root = $CFG->wwwroot;
        $computer->id = $DB->insert_record('guacamole_computers', $computer);

        // Mirror cron_task: resolve the Guacamole username before changing state.
        $skipped = false;
        try {
            guacamole_resolve_username($computer->userid);
            $computer->state = 'shutdown';
            $DB->update_record('guacamole_computers', $computer);
        } catch (\moodle_exception $e) {
            $this->assertSame('noidcusername', $e->errorcode);
            $skipped = true;
        }

        $this->assertTrue($skipped);
        $this->assertSame('started', $DB->get_field('guacamole_computers', 'state', ['id' => $computer->id]));

        $source = file_get_contents($CFG->dirroot . '/mod/guacamole/classes/task/cron_task.php');
        $resolvepos = strpos($source, 'guacamole_resolve_username($guacamolecomputer->userid)');
        $shutdownpos = strpos($source, "\$guacamolecomputer->state = 'shutdown'");
        $this->assertNotFalse($resolvepos);
        $this->assertNotFalse($shutdownpos);
        $this->assertLessThan($shutdownpos, $resolvepos);
        $this->assertStringContainsString('catch (\\moodle_exception $e)', $source);
    }

    /**
     * Load the Guacamole admin settings page with a full admin tree.
     *
     * @return \admin_settingpage The plugin settings page.
     */
    private function load_guacamole_admin_settings(): \admin_settingpage {
        $this->setAdminUser();
        $root = admin_get_root(true, true);
        $page = $root->locate('modsettingguacamole');
        $this->assertInstanceOf(\admin_settingpage::class, $page);
        return $page;
    }

    /**
     * Create a temporary auth_oidc_token table when the plugin is not installed.
     */
    private function create_oidc_table_if_missing(): void {
        global $DB;

        $dbman = $DB->get_manager();
        if ($dbman->table_exists('auth_oidc_token')) {
            $DB->delete_records('auth_oidc_token');
            return;
        }

        $table = new \xmldb_table('auth_oidc_token');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('oidcusername', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, 'unknown');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('userid', XMLDB_INDEX_NOTUNIQUE, ['userid']);
        $dbman->create_table($table);
        $this->createdoidctable = true;
    }

    /**
     * Insert a token row used by the OIDC username lookup.
     *
     * @param int $userid Moodle user id.
     * @param string $oidcusername Entra ID username, possibly empty.
     */
    private function insert_oidc_token(int $userid, string $oidcusername): void {
        global $DB;

        $record = new \stdClass();
        $record->userid = $userid;
        $record->oidcusername = $oidcusername;
        $DB->insert_record('auth_oidc_token', $record);
    }

    /**
     * Drop auth_oidc_token when the test needs the table to be absent.
     */
    private function drop_oidc_table_if_present(): void {
        global $DB;

        $dbman = $DB->get_manager();
        if ($dbman->table_exists('auth_oidc_token')) {
            $dbman->drop_table(new \xmldb_table('auth_oidc_token'));
            $this->createdoidctable = !$this->oidctablepreexisted;
        }
    }

    /**
     * Drop the temporary auth_oidc_token table created by this test.
     */
    private function drop_temporary_oidc_table(): void {
        global $DB;

        if (!$this->createdoidctable) {
            return;
        }

        $dbman = $DB->get_manager();
        if ($dbman->table_exists('auth_oidc_token')) {
            $dbman->drop_table(new \xmldb_table('auth_oidc_token'));
        }
        $this->createdoidctable = false;
    }

    /**
     * Create a stub auth_oidc plugin directory when the plugin is not installed.
     */
    private function stub_oidc_plugin_if_missing(): void {
        global $CFG;

        if (guacamole_is_oidc_available()) {
            return;
        }

        $plugindir = $CFG->dirroot . '/auth/oidc';
        if (!is_dir($plugindir) && !mkdir($plugindir, 0777, true) && !is_dir($plugindir)) {
            $this->fail('Could not create a stub auth_oidc plugin directory.');
        }

        $versionfile = $plugindir . '/version.php';
        $versionphp = "<?php\ndefined('MOODLE_INTERNAL') || die();\n"
            . "\$plugin = new stdClass();\n"
            . "\$plugin->component = 'auth_oidc';\n"
            . "\$plugin->version = 2024010100;\n";
        if (file_put_contents($versionfile, $versionphp) === false) {
            $this->fail('Could not write a stub auth_oidc version.php.');
        }

        $this->createdoidcplugin = true;
        $this->reset_plugin_caches();
        $this->assertTrue(guacamole_is_oidc_available());
    }

    /**
     * Skip tests that need auth_oidc to be absent when the plugin is installed.
     */
    private function hide_oidc_plugin_if_present(): void {
        if (guacamole_is_oidc_available()) {
            $this->markTestSkipped('auth_oidc is installed on this site.');
        }
        $this->reset_plugin_caches();
        $this->assertFalse(guacamole_is_oidc_available());
    }

    /**
     * Remove a stub auth_oidc plugin created by this test.
     */
    private function remove_stub_oidc_plugin(): void {
        global $CFG;

        if (!$this->createdoidcplugin) {
            return;
        }

        $plugindir = $CFG->dirroot . '/auth/oidc';
        $versionfile = $plugindir . '/version.php';
        if (is_file($versionfile)) {
            unlink($versionfile);
        }
        if (is_dir($plugindir)) {
            rmdir($plugindir);
        }
        $this->createdoidcplugin = false;
        $this->reset_plugin_caches();
    }

    /**
     * Reset Moodle plugin caches after changing the auth_oidc directory.
     */
    private function reset_plugin_caches(): void {
        \core_component::reset();
        if (method_exists('\core_plugin_manager', 'reset_caches')) {
            \core_plugin_manager::reset_caches();
        }
    }
}
