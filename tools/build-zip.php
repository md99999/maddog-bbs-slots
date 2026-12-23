<?php
/**
 * Builds an installable plugin zip with nothing but PHP: no git, no zip command, no
 * dependencies. Handy on Windows, and on hosts where PHP is the only tool you have.
 *
 *   php tools/build-zip.php --key=C:\keys\mdbbs-release.key        a signed release zip, in ..
 *   php tools/build-zip.php --key=FILE /path/to/output.zip         the same, written there
 *   php tools/build-zip.php --unsigned [/path/to/output.zip]       a development build
 *
 * Every build adds checksums.json, the SHA-256 of each packed file, which Install health compares the
 * installed files with. A release also has checksums.json.sig, an Ed25519 signature made with the
 * secret key from tools/keygen.php, which tools/verify-install.php checks against the public key in
 * tools/release-signing-key.pub. Signing refuses files that are not committed, so that what is signed
 * is what is in git; --allow-dirty overrides that. The verifier rejects --unsigned builds: never
 * publish one.
 *
 * It packs the working tree, so uncommitted edits are included. That is the difference from
 * `git archive`, which packs the last commit; both produce the same single top-level folder,
 * maddog-bbs-slots, which is what Plugins -> Add New -> Upload Plugin expects.
 */
if (PHP_SAPI !== 'cli') {
    header('HTTP/1.1 403 Forbidden');
    exit("CLI only.\n");
}
if (!class_exists('ZipArchive')) {
    fwrite(STDERR, "PHP's zip extension is not enabled, so this script cannot build the archive.\n");
    exit(1);
}

/** Prints why the build stopped, and stops. */
function mdbbs_build_fail($message, $status = 1) {
    fwrite(STDERR, $message . "\n");
    exit($status);
}

$root = dirname(__DIR__);
$slug = 'maddog-bbs-slots';

/** Anything that is not part of the plugin: repository metadata, this script, build output. */
$skip_dirs  = ['.git', '.github', '.idea', '.vscode', 'node_modules', 'vendor', 'tools', 'tests', 'tmp-build'];
$skip_files = ['.gitignore', '.gitattributes', '.DS_Store', 'Thumbs.db', 'desktop.ini'];
// Signing keys (.key, .pem) are never packed, wherever someone may have left one.
$skip_exts  = ['key', 'pem', 'pub', 'zip', 'log', 'swp', 'bak', 'orig', 'rej'];
/** Repository documents and dev tooling that are not part of the plugin, by path from the plugin folder. */
$skip_paths = [
    'docs/SETUP-BBS-ON-WORDPRESS.md',
    // Made fresh below; a copy left in the working tree is never the right one.
    'checksums.json',
    'checksums.json.sig',
    'composer.json',
    'composer.lock',
    'phpcs.xml.dist',
    'phpcs-security.xml.dist',
    'phpunit.xml.dist',
    '.phpunit.result.cache',
    // Only for installs from a git clone, which carry files a release does not. WordPress.org's
    // Plugin Check refuses hidden files in a plugin, and a release has nothing for it to protect.
    '.htaccess',
];

$version = 'unknown';
$header = (string) file_get_contents($root . '/' . $slug . '.php');
if (preg_match('/^\s*\*?\s*Version:\s*(.+)$/mi', $header, $m)) $version = trim($m[1]);

$key_file = null;
$unsigned = false;
$allow_dirty = false;
$out = null;
foreach (array_slice($argv, 1) as $arg) {
    if (strpos($arg, '--key=') === 0) {
        $key_file = substr($arg, 6);
    } elseif ($arg === '--unsigned') {
        $unsigned = true;
    } elseif ($arg === '--allow-dirty') {
        $allow_dirty = true;
    } elseif ($arg !== '' && $arg[0] !== '-' && $out === null) {
        $out = $arg;
    } else {
        mdbbs_build_fail("Unknown or repeated argument: $arg", 2);
    }
}
if ($unsigned === ($key_file !== null)) {
    mdbbs_build_fail('Pass --key=FILE for a release (see tools/keygen.php), or --unsigned for a development build.', 2);
}
if ($out === null) $out = dirname($root) . '/' . $slug . '-' . $version . '.zip';

$secret_key = null;
if ($key_file !== null) {
    if (!function_exists('sodium_crypto_sign_detached')) mdbbs_build_fail("PHP's sodium extension is not enabled, so the release cannot be signed.");
    $key_real = realpath($key_file);
    if ($key_real === false || !is_file($key_real)) mdbbs_build_fail("Cannot read the signing key $key_file");
    $norm = function ($p) { return rtrim(str_replace('\\', '/', $p), '/') . '/'; };
    if (stripos($norm($key_real), $norm($root)) === 0) {
        mdbbs_build_fail('The signing key is inside the repository, where it could be committed or packed. Move it out.');
    }
    if (!$allow_dirty) {
        exec('git -C ' . escapeshellarg($root) . ' status --porcelain --untracked-files=all', $changes, $status);
        exec('git -C ' . escapeshellarg($root) . ' -c core.quotepath=off ls-files', $tracked, $status2);
        if ($status !== 0 || $status2 !== 0) mdbbs_build_fail('Could not ask git whether everything is committed. Use --allow-dirty to sign anyway.');
        if ($changes) mdbbs_build_fail("Not everything is committed, so this would sign something that is not in git:\n" . implode("\n", $changes));
    }
    $secret_key = base64_decode(trim((string) file_get_contents($key_real, false, null, 0, 1024)), true);
    if ($secret_key === false || strlen($secret_key) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        mdbbs_build_fail("$key_file does not hold a secret key made by tools/keygen.php");
    }
    // Signing with a key the verifier does not trust would only be discovered after installing.
    $public = base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret_key));
    $pub_file = $root . '/tools/release-signing-key.pub';
    if (!is_file($pub_file) || !hash_equals($public, trim((string) file_get_contents($pub_file)))) {
        sodium_memzero($secret_key);
        mdbbs_build_fail("tools/release-signing-key.pub must hold this key's public half, committed:\n$public");
    }
}

$files = new RecursiveIteratorIterator(
    new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        function ($file) use ($skip_dirs) {
            // A symlink could point anywhere (wp-config.php, say); its target never goes in the zip.
            if ($file->isLink()) {
                fwrite(STDERR, 'Skipped symlink: ' . $file->getPathname() . "\n");
                return false;
            }
            if (!$file->isDir()) return true;
            // Any git folder (.git, .github and the like) as well as the named ones.
            return !in_array($file->getFilename(), $skip_dirs, true) && stripos($file->getFilename(), '.git') !== 0;
        }
    ),
    RecursiveIteratorIterator::LEAVES_ONLY
);

$entries = [];
$hashes = [];
foreach ($files as $file) {
    if ($file->isDir()) continue;
    $name = $file->getFilename();
    if (in_array($name, $skip_files, true) || stripos($name, '.git') === 0) continue;
    if (in_array(strtolower($file->getExtension()), $skip_exts, true)) continue;
    // Zip entries always use forward slashes, whatever the platform's separator is.
    $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
    if (in_array($relative, $skip_paths, true)) continue;
    // Hash and pack the same bytes, so an edit during the build cannot come between the two.
    $contents = file_get_contents($file->getPathname());
    if ($contents === false) mdbbs_build_fail("Could not read $relative");
    $entries[$relative] = $contents;
    $hashes[$relative] = hash('sha256', $contents);
}

if ($secret_key !== null && !$allow_dirty) {
    // "git status" says nothing about ignored files, so check that each packed file is one git tracks.
    $untracked = array_diff(array_keys($entries), $tracked);
    if ($untracked) mdbbs_build_fail("These files are not in git, so they will not be signed:\n" . implode("\n", $untracked));
}
ksort($hashes, SORT_STRING);
$checksums = json_encode(['plugin' => $slug, 'version' => $version, 'files' => $hashes], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
if ($checksums === false) mdbbs_build_fail('Could not write the list of files: ' . json_last_error_msg());
$checksums .= "\n";
$entries['checksums.json'] = $checksums;
if ($secret_key !== null) {
    $entries['checksums.json.sig'] = base64_encode(sodium_crypto_sign_detached($checksums, $secret_key)) . "\n";
    sodium_memzero($secret_key);
}

// Nothing is written, and an earlier zip is left alone, until everything above has worked.
if (file_exists($out) && !unlink($out)) mdbbs_build_fail("Could not replace $out");
$zip = new ZipArchive();
if ($zip->open($out, ZipArchive::CREATE) !== true) mdbbs_build_fail("Could not create $out");
foreach ($entries as $relative => $contents) {
    if (!$zip->addFromString($slug . '/' . $relative, $contents)) mdbbs_build_fail("Could not add $relative");
}

if (!$zip->close()) {
    fwrite(STDERR, "Could not write $out\n");
    exit(1);
}

printf("%s\n%d files, %.1f KB, version %s, %s\n", $out, count($entries), filesize($out) / 1024, $version,
    $unsigned ? 'UNSIGNED (development only, the verifier will reject it)' : 'signed');
