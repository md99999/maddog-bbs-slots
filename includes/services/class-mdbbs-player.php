<?php
if (!defined('ABSPATH')) exit;

/**
 * Players: one per WordPress user, with a player name chosen once and kept for good,
 * a bankroll that carries over, and a day's allowance of spins.
 */
class MDBBS_Player {
    const NAME_MIN = 3;
    const NAME_MAX = 20;

    /** Player names nobody may take (compared without spaces or punctuation, ignoring case). */
    const RESERVED = ['admin', 'administrator', 'sysop', 'sysadmin', 'moderator', 'webmaster', 'root', 'system', 'staff',
                      'support', 'house', 'thehouse', 'dealer', 'wpbbsslots', 'maddogbbsslots', 'aformerplayer', 'nobody', 'anonymous'];

    private static $current = false;

    /** The signed-in user's player, or null. Applies the new-day spins and top-up. */
    public static function current() {
        if (self::$current === false) {
            self::$current = is_user_logged_in() ? self::by_user(get_current_user_id()) : null;
            if (self::$current) {
                global $wpdb;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; see MDBBS_DB.
                $wpdb->update(MDBBS_DB::t('players'), ['last_seen' => current_time('mysql')], ['id' => self::$current->id]);
            }
        }
        return self::$current;
    }

    public static function by_user($user_id) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; see MDBBS_DB.
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE user_id = %d', MDBBS_DB::t('players'), $user_id));
        return $row ? self::new_day($row) : null;
    }

    public static function get($id) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; see MDBBS_DB.
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', MDBBS_DB::t('players'), $id));
        return $row ? self::new_day($row) : null;
    }

    /** Reads the player again from the database, without re-applying the new day. */
    public static function fresh($id) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; see MDBBS_DB.
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', MDBBS_DB::t('players'), $id));
    }

    /**
     * A new day hands out the day's spins and the daily top-up. The daily cron job does both for
     * every player at the site's midnight; a player's first visit of the day does the same for them,
     * in case cron is late. Whichever comes first wins, once a day.
     */
    private static function new_day($p) {
        $today = MDBBS_Game::today();
        if ($p->spins_date !== $today) {
            self::grant_spins($p->id);
        }
        if ($p->topup_date !== $today) {
            self::topup($p->id);
        }
        return ($p->spins_date !== $today || $p->topup_date !== $today) ? self::fresh($p->id) : $p;
    }

    /**
     * Hands out the day's spins, once a day (site timezone). With $player_id 0 it covers every
     * player (the cron job). Returns how many players received spins.
     *
     * A player who came by on the day they last received spins starts afresh with turns_per_day:
     * unused spins do not carry over. A player who missed whole days keeps what they had and gains
     * turns_per_day for each missed day, up to max_catchup_days' worth (10 a day for 7 days is 70).
     * "Came by" means any visit to a game page that day, whether or not they spun.
     */
    public static function grant_spins($player_id = 0) {
        global $wpdb;
        $today = MDBBS_Game::today();
        $turns = MDBBS_Settings::get('turns_per_day');
        $cap = $turns * MDBBS_Settings::get('max_catchup_days');
        $player_id = (int) $player_id;
        // Days since the last grant (GREATEST(COALESCE(DATEDIFF(...), 1), 1)); a player who never had one
        // counts as one day. A $player_id of 0 matches every player.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; see MDBBS_DB.
        return (int) $wpdb->query($wpdb->prepare(
            'UPDATE %i SET
                spins_left = IF(spins_date IS NOT NULL AND last_seen IS NOT NULL AND DATE(last_seen) >= spins_date,
                                LEAST(%d * GREATEST(COALESCE(DATEDIFF(%s, spins_date), 1), 1), %d),
                                LEAST(spins_left + %d * GREATEST(COALESCE(DATEDIFF(%s, spins_date), 1), 1), %d)),
                spins_date = %s, today_spins = 0, today_won = 0
             WHERE (spins_date IS NULL OR spins_date <> %s) AND (%d = 0 OR id = %d)',
            MDBBS_DB::t('players'), $turns, $today, $cap, $turns, $today, $cap, $today, $today, $player_id, $player_id
        ));
    }

    /**
     * Raises bankrolls under the daily floor to the floor, once a day. With $player_id 0 it
     * covers every player (the cron job). Returns how many players were topped up.
     */
    public static function topup($player_id = 0) {
        global $wpdb;
        $today = MDBBS_Game::today();
        $floor = MDBBS_Settings::get('daily_floor');
        $player_id = (int) $player_id;
        // A $player_id of 0 matches every player.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; see MDBBS_DB.
        $names = $wpdb->get_results($wpdb->prepare(
            'SELECT id, player_name, bankroll FROM %i WHERE bankroll < %d AND (topup_date IS NULL OR topup_date <> %s) AND (%d = 0 OR id = %d)',
            MDBBS_DB::t('players'), $floor, $today, $player_id, $player_id
        ));
        $count = 0;
        foreach ($names as $row) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; see MDBBS_DB.
            $done = $wpdb->query($wpdb->prepare(
                'UPDATE %i SET bankroll = %d, topup_date = %s
                 WHERE id = %d AND bankroll < %d AND (topup_date IS NULL OR topup_date <> %s)',
                MDBBS_DB::t('players'), $floor, $today, $row->id, $floor, $today
            ));
            if ($done) $count++;
        }
        // Everyone else has had today's top-up too: they did not need it.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; see MDBBS_DB.
        $wpdb->query($wpdb->prepare(
            'UPDATE %i SET topup_date = %s WHERE (topup_date IS NULL OR topup_date <> %s) AND (%d = 0 OR id = %d)',
            MDBBS_DB::t('players'), $today, $today, $player_id, $player_id
        ));
        return $count;
    }

    /** Checks a proposed player name; returns it cleaned up, or throws. */
    public static function clean_name($name) {
        $name = trim(preg_replace('/\s+/', ' ', sanitize_text_field((string) $name)));
        $len = mb_strlen($name);
        if ($len < self::NAME_MIN || $len > self::NAME_MAX) {
            throw new MDBBS_Exception(sprintf('Your player name must be %d to %d characters.', self::NAME_MIN, self::NAME_MAX)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- MDBBS_Exception messages are escaped where they are shown (esc_html in notices and flashes, textContent in the browser).
        }
        if (!preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9 ._\-]*[A-Za-z0-9])?$/', $name)) {
            throw new MDBBS_Exception('Use letters, numbers, spaces, dots, dashes and underscores only, starting and ending with a letter or number.');
        }
        // Names that could pass for the site's staff or the game itself, including look-alikes such as
        // "Sys0p", "Adm1n", "Admln" or "Webrnaster": both sides are folded the same way before comparing.
        $bare = self::fold($name);
        // "TheAdmin", "RealSysop", "OfficialModerator" and so on: the staff words count after these too.
        $unprefixed = self::fold(preg_replace('/^(?:the|real|official|site|head|chief|super|true)/', '', strtolower(preg_replace('/[^a-z0-9]/i', '', $name))));
        $staff = ['admin', 'sysop', 'sysadmin', 'moderator', 'webmaster'];
        foreach (self::RESERVED as $word) {
            $folded = self::fold($word);
            $starts = in_array($word, $staff, true) && (strpos($bare, $folded) === 0 || strpos($unprefixed, $folded) === 0);
            if ($bare === $folded || $starts) {
                throw new MDBBS_Exception('That player name is reserved. Please choose another.');
            }
        }
        return $name;
    }

    /**
     * A name reduced for look-alike comparison: lower case, letters and digits only, digits read as the
     * letters they resemble, and l, rn and vv read as i, m and w. Used only to compare, never shown.
     */
    private static function fold($name) {
        $bare = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $name));
        $bare = strtr($bare, ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '6' => 'g', '7' => 't', '8' => 'b', '9' => 'g', 'l' => 'i']);
        return str_replace(['rn', 'vv'], ['m', 'w'], $bare);
    }

    public static function create($user_id, $name) {
        global $wpdb;
        if (!$user_id) throw new MDBBS_Exception('Sign in to play.');
        if (!MDBBS_Settings::get('allow_new_players')) throw new MDBBS_Exception('New players are not being accepted at the moment.');
        if (self::by_user($user_id)) throw new MDBBS_Exception('You already have a player name, and it is yours for good.');
        $name = self::clean_name($name);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; see MDBBS_DB.
        $taken = $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i WHERE LOWER(player_name) = LOWER(%s)', MDBBS_DB::t('players'), $name
        ));
        if ($taken) throw new MDBBS_Exception('That player name is taken. Please choose another.');

        $s = MDBBS_Settings::all();
        $now = current_time('mysql');
        $today = MDBBS_Game::today();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; see MDBBS_DB.
        $ok = $wpdb->insert(MDBBS_DB::t('players'), [
            'user_id' => (int) $user_id, 'player_name' => $name,
            'bankroll' => (int) $s['starting_bankroll'], 'peak_bankroll' => (int) $s['starting_bankroll'],
            'spins_left' => (int) $s['turns_per_day'], 'spins_date' => $today, 'topup_date' => $today,
            // The join news already says they pulled up a stool, so today's arrival is not reported twice.
            'started_date' => $today,
            'last_bet' => MDBBS_Game::min_bet(), 'created_at' => $now, 'last_seen' => $now,
        ]);
        // The unique keys catch a name or account claimed a moment ago by another request.
        if (!$ok) throw new MDBBS_Exception('That player name is taken. Please choose another.');
        $id = (int) $wpdb->insert_id;
        MDBBS_Log::news('new_player', sprintf('%s pulled up a stool at the machine with %s credits.', $name, MDBBS_Game::fmt($s['starting_bankroll'])), $id);
        self::$current = false;
        return $id;
    }

    /**
     * Removes a player at their request: their row and monthly history go, their news is
     * deleted, and any Hall of Fame entries they held stay on the board with the name removed.
     */
    public static function delete($id) {
        global $wpdb;
        $p = self::fresh($id);
        if (!$p) throw new MDBBS_Exception('Player not found.');
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; see MDBBS_DB.
        $wpdb->delete(MDBBS_DB::t('monthly'), ['player_id' => $p->id]);
        $wpdb->delete(MDBBS_DB::t('news'), ['player_id' => $p->id]);
        $wpdb->update(MDBBS_DB::t('records'), ['player_id' => 0, 'player_name' => 'A former player'], ['player_id' => $p->id]);
        $wpdb->update(MDBBS_DB::t('jackpots'), ['player_id' => 0, 'player_name' => 'A former player'], ['player_id' => $p->id]);
        $wpdb->delete(MDBBS_DB::t('players'), ['id' => $p->id]);
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $p;
    }

    /** The highest wager this player can cover, or 0 if they cannot cover the smallest. */
    public static function max_affordable_bet($bankroll) {
        $best = 0;
        foreach (MDBBS_Game::BETS as $bet) {
            if ($bet <= $bankroll) $best = $bet;
        }
        return $best;
    }

    /** The wager to preselect: the last one used, lowered if the bankroll no longer covers it. */
    public static function default_bet($p) {
        $last = (int) $p->last_bet;
        // A wager no longer on the list (2,500 was dropped in 1.3.7) becomes the nearest one below it.
        if (!in_array($last, MDBBS_Game::BETS, true)) $last = self::max_affordable_bet($last) ?: MDBBS_Game::min_bet();
        if ($last <= (int) $p->bankroll) return $last;
        return self::max_affordable_bet((int) $p->bankroll) ?: MDBBS_Game::min_bet();
    }

    /** Top players by bankroll. */
    public static function top($limit = 20) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; see MDBBS_DB.
        return $wpdb->get_results($wpdb->prepare(
            'SELECT id, player_name, bankroll, rank_level, days_played, biggest_win, best_streak, jackpots_won, total_spins, last_played
             FROM %i ORDER BY bankroll DESC, id ASC LIMIT %d', MDBBS_DB::t('players'), max(1, (int) $limit)
        ));
    }

    /** Players who have spun today, most recent first. */
    public static function played_today($limit = 50) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; see MDBBS_DB.
        return $wpdb->get_results($wpdb->prepare(
            'SELECT id, player_name, bankroll, today_spins, today_won, last_played FROM %i
             WHERE last_played >= %s ORDER BY last_played DESC LIMIT %d',
            MDBBS_DB::t('players'), MDBBS_Game::today() . ' 00:00:00', max(1, (int) $limit)
        ));
    }
}
