<?php
/**
 * Makes the Ed25519 key pair that signs each release's checksums.json.
 *
 *   php tools/keygen.php C:\keys\mdbbs-release.key
 *
 * Writes the secret key to that path and the public key next to it as <path>.pub, and prints the
 * public key. Keep the secret key on your own computer, outside this repository and outside any
 * folder that is synced, shared or uploaded: whoever holds it can sign a tampered release that the
 * verifier will accept. Commit only the public key, as tools/release-signing-key.pub.
 *
 * Refuses to overwrite an existing key, and refuses to write inside the repository, so the secret
 * cannot end up in a commit or a release zip by accident.
 */
if (PHP_SAPI !== 'cli') {
    header('HTTP/1.1 403 Forbidden');
    exit("CLI only.\n");
}
if (!function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "PHP's sodium extension is not enabled, so no key can be made.\n");
    exit(2);
}
if ($argc !== 2 || $argv[1] === '' || $argv[1][0] === '-') {
    fwrite(STDERR, "Usage: php tools/keygen.php /path/outside/the/repository/mdbbs-release.key\n");
    exit(2);
}

$secret_path = $argv[1];
$public_path = $secret_path . '.pub';
$dir = realpath(dirname($secret_path));
if ($dir === false || !is_dir($dir)) {
    fwrite(STDERR, "The folder for $secret_path does not exist.\n");
    exit(2);
}
$repo = realpath(dirname(__DIR__));
$inside = function ($path, $root) {
    $path = rtrim(str_replace('\\', '/', $path), '/') . '/';
    $root = rtrim(str_replace('\\', '/', $root), '/') . '/';
    // Windows paths are case-insensitive, so compare them that way there.
    return DIRECTORY_SEPARATOR === '\\' ? stripos($path, $root) === 0 : strpos($path, $root) === 0;
};
if ($repo !== false && $inside($dir, $repo)) {
    fwrite(STDERR, "Refusing to write a secret key inside the repository ($repo). Choose a folder outside it.\n");
    exit(2);
}
foreach ([$secret_path, $public_path] as $path) {
    if (file_exists($path) || is_link($path)) {
        fwrite(STDERR, "$path already exists. Refusing to overwrite a key; move it away first.\n");
        exit(2);
    }
}

$pair = sodium_crypto_sign_keypair();
$secret = base64_encode(sodium_crypto_sign_secretkey($pair));
$public = base64_encode(sodium_crypto_sign_publickey($pair));
sodium_memzero($pair);

// Owner-only from the moment the file exists: umask covers POSIX, and 'x' fails if something
// raced us to the name (a planted symlink included) rather than writing through it.
$old_umask = umask(0077);
$fh = @fopen($secret_path, 'x');
if ($fh === false || fwrite($fh, $secret . "\n") === false || !fclose($fh)) {
    umask($old_umask);
    fwrite(STDERR, "Could not write $secret_path\n");
    exit(1);
}
@chmod($secret_path, 0600);
umask($old_umask);
sodium_memzero($secret);

if (file_put_contents($public_path, $public . "\n", LOCK_EX) === false) {
    fwrite(STDERR, "Could not write $public_path\n");
    exit(1);
}

echo "Secret key: $secret_path (keep it private and backed up offline)\n";
echo "Public key: $public_path\n";
echo "Public key (copy into tools/release-signing-key.pub and commit it):\n$public\n";
if (DIRECTORY_SEPARATOR === '\\') {
    echo "\nOn Windows, also restrict the secret key to your account:\n";
    echo '  icacls "' . $secret_path . '" /inheritance:r /grant:r "' . (getenv('USERNAME') ?: 'YOUR-WINDOWS-USER') . ':F"' . "\n";
}
