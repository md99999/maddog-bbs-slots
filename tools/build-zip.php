<?php
/**
 * Builds an installable plugin zip with nothing but PHP: no git, no zip command, no
 * dependencies. Handy on Windows, and on hosts where PHP is the only tool you have.
 *
 *   php tools/build-zip.php                        writes ../maddog-bbs-slots-<version>.zip
 *   php tools/build-zip.php /path/to/output.zip    writes that file instead
 *   php tools/build-zip.php --sign-key=/path/to/mdbbs-signing.key [/path/to/output.zip]
 *                                                  a release: also signs the file list
 *
 * Every zip gets integrity.json, the SHA-256 of each file in it, which Install health compares the
 * installed files with. With --sign-key it also gets integrity.json.sig, which tools/integrity-check.php
 * verifies on the server. Signing refuses uncommitted changes, so that what is signed is what is in
 * git; --allow-dirty overrides that for a test build. See docs/INTEGRITY.md.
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

require __DIR__ . '/integrity-lib.php';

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
    'docs/INTEGRITY.md',
    // Made fresh below; a copy left in the working tree is never the right one.
    'integrity.json',
    'integrity.json.sig',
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

$sign_key = null;
$allow_dirty = false;
$out = '';
foreach (array_slice($argv, 1) as $arg) {
    if (strpos($arg, '--sign-key=') === 0 && strlen($arg) > 11) {
        $sign_key = substr($arg, 11);
    } elseif ($arg === '--allow-dirty') {
        $allow_dirty = true;
    } elseif ($arg !== '' && $arg[0] !== '-' && $out === '') {
        $out = $arg;
    } elseif ($arg !== '') {
        mdbbs_build_fail("Unknown argument: $arg\nUsage: php tools/build-zip.php [--sign-key=FILE [--allow-dirty]] [output.zip]", 2);
    }
}
if ($out === '') $out = dirname($root) . '/' . $slug . '-' . $version . '.zip';

// Everything that can refuse to sign does so before any file is read.
$secret = null;
if ($sign_key !== null) {
    try {
        MDBBS_Release_Signing::require_sodium();
        if (!is_file($sign_key)) throw new RuntimeException("There is no signing key at $sign_key");
        if (MDBBS_Release_Signing::in_repository($sign_key, $root)) {
            throw new RuntimeException('The signing key is inside a git repository. Move it out, and if it was ever committed, make a new one.');
        }
        if (!$allow_dirty) {
            $git = [];
            exec('git -C ' . escapeshellarg($root) . ' status --porcelain --untracked-files=all', $git, $status);
            if ($status !== 0) throw new RuntimeException('Could not ask git whether everything is committed. Use --allow-dirty to sign anyway.');
            if ($git) throw new RuntimeException("There are uncommitted changes, so this would sign something that is not in git:\n" . implode("\n", $git));
        }
        $secret = MDBBS_Release_Signing::open_key($sign_key, MDBBS_Release_Signing::passphrase());
    } catch (Throwable $e) {
        mdbbs_build_fail($e->getMessage());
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

$public = null;
try {
    if ($secret !== null && !$allow_dirty) {
        // "git status" says nothing about ignored files, so check that each file is one git tracks.
        $tracked = [];
        exec('git -C ' . escapeshellarg($root) . ' -c core.quotepath=off ls-files', $tracked, $status);
        $untracked = array_diff(array_keys($entries), $tracked);
        if ($status !== 0 || $untracked) throw new RuntimeException("These files are not in git, so they will not be signed:\n" . implode("\n", $untracked));
    }
    $manifest = MDBBS_Release_Signing::manifest($slug, $version, $hashes);
    $entries['integrity.json'] = $manifest;
    if ($secret !== null) {
        $public = sodium_crypto_sign_publickey_from_secretkey($secret);
        $signature = sodium_crypto_sign_detached($manifest, $secret);
        sodium_memzero($secret);
        if (!sodium_crypto_sign_verify_detached($signature, $manifest, $public)) throw new RuntimeException('The signature did not verify.');
        $entries['integrity.json.sig'] = base64_encode($signature) . "\n";
    }
} catch (Throwable $e) {
    mdbbs_build_fail($e->getMessage());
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

printf("%s\n%d files, %.1f KB, version %s\n", $out, count($entries), filesize($out) / 1024, $version);
echo $public !== null
    ? 'Signed. Key fingerprint: ' . MDBBS_Release_Signing::fingerprint($public) . "\n"
    : "NOT SIGNED: fine for testing. For a release, add --sign-key=/path/to/mdbbs-signing.key\n";
