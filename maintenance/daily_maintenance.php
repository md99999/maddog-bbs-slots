<?php
/**
 * Optional: run from a system cron instead of relying on WP-Cron, once a day at the site's midnight.
 *   0 0 * * * php /path/to/wordpress/wp-content/plugins/maddog-bbs-slots/maintenance/daily_maintenance.php --wp-path=/path/to/wordpress
 *
 * WordPress never loads this file; it loads WordPress. So it runs only when ABSPATH is not yet
 * defined, and then only from the command line: a web request for it exits before doing anything.
 */
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') exit("CLI only.\n");
    require_once __DIR__ . '/bootstrap.php';
    MDBBS_CLI_Bootstrap::load(isset($argv) ? (array) $argv : [], __FILE__);
    // Plain text for a terminal or a cron mail, not HTML: escaping it would print entities.
    echo MDBBS_Maintenance::daily(false, 'Server cron') . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output, not HTML.
    exit(0);
}
