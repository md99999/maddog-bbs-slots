<?php
if (!defined('ABSPATH')) exit;

/**
 * Every page and admin screen renders against a real database without an error, with the
 * changes made for the findings (wp_kses() around the helpers, renamed template variables,
 * prepared queries) in place. A player name full of markup comes out escaped everywhere.
 */
class TemplatesRenderTest extends MDBBS_Test_Case {
    const EVIL = 'Evil<b>x';

    protected function setUp(): void {
        parent::setUp();
        $this->database('mdbbs-render_');
        MDBBS_Installer::seed_state();
        global $wpdb;
        $id = MDBBS_Player::create(1, 'Tester');
        // The name check would refuse this; write it straight in, as a hostile database row would.
        $wpdb->update(MDBBS_DB::t('players'), ['player_name' => self::EVIL], ['id' => $id]);
        MDBBS_Slots::spin(MDBBS_Player::fresh($id), 100);
    }

    private function render($file, array $vars = []) {
        extract($vars, EXTR_SKIP);
        ob_start();
        include MDBBS_TESTS_PLUGIN_DIR . $file;
        return ob_get_clean();
    }

    private function assertSafe($html, $what) {
        $this->assertNotSame('', trim($html), "$what rendered nothing");
        $this->assertStringNotContainsString(self::EVIL, $html, "$what printed a player name unescaped");
    }

    public function test_front_end_pages() {
        foreach (['home', 'gazette', 'hof'] as $key) {
            $this->assertSafe(MDBBS_Shortcodes::render($key), "[$key]");
            $this->assertSafe(MDBBS_Shortcodes::render($key, ['compact' => '1', 'limit' => '3']), "[$key compact]");
        }
        $html = MDBBS_Shortcodes::render('play');
        $this->assertSafe($html, '[play]');
        $this->assertStringContainsString('data-mdbbs="form"', $html, 'the spin form keeps its data attribute through wp_kses');
        $this->assertStringContainsString('name="mdbbs_nonce"', $html, 'the nonce field survives wp_kses');
    }

    public function test_admin_screens() {
        foreach (['dashboard', 'settings', 'players', 'maintenance'] as $screen) {
            $html = $this->render('admin/views/' . $screen . '.php');
            $this->assertSafe($html, "admin $screen");
        }
        $players = $this->render('admin/views/players.php');
        $this->assertStringContainsString('data-mdbbs-confirm="Delete this player permanently?"', $players);
        $this->assertStringContainsString('name="_mdbbsnonce"', $players);
    }
}
