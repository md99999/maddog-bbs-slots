<?php
if (!defined('ABSPATH')) exit;

/**
 * The machine itself: spinning the reels, paying out, the progressive jackpot and the
 * once-a-day bailout. Everything is decided here on the server; the browser only animates
 * the result it is sent.
 */
class MDBBS_Slots {

    /** One reel stop, weighted by MDBBS_Game::SYMBOLS. */
    public static function roll() {
        $total = 0;
        foreach (MDBBS_Game::SYMBOLS as $s) $total += $s['weight'];
        $pick = random_int(1, $total);
        foreach (MDBBS_Game::SYMBOLS as $key => $s) {
            $pick -= $s['weight'];
            if ($pick <= 0) return $key;
        }
        return 'lemon';
    }

    /**
     * Scores three reels against the score table.
     * @return array kind (jackpot, triple, pair, free or none), multiple and a description
     */
    public static function evaluate(array $reels) {
        list($a, $b, $c) = $reels;
        $sym = MDBBS_Game::SYMBOLS;
        if ($a === $b && $b === $c) {
            if ($a === 'jackpot') return ['kind' => 'jackpot', 'multiple' => 0, 'label' => 'Jackpot Jackpot Jackpot'];
            return ['kind' => 'triple', 'multiple' => (int) $sym[$a]['pays'], 'label' => 'Three ' . self::plural($a)];
        }
        if ($a === $b) {
            return ['kind' => 'pair', 'multiple' => MDBBS_Game::PAIR_PAYS, 'label' => 'A pair of ' . self::plural($a)];
        }
        if (in_array('cherry', $reels, true)) {
            return ['kind' => 'free', 'multiple' => 0, 'label' => 'A Cherry'];
        }
        return ['kind' => 'none', 'multiple' => 0, 'label' => ''];
    }

    private static function plural($key) {
        if ($key === 'cherry') return 'Cherries';
        if ($key === 'seven') return 'Sevens';
        return MDBBS_Game::SYMBOLS[$key]['label'] . 's';
    }

    /**
     * Spins the reels for $p at $bet and settles the result.
     *
     * The whole spin (wager, progressive, jackpot, payout, records, Gazette, bailout) is one database
     * transaction: it is saved completely or not at all. A failure part-way, whether a database error
     * or anything unexpected, rolls every step back, so a player is never charged for a spin that was
     * not paid out and a jackpot is never reset without being paid. (On a table engine without
     * transactions, such as MyISAM, the statements simply run one by one as before.)
     *
     * @return array the outcome, as sent to the browser
     */
    public static function spin($p, $bet) {
        global $wpdb;
        $bet = (int) $bet;
        if (!in_array($bet, MDBBS_Game::BETS, true)) throw new MDBBS_Exception('Choose a wager from the list.');
        $id = (int) $p->id;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        if ($wpdb->query('START TRANSACTION') === false) {
            throw new MDBBS_Exception('The machine is not available just now. Nothing was charged; please try again.');
        }
        try {
            $outcome = self::play($id, $bet);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
            if ($wpdb->query('COMMIT') === false) throw new RuntimeException('COMMIT failed: ' . $wpdb->last_error);
            return $outcome;
        } catch (Throwable $e) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
            $wpdb->query('ROLLBACK');
            // A refusal meant for the player (no spins left, wager too high) passes through as it is.
            if ($e instanceof MDBBS_Exception) throw $e;
            // Anything else is logged for the admin, after the rollback so the entry is kept, and the
            // player gets a plain message with no internals in it.
            MDBBS_Log::admin('error', sprintf('Spin for player #%d was rolled back (%s): %s', $id, get_class($e), $e->getMessage()));
            throw new MDBBS_Exception('That spin could not be completed, so nothing was charged. Please try again.');
        }
    }

    /**
     * The steps of one spin, run inside spin()'s transaction. Every database failure throws, so
     * spin() can roll the lot back.
     */
    private static function play($id, $bet) {
        global $wpdb;
        $t = MDBBS_DB::t('players');
        $p = MDBBS_Player::fresh($id);
        if (!$p) throw new MDBBS_Exception('Player not found.');
        if ((int) $p->spins_left <= 0) throw new MDBBS_Exception('You have no spins left today. Your spins come back tomorrow.', 'warning');
        if ((int) $p->bankroll < MDBBS_Game::min_bet()) throw new MDBBS_Exception('You are out of credits until tomorrow\'s top-up.', 'warning');
        if ((int) $p->bankroll < $bet) throw new MDBBS_Exception('Your bankroll does not cover that wager. Choose a smaller one.', 'warning');

        // Take the wager and the spin in one guarded statement, so a double click cannot spend either twice.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $took = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET bankroll = bankroll - %d, spins_left = spins_left - 1 WHERE id = %d AND bankroll >= %d AND spins_left > 0',
            $t, $bet, $p->id, $bet
        ));
        if (!$took) throw new MDBBS_Exception('That spin did not go through. Please try again.');

        // The first spin of the day goes in the Gazette, with what the player sat down with.
        self::announce_start($p);

        // Every spin feeds the progressive. This also locks the jackpot row until the spin is saved, so
        // spins that could win it take turns and claim_jackpot() always sees the true pot.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $fed = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET state_value = state_value + %d, updated_at = %s WHERE state_key = %s',
            MDBBS_DB::t('state'), MDBBS_Settings::get('jackpot_increment'), current_time('mysql'), 'jackpot'
        ));
        if ($fed === false) throw new RuntimeException('Progressive not updated: ' . $wpdb->last_error); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RuntimeException messages only reach the admin log, which escapes on output.

        $reels = [self::roll(), self::roll(), self::roll()];
        $result = self::evaluate($reels);
        $win = $result['kind'] === 'jackpot' ? self::claim_jackpot() : $bet * $result['multiple'];
        $won = $win > 0;
        $bonus = ($won || $result['kind'] === 'free') ? 1 : 0;
        $now = current_time('mysql');

        // MySQL applies these left to right, so best_streak and peak_bankroll see the new values, and
        // days_played counts the day before today_spins moves off zero.
        // The bankroll is capped at MAX_SCORE so a win can never push it past what the column holds.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $settled = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET days_played = days_played + IF(today_spins = 0, 1, 0), bankroll = LEAST(bankroll + %d, %d), spins_left = spins_left + %d, last_bet = %d,
                today_spins = today_spins + 1, today_won = today_won + %d,
                total_spins = total_spins + 1, total_wins = total_wins + %d, total_won = total_won + %d,
                biggest_win = GREATEST(biggest_win, %d),
                current_streak = IF(%d = 1, current_streak + 1, 0), best_streak = GREATEST(best_streak, current_streak),
                jackpots_won = jackpots_won + %d, peak_bankroll = GREATEST(peak_bankroll, bankroll), last_played = %s
             WHERE id = %d',
            $t, $win, MDBBS_Game::MAX_SCORE, $bonus, $bet, $win, $won ? 1 : 0, $win, $win, $won ? 1 : 0,
            $result['kind'] === 'jackpot' ? 1 : 0, $now, $p->id
        ));
        // Never leave a player charged for a spin that was not paid out: spin() rolls the wager, the
        // progressive and any jackpot claim back together.
        if ($settled === false) throw new RuntimeException('Payout not saved: ' . $wpdb->last_error); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RuntimeException messages only reach the admin log, which escapes on output.

        $p = MDBBS_Player::fresh($p->id);
        if (!$p) throw new RuntimeException('Player row missing after the payout: ' . $wpdb->last_error); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RuntimeException messages only reach the admin log, which escapes on output.
        $news = self::record_spin($p, $reels, $result, $bet, $win);

        if ($won) {
            $message = sprintf('%s! You won %s credits.', $result['label'], MDBBS_Game::fmt($win));
            if ($result['kind'] === 'jackpot') {
                $message = sprintf('JACKPOT! You won the progressive jackpot of %s credits!', MDBBS_Game::fmt($win));
            }
            $message .= ' Bonus Spin awarded.';
        } elseif ($result['kind'] === 'free') {
            $message = 'A Cherry: Bonus Spin! You get that spin back.';
        } else {
            $message = 'No win this time. Play again.';
        }

        $bailout = self::maybe_bailout($p);
        if ($bailout) $p = MDBBS_Player::fresh($p->id);

        // The last spin of the day (or running out of credits with no bailout left) goes in the Gazette.
        self::announce_finish($p);

        return [
            'reels'      => $reels,
            'kind'       => $result['kind'],
            'win'        => $win,
            'bet'        => $bet,
            'bonus'      => $bonus,
            'message'    => $message,
            'bailout'    => $bailout,
            'news'       => $news,
            'bankroll'   => (int) $p->bankroll,
            'spins_left' => (int) $p->spins_left,
            'jackpot'    => MDBBS_Game::jackpot(),
            'next_bet'   => MDBBS_Player::default_bet($p),
            'rank'       => MDBBS_Game::player_rank($p),
        ];
    }

    /**
     * Awards the progressive and resets it to its starting value. Runs inside spin()'s transaction,
     * which already holds the jackpot row's lock (taken when this spin fed the progressive), so no
     * other spin can read or claim the same pot until this one is saved or rolled back. Throws if
     * the pot cannot be read or reset, rather than paying out an amount that was never in the pot.
     */
    private static function claim_jackpot() {
        global $wpdb;
        $table = MDBBS_DB::t('state');
        $read = function () use ($wpdb, $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
            return $wpdb->get_var($wpdb->prepare('SELECT state_value FROM %i WHERE state_key = %s', $table, 'jackpot'));
        };
        $amount = $read();
        if ($amount === null) {
            // No jackpot row (an interrupted install): create it at the seed, then read it back.
            MDBBS_Installer::seed_state();
            $amount = $read();
        }
        if ($amount === null) throw new RuntimeException('Jackpot not readable: ' . $wpdb->last_error); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RuntimeException messages only reach the admin log, which escapes on output.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $reset = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET state_value = %d, updated_at = %s WHERE state_key = %s',
            $table, MDBBS_Settings::get('jackpot_seed'), current_time('mysql'), 'jackpot'
        ));
        if ($reset === false) throw new RuntimeException('Jackpot not reset: ' . $wpdb->last_error); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RuntimeException messages only reach the admin log, which escapes on output.
        return (int) $amount;
    }

    /**
     * The once-a-day bailout: a player whose bankroll falls under the threshold (1,000) with spins
     * still to play is given the bailout amount (10,000) to finish the day. Once only, until tomorrow.
     * @return string a message for the player, or '' if no bailout was given
     */
    public static function maybe_bailout($p) {
        global $wpdb;
        $threshold = MDBBS_Settings::get('bailout_threshold');
        $amount = MDBBS_Settings::get('bailout_amount');
        $today = MDBBS_Game::today();
        if ($amount <= 0 || (int) $p->spins_left <= 0 || (int) $p->bankroll >= $threshold || $p->bailout_date === $today) return '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $done = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET bankroll = bankroll + %d, bailout_date = %s
             WHERE id = %d AND bankroll < %d AND spins_left > 0 AND (bailout_date IS NULL OR bailout_date <> %s)',
            MDBBS_DB::t('players'), $amount, $today, $p->id, $threshold, $today
        ));
        if (!$done) return '';
        MDBBS_Log::news('bailout', sprintf('%s ran low and took the daily bailout of %s credits.', $p->player_name, MDBBS_Game::fmt($amount)), $p->id);
        return sprintf('Your bankroll ran low, so the house has given you today\'s one-time bailout of %s credits to finish your spins. There is only one bailout a day.', MDBBS_Game::fmt($amount));
    }

    /**
     * Reports the player's first spin of the day in the Gazette, with the bankroll and spins they
     * had before it. Claimed with a guarded update, like the bailout, so two spins at the same
     * moment cannot both report it. $p is the player as read before the wager was taken.
     */
    private static function announce_start($p) {
        global $wpdb;
        $today = MDBBS_Game::today();
        // today_spins only moves once a spin is settled, so it is still 0 here on the day's first spin.
        if ($p->started_date === $today || (int) $p->today_spins !== 0) return;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $done = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET started_date = %s
             WHERE id = %d AND today_spins = 0 AND (started_date IS NULL OR started_date <> %s)',
            MDBBS_DB::t('players'), $today, $p->id, $today
        ));
        if (!$done) return;
        $spins = (int) $p->spins_left;
        MDBBS_Log::news('day_start', sprintf('%s pulled up a stool at the machine with %s credits and %d %s to play.',
            $p->player_name, MDBBS_Game::fmt($p->bankroll), $spins, $spins === 1 ? 'spin' : 'spins'), $p->id);
    }

    /**
     * Reports the end of the player's day in the Gazette, once a day, with their score: either
     * their last spin is played, or they cannot cover the smallest wager and today's bailout is
     * spent (or switched off). $p is the player as it stands after the spin and any bailout.
     */
    private static function announce_finish($p) {
        global $wpdb;
        $today = MDBBS_Game::today();
        $spins = (int) $p->spins_left;
        $min = MDBBS_Game::min_bet();
        $broke = $spins > 0 && (int) $p->bankroll < $min;
        if (($spins > 0 && !$broke) || $p->finished_date === $today) return;
        // The guard re-checks the same condition in the database, so only the request that ends the day reports it.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $done = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET finished_date = %s
             WHERE id = %d AND (spins_left <= 0 OR bankroll < %d) AND (finished_date IS NULL OR finished_date <> %s)',
            MDBBS_DB::t('players'), $today, $p->id, $min, $today
        ));
        if (!$done) return;
        $played = (int) $p->today_spins;
        $summary = sprintf('%s credits won today over %d %s', MDBBS_Game::fmt($p->today_won), $played, $played === 1 ? 'spin' : 'spins');
        if ($broke) {
            $message = sprintf('%s ran dry with %d %s unplayed and stepped away from the machine with a score of %s credits (%s).',
                $p->player_name, $spins, $spins === 1 ? 'spin' : 'spins', MDBBS_Game::fmt($p->bankroll), $summary);
        } else {
            $message = sprintf('%s played the last spin of the day and stepped away from the machine with a score of %s credits (%s).',
                $p->player_name, MDBBS_Game::fmt($p->bankroll), $summary);
        }
        MDBBS_Log::news('day_end', $message, $p->id);
    }

    /** Hall of Fame and Gazette bookkeeping after a spin. Returns lines worth showing the player. */
    private static function record_spin($p, array $reels, array $result, $bet, $win) {
        global $wpdb;
        $lines = [];
        $big = MDBBS_Settings::get('big_win_news');
        $name = $p->player_name;

        if ($result['kind'] === 'jackpot') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
            $wpdb->insert(MDBBS_DB::t('jackpots'), [
                'player_id' => $p->id, 'player_name' => $name, 'amount' => $win, 'bet' => $bet, 'won_at' => current_time('mysql'),
            ]);
            MDBBS_Log::news('jackpot', sprintf('JACKPOT! %s lined up three Jackpots and won the progressive: %s credits! The progressive resets to %s.',
                $name, MDBBS_Game::fmt($win), MDBBS_Game::fmt(MDBBS_Settings::get('jackpot_seed'))), $p->id);
        } elseif ($big > 0 && $win >= $big) {
            MDBBS_Log::news('big_win', sprintf('%s hit %s on a %s wager for %s credits.', $name, $result['label'], MDBBS_Game::fmt($bet), MDBBS_Game::fmt($win)), $p->id);
        }

        if ($win > 0) {
            $detail = $result['label'] . ' on a ' . MDBBS_Game::fmt($bet) . ' wager';
            if (MDBBS_Records::claim(MDBBS_Records::BIGGEST_SPIN, $p, $win, $detail)) {
                $lines[] = 'New Hall of Fame record: the highest single spin win!';
                if ($big > 0 && $win >= $big) MDBBS_Log::news('record', sprintf('%s set a new Hall of Fame record for the highest single spin win: %s credits.', $name, MDBBS_Game::fmt($win)), $p->id);
            }
            $streak = (int) $p->current_streak;
            if ($streak >= 2 && MDBBS_Records::claim(MDBBS_Records::LONGEST_STREAK, $p, $streak, $streak . ' wins in a row')) {
                $lines[] = sprintf('New Hall of Fame record: %d wins in a row!', $streak);
                if ($streak >= 3) MDBBS_Log::news('record', sprintf('%s won %d spins in a row, a new Hall of Fame record.', $name, $streak), $p->id);
            }
        }

        MDBBS_Records::monthly($p->id, (int) $p->bankroll);
        return array_merge($lines, self::promote($p));
    }

    /**
     * Raises the player's rank if their best-ever score or their days played now earn a higher one.
     * Ranks only ever go up. Returns lines for the player, and reports the promotion in the Gazette.
     */
    private static function promote($p) {
        global $wpdb;
        $level = MDBBS_Game::rank_for(max((int) $p->peak_bankroll, (int) $p->bankroll), (int) $p->days_played);
        if ($level <= (int) $p->rank_level) return [];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $done = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET rank_level = %d WHERE id = %d AND rank_level < %d', MDBBS_DB::t('players'), $level, $p->id, $level
        ));
        if (!$done) return [];
        $p->rank_level = $level;
        $title = MDBBS_Game::rank_title($level);
        $lines = [sprintf('Promotion! You are now a %s, and that rank is yours to keep.', $title)];
        if (in_array($title, MDBBS_Records::rank_firsts($p, $level), true)) {
            $lines[] = sprintf('You are the first player to reach the rank of %s!', $title);
            MDBBS_Log::news('rank', sprintf('%s is the first player to reach the rank of %s.', $p->player_name, $title), $p->id);
        } else {
            MDBBS_Log::news('promotion', sprintf('%s has risen to the rank of %s.', $p->player_name, $title), $p->id);
        }
        return $lines;
    }
}
