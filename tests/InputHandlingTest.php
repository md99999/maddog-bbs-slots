<?php
if (!defined('ABSPATH')) exit;

/**
 * Plugin Check and PHPCS: WordPress.Security.NonceVerification (11 findings),
 * ValidatedSanitizedInput.InputNotSanitized (4) and MissingUnslash (1).
 *
 * Posted fields are now sanitized where they are read, and the nonce checks the sniff cannot
 * see across methods are proven here: no handler runs before the nonce and capability checks.
 */
class InputHandlingTest extends MDBBS_Test_Case {
    public function test_admin_fields_are_unslashed_and_sanitized() {
        $_POST = [
            'text'   => '<b>Bold</b>\\\'s  name' . "\n" . 'next',
            'array'  => ['x'],
            'mdbbs'  => ['Turns_Per_Day<x>' => '<script>5</script>', 'ok' => ['nested']],
        ];
        $this->assertSame("Bold's name next", self::call_private('MDBBS_Admin', 'post', 'text'));
        $this->assertSame('fallback', self::call_private('MDBBS_Admin', 'post', 'array', 'fallback'), 'arrays are discarded');
        $this->assertSame('fallback', self::call_private('MDBBS_Admin', 'post', 'missing', 'fallback'));
        $this->assertSame(['turns_per_dayx' => '5'], self::call_private('MDBBS_Admin', 'post_array', 'mdbbs'));
    }

    public function test_front_end_fields_are_sanitized_and_the_return_url_kept_intact() {
        $_POST = [
            'player_name'  => '<script>x</script>Tester',
            'mdbbs_return' => 'https://example.test/game/?a=1%26b&c=d',
            'bet'          => ['100'],
        ];
        $this->assertSame('xTester', self::call_private('MDBBS_Actions', 'field', 'player_name'));
        $this->assertSame('https://example.test/game/?a=1%26b&c=d', self::call_private('MDBBS_Actions', 'field', 'mdbbs_return'));
        $_POST['mdbbs_return'] = 'javascript:alert(1)';
        $this->assertSame('', self::call_private('MDBBS_Actions', 'field', 'mdbbs_return'));
        $this->assertSame('', self::call_private('MDBBS_Actions', 'field', 'bet'), 'arrays are discarded');
        // A wager must be plain digits from the fixed list.
        foreach (['5000 OR 1=1', '1e3', '-100', '100.5', ''] as $bad) {
            $_POST['bet'] = $bad;
            $this->assertSame(0, self::call_private('MDBBS_Actions', 'bet'), "bet '$bad'");
        }
    }

    public function test_admin_handler_never_runs_without_the_nonce() {
        MDBBS_Test_WP::$nonce_ok = false;
        $_POST = ['confirm_warning' => '1', 'confirm_text' => 'NEW GAME'];
        try {
            MDBBS_Admin::handle('reset_all');
            $this->fail('handle() went on without a valid nonce');
        } catch (MDBBS_Test_Halt $e) {
            $this->assertStringContainsString('check_admin_referer', $e->getMessage());
        }
        $this->assertSame([['check_admin_referer', 'mdbbs_admin_reset_all', '_mdbbsnonce']], MDBBS_Test_WP::$calls,
            'only the nonce check ran: no database work, no redirect');
    }

    public function test_admin_handler_needs_the_capability_first() {
        MDBBS_Test_WP::$can = false;
        try {
            MDBBS_Admin::handle('reset_all');
            $this->fail('handle() went on without the capability');
        } catch (MDBBS_Test_Halt $e) {
            $this->assertStringContainsString('wp_die', $e->getMessage());
        }
        $this->assertSame('wp_die', MDBBS_Test_WP::$calls[0][0]);
        $this->assertCount(1, MDBBS_Test_WP::$calls, 'the nonce was not even looked at');
    }

    public function test_front_end_action_refused_without_the_nonce() {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['mdbbs_action' => 'register', 'mdbbs_nonce' => 'bad', 'player_name' => 'Tester',
                  'mdbbs_return' => 'https://example.test/game/'];
        MDBBS_Test_WP::$nonce_ok = false;
        try {
            MDBBS_Actions::handle();
            $this->fail('handle() did not stop');
        } catch (MDBBS_Test_Halt $e) {
            $this->assertStringContainsString('redirect', $e->getMessage());
        }
        $this->assertSame(['wp_verify_nonce', 'mdbbs_action'], MDBBS_Test_WP::$calls[0]);
        $flash = get_transient('mdbbs_flash_1');
        $this->assertSame('error', $flash[0][0]);
        $this->assertStringContainsString('session expired', $flash[0][1]);
    }

    public function test_front_end_ignores_other_request_methods() {
        $_SERVER['REQUEST_METHOD'] = "GET";
        $_POST = ['mdbbs_action' => 'register'];
        MDBBS_Actions::handle();
        $this->assertSame([], MDBBS_Test_WP::$calls, 'a GET does nothing');
        unset($_SERVER['REQUEST_METHOD']);
        MDBBS_Actions::handle();
        $this->assertSame([], MDBBS_Test_WP::$calls, 'no method at all does nothing');
    }
}
