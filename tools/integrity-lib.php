<?php
/**
 * Release signing: makes and opens the signing key, and writes and signs the file list.
 * Used by tools/integrity-key.php and tools/build-zip.php. Development only; never shipped.
 *
 * The signature is Ed25519 over the exact bytes of integrity.json. The private key is stored
 * encrypted (Argon2id and XSalsa20-Poly1305) under a passphrase, and must never be kept in the
 * repository or on the web server.
 */
if (PHP_SAPI !== 'cli') exit("CLI only.\n");

class MDBBS_Release_Signing {
    const KEY_TYPE = 'mdbbs-signing-key';
    const PASSPHRASE_ENV = 'MDBBS_SIGN_PASSPHRASE';
    const MIN_PASSPHRASE = 12;

    public static function require_sodium() {
        if (!function_exists('sodium_crypto_sign_detached') || !function_exists('sodium_crypto_pwhash')) {
            throw new RuntimeException("PHP's sodium extension is not enabled, so nothing can be signed. (On Windows, add: -d extension_dir=\"<php folder>\\ext\" -d extension=sodium)");
        }
    }

    /** Writes integrity.json's contents for $files (relative path => sha256). */
    public static function manifest($slug, $version, array $files) {
        if (!$files) throw new RuntimeException('There are no files to list.');
        ksort($files, SORT_STRING);
        $data = ['format' => 1, 'plugin' => $slug, 'version' => $version, 'created' => gmdate('Y-m-d\TH:i:s\Z'), 'files' => $files];
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /** A short name for a public key, for comparing two by eye. */
    public static function fingerprint($public) {
        return implode(' ', str_split(substr(hash('sha256', $public), 0, 32), 4));
    }

    /** @return array [encrypted key file contents, public key (raw)] */
    public static function generate($passphrase) {
        self::require_sodium();
        if (strlen($passphrase) < self::MIN_PASSPHRASE) throw new RuntimeException('The passphrase must be at least ' . self::MIN_PASSPHRASE . ' characters.');
        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $wrap = self::wrapping_key($passphrase, $salt);
        $json = json_encode([
            'type' => self::KEY_TYPE, 'v' => 1, 'public' => base64_encode($public),
            'salt' => base64_encode($salt), 'nonce' => base64_encode($nonce),
            'box' => base64_encode(sodium_crypto_secretbox($secret, $nonce, $wrap)),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        sodium_memzero($secret);
        sodium_memzero($pair);
        sodium_memzero($wrap);
        return [$json, $public];
    }

    /** Decrypts a key file. @return string the raw secret key; the caller wipes it */
    public static function open_key($path, $passphrase) {
        self::require_sodium();
        $data = self::read_key_file($path);
        $wrap = self::wrapping_key($passphrase, $data['salt']);
        $secret = sodium_crypto_secretbox_open($data['box'], $data['nonce'], $wrap);
        sodium_memzero($wrap);
        if ($secret === false) throw new RuntimeException('Wrong passphrase, or the key file is damaged.');
        if (strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) throw new RuntimeException('The key file does not hold a signing key.');
        return $secret;
    }

    private static function read_key_file($path) {
        $raw = is_file($path) && is_readable($path) && filesize($path) < 10000 ? file_get_contents($path) : false;
        if ($raw === false) throw new RuntimeException("Could not read the signing key at $path");
        $data = json_decode($raw, true, 4);
        if (!is_array($data) || ($data['type'] ?? null) !== self::KEY_TYPE || ($data['v'] ?? null) !== 1) {
            throw new RuntimeException("$path is not a signing key made by tools/integrity-key.php");
        }
        $out = [];
        foreach (['salt' => SODIUM_CRYPTO_PWHASH_SALTBYTES, 'nonce' => SODIUM_CRYPTO_SECRETBOX_NONCEBYTES,
            'box' => SODIUM_CRYPTO_SIGN_SECRETKEYBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES] as $field => $length) {
            $value = is_string($data[$field] ?? null) ? base64_decode($data[$field], true) : false;
            if ($value === false || strlen($value) !== $length) throw new RuntimeException("The signing key at $path is damaged.");
            $out[$field] = $value;
        }
        return $out;
    }

    private static function wrapping_key($passphrase, $salt) {
        return sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $passphrase, $salt,
            SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    }

    /** Whether $path (which need not exist yet) is inside $dir, or inside any git working tree. */
    public static function in_repository($path, $dir) {
        $parent = realpath(dirname($path));
        if ($parent === false) throw new RuntimeException('That folder does not exist: ' . dirname($path));
        $dir = realpath($dir);
        for ($walk = $parent; ; $walk = dirname($walk)) {
            if ($walk === $dir || file_exists($walk . DIRECTORY_SEPARATOR . '.git')) return true;
            if ($walk === dirname($walk)) return false;
        }
    }

    /** The passphrase from the environment, or typed at the terminal (hidden where the terminal allows). */
    public static function passphrase($confirm = false) {
        $env = getenv(self::PASSPHRASE_ENV);
        if ($env !== false && $env !== '') return $env;
        if (!stream_isatty(STDIN)) throw new RuntimeException('No terminal to ask for the passphrase on. Set ' . self::PASSPHRASE_ENV . ' instead.');
        $first = self::ask('Signing key passphrase: ');
        if ($confirm && !hash_equals($first, self::ask('Type it again: '))) throw new RuntimeException('The two passphrases are different.');
        return $first;
    }

    private static function ask($prompt) {
        $hide = DIRECTORY_SEPARATOR === '/';
        $saved = $hide ? trim((string) shell_exec('stty -g 2>/dev/null')) : '';
        if ($saved === '') fwrite(STDERR, "(This terminal will show what you type.)\n");
        fwrite(STDERR, $prompt);
        if ($saved !== '') shell_exec('stty -echo');
        try {
            $line = fgets(STDIN);
        } finally {
            if ($saved !== '') {
                shell_exec('stty ' . escapeshellarg($saved));
                fwrite(STDERR, "\n");
            }
        }
        if ($line === false) throw new RuntimeException('No passphrase was given.');
        return rtrim($line, "\r\n");
    }
}
