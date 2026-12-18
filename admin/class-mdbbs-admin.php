<?php
if (!defined('ABSPATH')) exit;

/**
 * wp-admin screens: dashboard (pages and menu), settings, players and maintenance.
 * Every action posts to admin-post.php with a nonce and a capability check, and is logged.
 */
class MDBBS_Admin {
    const CAP = 'manage_options';

    const SCREENS = [
        'mdbbs_dashboard'   => ['Dashboard', 'dashboard'],
        'mdbbs_settings'    => ['Settings', 'settings'],
        'mdbbs_players'     => ['Players', 'players'],
        'mdbbs_maintenance' => ['Maintenance', 'maintenance'],
    ];

    const POST_ACTIONS = ['setup_pages', 'save_settings', 'player_update', 'player_delete', 'run_maintenance', 'reset_jackpot', 'reset_scores', 'reset_all'];

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_notices', ['MDBBS_Health', 'notice']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'assets']);
        foreach (self::POST_ACTIONS as $action) {
            add_action('admin_post_mdbbs_' . $action, function () use ($action) {
                MDBBS_Admin::handle($action);
            });
        }
    }

    public static function menu() {
        add_menu_page(MDBBS_GAME_NAME, MDBBS_GAME_NAME, self::CAP, 'mdbbs_dashboard', [__CLASS__, 'render'], 'dashicons-games', 58);
        foreach (self::SCREENS as $slug => $def) {
            add_submenu_page('mdbbs_dashboard', MDBBS_GAME_NAME . ' ' . $def[0], $def[0], self::CAP, $slug, [__CLASS__, 'render']);
        }
    }

    public static function assets($hook) {
        if (strpos($hook, 'mdbbs_') === false) return;
        wp_add_inline_style('common', '
            .mdbbs-admin .mdbbs-cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:12px;margin:16px 0}
            .mdbbs-admin .mdbbs-card{background:#fff;border:1px solid #c3c4c7;padding:12px 16px}
            .mdbbs-admin .mdbbs-card strong{display:block;font-size:22px;line-height:1.3}
            .mdbbs-admin .mdbbs-danger{border-left:4px solid #d63638;background:#fff;padding:12px 16px;margin:16px 0;max-width:860px}
            .mdbbs-admin .mdbbs-box{background:#fff;border:1px solid #c3c4c7;padding:12px 16px;margin:16px 0;max-width:860px}
            .mdbbs-admin input.small-text{width:110px}
            .mdbbs-admin .mdbbs-danger-zone{border:2px solid #d63638;border-left-width:6px}
            .mdbbs-admin .mdbbs-danger-zone>h2{color:#d63638;letter-spacing:.05em}
        ');
        // Forms that ask before they submit carry their question in data-mdbbs-confirm, rather than
        // in an inline onsubmit handler, so the markup holds no script and passes through wp_kses.
        wp_add_inline_script('common', "document.addEventListener('submit',function(e){var f=e.target,"
            . "m=f&&f.getAttribute?f.getAttribute('data-mdbbs-confirm'):null;if(m&&!window.confirm(m)){e.preventDefault();}},true);");
    }

    public static function render() {
        if (!current_user_can(self::CAP)) wp_die('Not allowed.');
        // Which screen to show; it only selects from SCREENS and changes nothing, so it needs no nonce.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : 'mdbbs_dashboard'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (!isset(self::SCREENS[$page])) $page = 'mdbbs_dashboard';
        echo '<div class="wrap mdbbs-admin"><h1>' . esc_html(MDBBS_GAME_NAME) . ' &mdash; ' . esc_html(self::SCREENS[$page][0]) . '</h1>';
        self::render_notices();
        // The view file comes from the fixed SCREENS list, never from the request.
        include MDBBS_PATH . 'admin/views/' . self::SCREENS[$page][1] . '.php';
        self::disclaimer();
        echo '</div>';
    }

    /** The at-your-own-risk notice shown at the foot of every admin screen. */
    public static function disclaimer() {
        ?>
        <div class="mdbbs-danger">
            <h2>Disclaimer</h2>
            <p>You run this plugin at your own risk. The author accepts no responsibility or liability for any loss, damage or
                compromise arising from its use. Every effort has been made to write it safely, but new vulnerabilities appear in
                software of every kind every day and no website can be guaranteed secure. It is provided as is, without warranty of
                any kind, under the <a href="https://www.gnu.org/licenses/gpl-2.0.html" target="_blank" rel="noopener">GNU General Public License v2</a>.</p>
            <p>Test on a staging site first, keep backups of your database and files, keep WordPress, PHP, your theme and plugins up
                to date, and serve the site over HTTPS. Full details are in the plugin's README.md. Found a security problem? Please
                report it privately to <a href="mailto:sysop@maddogproductions.online">sysop@maddogproductions.online</a>.</p>
            <p>Credits in this game have no cash value and depict a game score only. <?php echo esc_html(MDBBS_GAME_NAME); ?> is not
                affiliated with any casino, sports or gaming company, or any other slot machine game or code.</p>
        </div>
        <?php
    }

    /**
     * Opens an admin-post form for $action with its nonce. Echo it through
     * wp_kses($html, MDBBS_UI::allowed_html()).
     *
     * @param array $attrs extra attributes, name => value; values are escaped, event handlers refused
     */
    public static function form_open($action, array $attrs = []) {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"' . MDBBS_UI::attrs($attrs) . '>'
            . '<input type="hidden" name="action" value="mdbbs_' . esc_attr($action) . '">'
            . wp_nonce_field('mdbbs_admin_' . $action, '_mdbbsnonce', true, false);
    }

    public static function notice($type, $message) {
        $key = 'mdbbs_admin_notice_' . get_current_user_id();
        $list = get_transient($key) ?: [];
        $list[] = [$type, $message];
        set_transient($key, $list, 5 * MINUTE_IN_SECONDS);
    }

    private static function render_notices() {
        $key = 'mdbbs_admin_notice_' . get_current_user_id();
        $list = get_transient($key);
        if (!$list) return;
        delete_transient($key);
        foreach ($list as $n) {
            echo '<div class="notice notice-' . esc_attr($n[0]) . ' is-dismissible"><p>' . esc_html($n[1]) . '</p></div>';
        }
    }

    public static function handle($action) {
        if (!current_user_can(self::CAP)) wp_die('Not allowed.', 403);
        check_admin_referer('mdbbs_admin_' . $action, '_mdbbsnonce');
        $back = wp_get_referer() ?: admin_url('admin.php?page=mdbbs_dashboard');
        try {
            $method = 'do_' . $action;
            self::$method();
        } catch (MDBBS_Exception $e) {
            self::notice('error', $e->getMessage());
        }
        wp_safe_redirect($back);
        exit;
    }

    /*
     * The two readers below run only from the do_* handlers, which handle() calls after
     * check_admin_referer() has verified the nonce and current_user_can() the capability. The
     * sniff cannot follow that call, hence the NonceVerification ignores.
     */

    /**
     * A posted field as plain text (tags, line breaks and stray whitespace removed); non-scalars
     * are discarded so callers always get a string. Callers cast or check it further.
     */
    private static function post($name, $default = '') {
        if (!isset($_POST[$name]) || !is_scalar($_POST[$name])) return $default; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        return sanitize_text_field(wp_unslash($_POST[$name])); // phpcs:ignore WordPress.Security.NonceVerification.Missing
    }

    /** A posted array of settings: keys through sanitize_key(), values as plain text. MDBBS_Settings clamps them. */
    private static function post_array($name) {
        if (empty($_POST[$name]) || !is_array($_POST[$name])) return []; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $out = [];
        foreach (wp_unslash($_POST[$name]) as $key => $value) { // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each key and value is sanitized on the next line.
            if (is_scalar($value)) $out[sanitize_key($key)] = sanitize_text_field((string) $value);
        }
        return $out;
    }

    // ----- Handlers -----

    private static function do_setup_pages() {
        $ids = get_option('mdbbs_page_ids', []);
        $created = 0;
        $renamed = 0;
        foreach (MDBBS_UI::PAGES as $key => $def) {
            list($title, $slug, $shortcode) = $def;
            // A page the game already uses comes first: pages made before the rename to
            // Maddog BBS Slots keep their old wp-bbs-slots slugs, and their URLs, for good.
            $existing = !empty($ids[$key]) ? get_post((int) $ids[$key]) : null;
            if (!$existing || $existing->post_type !== 'page' || $existing->post_status === 'trash') $existing = get_page_by_path($slug);
            if ($existing && $existing->post_status !== 'trash') {
                $ids[$key] = $existing->ID;
                if ($existing->post_title !== $title) {
                    wp_update_post(['ID' => $existing->ID, 'post_title' => $title]);
                    $renamed++;
                }
                continue;
            }
            $ids[$key] = wp_insert_post([
                'post_title' => $title, 'post_name' => $slug, 'post_content' => '[' . $shortcode . ']',
                'post_status' => 'publish', 'post_type' => 'page', 'comment_status' => 'closed', 'ping_status' => 'closed',
            ]);
            $created++;
        }
        update_option('mdbbs_page_ids', $ids);
        $msg = sprintf('%d page(s) created, %d renamed.', $created, $renamed);

        // Adding the home page to a menu is optional: nowhere (the default), a block theme's
        // header, or one of the theme's classic menu locations.
        $location = sanitize_key(self::post('menu_location'));
        if ($location) {
            $menu = wp_get_nav_menu_object(MDBBS_GAME_NAME);
            $menu_id = $menu ? $menu->term_id : wp_create_nav_menu(MDBBS_GAME_NAME);
            if (is_wp_error($menu_id)) throw new MDBBS_Exception('Could not create the menu: ' . $menu_id->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- MDBBS_Exception messages are escaped where they are shown (esc_html in notices and flashes, textContent in the browser).
            $home_item = 0;
            foreach ((array) wp_get_nav_menu_items($menu_id) as $item) {
                if ($item && $item->object === 'page' && (int) $item->object_id === (int) $ids['home']) $home_item = (int) $item->db_id;
            }
            $item_id = wp_update_nav_menu_item($menu_id, $home_item, [
                'menu-item-title' => MDBBS_GAME_NAME, 'menu-item-object' => 'page',
                'menu-item-object-id' => $ids['home'], 'menu-item-type' => 'post_type',
                'menu-item-status' => 'publish', 'menu-item-parent-id' => 0, 'menu-item-position' => 1,
            ]);
            if (is_wp_error($item_id)) throw new MDBBS_Exception('Could not add the menu item: ' . $item_id->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- MDBBS_Exception messages are escaped where they are shown (esc_html in notices and flashes, textContent in the browser).

            if ($location === 'block_header') {
                self::build_block_navigation($ids);
                $msg .= ' A block navigation menu with a single "' . MDBBS_GAME_NAME . '" link was created for your theme\'s header;'
                    . ' if the header still shows another menu, choose it in the Navigation block in the Site Editor.';
            } elseif (array_key_exists($location, get_registered_nav_menus())) {
                $locations = get_theme_mod('nav_menu_locations', []);
                $locations[$location] = $menu_id;
                set_theme_mod('nav_menu_locations', $locations);
                $msg .= ' The "' . MDBBS_GAME_NAME . '" menu, with a single link to the home page, is assigned to the "' . $location . '" location.';
            }
        } else {
            $msg .= ' No menu was changed; add the "' . MDBBS_GAME_NAME . '" page to a menu under Appearance whenever you like.';
        }
        MDBBS_Log::admin('setup', $msg);
        self::notice('success', $msg);
    }

    /**
     * Block themes ignore classic menus: their header Navigation block shows a wp_navigation
     * post. This creates (or refreshes) one holding a single link to the home page.
     */
    private static function build_block_navigation(array $ids) {
        $content = get_comment_delimited_block_content('core/navigation-link', [
            'label' => MDBBS_GAME_NAME, 'type' => 'page', 'id' => (int) $ids['home'],
            'url' => get_permalink($ids['home']), 'kind' => 'post-type',
        ], '');
        $post_id = (int) get_option('mdbbs_nav_post_id');
        $post = [
            'post_type' => 'wp_navigation', 'post_status' => 'publish',
            'post_title' => MDBBS_GAME_NAME, 'post_content' => wp_slash($content),
        ];
        if ($post_id && get_post_type($post_id) === 'wp_navigation') {
            $post['ID'] = $post_id;
            $result = wp_update_post($post, true);
        } else {
            $result = wp_insert_post($post, true);
        }
        if (is_wp_error($result)) throw new MDBBS_Exception('Could not create the block navigation menu: ' . $result->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- MDBBS_Exception messages are escaped where they are shown (esc_html in notices and flashes, textContent in the browser).
        update_option('mdbbs_nav_post_id', (int) $result, false);
    }

    private static function do_save_settings() {
        $values = self::post_array('mdbbs');
        // An unticked checkbox sends nothing.
        $values['delete_data_on_uninstall'] = !empty($values['delete_data_on_uninstall']) ? 1 : 0;
        $values['allow_new_players'] = !empty($values['allow_new_players']) ? 1 : 0;
        MDBBS_Settings::update($values);
        MDBBS_Log::admin('settings', 'Settings updated.');
        self::notice('success', 'Settings saved.');
    }

    private static function do_player_update() {
        global $wpdb;
        $id = (int) self::post('player_id');
        $p = MDBBS_Player::fresh($id);
        if (!$p) throw new MDBBS_Exception('Player not found.');
        $bankroll = max(0, min(MDBBS_Game::MAX_SCORE, (int) self::post('bankroll')));
        $days = max(0, min(100000, (int) self::post('days_played', (string) $p->days_played)));
        $spins = max(0, min(1000, (int) self::post('spins_left')));
        // Ranks only go up: an edit can earn a higher one, never take one away.
        $level = max((int) $p->rank_level, MDBBS_Game::rank_for(max((int) $p->peak_bankroll, $bankroll), $days));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $saved = $wpdb->update(MDBBS_DB::t('players'), [
            'bankroll'    => $bankroll,
            'spins_left'  => $spins,
            'days_played' => $days,
            'rank_level'  => $level,
        ], ['id' => $id]);
        if ($saved === false) {
            MDBBS_Log::admin('error', sprintf('Edit of player #%d could not be saved: %s', $id, $wpdb->last_error));
            throw new MDBBS_Exception('The player could not be saved. Nothing was changed.');
        }
        if ($level > (int) $p->rank_level) MDBBS_Records::rank_firsts($p, $level);
        // Old and new values, so a changed leaderboard can be traced back to who changed what.
        $changes = [];
        foreach (['score' => [(int) $p->bankroll, $bankroll], 'spins left' => [(int) $p->spins_left, $spins],
                  'days played' => [(int) $p->days_played, $days]] as $what => $pair) {
            if ($pair[0] !== $pair[1]) $changes[] = sprintf('%s %s -> %s', $what, number_format($pair[0]), number_format($pair[1]));
        }
        if ($level !== (int) $p->rank_level) {
            $changes[] = sprintf('rank %s -> %s', MDBBS_Game::rank_title($p->rank_level), MDBBS_Game::rank_title($level));
        }
        MDBBS_Log::admin('player', sprintf('Edited player #%d (%s): %s.', $id, $p->player_name, $changes ? implode('; ', $changes) : 'no change'));
        self::notice('success', sprintf('%s updated. Rank: %s.', $p->player_name, MDBBS_Game::rank_title($level)));
    }

    private static function do_player_delete() {
        if (!self::post('confirm_delete')) throw new MDBBS_Exception('Tick the box to confirm the deletion.');
        $p = MDBBS_Player::delete((int) self::post('player_id'));
        MDBBS_Log::admin('player', sprintf('Deleted player #%d.', $p->id));
        self::notice('success', sprintf('Deleted %s. Their news is gone and any Hall of Fame entries no longer show their name.', $p->player_name));
    }

    private static function do_run_maintenance() {
        $u = wp_get_current_user();
        $result = MDBBS_Maintenance::daily(true, 'Run now by ' . $u->user_login);
        MDBBS_Log::admin('maintenance', 'Manual run: ' . $result);
        self::notice('success', $result);
    }

    /** The resets in the DANGER SECTION need the warning box ticked and $word typed exactly. */
    private static function confirm($word, $what) {
        if (!self::post('confirm_warning') || trim(self::post('confirm_text')) !== $word) {
            throw new MDBBS_Exception(sprintf('%s cancelled: tick the warning box and type %s to confirm.', $what, $word)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- MDBBS_Exception messages are escaped where they are shown (esc_html in notices and flashes, textContent in the browser).
        }
    }

    /** A new season: every player back to the starting bankroll and spins, stats cleared. The Hall of Fame is kept. */
    private static function do_reset_scores() {
        global $wpdb;
        self::confirm('SCORES', 'Score reset');
        $s = MDBBS_Settings::all();
        $today = MDBBS_Game::today();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $count = (int) $wpdb->query($wpdb->prepare(
            'UPDATE %i SET bankroll = %d, peak_bankroll = %d, spins_left = %d, spins_date = %s, topup_date = %s,
                bailout_date = NULL, started_date = NULL, finished_date = NULL, last_bet = %d, today_spins = 0, today_won = 0, total_spins = 0, total_wins = 0, total_won = 0,
                biggest_win = 0, current_streak = 0, best_streak = 0, jackpots_won = 0',
            MDBBS_DB::t('players'), $s['starting_bankroll'], $s['starting_bankroll'], $s['turns_per_day'], $today, $today, MDBBS_Game::min_bet()
        ));
        MDBBS_Log::news('season', sprintf('A new season begins! Every player starts again with %s credits. The Hall of Fame remembers the last one.',
            MDBBS_Game::fmt($s['starting_bankroll'])));
        MDBBS_Log::admin('reset', sprintf('All scores reset: %d players back to %d credits.', $count, $s['starting_bankroll']));
        self::notice('success', sprintf('All scores reset: %d players are back to %s credits and %d spins.', $count,
            MDBBS_Game::fmt($s['starting_bankroll']), $s['turns_per_day']));
    }

    /** Back to new: all game data deleted and the progressive reseeded. Settings and pages are kept. */
    private static function do_reset_all() {
        global $wpdb;
        self::confirm('NEW GAME', 'Game reset');
        // The admin log is kept: a reset must not erase the record of what was done before it.
        foreach (['players', 'jackpots', 'records', 'monthly', 'news'] as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
            $wpdb->query($wpdb->prepare('DELETE FROM %i', MDBBS_DB::t($table)));
        }
        MDBBS_Installer::seed_state();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $wpdb->update(MDBBS_DB::t('state'), ['state_value' => MDBBS_Settings::get('jackpot_seed'), 'updated_at' => current_time('mysql')], ['state_key' => 'jackpot']);
        delete_option('mdbbs_last_daily');
        MDBBS_Log::admin('reset', 'Game reset to new: all players, scores, records and news deleted. The admin log was kept.');
        self::notice('success', 'The game has been reset to new. Every player will choose a player name again.');
    }

    private static function do_reset_jackpot() {
        global $wpdb;
        self::confirm('RESET', 'Jackpot reset');
        $seed = MDBBS_Settings::get('jackpot_seed');
        MDBBS_Installer::seed_state();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
        $wpdb->update(MDBBS_DB::t('state'), ['state_value' => $seed, 'updated_at' => current_time('mysql')], ['state_key' => 'jackpot']);
        MDBBS_Log::admin('jackpot', 'Progressive reset to ' . $seed . '.');
        self::notice('success', 'The progressive jackpot has been reset to ' . MDBBS_Game::fmt($seed) . '.');
    }
}
