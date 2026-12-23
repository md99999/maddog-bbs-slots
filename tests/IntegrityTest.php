<?php
if (!defined('ABSPATH')) exit;

/**
 * Tamper detection, end to end: a throwaway key, a release built and signed with it, unpacked, and
 * then altered in the ways an intruder (or an accident) would. Covers the wp-admin check
 * (MDBBS_Integrity), tools/build-zip.php's signing rules and tools/verify-install.php.
 */
class IntegrityTest extends MDBBS_Test_Case {
    private static $base;
    private static $src;
    private $dir;
    private $plugin;

    public static function setUpBeforeClass(): void {
        if (!class_exists('ZipArchive') || !function_exists('sodium_crypto_sign_keypair')) self::markTestSkipped('The zip and sodium extensions are needed.');
        self::$base = realpath(sys_get_temp_dir()) . '/mdbbs-integrity-' . bin2hex(random_bytes(6));
        mkdir(self::$base, 0700);
        // Built from a copy, so the throwaway public key never goes in the repository.
        self::must([MDBBS_TESTS_PLUGIN_DIR . 'tools/build-zip.php', '--unsigned', self::$base . '/plain.zip']);
        self::unzip(self::$base . '/plain.zip', self::$base . '/src');
        self::$src = self::$base . '/src/maddog-bbs-slots';
        mkdir(self::$src . '/tools');
        foreach (['build-zip.php', 'verify-install.php'] as $f) copy(MDBBS_TESTS_PLUGIN_DIR . 'tools/' . $f, self::$src . '/tools/' . $f);
        foreach (['good', 'other'] as $key) self::must([MDBBS_TESTS_PLUGIN_DIR . 'tools/keygen.php', self::$base . "/$key.key"]);
        copy(self::$base . '/good.key.pub', self::$src . '/tools/release-signing-key.pub');
        self::must([self::$src . '/tools/build-zip.php', '--allow-dirty', '--key=' . self::$base . '/good.key', self::$base . '/signed.zip']);
    }

    public static function tearDownAfterClass(): void {
        if (self::$base) self::remove(self::$base);
    }

    protected function setUp(): void {
        parent::setUp();
        $this->dir = self::$base . '/' . bin2hex(random_bytes(4));
        self::unzip(self::$base . '/signed.zip', $this->dir);
        $this->plugin = $this->dir . '/maddog-bbs-slots';
    }

    // ----- Helpers -----

    private static function remove($dir) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        rmdir($dir);
    }

    /** @return array [exit status, output] */
    private static function php(array $args) {
        $out = [];
        exec(implode(' ', array_map('escapeshellarg', array_merge([PHP_BINARY], $args))) . ' 2>&1', $out, $status);
        return [$status, implode("\n", $out)];
    }

    private static function must(array $args) {
        [$status, $out] = self::php($args);
        if ($status !== 0) throw new RuntimeException($out);
    }

    private static function unzip($file, $to) {
        $zip = new ZipArchive();
        if ($zip->open($file) !== true || !$zip->extractTo($to)) throw new RuntimeException("Could not unpack $file");
        $zip->close();
    }

    private function assert_verify($status, $contains, array $more = []) {
        [$got, $out] = self::php(array_merge([self::$src . '/tools/verify-install.php', $this->plugin], $more));
        $this->assertSame($status, $got, $out);
        foreach ((array) $contains as $text) $this->assertStringContainsString($text, $out);
        return $out;
    }

    // ----- Keys and builds -----

    public function test_every_file_in_the_zip_is_listed_and_no_other() {
        $list = json_decode(file_get_contents($this->plugin . '/checksums.json'), true);
        $this->assertSame(MDBBS_VERSION, $list['version']);
        $zip = new ZipArchive();
        $zip->open(self::$base . '/signed.zip');
        $seen = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $rel = substr($zip->getNameIndex($i), strlen('maddog-bbs-slots/'));
            if (strpos($rel, 'checksums.json') !== 0) $seen[$rel] = hash('sha256', $zip->getFromIndex($i));
        }
        $zip->close();
        ksort($seen, SORT_STRING);
        $this->assertSame($seen, $list['files']);
    }

    public function test_a_refused_build_leaves_the_earlier_zip_alone() {
        $build = self::$src . '/tools/build-zip.php';
        $out = $this->dir . '/x.zip';
        file_put_contents($out, 'earlier');
        $good = '--key=' . self::$base . '/good.key';
        $this->assertSame(2, self::php([$build, $out])[0], 'neither --key nor --unsigned');
        $this->assertSame(2, self::php([$build, $good, '--unsigned', $out])[0]);
        [$status, $text] = self::php([$build, '--allow-dirty', '--key=' . self::$base . '/other.key', $out]);
        $this->assertSame(1, $status);
        $this->assertStringContainsString('release-signing-key.pub must hold', $text);
        $this->assertSame(1, self::php([$build, $good, $out])[0], 'outside git, nothing vouches for the files');
        copy(self::$base . '/good.key', self::$src . '/stray.key');
        [$status, $text] = self::php([$build, '--allow-dirty', '--key=' . self::$src . '/stray.key', $out]);
        $this->assertSame(1, $status);
        $this->assertStringContainsString('inside the repository', $text);
        $this->assertSame('earlier', file_get_contents($out));
        // A key left in the folder is never packed.
        self::must([$build, '--unsigned', $out]);
        unlink(self::$src . '/stray.key');
        $zip = new ZipArchive();
        $zip->open($out);
        $this->assertFalse($zip->locateName('maddog-bbs-slots/stray.key'));
        $zip->close();
    }

    public function test_a_key_is_never_made_inside_the_repository_or_over_another() {
        $keygen = MDBBS_TESTS_PLUGIN_DIR . 'tools/keygen.php';
        $this->assertSame(2, self::php([$keygen, MDBBS_TESTS_PLUGIN_DIR . 'docs/x.key'])[0]);
        $this->assertFileDoesNotExist(MDBBS_TESTS_PLUGIN_DIR . 'docs/x.key');
        $before = file_get_contents(self::$base . '/good.key');
        $this->assertSame(2, self::php([$keygen, self::$base . '/good.key'])[0]);
        $this->assertSame($before, file_get_contents(self::$base . '/good.key'));
        $this->assertSame(0600, fileperms(self::$base . '/good.key') & 0777);
    }

    // ----- wp-admin -----

    public function test_admin_check_finds_each_kind_of_change() {
        $this->assertSame('ok', MDBBS_Integrity::check($this->plugin)['status']);
        file_put_contents($this->plugin . '/uninstall.php', '// x', FILE_APPEND);
        unlink($this->plugin . '/LICENSE');
        file_put_contents($this->plugin . '/assets/shell.php', '<?php');
        symlink('/etc/passwd', $this->plugin . '/link');
        $r = MDBBS_Integrity::check($this->plugin);
        $this->assertSame(['uninstall.php'], $r['changed']);
        $this->assertSame(['LICENSE'], $r['missing']);
        $this->assertSame(['assets/shell.php', 'link'], $r['unexpected']);
        $this->assertSame(['link'], MDBBS_Integrity::check($this->plugin, ['assets/'])['unexpected'], 'paths reported elsewhere are skipped');
        file_put_contents($this->plugin . '/checksums.json', '{"plugin":"maddog-bbs-slots","version":"1","files":{"a":[]}}');
        $this->assertSame('invalid', MDBBS_Integrity::check($this->plugin)['status']);
        unlink($this->plugin . '/checksums.json');
        $this->assertSame('missing', MDBBS_Integrity::check($this->plugin)['status']);
    }

    public function test_admin_notice_wording_and_level() {
        $issue = function (array $r, $clone = false) {
            return self::call_private('MDBBS_Health', 'integrity_issue', $r + ['status' => 'differs', 'version' => '1.0', 'changed' => [], 'missing' => [], 'unexpected' => [], 'truncated' => false], $clone);
        };
        $this->assertNull($issue(['status' => 'ok']));
        $this->assertNull($issue(['status' => 'missing'], true), 'a clone is already reported as one');
        $this->assertSame('warning', $issue(['status' => 'missing'])['level']);
        $this->assertSame('error', $issue(['status' => 'invalid'])['level']);
        $this->assertSame('error', $issue(['changed' => ['a.php']])['level']);
        $this->assertSame('warning', $issue(['unexpected' => ['error_log']])['level']);
        foreach (['x.php', 'x.phtml', 'a/.htaccess', '.user.ini'] as $f) $this->assertSame('error', $issue(['unexpected' => [$f]])['level'], $f);
        $this->assertStringNotContainsString('<img', $issue(['unexpected' => ['<img src=x onerror=alert(1)>']])['body']);
    }

    // ----- tools/verify-install.php -----

    public function test_verifier_passes_an_untouched_copy() {
        $this->assert_verify(0, 'match signed release ' . MDBBS_VERSION, ['--expect-version=' . MDBBS_VERSION]);
    }

    public function test_verifier_finds_each_kind_of_change() {
        file_put_contents($this->plugin . '/uninstall.php', '// x', FILE_APPEND);
        unlink($this->plugin . '/LICENSE');
        file_put_contents($this->plugin . "/assets/bad\x1b[2J.php", '<?php');
        symlink('/etc/passwd', $this->plugin . '/link');
        $out = $this->assert_verify(1, ['4 problem(s)', 'uninstall.php has been changed', 'LICENSE is missing',
            'assets/bad\x1b[2J.php is not part of the release', 'link is a link']);
        $this->assertStringNotContainsString("\x1b", $out);
    }

    public function test_rewriting_the_checksums_fools_wp_admin_but_not_the_verifier() {
        $file = $this->plugin . '/uninstall.php';
        $old = hash_file('sha256', $file);
        file_put_contents($file, '// x', FILE_APPEND);
        $list = $this->plugin . '/checksums.json';
        file_put_contents($list, str_replace($old, hash_file('sha256', $file), file_get_contents($list)));
        $this->assertSame('ok', MDBBS_Integrity::check($this->plugin)['status']);
        $this->assert_verify(1, 'does not match the release key');
    }

    public function test_verifier_refuses_an_older_release_a_missing_signature_and_a_foreign_key() {
        $this->assert_verify(1, 'expected 99.0.0', ['--expect-version=99.0.0']);
        $this->assert_verify(1, 'does not match the release key', ['--pubkey-file=' . self::$base . '/other.key.pub']);
        $this->assert_verify(2, 'cannot read the public key', ['--pubkey-file=' . self::$base . '/none.pub']);
        unlink($this->plugin . '/checksums.json.sig');
        $this->assert_verify(1, 'is missing');
    }
}
