<?php
if (!defined('ABSPATH')) exit;

/**
 * The daily job. Runs from WP-Cron at the site's midnight, from the admin Maintenance page,
 * or from maintenance/daily_maintenance.php for a real system cron.
 */
class MDBBS_Maintenance {
    const DAILY_HOOK = 'mdbbs_daily_maintenance';

    public static function schedule() {
        if (!wp_next_scheduled(self::DAILY_HOOK)) {
            // First run at the next local midnight.
            $midnight = new DateTime('tomorrow', wp_timezone());
            wp_schedule_event($midnight->getTimestamp(), 'daily', self::DAILY_HOOK);
        }
    }

    public static function unschedule() {
        wp_clear_scheduled_hook(self::DAILY_HOOK);
    }

    /**
     * Moves the job to the next midnight in the site's current timezone. Called when the timezone
     * under Settings -> General changes, and after each run so daylight saving never leaves it an
     * hour off.
     */
    public static function reschedule() {
        self::unschedule();
        self::schedule();
    }

    /** When the job is next due to start, as a Unix timestamp, or 0. */
    public static function next_run() {
        return (int) wp_next_scheduled(self::DAILY_HOOK);
    }

    /** True when the next run is not at a midnight in the site's timezone. */
    public static function off_midnight() {
        $next = self::next_run();
        return $next && wp_date('H:i', $next) !== '00:00';
    }

    /*
     * Running WP-Cron and a real cron job side by side is safe. The job takes a database lock
     * before doing anything, so only one run happens at a time whatever started it, and it
     * refuses to run twice on the same day. Players are also topped up and given their spins the
     * first time they visit on a new day, so the game works even if cron is late.
     */

    /** Lock name, scoped to this database and table prefix so sites on shared hosting don't collide. */
    private static function lock_name() {
        global $wpdb;
        return 'mdbbs_daily_' . substr(md5((defined('DB_NAME') ? DB_NAME : '') . $wpdb->prefix), 0, 16);
    }

    /** @return bool true if this process may proceed (also true where the database has no advisory locks) */
    private static function lock() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', self::lock_name()));
        return $got === null ? true : (int) $got === 1;
    }

    private static function unlock() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::lock_name()));
    }

    /** Option holding the run log shown on the Maintenance page: one entry per day, newest first. */
    const LOG_OPTION = 'mdbbs_daily_log';
    const LOG_DAYS = 10;

    /** Days of admin log the daily job keeps. */
    const ADMIN_LOG_DAYS = 365;

    /**
     * Gives every player the day's spins, tops every bankroll under the daily floor up to it and
     * purges old news.
     * Runs at most once per calendar day (site timezone) unless $force is set.
     * $source says what started it, for the run log: WP-Cron, Run now, or the server's cron.
     */
    public static function daily($force = false, $source = 'WP-Cron') {
        $today = MDBBS_Game::today();
        if (!$force && substr((string) get_option('mdbbs_last_daily'), 0, 10) === $today) {
            return self::log($source, 'Skipped: it already ran today at ' . get_option('mdbbs_last_daily') . '.', false);
        }
        if (!self::lock()) {
            return self::log($source, 'Stood down: another run was already in progress.', false);
        }
        try {
            if (!$force && substr((string) get_option('mdbbs_last_daily'), 0, 10) === $today) {
                return self::log($source, 'Skipped: another run had just completed it at ' . get_option('mdbbs_last_daily') . '.', false);
            }
            return self::log($source, self::run_daily(), true);
        } catch (Throwable $e) {
            self::log($source, 'Failed: ' . $e->getMessage(), true);
            throw $e;
        } finally {
            self::unlock();
        }
    }

    /**
     * Records a run in the log, one entry per day, keeping the last LOG_DAYS days. A completed run
     * replaces the day's entry; a skipped one only adds to its count of attempts, so it never hides
     * the result of the run that did the work.
     * @return string the message, for the caller to pass on
     */
    private static function log($source, $message, $completed) {
        $today = MDBBS_Game::today();
        $log = get_option(self::LOG_OPTION, []);
        if (!is_array($log)) $log = [];
        $entry = $log[$today] ?? null;
        if ($completed || !$entry) {
            $log[$today] = [
                'time'     => current_time('mysql'),
                'source'   => $source,
                'result'   => $message,
                'attempts' => ($entry['attempts'] ?? 0) + 1,
            ];
        } else {
            $log[$today]['attempts'] = ($entry['attempts'] ?? 1) + 1;
        }
        krsort($log);
        update_option(self::LOG_OPTION, array_slice($log, 0, self::LOG_DAYS, true), false);
        return $message;
    }

    /** The run log, newest day first: date => [time, source, result, attempts]. */
    public static function run_log() {
        $log = get_option(self::LOG_OPTION, []);
        return is_array($log) ? $log : [];
    }

    private static function run_daily() {
        global $wpdb;
        MDBBS_Installer::seed_state();
        $floor = MDBBS_Settings::get('daily_floor');
        $granted = MDBBS_Player::grant_spins();
        $topped = MDBBS_Player::topup();
        if ($topped) {
            MDBBS_Log::news('topup', sprintf('A new day at the machine: %d %s topped up to %s credits.',
                $topped, $topped === 1 ? 'player was' : 'players were', MDBBS_Game::fmt($floor)));
        }
        $cutoff = wp_date('Y-m-d H:i:s', time() - MDBBS_Settings::get('news_retention_days') * DAY_IN_SECONDS);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $purged = (int) $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at < %s', MDBBS_DB::t('news'), $cutoff));
        // The admin log keeps a year: long enough to trace any change, without growing for ever.
        $log_cutoff = wp_date('Y-m-d H:i:s', time() - self::ADMIN_LOG_DAYS * DAY_IN_SECONDS);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at < %s', MDBBS_DB::t('admin_log'), $log_cutoff));
        update_option('mdbbs_last_daily', current_time('mysql'), false);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $players = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', MDBBS_DB::t('players')));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $below = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE bankroll < %d', MDBBS_DB::t('players'), $floor));
        return sprintf('%d %s: %d given the day\'s spins, %d topped up to %s credits%s; %d old news items purged.',
            $players, $players === 1 ? 'player' : 'players', $granted, $topped, MDBBS_Game::fmt($floor),
            $below ? sprintf(' (%d still under %s: check the Players screen)', $below, MDBBS_Game::fmt($floor)) : '', $purged);
    }

    /** The WP-Cron entry point: the daily job, then back on to local midnight if it has drifted. */
    public static function cron() {
        $result = self::daily(false, 'WP-Cron');
        if (self::off_midnight()) self::reschedule();
        return $result;
    }
}
