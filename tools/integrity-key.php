<?php
/**
 * Makes the key that signs releases. Run it once, on your own computer, not on the web server.
 *
 *   php tools/integrity-key.php /path/outside/the/repository/mdbbs-signing.key
 *
 * Writes two files: the private key (encrypted with a passphrase you choose), and the public key
 * beside it with .pub added. Keep the private key and its passphrase to yourself, with a backup.
 * The .pub file goes on the server, next to tools/integrity-check.php. See docs/INTEGRITY.md.
 */
if (PHP_SAPI !== 'cli') {
    header('HTTP/1.1 403 Forbidden');
    exit("CLI only.\n");
}
require __DIR__ . '/integrity-lib.php';

/** Writes a file that must not exist yet, with $mode set before anything is in it. */
function mdbbs_write_new($path, $contents, $mode) {
    $old = umask(0777 & ~$mode);
    $handle = @fopen($path, 'x');
    umask($old);
    if (!$handle) throw new RuntimeException("Could not create $path");
    $ok = fwrite($handle, $contents) === strlen($contents);
    if (!fclose($handle) || !$ok) {
        unlink($path);
        throw new RuntimeException("Could not write $path");
    }
}

try {
    if ($argc !== 2 || $argv[1] === '' || $argv[1][0] === '-') {
        fwrite(STDERR, "Usage: php tools/integrity-key.php /path/outside/the/repository/mdbbs-signing.key\n");
        exit(2);
    }
    $path = $argv[1];
    MDBBS_Release_Signing::require_sodium();
    if (MDBBS_Release_Signing::in_repository($path, dirname(__DIR__))) {
        throw new RuntimeException('Refusing to put a private key inside a git repository. Choose a folder outside it.');
    }
    foreach ([$path, $path . '.pub'] as $file) {
        if (file_exists($file) || is_link($file)) throw new RuntimeException("$file already exists; it will not be overwritten.");
    }
    [$key, $public] = MDBBS_Release_Signing::generate(MDBBS_Release_Signing::passphrase(true));
    mdbbs_write_new($path, $key, 0600);
    try {
        mdbbs_write_new($path . '.pub', base64_encode($public) . "\n", 0644);
    } catch (RuntimeException $e) {
        unlink($path);
        throw $e;
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
printf("Private key: %s  (keep it off the server, and back it up)\nPublic key:  %s.pub  (this one goes on the server)\nFingerprint: %s\n",
    $path, $path, MDBBS_Release_Signing::fingerprint($public));
