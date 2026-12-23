<?php
if (!defined('ABSPATH')) exit;

/**
 * Plugin Check: hidden_files (.htaccess), missing_direct_file_access_protection (the two CLI
 * maintenance files), no_stable_tag, missing_readme_header_tested and no_license (no readme.txt).
 *
 * Builds the release zip with tools/build-zip.php, exactly as a release is built, and checks
 * what is in it.
 */
class PackagingTest extends MDBBS_Test_Case {
    private static $zip;
    private static $entries = [];

    public static function setUpBeforeClass(): void {
        if (!class_exists('ZipArchive')) self::markTestSkipped('PHP zip extension not available.');
        self::$zip = sys_get_temp_dir() . '/mdbbs-test-' . bin2hex(random_bytes(6)) . '.zip';
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(MDBBS_TESTS_PLUGIN_DIR . 'tools/build-zip.php') . ' --unsigned ' . escapeshellarg(self::$zip) . ' 2>&1';
        exec($cmd, $out, $status);
        if ($status !== 0) throw new RuntimeException("build-zip.php failed:\n" . implode("\n", $out));
        $zip = new ZipArchive();
        $zip->open(self::$zip);
        for ($i = 0; $i < $zip->numFiles; $i++) self::$entries[] = $zip->getNameIndex($i);
        $zip->close();
    }

    public static function tearDownAfterClass(): void {
        if (self::$zip && is_file(self::$zip)) unlink(self::$zip);
    }

    public function test_one_top_level_folder_with_the_main_file() {
        $this->assertContains('maddog-bbs-slots/maddog-bbs-slots.php', self::$entries);
        $this->assertContains('maddog-bbs-slots/readme.txt', self::$entries);
        $this->assertContains('maddog-bbs-slots/checksums.json', self::$entries);
        foreach (self::$entries as $e) $this->assertStringStartsWith('maddog-bbs-slots/', $e);
    }

    public function test_no_hidden_or_development_files_ship() {
        foreach (self::$entries as $e) {
            $rel = substr($e, strlen('maddog-bbs-slots/'));
            foreach (explode('/', $rel) as $part) {
                $this->assertStringStartsNotWith('.', $part, "hidden file or folder in the zip: $rel");
            }
            foreach (MDBBS_Health::DEV_FILES as $dev) {
                $this->assertFalse(substr($dev, -1) === '/' ? strpos($rel, $dev) === 0 : $rel === $dev, "development file in the zip: $rel");
            }
        }
    }

    /** Every PHP file that ships either exits unless WordPress (or uninstall) loaded it, or only declares a class. */
    public function test_every_php_file_refuses_direct_access() {
        $zip = new ZipArchive();
        $zip->open(self::$zip);
        foreach (self::$entries as $e) {
            if (substr($e, -4) !== '.php') continue;
            $src = $zip->getFromName($e);
            $code = preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $src);
            $guarded = preg_match("/^<\?php\s*(\/\/[^\n]*\s*)*if \(!defined\('(ABSPATH|WP_UNINSTALL_PLUGIN)'\)\)/", $code)
                || preg_match("/^<\?php\s*\/\/ Silence is golden[^\n]*\s*$/", $src)
                || preg_match('/^<\?php\s*class \w+ \{/', $code);
            $this->assertTrue((bool) $guarded, "$e has no direct-access guard");
        }
        $zip->close();
    }

    public function test_readme_matches_the_plugin_header() {
        $readme = file_get_contents(MDBBS_TESTS_PLUGIN_DIR . 'readme.txt');
        $main = file_get_contents(MDBBS_TESTS_PLUGIN_DIR . 'maddog-bbs-slots.php');
        $field = function ($text, $name) {
            return preg_match('/^\s*\*?\s*' . preg_quote($name, '/') . ':\s*(.+)$/mi', $text, $m) ? trim($m[1]) : null;
        };
        $version = $field($main, 'Version');
        $this->assertSame($version, $field($readme, 'Stable tag'), 'readme.txt Stable tag must equal the plugin Version');
        $this->assertSame($version, MDBBS_VERSION, 'MDBBS_VERSION must equal the plugin Version');
        $this->assertSame($field($main, 'Requires PHP'), $field($readme, 'Requires PHP'));
        $this->assertSame($field($main, 'Requires at least'), $field($readme, 'Requires at least'));
        $this->assertNotEmpty($field($readme, 'Tested up to'));
        $this->assertSame('GPLv2 or later', $field($readme, 'License'));
        $this->assertMatchesRegularExpression('/^= ' . preg_quote($version, '/') . ' =$/m', $readme, 'readme.txt changelog has the current version');
        $short = trim(explode("\n", trim(explode('== Description ==', explode("\n\n", $readme, 2)[1])[0]))[0]);
        $this->assertLessThanOrEqual(150, strlen($short), 'short description over 150 characters');
    }

    /**
     * The Update URI header stays: the plugin is not on WordPress.org, and the header stops
     * WordPress from offering a WordPress.org plugin that happens to use the same folder name as
     * an "update". CI tells Plugin Check to expect it (plugin_updater_detected).
     */
    public function test_update_uri_points_at_the_project() {
        $main = file_get_contents(MDBBS_TESTS_PLUGIN_DIR . 'maddog-bbs-slots.php');
        $this->assertMatchesRegularExpression('#^Update URI: https://github\.com/md99999/maddog-bbs-slots$#m', $main);
        $ci = file_get_contents(MDBBS_TESTS_PLUGIN_DIR . '.github/workflows/ci.yml');
        $this->assertStringContainsString('plugin_updater_detected', $ci);
    }
}
