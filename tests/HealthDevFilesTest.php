<?php
if (!defined('ABSPATH')) exit;

/**
 * The install health check for development files: the GitHub Actions workflow and the other
 * build and test files must never be installed with the plugin, and it says so when they are.
 */
class HealthDevFilesTest extends MDBBS_Test_Case {
    private $dir;

    protected function setUp(): void {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/mdbbs-health-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
        file_put_contents($this->dir . '/maddog-bbs-slots.php', '<?php');
    }

    protected function tearDown(): void {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        rmdir($this->dir);
        parent::tearDown();
    }

    private function make($path) {
        $full = $this->dir . '/' . $path;
        if (substr($path, -1) === '/') { mkdir($full, 0700, true); return; }
        if (!is_dir(dirname($full))) mkdir(dirname($full), 0700, true);
        file_put_contents($full, 'x');
    }

    public function test_a_release_install_has_no_development_files() {
        $this->assertSame([], MDBBS_Health::dev_files($this->dir));
    }

    public function test_the_github_workflow_is_listed_by_name() {
        $this->make('.github/workflows/ci.yml');
        $this->make('.github/workflows/release.yaml');
        $found = MDBBS_Health::dev_files($this->dir);
        $this->assertContains('.github/workflows/ci.yml', $found);
        $this->assertContains('.github/workflows/release.yaml', $found);
    }

    public function test_every_development_file_is_listed() {
        foreach (MDBBS_Health::DEV_FILES as $path) $this->make($path);
        $this->assertSame(MDBBS_Health::DEV_FILES, MDBBS_Health::dev_files($this->dir));
    }

    /** The repository's own development files are exactly the ones the health check knows about. */
    public function test_the_check_covers_everything_the_zip_leaves_out() {
        $repo = rtrim(MDBBS_TESTS_PLUGIN_DIR, '/');
        foreach (['composer.json', 'composer.lock', 'phpcs.xml.dist', 'phpcs-security.xml.dist', 'phpunit.xml.dist', 'tests/', 'tools/'] as $path) {
            $this->assertContains($path, MDBBS_Health::DEV_FILES, "$path is in the repository but the health check would not report it");
        }
        $this->assertContains('.github/workflows/ci.yml', MDBBS_Health::dev_files($repo), 'the repository\'s own workflow is detected');
    }

    /** The notice itself, for this plugin's folder: an error for dependency folders, the workflow named. */
    public function test_notice_wording_and_level() {
        $this->assertNull(self::call_private('MDBBS_Health', 'dev_issue', []));
        $issue = self::call_private('MDBBS_Health', 'dev_issue', ['.github/workflows/ci.yml', 'composer.json']);
        $this->assertSame('warning', $issue['level']);
        $this->assertStringContainsString('GitHub workflow', $issue['title']);
        $this->assertStringContainsString('<code>.github/workflows/ci.yml</code>', $issue['body']);
        $issue = self::call_private('MDBBS_Health', 'dev_issue', ['vendor/']);
        $this->assertSame('error', $issue['level']);
        $this->assertStringContainsString('third-party code', $issue['body']);
        // File names are escaped in the notice.
        $issue = self::call_private('MDBBS_Health', 'dev_issue', ['.github/workflows/<img src=x onerror=alert(1)>.yml']);
        $this->assertStringNotContainsString('<img', $issue['body']);
    }
}
