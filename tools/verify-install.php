<?php
/**
 * Checks an installed copy of the plugin against the signed checksums of the release it claims
 * to be, without loading WordPress or any file from that copy.
 *
 *   php tools/verify-install.php C:\mirror\maddog-bbs-slots
 *   php tools/verify-install.php /path/to/wp-content/plugins/maddog-bbs-slots --expect-version=1.9.0
 *
 * Options:
 *   --pubkey-file=FILE    the release public key; defaults to release-signing-key.pub beside this script
 *   --expect-version=X    fail unless the copy is exactly version X (stops a swap to an older, signed release)
 *   --quiet               print nothing when everything matches
 *
 * Exit codes: 0 every file matches; 1 tampered, unsigned or unexpected content; 2 could not check.
 *
 * Where to run it matters more than what it does. Anyone who can change the plugin's files on the
 * server can change a checker on the same server, under the same account, as well. On a single-
 * account host such as cPanel, run this on another machine against a fresh copy of the plugin folder
 * downloaded over SFTP, with this script and the public key from your own copy of the repository.
 * The checksums file and signature come from the copy being checked; the signature is what makes
 * them trustworthy, because they cannot be re-signed without the secret key, which never leaves
 * your computer.
 */
if (PHP_SAPI !== 'cli') {
    header('HTTP/1.1 403 Forbidden');
    exit("CLI only.\n");
}

const MDBBS_VERIFY_SLUG = 'maddog-bbs-slots';
const MDBBS_VERIFY_MANIFEST = 'checksums.json';
const MDBBS_VERIFY_SIGNATURE = 'checksums.json.sig';
const MDBBS_VERIFY_MAX_MANIFEST_BYTES = 1048576;
const MDBBS_VERIFY_MAX_FILES = 5000;

/** File names in the copy are chosen by whoever put them there: keep control characters off the terminal. */
function mdbbs_verify_clean($text) {
    return preg_replace_callback('/[^\x20-\x7e]/', function ($m) { return sprintf('\x%02x', ord($m[0])); }, $text);
}

/** Usage or environment problems: the copy was not checked at all. */
function mdbbs_verify_fail_setup($message) {
    fwrite(STDERR, "verify-install: $message\n");
    exit(2);
}

$plugin_dir = null;
$pubkey_file = __DIR__ . DIRECTORY_SEPARATOR . 'release-signing-key.pub';
$expect_version = null;
$quiet = false;
foreach (array_slice($argv, 1) as $arg) {
    if (strpos($arg, '--pubkey-file=') === 0) {
        $pubkey_file = substr($arg, 14);
    } elseif (strpos($arg, '--expect-version=') === 0) {
        $expect_version = substr($arg, 17);
        if (!preg_match('/^\d+(\.\d+){1,3}$/', $expect_version)) mdbbs_verify_fail_setup("--expect-version must look like 1.9.0");
    } elseif ($arg === '--quiet') {
        $quiet = true;
    } elseif ($arg !== '' && $arg[0] !== '-' && $plugin_dir === null) {
        $plugin_dir = $arg;
    } else {
        mdbbs_verify_fail_setup("unknown or repeated argument: $arg");
    }
}
if ($plugin_dir === null) mdbbs_verify_fail_setup('usage: php verify-install.php PLUGIN_DIR [--pubkey-file=FILE] [--expect-version=X] [--quiet]');
if (!function_exists('sodium_crypto_sign_verify_detached')) mdbbs_verify_fail_setup("PHP's sodium extension is not enabled, so signatures cannot be checked.");

// The public key is the trust anchor, so it must come from your side, never from the copy.
$pub_raw = is_file($pubkey_file) ? file_get_contents($pubkey_file, false, null, 0, 1024) : false;
if ($pub_raw === false) mdbbs_verify_fail_setup("cannot read the public key $pubkey_file (make one with tools/keygen.php and commit the .pub)");
$public_key = base64_decode(trim($pub_raw), true);
if ($public_key === false || strlen($public_key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) mdbbs_verify_fail_setup("$pubkey_file does not hold an Ed25519 public key");

$root = realpath($plugin_dir);
if ($root === false || !is_dir($root)) mdbbs_verify_fail_setup("$plugin_dir is not a folder");

$problems = [];

// 1. The checksums file must be signed by the release key.
$manifest_path = $root . DIRECTORY_SEPARATOR . MDBBS_VERIFY_MANIFEST;
$signature_path = $root . DIRECTORY_SEPARATOR . MDBBS_VERIFY_SIGNATURE;
foreach ([$manifest_path, $signature_path] as $path) {
    if (!is_file($path) || is_link($path)) {
        fwrite(STDERR, "TAMPERED OR UNSIGNED: " . basename($path) . " is missing, so this copy cannot be checked.\n");
        exit(1);
    }
}
if (filesize($manifest_path) > MDBBS_VERIFY_MAX_MANIFEST_BYTES) {
    fwrite(STDERR, "TAMPERED: " . MDBBS_VERIFY_MANIFEST . " is far larger than any release's.\n");
    exit(1);
}
$manifest_raw = file_get_contents($manifest_path);
$signature = base64_decode(trim((string) file_get_contents($signature_path, false, null, 0, 1024)), true);
if ($manifest_raw === false || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
    || !sodium_crypto_sign_verify_detached($signature, $manifest_raw, $public_key)) {
    fwrite(STDERR, "TAMPERED: the signature on " . MDBBS_VERIFY_MANIFEST . " does not match the release key.\n");
    exit(1);
}

// 2. Signed, so its content is ours; still parse it strictly rather than trusting its shape.
try {
    $manifest = json_decode($manifest_raw, true, 8, JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    mdbbs_verify_fail_setup('the signed checksums file is not valid JSON: ' . $e->getMessage());
}
if (!is_array($manifest) || ($manifest['plugin'] ?? null) !== MDBBS_VERIFY_SLUG
    || !is_string($manifest['version'] ?? null) || !is_array($manifest['files'] ?? null)
    || count($manifest['files']) === 0 || count($manifest['files']) > MDBBS_VERIFY_MAX_FILES) {
    mdbbs_verify_fail_setup('the signed checksums file is not in the expected format');
}
$version = $manifest['version'];
if ($expect_version !== null && $version !== $expect_version) {
    $problems[] = "version is $version, expected $expect_version (an older or different signed release)";
}

$expected = [];
foreach ($manifest['files'] as $rel => $hash) {
    // Plain relative paths only: no traversal, no absolute paths, no drive letters, no backslashes.
    if (!is_string($rel) || !preg_match('#^[A-Za-z0-9_.\-]+(/[A-Za-z0-9_.\-]+)*$#', $rel)
        || preg_match('#(^|/)\.\.?(/|$)#', $rel) || !is_string($hash) || !preg_match('/^[0-9a-f]{64}$/', $hash)) {
        mdbbs_verify_fail_setup('the signed checksums file lists an invalid entry');
    }
    $expected[$rel] = $hash;
}

// 3. Walk the copy without following links, and compare every file with the list.
$seen = [];
$walk = function ($dir, $prefix, $depth) use (&$walk, &$seen, &$problems, $expected) {
    if ($depth > 12) { $problems[] = "{$prefix} nests deeper than any release"; return; }
    $entries = @scandir($dir);
    if ($entries === false) { $problems[] = "cannot read folder " . ($prefix === '' ? '.' : $prefix); return; }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $path = $dir . DIRECTORY_SEPARATOR . $entry;
        $rel = $prefix . $entry;
        // A link or a Windows junction resolves somewhere else; is_link() misses junctions, so
        // also compare the resolved path. Never follow one, and treat it as tampering.
        if (is_link($path) || realpath($path) !== $path) { $problems[] = "$rel is a link"; continue; }
        if (is_dir($path)) { $walk($path, $rel . '/', $depth + 1); continue; }
        if ($rel === MDBBS_VERIFY_MANIFEST || $rel === MDBBS_VERIFY_SIGNATURE) continue;
        if (!isset($expected[$rel])) { $problems[] = "$rel is not part of the release"; continue; }
        $seen[$rel] = true;
        if (!is_file($path)) { $problems[] = "$rel is no longer an ordinary file"; continue; }
        $actual = hash_file('sha256', $path);
        if ($actual === false) { $problems[] = "$rel cannot be read"; continue; }
        if (!hash_equals($expected[$rel], $actual)) $problems[] = "$rel has been changed";
    }
};
$walk($root, '', 0);
foreach (array_keys($expected) as $rel) {
    if (!isset($seen[$rel]) && !in_array("$rel is a link", $problems, true)) $problems[] = "$rel is missing";
}

if ($problems) {
    sort($problems);
    fwrite(STDERR, "TAMPERED: " . count($problems) . " problem(s) in $root against signed release $version:\n");
    foreach ($problems as $p) fwrite(STDERR, "  - " . mdbbs_verify_clean($p) . "\n");
    exit(1);
}
if (!$quiet) printf("OK: all %d files match signed release %s.\n", count($expected), $version);
exit(0);
