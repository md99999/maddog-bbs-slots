<?php
/**
 * Checks an installed copy of Maddog BBS Slots against its signed file list, and raises the alarm
 * about any file changed, missing or added. Runs from its own cron job. One file, no dependencies.
 *
 * Copy this file and the public key to a folder OUTSIDE the web root that the web server's user
 * cannot write to. It never loads WordPress or any code from the plugin, so altered plugin code
 * cannot influence it.
 *
 *   php integrity-check.php --plugin=/path/to/wp-content/plugins/maddog-bbs-slots
 *       --public-key=/path/to/mdbbs-signing.key.pub --state-dir=/path/to/state [options]
 *
 *   --email=ADDRESS     email alerts here, with PHP's mail(). Without it, alerts are printed, and
 *                       cron emails them if MAILTO is set.
 *   --from=ADDRESS      the From address for those emails
 *   --test-email        send one test message to --email, and stop
 *   --ignore=PATH       do not report this extra file (exact path from the plugin folder; may be
 *                       repeated). Never applies to a file that is part of the release.
 *   --settle=SECONDS    before alerting, wait this long and look again, so an update in progress is
 *                       not reported (default 30, 0 to 300)
 *   --trust-installed   run once by hand after deliberately going back to an older signed release
 *   --verbose           always say what was found (the default at a terminal)
 *
 * The first run keeps a trusted copy of the signed list in --state-dir. Later runs compare with
 * that copy. A newer list in the plugin folder replaces it only if the signature is good, so normal
 * updates need nothing from you, and an old vulnerable release put back by someone else is reported.
 *
 * The same alert is repeated once a day, not on every run.
 * Exit status: 0 all files match, 1 they do not, 2 the check could not be made.
 *
 * See docs/INTEGRITY.md for setup, and for what this does not catch.
 */
if (PHP_SAPI !== 'cli') {
    header('HTTP/1.1 403 Forbidden');
    exit("CLI only.\n");
}

/** The check could not be made: exit status 2. */
class MDBBS_Check_Error extends RuntimeException {}

class MDBBS_Integrity_Check {
    const SLUG = 'maddog-bbs-slots';
    const LIST_FILE = 'integrity.json';
    const SIGNATURE_FILE = 'integrity.json.sig';
    const MAX_BYTES = 1048576;
    const MAX_ENTRIES = 20000;
    const MAX_SHOWN = 50;
    const REPEAT_AFTER = 86400;

    private $opt = ['plugin' => '', 'public-key' => '', 'state-dir' => '', 'email' => '', 'from' => '', 'settle' => 30,
        'ignore' => [], 'test-email' => false, 'trust-installed' => false, 'verbose' => false];
    private $public = '';
    private $state = '';
    private $lock = null;

    public function run(array $argv) {
        try {
            $this->options(array_slice($argv, 1));
            if ($this->opt['test-email']) return $this->test_email();
            $this->prepare();
            [$problems, $notes] = $this->look($this->opt['trust-installed']);
            if ($problems && $this->opt['settle'] > 0) {
                sleep($this->opt['settle']);
                // Notes from the first look still matter: it may be the one that saw the update.
                [$problems, $more] = $this->look(false);
                $notes = array_merge($notes, $more);
            }
            $this->report($problems, $notes);
            $this->write('last-run.json', ['time' => gmdate('Y-m-d\TH:i:s\Z'), 'match' => !$problems]);
            return $problems ? 1 : 0;
        } catch (MDBBS_Check_Error $e) {
            $message = 'The integrity check could not be made: ' . $e->getMessage();
            // With no usable state folder there is nowhere to remember this, so it is sent every time.
            if ($this->state === '' || $this->due('error:' . $message)) {
                if ($this->alert('integrity check FAILED TO RUN', $message . "\n\nUntil this is fixed, nothing is watching the plugin's files.") && $this->state !== '') {
                    $this->remember('error:' . $message);
                }
            }
            fwrite(STDERR, $message . "\n");
            return 2;
        }
    }

    // ----- Options and preconditions -----

    private function options(array $args) {
        $bad = null;
        foreach ($args as $arg) {
            if ($arg === '--help') {
                echo "See the comment at the top of this file, or docs/INTEGRITY.md.\n";
                exit(0);
            }
            if (!preg_match('/\A--([a-z-]+)(?:=(.*))?\z/s', $arg, $m) || !array_key_exists($m[1], $this->opt)) {
                $bad = $bad ?? 'unknown option ' . self::clean($arg);
                continue;
            }
            $flag = is_bool($this->opt[$m[1]]);
            if ($flag === isset($m[2]) || (!$flag && $m[2] === '')) {
                $bad = $bad ?? "--$m[1] " . ($flag ? 'takes no value' : 'needs a value');
                continue;
            }
            if ($flag) $this->opt[$m[1]] = true;
            elseif ($m[1] === 'ignore') $this->opt['ignore'][] = $m[2];
            else $this->opt[$m[1]] = $m[2];
        }
        // The addresses first, so that every later complaint can be emailed.
        foreach (['email', 'from'] as $name) {
            if ($this->opt[$name] !== '' && !filter_var($this->opt[$name], FILTER_VALIDATE_EMAIL)) {
                $this->opt[$name] = '';
                $bad = $bad ?? "--$name is not an email address";
            }
        }
        if ($bad !== null) throw new MDBBS_Check_Error($bad);
        if ($this->opt['test-email']) {
            if ($this->opt['email'] === '') throw new MDBBS_Check_Error('--test-email needs --email');
            return;
        }
        if (!preg_match('/\A\d{1,3}\z/', (string) $this->opt['settle']) || (int) $this->opt['settle'] > 300) {
            throw new MDBBS_Check_Error('--settle must be 0 to 300 seconds');
        }
        $this->opt['settle'] = (int) $this->opt['settle'];
        foreach (['plugin', 'public-key', 'state-dir'] as $name) {
            if ($this->opt[$name] === '') throw new MDBBS_Check_Error("--$name is required");
        }
    }

    private function prepare() {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw new MDBBS_Check_Error("this PHP has no sodium extension, so signatures cannot be verified");
        }
        // The plugin folder itself may be missing (that is a finding), but not the folder it goes in.
        $plugins = realpath(dirname($this->opt['plugin']));
        if ($plugins === false) throw new MDBBS_Check_Error('there is no such folder: ' . self::clean(dirname($this->opt['plugin'])));
        $plugin = $plugins . DIRECTORY_SEPARATOR . basename($this->opt['plugin']);
        $this->opt['plugin'] = $plugin;

        $state = realpath($this->opt['state-dir']);
        if ($state === false || !is_dir($state) || !is_writable($state)) {
            throw new MDBBS_Check_Error('--state-dir must be an existing folder that this user can write to');
        }
        $key = realpath($this->opt['public-key']);
        if ($key === false || !is_file($key) || !is_readable($key)) throw new MDBBS_Check_Error('the public key cannot be read');

        // Whatever the web server can replace proves nothing.
        $zones = [$plugin, realpath($plugin)];
        $site = dirname($plugins, 2);
        if (is_file($site . '/wp-load.php')) $zones[] = $site;
        foreach (['this script' => realpath(__FILE__), 'the public key' => $key, 'the state folder' => $state] as $what => $path) {
            foreach (array_filter($zones) as $zone) {
                if ($path === $zone || strpos($path, rtrim($zone, '/\\') . DIRECTORY_SEPARATOR) === 0) {
                    throw new MDBBS_Check_Error("$what is inside the website ($path); move it outside the web root");
                }
            }
            if (DIRECTORY_SEPARATOR === '/' && (fileperms($path) & 0002)) {
                throw new MDBBS_Check_Error("$what can be written to by any user ($path); run chmod o-w on it");
            }
        }

        $public = base64_decode(trim((string) file_get_contents($key, false, null, 0, 200)), true);
        if ($public === false || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) throw new MDBBS_Check_Error('the public key file does not hold a public key');
        $this->public = $public;

        $this->lock = @fopen($state . '/lock', 'c');
        if (!$this->lock) throw new MDBBS_Check_Error('the lock file in --state-dir cannot be opened');
        if (!flock($this->lock, LOCK_EX | LOCK_NB)) throw new MDBBS_Check_Error('another check is still running');
        $this->state = $state;
        if (DIRECTORY_SEPARATOR === '/' && is_dir($plugin) && fileowner(__FILE__) === fileowner($plugin)) {
            $this->say("Note: this script and the plugin have the same owner. If PHP on the website runs as that user too, a\n"
                . "break-in there could alter this script as well. See docs/INTEGRITY.md.");
        }
    }

    // ----- The check -----

    /** @return array [problems: kind => list of paths, notes: list of strings] */
    private function look($trust_installed) {
        $root = $this->opt['plugin'];
        clearstatcache();
        $notes = [];
        $trusted = $trust_installed ? null : $this->trusted();
        if (!is_dir($root)) return [['The plugin folder is missing' => [$root]], $notes];

        $shipped = $this->shipped($root, $why);
        if ($shipped && (!$trusted || self::is_newer($shipped['list'], $trusted['list']))) {
            $this->write('trusted.json', ['manifest' => $shipped['manifest'], 'signature' => $shipped['signature']]);
            $notes[] = 'Now checking against the signed list for version ' . self::clean($shipped['list']['version'])
                . ' (built ' . self::clean($shipped['list']['created']) . ')'
                . ($trusted ? ', replacing version ' . self::clean($trusted['list']['version']) . '. If you did not update the plugin, find out who did.' : '.');
            $trusted = $shipped;
        }
        if (!$trusted) return [["There is no usable signed file list ($why)" => [self::LIST_FILE]], $notes];

        $problems = [];
        if (!$shipped) {
            $problems["The installed file list or its signature is not valid ($why)"] = [self::LIST_FILE];
        } elseif ($shipped['manifest'] !== $trusted['manifest']) {
            $problems['A different signed release is installed: version ' . self::clean($shipped['list']['version'])
                . ', not ' . self::clean($trusted['list']['version'])
                . '. If you went back to it on purpose, run this once with --trust-installed'] = [self::LIST_FILE];
        }
        return [$problems + $this->compare($root, $trusted['list']['files']), $notes];
    }

    private function compare($root, array $files) {
        $found = [];
        $complete = $this->walk($root, '', $found);
        $out = ['Changed' => [], 'Missing' => [], 'Not part of the release' => [], 'Cannot be read' => []];
        // Only paths found by walking the folder are opened, never a path taken from a list.
        foreach ($found as $path => $type) {
            $path = (string) $path;
            if ($path === self::LIST_FILE || $path === self::SIGNATURE_FILE) continue;
            if ($type === 'unreadable') {
                $out['Cannot be read'][] = $path;
            } elseif (!isset($files[$path])) {
                if (!in_array($path, $this->opt['ignore'], true)) $out['Not part of the release'][] = $path . ($type === 'file' ? '' : " ($type)");
            } elseif ($type !== 'file') {
                $out['Changed'][] = "$path (now a $type)";
            } else {
                $hash = @hash_file('sha256', $root . '/' . $path);
                if ($hash === false) $out['Cannot be read'][] = $path;
                elseif (!hash_equals($files[$path], $hash)) $out['Changed'][] = $path;
            }
        }
        if ($complete) $out['Missing'] = array_map('strval', array_keys(array_diff_key($files, $found)));
        else $out['Far more files than a release has, so not all were checked'] = [$root];
        foreach ($out as &$paths) sort($paths, SORT_STRING);
        unset($paths);
        return array_filter($out);
    }

    /** Fills $found with path => 'file', 'symlink', 'special file' or 'unreadable'. False if it hit MAX_ENTRIES. */
    private function walk($root, $rel, array &$found) {
        $entries = @scandir($root . '/' . $rel);
        if ($entries === false) {
            $found[$rel === '' ? '.' : $rel] = 'unreadable';
            return true;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            if (count($found) >= self::MAX_ENTRIES) return false;
            $path = $rel . $entry;
            $full = $root . '/' . $path;
            if (is_link($full)) $found[$path] = 'symlink';
            elseif (is_dir($full)) {
                if (!$this->walk($root, $path . '/', $found)) return false;
            } else $found[$path] = is_file($full) ? 'file' : 'special file';
        }
        return true;
    }

    // ----- Signed lists -----

    /** The list in the plugin folder if its signature is good, or null, with the reason in $why. */
    private function shipped($root, &$why) {
        $raw = [];
        foreach ([self::LIST_FILE, self::SIGNATURE_FILE] as $name) {
            $file = $root . '/' . $name;
            if (is_link($file) || !is_file($file)) {
                $why = "$name is missing";
                return null;
            }
            $contents = filesize($file) <= self::MAX_BYTES ? @file_get_contents($file, false, null, 0, self::MAX_BYTES + 1) : false;
            if ($contents === false) {
                $why = "$name cannot be read or is too big";
                return null;
            }
            $raw[] = $contents;
        }
        return $this->verify($raw[0], trim($raw[1]), $why);
    }

    /** The copy kept in the state folder, or null before the first run. Its signature is checked every time. */
    private function trusted() {
        $data = $this->read('trusted.json');
        if ($data === null) return null;
        $ok = is_string($data['manifest'] ?? null) && is_string($data['signature'] ?? null)
            ? $this->verify($data['manifest'], $data['signature'], $why) : null;
        if (!$ok) {
            throw new MDBBS_Check_Error('the trusted copy of the list in --state-dir does not match the public key. Someone may have altered it.'
                . ' If you have changed your signing key, run this once with --trust-installed');
        }
        return $ok;
    }

    private function verify($manifest, $signature, &$why) {
        $sig = base64_decode($signature, true);
        if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES || !sodium_crypto_sign_verify_detached($sig, $manifest, $this->public)) {
            $why = 'the signature was not made by your key';
            return null;
        }
        $list = json_decode($manifest, true, 8);
        $ok = is_array($list) && ($list['format'] ?? null) === 1 && ($list['plugin'] ?? null) === self::SLUG
            && is_string($list['version'] ?? null) && preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', (string) ($list['created'] ?? ''))
            && is_array($list['files'] ?? null) && $list['files'];
        foreach ($ok ? $list['files'] : [] as $hash) {
            if (!is_string($hash) || !preg_match('/\A[0-9a-f]{64}\z/', $hash)) $ok = false;
        }
        if (!$ok) {
            $why = 'it is signed, but is not a file list this script understands';
            return null;
        }
        return ['list' => $list, 'manifest' => $manifest, 'signature' => $signature];
    }

    /** A higher version, or a later build of the same one. */
    private static function is_newer(array $a, array $b) {
        $order = version_compare($a['version'], $b['version']);
        return $order > 0 || ($order === 0 && strcmp($a['created'], $b['created']) > 0);
    }

    // ----- Reporting -----

    private function report(array $problems, array $notes) {
        $text = '';
        foreach ($problems as $title => $paths) {
            $text .= "$title:\n";
            foreach (array_slice($paths, 0, self::MAX_SHOWN) as $path) $text .= '  ' . self::clean($path) . "\n";
            if (count($paths) > self::MAX_SHOWN) $text .= '  and ' . (count($paths) - self::MAX_SHOWN) . " more\n";
        }
        $news = $notes ? implode("\n", $notes) . "\n\n" : '';
        $where = 'Checked: ' . self::clean($this->opt['plugin']) . "\n";
        if ($problems) {
            $body = "The plugin's files do not match its signed release.\n\n$text\n$news$where\n"
                . "If this was not you, treat it as a possible break-in: keep a copy of the folder to examine, reinstall\n"
                . "from a release zip you have checked, and look over the rest of the site.\n";
            $this->say($body);
            if (!$news && !$this->due($text)) return;
            if ($this->alert('files do NOT match the release', $body)) $this->remember($text);
            return;
        }
        $this->say("All files match the signed release.\n$news$where");
        $last = $this->read('last-alert.json');
        if ($last || $notes) {
            $sent = $this->alert($last ? 'files match the release again' : 'integrity check: new signed list',
                "All files match the signed release.\n\n$news$where");
            if ($sent && $last && !@unlink($this->state . '/last-alert.json')) throw new MDBBS_Check_Error('last-alert.json in --state-dir cannot be deleted');
        }
    }

    /** Whether this alert is new, or was last sent a day or more ago. */
    private function due($text) {
        $last = $this->read('last-alert.json');
        $age = time() - (int) ($last['time'] ?? 0);
        return ($last['hash'] ?? '') !== hash('sha256', $text) || $age < 0 || $age >= self::REPEAT_AFTER - 300;
    }

    private function remember($text) {
        try {
            $this->write('last-alert.json', ['hash' => hash('sha256', $text), 'time' => time()]);
        } catch (MDBBS_Check_Error $e) {
            // The alert has gone out; the worst that follows is that it goes out again next time.
            fwrite(STDERR, $e->getMessage() . "\n");
        }
    }

    /** Emails the alert, or prints it for cron to email. If the email is refused, it is printed too. */
    private function alert($subject, $body) {
        if ($this->opt['email'] !== '') {
            $headers = ['Content-Type' => 'text/plain; charset=UTF-8'];
            if ($this->opt['from'] !== '') $headers['From'] = $this->opt['from'];
            $subject = '[' . self::clean((string) php_uname('n')) . '] Maddog BBS Slots: ' . $subject;
            if (@mail($this->opt['email'], $subject, $body, $headers)) return true;
            fwrite(STDERR, "The alert could not be emailed: PHP's mail() refused it.\n");
        }
        if (!$this->talkative()) echo $body . "\n";
        return $this->opt['email'] === '';
    }

    private function test_email() {
        $sent = $this->alert('test message', "This is a test from integrity-check.php. If you can read it in your inbox, alerts will reach you.\n");
        if ($sent) echo "Handed to the mail system. Check that it arrives, and look in the spam folder too.\n";
        return $sent ? 0 : 2;
    }

    private function talkative() { return $this->opt['verbose'] || stream_isatty(STDOUT); }

    private function say($text) { if ($this->talkative()) echo rtrim($text) . "\n"; }

    /** File names are chosen by whoever put the file there: no control characters or lookalikes reach an email or terminal. */
    private static function clean($s) {
        return preg_replace_callback('/[^\x20-\x7e]/', function ($m) { return sprintf('\x%02x', ord($m[0])); }, substr((string) $s, 0, 1000));
    }

    // ----- State -----

    private function read($name) {
        $file = $this->state . '/' . $name;
        if (!file_exists($file)) return null;
        $data = json_decode((string) @file_get_contents($file), true, 8);
        return is_array($data) ? $data : [];
    }

    private function write($name, array $data) {
        $file = $this->state . '/' . $name;
        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $json = json_encode($data);
        if ($json === false || @file_put_contents($tmp, $json) !== strlen($json) || !@rename($tmp, $file)) {
            @unlink($tmp);
            throw new MDBBS_Check_Error("$name cannot be written in --state-dir");
        }
    }
}

exit((new MDBBS_Integrity_Check())->run($argv));
