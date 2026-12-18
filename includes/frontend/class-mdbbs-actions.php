<?php
if (!defined('ABSPATH')) exit;

/**
 * Handles the game's two forms (choosing a player name, and pulling the handle when JavaScript
 * is off) as POST -> redirect -> GET, plus the AJAX spin and jackpot ticker.
 *
 * The only things a player can send are a player name and a wager. The name goes through
 * sanitize_text_field() and a strict character whitelist; the wager must be one of the fixed
 * MDBBS_Game::BETS values. Every request carries a nonce and requires a signed-in user.
 */
class MDBBS_Actions {

    public static function handle() {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) : '';
        // Only notices that this is one of ours; the nonce is checked below before anything is done.
        if ($method !== 'POST' || empty($_POST['mdbbs_action']) || !is_user_logged_in()) return; // phpcs:ignore WordPress.Security.NonceVerification.Missing

        $return = self::field('mdbbs_return');
        $redirect = $return ? wp_validate_redirect($return, MDBBS_UI::url('play')) : MDBBS_UI::url('play');
        $nonce = self::field('mdbbs_nonce');
        if (!$nonce || !wp_verify_nonce(sanitize_text_field($nonce), 'mdbbs_action')) {
            MDBBS_UI::flash('error', 'Your session expired. Please try again.');
            wp_safe_redirect($redirect);
            exit;
        }

        $action = sanitize_key(self::field('mdbbs_action'));
        try {
            switch ($action) {
                case 'register':
                    MDBBS_Player::create(get_current_user_id(), self::field('player_name'));
                    MDBBS_UI::flash('success', 'Welcome to the machine! Your player name is yours for good. Pick a wager and pull the handle.');
                    $redirect = MDBBS_UI::url('play');
                    break;
                case 'spin':
                    $p = MDBBS_Player::current();
                    if (!$p) throw new MDBBS_Exception('Choose a player name first.');
                    $r = MDBBS_Slots::spin($p, self::bet());
                    $faces = implode(' | ', array_map(function ($k) { return MDBBS_Game::SYMBOLS[$k]['label']; }, $r['reels']));
                    MDBBS_UI::flash($r['win'] > 0 ? 'success' : 'info', '[ ' . $faces . " ]\n" . $r['message']);
                    foreach ($r['news'] as $line) MDBBS_UI::flash('success', $line);
                    if ($r['bailout']) MDBBS_UI::flash('warning', $r['bailout']);
                    break;
                default:
                    throw new MDBBS_Exception('Unknown command.');
            }
        } catch (MDBBS_Exception $e) {
            MDBBS_UI::flash($e->type, $e->getMessage());
        } catch (Throwable $e) {
            // Anything unexpected: logged for the admin, and a plain message for the player instead of
            // a fatal-error page (which, with WP_DEBUG_DISPLAY on, would show file paths).
            self::log_unexpected($action, $e);
            MDBBS_UI::flash('error', 'Something went wrong. Please try again.');
        }
        wp_safe_redirect($redirect);
        exit;
    }

    /** One pull of the handle, for the animated reels. */
    public static function ajax_spin() {
        if (!is_user_logged_in()) wp_send_json_error(['message' => 'Sign in to play.'], 403);
        if (!check_ajax_referer('mdbbs_spin', 'nonce', false)) {
            wp_send_json_error(['message' => 'Your session expired. Reload the page and try again.'], 403);
        }
        try {
            $p = MDBBS_Player::current();
            if (!$p) throw new MDBBS_Exception('Choose a player name first.');
            wp_send_json_success(MDBBS_Slots::spin($p, self::bet()));
        } catch (Throwable $e) {
            if (!$e instanceof MDBBS_Exception) {
                self::log_unexpected('ajax_spin', $e);
                $e = new MDBBS_Exception('Something went wrong. Please try again.');
            }
            $p = MDBBS_Player::current() ? MDBBS_Player::fresh(MDBBS_Player::current()->id) : null;
            wp_send_json_error([
                'message'    => $e->getMessage(),
                'bankroll'   => $p ? (int) $p->bankroll : 0,
                'spins_left' => $p ? (int) $p->spins_left : 0,
                'next_bet'   => $p ? MDBBS_Player::default_bet($p) : MDBBS_Game::min_bet(),
            ]);
        }
    }

    /** Records an unexpected error in the admin log; never lets the logging itself break the response. */
    private static function log_unexpected($where, Throwable $e) {
        try {
            MDBBS_Log::admin('error', sprintf('%s during %s: %s', get_class($e), sanitize_key($where), $e->getMessage()));
        } catch (Throwable $ignored) {
            error_log('[' . MDBBS_GAME_NAME . '] ' . get_class($e) . ' during ' . sanitize_key($where) . ': ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- last resort when the plugin's own log cannot be written; goes to the server's PHP error log.
        }
    }

    /** The current progressive, for the ticker on the play page. Public and read-only. */
    public static function ajax_jackpot() {
        wp_send_json_success(['jackpot' => MDBBS_Game::jackpot()]);
    }

    /**
     * The posted wager. Only plain digits are accepted, so "5000 OR 1=1" or "1e3" is refused rather
     * than cast to a number; MDBBS_Slots::spin() then checks it against the fixed list of wagers.
     */
    private static function bet() {
        $bet = trim(self::field('bet'));
        return (ctype_digit($bet) && strlen($bet) <= 6) ? (int) $bet : 0;
    }

    /**
     * A posted field as a string. Anything that is not a scalar (an array posted where a string
     * is expected, say) is discarded, so the sanitisers always get the type they expect.
     */
    private static function field($name, $default = '') {
        // Reads only: handle() verifies the nonce (and ajax_spin() check_ajax_referer()) before any field is acted on.
        if (!isset($_POST[$name]) || !is_scalar($_POST[$name])) return $default; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        // The return address is a URL, and sanitize_text_field() would strip its %-encoded characters.
        if ($name === 'mdbbs_return') return esc_url_raw(wp_unslash($_POST[$name])); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        return sanitize_text_field(wp_unslash($_POST[$name])); // phpcs:ignore WordPress.Security.NonceVerification.Missing
    }
}
