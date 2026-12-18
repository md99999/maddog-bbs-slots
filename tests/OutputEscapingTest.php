<?php
if (!defined('ABSPATH')) exit;

/**
 * Plugin Check and PHPCS: WordPress.Security.EscapeOutput.OutputNotEscaped (29 findings).
 *
 * The HTML helpers are now echoed through wp_kses($html, MDBBS_UI::allowed_html()). These tests
 * prove the two halves of that: every helper's markup fits the allowlist (so wp_kses never strips
 * part of the game's own interface), and the allowlist itself has no way to run script.
 */
class OutputEscapingTest extends MDBBS_Test_Case {
    /** Every element and attribute in $html must be allowed by MDBBS_UI::allowed_html(). */
    private function assertFitsAllowlist($html, $what) {
        $allowed = MDBBS_UI::allowed_html();
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        $count = 0;
        foreach ($doc->getElementsByTagName('*') as $el) {
            if ($el->tagName === 'body') continue;
            $count++;
            $this->assertArrayHasKey($el->tagName, $allowed, "$what: <{$el->tagName}> is not in the allowlist");
            foreach ($el->attributes as $attr) {
                $ok = isset($allowed[$el->tagName][$attr->name])
                    || (strpos($attr->name, 'data-') === 0 && !empty($allowed[$el->tagName]['data-*']));
                $this->assertTrue($ok, "$what: <{$el->tagName} {$attr->name}> is not in the allowlist");
            }
        }
        $this->assertGreaterThan(0, $count, "$what produced no markup");
    }

    private function player($name) {
        return (object) ['player_name' => $name, 'bankroll' => 12345, 'spins_left' => 7, 'rank_level' => 0,
                         'peak_bankroll' => 12345, 'days_played' => 1];
    }

    public function test_every_helper_fits_the_allowlist() {
        foreach (array_keys(MDBBS_Game::SYMBOLS) as $key) $this->assertFitsAllowlist(MDBBS_UI::symbol($key), "symbol($key)");
        $this->assertFitsAllowlist(MDBBS_UI::status_bar($this->player('Tester')), 'status_bar()');
        $this->assertFitsAllowlist(MDBBS_UI::nav('play'), 'nav()');
        $this->assertFitsAllowlist(MDBBS_UI::footer(), 'footer()');
        MDBBS_Test_WP::$options['users_can_register'] = 1;
        $this->assertFitsAllowlist(MDBBS_UI::sign_in_buttons(), 'sign_in_buttons()');
        MDBBS_UI::flash('error', "Line one\nline two");
        $this->assertFitsAllowlist(MDBBS_UI::render_flashes(), 'render_flashes()');
        $this->assertFitsAllowlist(MDBBS_UI::form_open('spin', 'mdbbs-controls', ['data-mdbbs' => 'form']) . '</form>', 'MDBBS_UI::form_open()');
        $this->assertFitsAllowlist(MDBBS_Admin::form_open('player_delete', ['data-mdbbs-confirm' => 'Sure?']) . '</form>', 'MDBBS_Admin::form_open()');
    }

    public function test_allowlist_cannot_run_script() {
        $allowed = MDBBS_UI::allowed_html();
        foreach (['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'img', 'link', 'meta', 'base'] as $tag) {
            $this->assertArrayNotHasKey($tag, $allowed, "<$tag> must not be allowed");
        }
        foreach ($allowed as $tag => $attrs) {
            foreach (array_keys($attrs) as $attr) {
                $this->assertStringStartsNotWith('on', $attr, "$tag: event handler $attr must not be allowed");
                $this->assertNotContains($attr, ['style', 'srcdoc', 'formaction'], "$tag: $attr must not be allowed");
            }
        }
    }

    public function test_player_name_is_escaped_in_the_status_bar() {
        $html = MDBBS_UI::status_bar($this->player('<script>alert(1)</script>'));
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_flash_and_exception_messages_are_escaped() {
        // ExceptionNotEscaped: MDBBS_Exception messages end up in flashes, which escape them.
        $e = new MDBBS_Exception('<img src=x onerror=alert(1)> & "quotes"');
        MDBBS_UI::flash($e->type, $e->getMessage());
        $html = MDBBS_UI::render_flashes();
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt; &amp; &quot;quotes&quot;', $html);
        // The flash type becomes a class name; it is escaped too.
        MDBBS_UI::flash('x" onclick="alert(1)', 'hi');
        $this->assertStringNotContainsString('onclick="', MDBBS_UI::render_flashes());
    }

    public function test_admin_notices_escape_exception_messages() {
        MDBBS_Admin::notice('error', '<script>alert(1)</script>');
        ob_start();
        self::call_private('MDBBS_Admin', 'render_notices');
        $html = ob_get_clean();
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    /** form_open() used to take a raw attribute string; now names are checked and values escaped. */
    public function test_form_attributes_are_escaped_and_event_handlers_refused() {
        $html = MDBBS_UI::form_open('spin', '', [
            'data-mdbbs'     => '"><script>alert(1)</script>',
            'onsubmit'       => 'alert(1)',
            'OnClick'        => 'alert(1)',
            'x" onmouseover' => 'alert(1)',
        ]);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('data-mdbbs="&quot;&gt;&lt;script&gt;', $html);
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+=/i', $html);

        $admin = MDBBS_Admin::form_open('player_delete', ['onsubmit' => 'return confirm(1)', 'data-mdbbs-confirm' => 'Delete "x"?']);
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+=/i', $admin);
        $this->assertStringContainsString('data-mdbbs-confirm="Delete &quot;x&quot;?"', $admin);
        $this->assertStringContainsString('name="action" value="mdbbs_player_delete"', $admin);
    }

    /** No template echoes one of the HTML helpers without wp_kses() and the allowlist around it. */
    public function test_templates_echo_helpers_through_wp_kses() {
        $files = array_merge(glob(MDBBS_TESTS_PLUGIN_DIR . 'includes/frontend/views/*.php'), glob(MDBBS_TESTS_PLUGIN_DIR . 'admin/views/*.php'),
            [MDBBS_TESTS_PLUGIN_DIR . 'includes/frontend/class-mdbbs-shortcodes.php']);
        $helpers = 'symbol|status_bar|nav|footer|sign_in_buttons|render_flashes|form_open';
        foreach ($files as $file) {
            $src = file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/echo\s+MDBBS_(UI|Admin)::(' . $helpers . ')\(/', $src, basename($file) . ' echoes a helper without wp_kses()');
            $this->assertStringNotContainsString('onsubmit=', $src, basename($file) . ' has an inline event handler');
        }
    }
}
