<?php
if (!defined('ABSPATH')) exit;

/**
 * Tamper detection, end to end: a throwaway key, a release built and signed with it, unpacked into
 * a pretend site, and then altered in the ways an intruder (or an accident) would. Covers the
 * wp-admin check (MDBBS_Integrity) and the cron checker (tools/integrity-check.php).
 */
class IntegrityTest extends MDBBS_Test_Case {
    const PASS = 'throwaway test passphrase';
    private static $base;
    private static $zips = [];
    private $dir;
    private $plugin;

    public static function setUpBeforeClass(): void {
        if (!class_exists('ZipArchive') || !function_exists('sodium_crypto_pwhash')) self::markTestSkipped('The zip and sodium extensions are needed.');
        self::$base = realpath(sys_get_temp_dir()) . '/mdbbs-integrity-' . bin2hex(random_bytes(6));
        mkdir(self::$base, 0700);
        // Built from a copy, so versions can be changed without touching the repository.
        $src = self::$base . '/src';
        self::unzip_build(MDBBS_TESTS_PLUGIN_DIR, [], self::$base . '/plain.zip', $src);
        $src .= '/maddog-bbs-slots';
        mkdir($src . '/tools');
        foreach (['build-zip.php', 'integrity-lib.php', 'integrity-check.php', 'integrity-key.php'] as $f) copy(MDBBS_TESTS_PLUGIN_DIR . 'tools/' . $f, $src . '/tools/' . $f);
        foreach (['good', 'other'] as $key) {
            [$status, $out] = self::php([MDBBS_TESTS_PLUGIN_DIR . 'tools/integrity-key.php', self::$base . "/$key.key"]);
            if ($status !== 0) throw new RuntimeException($out);
        }
        $main = file_get_contents($src . '/maddog-bbs-slots.php');
        foreach (['1.0.0' => 'good', '2.0.0' => 'good', '3.0.0' => 'other'] as $version => $key) {
            file_put_contents($src . '/maddog-bbs-slots.php', preg_replace('/^Version: .+$/m', "Version: $version", $main));
            self::$zips[$version] = self::$base . "/$version.zip";
            [$status, $out] = self::php([$src . '/tools/build-zip.php', '--allow-dirty', '--sign-key=' . self::$base . "/$key.key", self::$zips[$version]]);
            if ($status !== 0) throw new RuntimeException($out);
        }
    }

    public static function tearDownAfterClass(): void {
        if (self::$base) self::remove(self::$base);
    }

    protected function setUp(): void {
        parent::setUp();
        $this->dir = self::$base . '/' . bin2hex(random_bytes(4));
        $this->plugin = $this->dir . '/site/wp-content/plugins/maddog-bbs-slots';
        mkdir(dirname($this->plugin), 0700, true);
        file_put_contents($this->dir . '/site/wp-load.php', '<?php');
        mkdir($this->dir . '/safe/state', 0700, true);
        copy(MDBBS_TESTS_PLUGIN_DIR . 'tools/integrity-check.php', $this->dir . '/safe/check.php');
        copy(self::$base . '/good.key.pub', $this->dir . '/safe/key.pub');
        // Stands in for the mail system: appends each message to a file.
        file_put_contents($this->dir . '/safe/sendmail', "#!/bin/sh\ncat >> " . escapeshellarg($this->dir . '/safe/mail') . "\n");
        chmod($this->dir . '/safe/sendmail', 0700);
        $this->install('1.0.0');
    }

    // ----- Helpers -----

    private static function remove($dir) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        rmdir($dir);
    }

    private static function php(array $args, $pass = self::PASS) {
        $env = getenv();
        $env['MDBBS_SIGN_PASSPHRASE'] = $pass;
        $p = proc_open(array_merge([PHP_BINARY], $args), [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $env);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return [proc_close($p), $out];
    }

    private static function unzip_build($root, array $args, $zip, $to) {
        [$status, $out] = self::php(array_merge([$root . '/tools/build-zip.php'], $args, [$zip]));
        if ($status !== 0) throw new RuntimeException($out);
        self::unzip($zip, $to);
    }

    private static function unzip($file, $to) {
        $zip = new ZipArchive();
        if ($zip->open($file) !== true || !$zip->extractTo($to)) throw new RuntimeException("Could not unpack $file");
        $zip->close();
    }

    private function install($version) {
        if (is_dir($this->plugin)) self::remove($this->plugin);
        self::unzip(self::$zips[$version], dirname($this->plugin));
    }

    private function run_check(array $more = [], $email = false) {
        $args = ['-d', 'sendmail_path=' . $this->dir . '/safe/sendmail', $this->dir . '/safe/check.php', '--plugin=' . $this->plugin,
            '--public-key=' . $this->dir . '/safe/key.pub', '--state-dir=' . $this->dir . '/safe/state', '--settle=0'];
        if ($email) $args[] = '--email=admin@example.test';
        return self::php(array_merge($args, $more));
    }

    private function mails() {
        $f = $this->dir . '/safe/mail';
        return is_file($f) ? substr_count(file_get_contents($f), 'Subject:') : 0;
    }

    private function assert_check($status, $contains, array $more = []) {
        [$got, $out] = $this->run_check(array_merge(['--verbose'], $more));
        $this->assertSame($status, $got, $out);
        foreach ((array) $contains as $text) $this->assertStringContainsString($text, $out);
        return $out;
    }

    // ----- The build -----

    public function test_every_file_in_the_zip_is_listed_and_no_other() {
        $list = json_decode(file_get_contents($this->plugin . '/integrity.json'), true);
        $this->assertSame('1.0.0', $list['version']);
        $zip = new ZipArchive();
        $zip->open(self::$zips['1.0.0']);
        $seen = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $rel = substr($zip->getNameIndex($i), strlen('maddog-bbs-slots/'));
            if (strpos($rel, 'integrity.json') === 0) continue;
            $seen[$rel] = hash('sha256', $zip->getFromIndex($i));
        }
        $zip->close();
        ksort($seen, SORT_STRING);
        $this->assertSame($seen, $list['files']);
    }

    public function test_a_failed_signing_leaves_no_zip_and_no_key_ships() {
        $out = $this->dir . '/x.zip';
        $build = self::$base . '/src/maddog-bbs-slots/tools/build-zip.php';
        file_put_contents($out, 'earlier');
        [$status, $text] = self::php([$build, '--allow-dirty', '--sign-key=' . self::$base . '/good.key', $out], 'not the passphrase');
        $this->assertSame(1, $status);
        $this->assertStringContainsString('Wrong passphrase', $text);
        $this->assertSame('earlier', file_get_contents($out));
        // Outside git nothing can vouch for the files, so --allow-dirty is needed.
        $this->assertSame(1, self::php([$build, '--sign-key=' . self::$base . '/good.key', $out])[0]);
        $this->assertSame(2, self::php([$build, '--sign-kye=x', $out])[0]);
        // The key file holds no usable key without the passphrase, and only its owner can read it.
        $this->assertSame(0600, fileperms(self::$base . '/good.key') & 0777);
        // A key left in the plugin folder is not packed, and is refused for signing.
        $stray = self::$base . '/src/maddog-bbs-slots/stray.key';
        copy(self::$base . '/good.key', $stray);
        [$status] = self::php([$build, $out]);
        $this->assertSame(0, $status);
        $zip = new ZipArchive();
        $zip->open($out);
        $this->assertFalse($zip->locateName('maddog-bbs-slots/stray.key'));
        $zip->close();
        [$status, $text] = self::php([$build, '--allow-dirty', "--sign-key=$stray", $out]);
        unlink($stray);
        $this->assertSame(1, $status);
        $this->assertStringContainsString('inside a git repository', $text);
    }

    public function test_a_key_is_never_made_inside_the_repository_or_over_another() {
        [$status, $out] = self::php([MDBBS_TESTS_PLUGIN_DIR . 'tools/integrity-key.php', MDBBS_TESTS_PLUGIN_DIR . 'docs/x.key']);
        $this->assertSame(1, $status, $out);
        $this->assertFileDoesNotExist(MDBBS_TESTS_PLUGIN_DIR . 'docs/x.key');
        $before = file_get_contents(self::$base . '/good.key');
        $this->assertSame(1, self::php([MDBBS_TESTS_PLUGIN_DIR . 'tools/integrity-key.php', self::$base . '/good.key'])[0]);
        $this->assertSame($before, file_get_contents(self::$base . '/good.key'));
        $this->assertSame(1, self::php([MDBBS_TESTS_PLUGIN_DIR . 'tools/integrity-key.php', $this->dir . '/short.key'], 'short')[0]);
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
        file_put_contents($this->plugin . '/integrity.json', '{"format":1,"plugin":"maddog-bbs-slots","version":"1","files":{"a":[]}}');
        $this->assertSame('invalid', MDBBS_Integrity::check($this->plugin)['status']);
        unlink($this->plugin . '/integrity.json');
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

    // ----- The cron checker -----

    public function test_checker_is_silent_when_all_is_well() {
        $this->assert_check(0, ['All files match', 'version 1.0.0']);
        [$status, $out] = $this->run_check();
        $this->assertSame([0, ''], [$status, $out]);
    }

    public function test_checker_finds_each_kind_of_change() {
        $this->assert_check(0, []);
        file_put_contents($this->plugin . '/includes/class-mdbbs-core.php', '// x', FILE_APPEND);
        unlink($this->plugin . '/includes/class-mdbbs-integrity.php');
        file_put_contents($this->plugin . "/bad\n\x1b[2Jname.php", '<?php');
        symlink('/etc/passwd', $this->plugin . '/link');
        unlink($this->plugin . '/LICENSE');
        posix_mkfifo($this->plugin . '/LICENSE', 0600); // Must not hang the check.
        file_put_contents($this->plugin . '/error_log', 'x');
        $out = $this->assert_check(1, ["Changed:\n  LICENSE (now a special file)\n  includes/class-mdbbs-core.php", "Missing:\n  includes/class-mdbbs-integrity.php",
            'bad\x0a\x1b[2Jname.php', 'link (symlink)'], ['--ignore=error_log', '--ignore=includes/class-mdbbs-core.php']);
        $this->assertStringNotContainsString('error_log', $out);
        $this->assertStringNotContainsString("\x1b", $out);
        self::remove($this->plugin);
        $this->assert_check(1, 'folder is missing');
    }

    public function test_rewriting_the_list_does_not_hide_a_change() {
        $this->assert_check(0, []);
        $file = $this->plugin . '/uninstall.php';
        $old = hash_file('sha256', $file);
        file_put_contents($file, '// x', FILE_APPEND);
        $list = $this->plugin . '/integrity.json';
        file_put_contents($list, str_replace($old, hash_file('sha256', $file), file_get_contents($list)));
        $this->assertSame('ok', MDBBS_Integrity::check($this->plugin)['status'], 'the check inside the plugin is fooled by this');
        $this->assert_check(1, ['signature was not made by your key', "Changed:\n  uninstall.php"]);
        // Nor on a first run, when there is no trusted copy yet.
        unlink($this->dir . '/safe/state/trusted.json');
        $this->assert_check(1, 'no usable signed file list');
    }

    public function test_updates_are_followed_but_old_and_foreign_releases_are_not() {
        $this->assert_check(0, []);
        $this->install('2.0.0');
        $this->assert_check(0, ['version 2.0.0', 'replacing version 1.0.0']);
        $this->install('1.0.0');
        $this->assert_check(1, 'A different signed release is installed: version 1.0.0, not 2.0.0');
        $this->assert_check(0, 'version 1.0.0', ['--trust-installed']);
        $this->assert_check(0, []);
        $this->install('3.0.0');
        $this->assert_check(1, 'signature was not made by your key');
        $this->assert_check(1, 'signature was not made by your key', ['--trust-installed']);
    }

    public function test_an_altered_trusted_copy_is_reported() {
        $this->assert_check(0, []);
        $f = $this->dir . '/safe/state/trusted.json';
        file_put_contents($f, str_replace('1.0.0', '9.0.0', file_get_contents($f)));
        $this->assert_check(2, 'does not match the public key');
        file_put_contents($f, 'nonsense');
        $this->assert_check(2, 'does not match the public key');
    }

    public function test_alerts_are_emailed_once_a_day_and_when_fixed() {
        $this->assertSame([0, ''], $this->run_check([], true));
        $this->assertSame(1, $this->mails(), 'says which list it now trusts');
        $this->run_check([], true);
        $this->assertSame(1, $this->mails());
        $file = $this->plugin . '/uninstall.php';
        $good = file_get_contents($file);
        file_put_contents($file, 'x');
        $this->assertSame([1, ''], $this->run_check([], true));
        $this->assertSame([1, ''], $this->run_check([], true));
        $this->assertSame(2, $this->mails(), 'not repeated on the next run');
        $state = $this->dir . '/safe/state/last-alert.json';
        $last = json_decode(file_get_contents($state), true);
        file_put_contents($state, json_encode(['time' => $last['time'] - 86400] + $last));
        $this->run_check([], true);
        $this->assertSame(3, $this->mails(), 'repeated after a day');
        file_put_contents($this->plugin . '/new.php', 'x');
        $this->run_check([], true);
        $this->assertSame(4, $this->mails(), 'a new finding is sent at once');
        file_put_contents($file, $good);
        unlink($this->plugin . '/new.php');
        $this->run_check([], true);
        $this->run_check([], true);
        $this->assertSame(5, $this->mails(), 'one message when it is fixed');
        // A refused email is printed for cron, and tried again next time.
        file_put_contents($file, 'x');
        file_put_contents($this->dir . '/safe/sendmail', "#!/bin/sh\nexit 1\n");
        for ($i = 0; $i < 2; $i++) {
            [$status, $out] = $this->run_check([], true);
            $this->assertSame(1, $status);
            $this->assertStringContainsString('could not be emailed', $out);
            $this->assertStringContainsString('uninstall.php', $out);
        }
    }

    public function test_checker_refuses_an_unsafe_or_mistyped_setup() {
        $this->assert_check(2, 'unknown option --ignroe', ['--ignroe=x']);
        $this->assert_check(2, 'not an email address', ["--email=a@example.test\nBcc: b@example.test"]);
        $this->assert_check(2, '--settle must be', ['--settle=9999']);
        copy(self::$base . '/good.key.pub', $this->dir . '/site/key.pub');
        $this->assert_check(2, 'the public key is inside the website', ['--public-key=' . $this->dir . '/site/key.pub']);
        mkdir($this->dir . '/site/state');
        $this->assert_check(2, 'the state folder is inside the website', ['--state-dir=' . $this->dir . '/site/state']);
        chmod($this->dir . '/safe/key.pub', 0666);
        $this->assert_check(2, 'can be written to by any user');
    }

    public function test_a_file_that_disappears_during_an_update_is_not_reported() {
        $this->assert_check(0, []);
        $file = $this->plugin . '/uninstall.php';
        rename($file, $this->dir . '/held');
        $p = proc_open(['sh', '-c', 'sleep 1; mv "$1" "$2"', 'sh', $this->dir . '/held', $file], [], $pipes);
        $this->assert_check(0, 'All files match', ['--settle=3']);
        proc_close($p);
    }
}
