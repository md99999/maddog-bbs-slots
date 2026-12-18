<?php
if (!defined('ABSPATH')) exit;

/**
 * Plugin Check: missing_direct_file_access_protection and file_system_operations_fwrite on
 * maintenance/bootstrap.php and daily_maintenance.php.
 *
 * bootstrap.php now only declares MDBBS_CLI_Bootstrap, and daily_maintenance.php does all its
 * work inside if (!defined('ABSPATH')) { ... } after refusing anything but the CLI.
 */
class CliMaintenanceTest extends MDBBS_Test_Case {
    private $root;

    protected function setUp(): void {
        parent::setUp();
        putenv('MDBBS_WP_PATH');
        putenv('WPBBS_WP_PATH');
        $this->root = sys_get_temp_dir() . '/mdbbs-cli-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/wp-includes', 0700, true);
        mkdir($this->root . '/wp-content/plugins/maddog-bbs-slots/maintenance', 0700, true);
        foreach (['wp-load.php', 'wp-settings.php', 'wp-includes/version.php'] as $f) file_put_contents($this->root . '/' . $f, '<?php');
    }

    protected function tearDown(): void {
        exec('rm -rf ' . escapeshellarg($this->root));
        putenv('MDBBS_WP_PATH');
        parent::tearDown();
    }

    public function test_explicit_path() {
        $this->assertSame(realpath($this->root), MDBBS_CLI_Bootstrap::find(['x', '--wp-path=' . $this->root], '/nowhere/x.php', '/'));
        putenv('MDBBS_WP_PATH=' . $this->root);
        $this->assertSame(realpath($this->root), MDBBS_CLI_Bootstrap::find(['x'], '/nowhere/x.php', '/'));
    }

    public function test_explicit_path_that_is_not_wordpress_is_refused() {
        unlink($this->root . '/wp-settings.php');
        $this->expectException(RuntimeException::class);
        MDBBS_CLI_Bootstrap::find(['x', '--wp-path=' . $this->root], '/nowhere/x.php', '/');
    }

    public function test_walks_up_from_the_script_path_as_typed() {
        $script = $this->root . '/wp-content/plugins/maddog-bbs-slots/maintenance/daily_maintenance.php';
        $this->assertSame($this->root, MDBBS_CLI_Bootstrap::find(['x'], $script, '/'));
        $this->assertSame($this->root, MDBBS_CLI_Bootstrap::find(['x'], 'maintenance/daily_maintenance.php', $this->root . '/wp-content/plugins/maddog-bbs-slots'));
        $this->assertSame('', MDBBS_CLI_Bootstrap::find(['x'], '/nowhere/at/all.php', '/'));
    }

    /** Run as a separate CLI process: without --wp-path to a real site it reports and exits 1, printing nothing to stdout. */
    public function test_script_fails_closed() {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(MDBBS_TESTS_PLUGIN_DIR . 'maintenance/daily_maintenance.php')
            . ' --wp-path=' . escapeshellarg($this->root . '/missing') . ' 2>&1';
        exec($cmd, $out, $status);
        $this->assertSame(1, $status);
        $this->assertStringContainsString('No WordPress install found', implode("\n", $out));
    }

    /** Requested over the web, neither file does anything: bootstrap.php declares a class, the script exits. */
    public function test_files_have_no_top_level_side_effects() {
        $boot = file_get_contents(MDBBS_TESTS_PLUGIN_DIR . 'maintenance/bootstrap.php');
        $code = preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $boot);
        $this->assertMatchesRegularExpression('/^<\?php\s*class MDBBS_CLI_Bootstrap \{.*\}\s*$/s', $code);
        $script = file_get_contents(MDBBS_TESTS_PLUGIN_DIR . 'maintenance/daily_maintenance.php');
        $code = preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $script);
        $this->assertMatchesRegularExpression("/^<\?php\s*if \(!defined\('ABSPATH'\)\) \{\s*if \(PHP_SAPI !== 'cli'\) exit/s", $code);
    }
}
