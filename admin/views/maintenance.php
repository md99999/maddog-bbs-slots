<?php
if (!defined('ABSPATH')) exit;
// A template: it is included inside a method (MDBBS_Shortcodes::render() or MDBBS_Admin::render()), so its
// variables are local to that method, not globals.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
// Keep the job on midnight in the site's timezone, even if that was changed before this version.
if (!MDBBS_Maintenance::next_run() || MDBBS_Maintenance::off_midnight()) MDBBS_Maintenance::reschedule();
$next = MDBBS_Maintenance::next_run();
$next = $next ? wp_date('Y-m-d H:i:s', $next) : 'not scheduled';
$tz = wp_timezone_string();
$cron_url = home_url('/wp-cron.php?doing_wp_cron');
$php_bin = defined('PHP_BINARY') && PHP_BINARY ? PHP_BINARY : 'php';
$daily_php = MDBBS_PATH . 'maintenance/daily_maintenance.php';
$wp_cron_off = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
$floor = MDBBS_Game::fmt(MDBBS_Settings::get('daily_floor'));
// Quoted for the shell, so a path or URL with a space or a shell character pastes into a cron job intact.
$q_cron_url = escapeshellarg($cron_url);

/** A read-only field that selects itself when clicked, so the command is easy to copy. */
$cmd = function ($command) {
    echo '<p><input type="text" class="large-text code" readonly onfocus="this.select()" value="' . esc_attr($command) . '"></p>';
};
?>
<table class="widefat striped" style="max-width:860px">
    <thead><tr><th>Job</th><th>What it does</th><th>Last run</th><th>Next run</th><th></th></tr></thead>
    <tbody>
        <tr>
            <td><strong>Daily</strong></td>
            <td>Gives every player the day's spins, tops every bankroll under <?php echo esc_html($floor); ?> up to <?php echo esc_html($floor); ?>, and purges old news.</td>
            <td><?php echo esc_html(get_option('mdbbs_last_daily', 'never')); ?></td>
            <td><?php echo esc_html($next); ?></td>
            <td><?php echo wp_kses(MDBBS_Admin::form_open('run_maintenance'), MDBBS_UI::allowed_html()); ?><button class="button">Run now</button></form></td>
        </tr>
    </tbody>
</table>
<p class="description" style="max-width:860px">Times are in the site's timezone, <strong><?php echo esc_html($tz); ?></strong>
    (Settings &rarr; General), where it is now <?php echo esc_html(current_time('Y-m-d H:i')); ?>. The game's day starts at midnight
    there, and the job moves with it if the timezone is changed. Each player is also given the day's spins and topped up the first time
    they visit on a new day, so play works even if cron is late. Running the job twice in a day does no harm: nobody gets a second day's
    spins or top-up.</p>

<?php $runs = MDBBS_Maintenance::run_log(); ?>
<div class="mdbbs-box">
    <h2>Daily job log</h2>
    <p class="description">One line per day for the last <?php echo (int) MDBBS_Maintenance::LOG_DAYS; ?> days: the run that did the day's work,
        or, if none did, the first attempt. "Attempts" counts every time the job was started that day, including runs that were skipped
        because the day was already done.</p>
    <?php if (!$runs) : ?>
        <p>No runs recorded yet. The first will appear after the next midnight, or straight away if you click <strong>Run now</strong>.</p>
    <?php else : ?>
        <table class="widefat striped">
            <thead><tr><th>Day</th><th>Ran at</th><th>Started by</th><th>Result</th><th>Attempts</th></tr></thead>
            <tbody>
            <?php foreach ($runs as $day => $run) : ?>
                <tr>
                    <td><?php echo esc_html($day); ?></td>
                    <td><?php echo esc_html(substr((string) ($run['time'] ?? ''), 11)); ?></td>
                    <td><?php echo esc_html($run['source'] ?? ''); ?></td>
                    <td><?php echo esc_html($run['result'] ?? ''); ?></td>
                    <td><?php echo (int) ($run['attempts'] ?? 1); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<div class="mdbbs-box">
    <h2>Set up a real cron job</h2>
    <p>WordPress's own scheduler (WP-Cron) only runs when someone visits the site. A real cron job, added in your hosting control
        panel, makes the daily top-up happen at midnight even on a quiet site.</p>
    <p><strong>Running both is safe.</strong> The job takes a database lock before it does anything and refuses to run twice on
        the same day. <em>WP-Cron is currently <?php echo $wp_cron_off ? 'disabled on this site (DISABLE_WP_CRON is set), so a real cron job is required' : 'enabled on this site'; ?>.</em></p>

    <h3>Recommended: trigger WordPress's scheduler every 5 minutes</h3>
    <p>In cPanel open <strong>Advanced &rarr; Cron Jobs</strong>, choose <strong>Once Per Five Minutes</strong> and paste this into
        <strong>Command</strong> (click the box to select it):</p>
    <?php $cmd('curl -s ' . $q_cron_url . ' > /dev/null 2>&1'); ?>
    <p class="description">If the host has no <code>curl</code>, use <code>wget</code>:</p>
    <?php $cmd('wget -q -O - ' . $q_cron_url . ' > /dev/null 2>&1'); ?>
    <p class="description">Editing a crontab by hand? Paste the whole line:</p>
    <?php $cmd('*/5 * * * * curl -s ' . $q_cron_url . ' > /dev/null 2>&1'); ?>

    <h3>Alternative: run the game's daily job directly</h3>
    <p>Run this once a day at your site's midnight (cPanel: <em>Once Per Day</em>, then set the hour):</p>
    <?php $cmd(escapeshellarg($php_bin) . ' ' . escapeshellarg($daily_php) . ' ' . escapeshellarg('--wp-path=' . untrailingslashit(ABSPATH))); ?>
    <p class="description">Cron follows the <em>server's</em> clock, often UTC, while the game uses the timezone in Settings &rarr; General
        (currently <code><?php echo esc_html(wp_timezone_string()); ?></code>, where it is now <?php echo esc_html(current_time('H:i')); ?>).
        Choose the hour that matches your local midnight.</p>

    <h3>Protecting it from tampering</h3>
    <p>The game's jobs run with the same rights as the rest of WordPress, so the protection that matters is for the whole site:
        two-factor sign-in, <code>DISALLOW_FILE_EDIT</code> in <code>wp-config.php</code>, and checking the plugin's files against
        the signed release from your own computer with <code>tools/verify-install.php</code>. The <strong>Hardening</strong> section
        of the plugin's README.md lists every recommendation in order.</p>
</div>

<p class="description" style="max-width:860px">Resetting the jackpot, the scores or the whole game is under
    <a href="<?php echo esc_url(admin_url('admin.php?page=mdbbs_settings#mdbbs-danger')); ?>">Settings &rarr; DANGER SECTION</a>.</p>
