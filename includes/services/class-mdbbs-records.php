<?php
if (!defined('ABSPATH')) exit;

/**
 * The Hall of Fame: all-time records, the first player to reach each rank, jackpot winners and
 * each month's highest bankroll.
 */
class MDBBS_Records {
    const BIGGEST_SPIN = 'biggest_spin';
    const LONGEST_STREAK = 'longest_streak';

    /**
     * Claims record $key for the player if $value beats the standing record (or there is none).
     * @return bool true if this is a new record
     */
    public static function claim($key, $player, $value, $detail = '') {
        global $wpdb;
        $table = MDBBS_DB::t('records');
        $now = current_time('mysql');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $inserted = $wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO %i (record_key, player_id, player_name, record_value, detail, achieved_at) VALUES (%s, %d, %s, %d, %s, %s)',
            $table, $key, $player->id, $player->player_name, $value, $detail, $now
        ));
        if ($inserted) return true;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        return (bool) $wpdb->query($wpdb->prepare(
            'UPDATE %i SET player_id = %d, player_name = %s, record_value = %d, detail = %s, achieved_at = %s
             WHERE record_key = %s AND record_value < %d',
            $table, $player->id, $player->player_name, $value, $detail, $now, $key, $value
        ));
    }

    /** The record key for being first to a rank. (Keyed by the rank's score, as earlier versions were.) */
    private static function rank_key($level) {
        return 'rank_' . MDBBS_Game::RANKS[$level]['score'];
    }

    /** Records the first player to reach each rank up to $level; returns the titles newly claimed. */
    public static function rank_firsts($player, $level) {
        global $wpdb;
        $claimed = [];
        foreach (MDBBS_Game::RANKS as $i => $r) {
            if ($i <= 0 || $i > $level) continue;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
            $done = $wpdb->query($wpdb->prepare(
                'INSERT IGNORE INTO %i (record_key, player_id, player_name, record_value, detail, achieved_at) VALUES (%s, %d, %s, %d, %s, %s)',
                MDBBS_DB::t('records'), self::rank_key($i), $player->id, $player->player_name, $i, $r['title'], current_time('mysql')
            ));
            if ($done) $claimed[] = $r['title'];
        }
        return $claimed;
    }

    /** Keeps the player's highest bankroll for the current month. */
    public static function monthly($player_id, $bankroll) {
        global $wpdb;
        $table = MDBBS_DB::t('monthly');
        // reached_at is assigned before peak_bankroll so it compares against the old peak.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (player_id, month, peak_bankroll, reached_at) VALUES (%d, %s, %d, %s)
             ON DUPLICATE KEY UPDATE
               reached_at = IF(VALUES(peak_bankroll) > peak_bankroll, VALUES(reached_at), reached_at),
               peak_bankroll = GREATEST(peak_bankroll, VALUES(peak_bankroll))',
            $table, $player_id, MDBBS_Game::month(), $bankroll, current_time('mysql')
        ));
    }

    public static function get($key) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE record_key = %s', MDBBS_DB::t('records'), $key));
    }

    /** First to reach each rank, lowest rank first. */
    public static function rank_list() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE record_key LIKE %s', MDBBS_DB::t('records'), $wpdb->esc_like('rank_') . '%'
        ));
        $by_key = [];
        foreach ($rows as $row) $by_key[$row->record_key] = $row;
        $out = [];
        foreach (MDBBS_Game::RANKS as $i => $r) {
            if ($i <= 0) continue;
            $out[] = ['title' => $r['title'], 'score' => $r['score'], 'days' => $r['days'], 'record' => $by_key[self::rank_key($i)] ?? null];
        }
        return $out;
    }

    public static function biggest_jackpot() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i ORDER BY amount DESC, id ASC LIMIT 1', MDBBS_DB::t('jackpots')));
    }

    public static function jackpots($limit = 10) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        return $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i ORDER BY won_at DESC, id DESC LIMIT %d', MDBBS_DB::t('jackpots'), max(1, (int) $limit)
        ));
    }

    /** The highest monthly bankroll of all time. */
    public static function best_month() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        return $wpdb->get_row($wpdb->prepare(
            'SELECT m.month, m.peak_bankroll, m.reached_at, p.player_name FROM %i m
             JOIN %i p ON p.id = m.player_id
             ORDER BY m.peak_bankroll DESC, m.reached_at ASC LIMIT 1',
            MDBBS_DB::t('monthly'), MDBBS_DB::t('players')
        ));
    }

    /** Each recent month's highest bankroll, newest month first. */
    public static function monthly_leaders($months = 12) {
        global $wpdb;
        $m = MDBBS_DB::t('monthly');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT m.month, m.peak_bankroll, p.player_name FROM %i m
             JOIN %i p ON p.id = m.player_id
             JOIN (SELECT month, MAX(peak_bankroll) AS best FROM %i GROUP BY month) b
               ON b.month = m.month AND b.best = m.peak_bankroll
             ORDER BY m.month DESC, m.reached_at ASC LIMIT %d',
            $m, MDBBS_DB::t('players'), $m, max(1, (int) $months) * 3
        ));
        // A tie goes to whoever got there first: keep one row per month.
        $out = [];
        foreach ($rows as $row) {
            if (!isset($out[$row->month])) $out[$row->month] = $row;
        }
        return array_slice(array_values($out), 0, max(1, (int) $months));
    }
}
