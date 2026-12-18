<?php
/**
 * PHPUnit bootstrap: loads the plugin with small stand-ins for the WordPress functions it calls,
 * so its code can be tested without a WordPress install. Tests that need a database use a real
 * MySQL or MariaDB one through MDBBS_Test_Wpdb (see tests/support), and skip when none is set up.
 *
 *   composer install && composer test
 *
 * Development only: the tests/ folder is left out of release zips, and this file refuses to run
 * anywhere but the command line.
 */
if (PHP_SAPI !== 'cli') exit("CLI only.\n");

define('ABSPATH', sys_get_temp_dir() . '/mdbbs-tests-abspath/');
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('WP_PLUGIN_DIR', sys_get_temp_dir() . '/mdbbs-tests-plugins');
define('MDBBS_TESTS_PLUGIN_DIR', dirname(__DIR__) . '/');

/** Raised by the wp_die(), wp_safe_redirect() and check_*_referer() stand-ins, so a test can see that the code stopped. */
class MDBBS_Test_Halt extends Exception {}

/** Recorded calls and settable answers for the stand-ins below. Reset by MDBBS_Test_Case::setUp(). */
class MDBBS_Test_WP {
    public static $options = [];
    public static $transients = [];
    public static $user_id = 1;
    public static $logged_in = true;
    public static $can = true;
    public static $nonce_ok = true;
    public static $calls = [];

    public static function reset() {
        self::$options = [];
        self::$transients = [];
        self::$user_id = 1;
        self::$logged_in = true;
        self::$can = true;
        self::$nonce_ok = true;
        self::$calls = [];
    }
}

// ----- Escaping and sanitizing: the same contracts as WordPress's own functions -----

function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function esc_attr($s) { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function esc_url_raw($url) {
    $url = trim((string) $url);
    if ($url === '') return '';
    // Like esc_url(): only these protocols, or a relative URL.
    if (preg_match('#^([a-z][a-z0-9+.-]*):#i', $url, $m) && !in_array(strtolower($m[1]), ['http', 'https', 'mailto'], true)) return '';
    return preg_replace('/[^a-z0-9\-~+_.?#=!&;,\/:%@$|*\'()\[\]\\\\x80-\\\\xff]/i', '', $url);
}
function esc_url($url) { return str_replace(['&', "'"], ['&#038;', '&#039;'], esc_url_raw($url)); }
function sanitize_text_field($s) {
    $s = (string) $s;
    $s = strip_tags($s);
    $s = preg_replace('/[\r\n\t ]+/', ' ', $s);
    $s = preg_replace('/%[a-f0-9]{2}/i', '', $s);
    return trim($s);
}
function sanitize_key($k) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $k)); }
function wp_unslash($v) { return is_array($v) ? array_map('wp_unslash', $v) : (is_string($v) ? stripslashes($v) : $v); }
function wp_slash($v) { return is_array($v) ? array_map('wp_slash', $v) : (is_string($v) ? addslashes($v) : $v); }
function wp_kses_post($s) { return (string) $s; }
/**
 * A strict stand-in for wp_kses(): elements not in $allowed are unwrapped (their text kept),
 * attributes not allowed are dropped, as are URLs in href or action with any protocol but
 * http, https or mailto. WordPress's own wp_kses() is at least as strict for these inputs.
 */
function wp_kses($html, $allowed) {
    $html = (string) $html;
    if ($html === '') return '';
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="mdbbs-kses-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('mdbbs-kses-root');
    $walk = function (DOMNode $node) use (&$walk, $allowed) {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof DOMComment) { $node->removeChild($child); continue; }
            if (!$child instanceof DOMElement) continue;
            $walk($child);
            $tag = strtolower($child->tagName);
            if (!isset($allowed[$tag]) || in_array($tag, ['script', 'style'], true)) {
                if (in_array($tag, ['script', 'style'], true)) { $node->removeChild($child); continue; }
                while ($child->firstChild) $node->insertBefore($child->firstChild, $child);
                $node->removeChild($child);
                continue;
            }
            foreach (iterator_to_array($child->attributes) as $attr) {
                $name = strtolower($attr->name);
                $ok = !empty($allowed[$tag][$name]) || (strpos($name, 'data-') === 0 && !empty($allowed[$tag]['data-*']));
                if ($ok && in_array($name, ['href', 'action'], true) && esc_url_raw($attr->value) === '') $ok = false;
                if (!$ok) $child->removeAttribute($attr->name);
            }
        }
    };
    $walk($root);
    $out = '';
    foreach ($root->childNodes as $c) $out .= $doc->saveHTML($c);
    return $out;
}
function wp_parse_args($a, $d) { return array_merge($d, (array) $a); }
function untrailingslashit($s) { return rtrim((string) $s, '/\\'); }
function trailingslashit($s) { return untrailingslashit($s) . '/'; }

// ----- Options, transients, users, time -----

function get_option($k, $d = false) { return array_key_exists($k, MDBBS_Test_WP::$options) ? MDBBS_Test_WP::$options[$k] : $d; }
function update_option($k, $v, $a = null) { MDBBS_Test_WP::$options[$k] = $v; return true; }
function add_option($k, $v, $x = '', $a = null) { if (array_key_exists($k, MDBBS_Test_WP::$options)) return false; MDBBS_Test_WP::$options[$k] = $v; return true; }
function delete_option($k) { unset(MDBBS_Test_WP::$options[$k]); return true; }
function get_transient($k) { return MDBBS_Test_WP::$transients[$k] ?? false; }
function set_transient($k, $v, $t = 0) { MDBBS_Test_WP::$transients[$k] = $v; return true; }
function delete_transient($k) { unset(MDBBS_Test_WP::$transients[$k]); return true; }
function get_current_user_id() { return MDBBS_Test_WP::$user_id; }
function is_user_logged_in() { return MDBBS_Test_WP::$logged_in; }
function current_user_can($cap) { return MDBBS_Test_WP::$can; }
function wp_get_current_user() { return (object) ['ID' => MDBBS_Test_WP::$user_id, 'user_login' => 'tester']; }
function current_time($f) { return $f === 'mysql' ? date('Y-m-d H:i:s') : ($f === 'timestamp' ? time() : date($f)); }
function wp_date($f, $t = null) { return date($f, $t ?? time()); }
function number_format_i18n($n) { return number_format((float) $n); }
function human_time_diff($a, $b = 0) { return abs((int) $b - (int) $a) . ' secs'; }

// ----- URLs, nonces, requests -----

function home_url($path = '') { return 'https://example.test' . $path; }
function admin_url($path = '') { return 'https://example.test/wp-admin/' . ltrim($path, '/'); }
function plugins_url($path = '', $plugin = '') { return 'https://example.test/wp-content/plugins/maddog-bbs-slots/' . ltrim($path, '/'); }
function wp_login_url($redirect = '') { return 'https://example.test/wp-login.php?redirect_to=' . rawurlencode($redirect); }
function wp_registration_url() { return 'https://example.test/wp-login.php?action=register'; }
function add_query_arg(...$args) {
    if (is_array($args[0])) {
        $url = $args[1] ?? '/game/';
        return $args[0] ? $url . (strpos($url, '?') === false ? '?' : '&') . http_build_query($args[0]) : $url;
    }
    return ($args[2] ?? '/game/') . '?' . rawurlencode($args[0]) . '=' . rawurlencode((string) $args[1]);
}
function remove_query_arg($keys, $url) { return $url; }
function get_page_by_path($p) { return null; }
function get_post_status($id) { return 'publish'; }
function get_permalink($id) { return 'https://example.test/?p=' . (int) $id; }
function wp_nonce_field($action, $name, $referer = true, $echo = true) {
    $html = '<input type="hidden" id="' . esc_attr($name) . '" name="' . esc_attr($name) . '" value="' . esc_attr(substr(md5($action), 0, 10)) . '" />'
        . ($referer ? '<input type="hidden" name="_wp_http_referer" value="/game/" />' : '');
    if ($echo) echo $html;
    return $html;
}
function wp_verify_nonce($nonce, $action) { MDBBS_Test_WP::$calls[] = ['wp_verify_nonce', $action]; return MDBBS_Test_WP::$nonce_ok ? 1 : false; }
function check_admin_referer($action, $name) {
    MDBBS_Test_WP::$calls[] = ['check_admin_referer', $action, $name];
    if (!MDBBS_Test_WP::$nonce_ok) throw new MDBBS_Test_Halt('check_admin_referer: bad nonce');
    return 1;
}
function check_ajax_referer($action, $name, $die = true) { MDBBS_Test_WP::$calls[] = ['check_ajax_referer', $action]; return MDBBS_Test_WP::$nonce_ok ? 1 : false; }
function wp_get_referer() { return 'https://example.test/wp-admin/admin.php?page=mdbbs_dashboard'; }
function wp_validate_redirect($url, $fallback = '') { return strpos((string) $url, 'https://example.test/') === 0 ? $url : $fallback; }
function wp_safe_redirect($url) { MDBBS_Test_WP::$calls[] = ['redirect', $url]; throw new MDBBS_Test_Halt('redirect: ' . $url); }
function wp_die($message = '', $code = 0) { MDBBS_Test_WP::$calls[] = ['wp_die', $message]; throw new MDBBS_Test_Halt('wp_die: ' . $message); }
function is_wp_error($x) { return false; }
function wp_remote_get($url, $args = []) { return ['response' => ['code' => 404], 'body' => '']; }
function wp_remote_retrieve_response_code($r) { return $r['response']['code']; }
function wp_remote_retrieve_body($r) { return $r['body']; }

// ----- Scheduling, menus, posts, users: only what the admin screens and uninstall.php read -----

function wp_clear_scheduled_hook($hook) { return 0; }
function wp_next_scheduled($hook) { return MDBBS_Test_WP::$options['_cron'][$hook] ?? false; }
function wp_schedule_event($ts, $rec, $hook, $args = []) { MDBBS_Test_WP::$options['_cron'][$hook] = $ts; return true; }
function wp_unschedule_event($ts, $hook, $args = []) { unset(MDBBS_Test_WP::$options['_cron'][$hook]); return true; }
function get_registered_nav_menus() { return []; }
function submit_button($text = "Save", $type = "primary", $name = "submit", $wrap = true) { echo "<button type=\"submit\">" . esc_html($text) . "</button>"; }
function wp_is_block_theme() { return false; }
function get_post($id) { return null; }
function wp_enqueue_style(...$a) {}
function wp_enqueue_script(...$a) {}
function has_shortcode($c, $t) { return false; }
function is_singular() { return false; }
function get_users($args = []) { return []; }
function get_user_by($f, $v) { return false; }
function wp_timezone() { return new DateTimeZone('UTC'); }
function wp_timezone_string() { return 'UTC'; }
function get_theme_mod($n, $d = false) { return $d; }
function get_userdata($id) { return (object) ['ID' => (int) $id, 'user_login' => 'user' . (int) $id]; }
function selected($a, $b, $echo = true) { $r = (string) $a === (string) $b ? ' selected="selected"' : ''; if ($echo) echo $r; return $r; }
function disabled($a, $b = true, $echo = true) { $r = (string) $a === (string) $b ? ' disabled="disabled"' : ''; if ($echo) echo $r; return $r; }
function checked($a, $b = true, $echo = true) { $r = (string) $a === (string) $b ? ' checked="checked"' : ''; if ($echo) echo $r; return $r; }

// ----- Loading the plugin -----

function plugin_dir_path($file) { return trailingslashit(dirname($file)); }
function plugin_dir_url($file) { return 'https://example.test/wp-content/plugins/maddog-bbs-slots/'; }
function register_activation_hook($f, $cb) {}
function register_deactivation_hook($f, $cb) {}
function add_action(...$a) { return true; }
function add_filter(...$a) { return true; }
function is_admin() { return false; }

require MDBBS_TESTS_PLUGIN_DIR . 'maddog-bbs-slots.php';
require MDBBS_TESTS_PLUGIN_DIR . 'admin/class-mdbbs-admin.php';
require MDBBS_TESTS_PLUGIN_DIR . 'maintenance/bootstrap.php';
require __DIR__ . '/support/class-test-wpdb.php';
require __DIR__ . '/support/class-test-case.php';
