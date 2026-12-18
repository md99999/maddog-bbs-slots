<?php
/**
 * Loads WordPress for the CLI maintenance script.
 *
 * Pass the WordPress folder (the one holding wp-load.php) explicitly, as the Maintenance screen
 * shows:
 *   php daily_maintenance.php --wp-path=/path/to/wordpress
 * or set MDBBS_WP_PATH in the cron job's environment.
 *
 * Without either, it falls back to walking up from the path the script was run by, which only
 * finds the right site when the plugin really sits inside it. Through a symlinked plugin folder,
 * PHP's __DIR__ is the link's target, so walking up from there could land on a wp-load.php that
 * has nothing to do with this site; the walk starts from the path as typed instead, and insists
 * on a complete WordPress install (wp-load.php, wp-settings.php and wp-includes/version.php).
 *
 * This file only declares a class, so requesting it over the web runs nothing. The one entry
 * point, daily_maintenance.php, refuses to run anywhere but the command line.
 */
class MDBBS_CLI_Bootstrap {
    /** The WordPress folder named by --wp-path= or MDBBS_WP_PATH (or the old WPBBS_WP_PATH); '' if none. */
    public static function given_path(array $argv) {
        foreach (array_slice($argv, 1) as $arg) {
            if (is_string($arg) && strpos($arg, '--wp-path=') === 0) return substr($arg, 10);
        }
        $env = getenv('MDBBS_WP_PATH');
        // WPBBS_WP_PATH is the name from before the rename to Maddog BBS Slots; it still works.
        if ($env === false || $env === '') $env = getenv('WPBBS_WP_PATH');
        return $env !== false ? (string) $env : '';
    }

    /** Whether $dir holds a complete WordPress install, not just a stray wp-load.php. */
    public static function is_wordpress($dir) {
        return is_file($dir . '/wp-load.php') && is_file($dir . '/wp-settings.php') && is_file($dir . '/wp-includes/version.php');
    }

    /**
     * The WordPress folder to load.
     *
     * @param array  $argv   the script's arguments
     * @param string $script the script's path as it was typed (not resolved through symlinks)
     * @param string $cwd    the working directory, for a relative $script
     * @return string the folder, or '' if none was found
     * @throws RuntimeException when an explicitly given path is not a WordPress install
     */
    public static function find(array $argv, $script, $cwd) {
        $given = self::given_path($argv);
        if ($given !== '') {
            $dir = realpath($given);
            if ($dir === false || !self::is_wordpress($dir)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a CLI message for STDERR, not HTML.
                throw new RuntimeException("No WordPress install found at $given (looked for wp-load.php, wp-settings.php and wp-includes/).");
            }
            return $dir;
        }
        $start = (string) $script;
        if ($start === '') return '';
        if ($start[0] !== '/' && !preg_match('#^[A-Za-z]:[\\\\/]#', $start)) $start = $cwd . '/' . $start;
        $walk = dirname($start);
        while ($walk !== dirname($walk) && !self::is_wordpress($walk)) {
            $walk = dirname($walk);
        }
        return self::is_wordpress($walk) ? $walk : '';
    }

    /** Loads WordPress and checks the plugin is active, or writes the reason to STDERR and exits 1. */
    public static function load(array $argv, $fallback_script) {
        $script = isset($argv[0]) && $argv[0] !== '' ? $argv[0] : $fallback_script;
        try {
            $dir = self::find($argv, $script, (string) getcwd());
        } catch (RuntimeException $e) {
            self::fail($e->getMessage());
        }
        if ($dir === '') {
            self::fail('Could not locate WordPress. Run with --wp-path=/path/to/wordpress (the folder holding wp-load.php).');
        }
        require_once $dir . '/wp-load.php';
        if (!class_exists('MDBBS_Maintenance')) self::fail('The Maddog BBS Slots plugin is not active.');
    }

    private static function fail($message) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- a CLI error message on STDERR; WordPress is not loaded yet.
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}
