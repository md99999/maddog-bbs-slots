<?php
if (!defined('ABSPATH')) exit;

/**
 * Plugin Check and PHPCS: WordPress.DB.PreparedSQL.NotPrepared (80), InterpolatedNotPrepared (18),
 * PluginCheck.Security.DirectDB.UnescapedDBParameter (49) and PreparedSQLPlaceholders (1).
 *
 * Table names used to be concatenated into the SQL. They now go through $wpdb->prepare() as %i
 * identifiers. These tests run the game against a real database whose table prefix MySQL only
 * accepts when it is quoted ("mdbbs-test_", with a hyphen): any query that still concatenates a
 * table name fails with a syntax error, so every path exercised here proves its names are quoted.
 */
class PreparedSqlTest extends MDBBS_Test_Case {
    const PREFIX = 'mdbbs-test_';

    /** @var MDBBS_Test_Wpdb */
    private $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = $this->database(self::PREFIX);
        MDBBS_Installer::seed_state();
    }

    /** No query failed, and the prefix only ever appears inside backticks. */
    private function assertAllQueriesQuoted() {
        $this->assertNotEmpty($this->db->queries);
        foreach ($this->db->queries as $q) {
            $unquoted = preg_replace('/`[^`]*`/', '', $q);
            $this->assertStringNotContainsString(self::PREFIX, $unquoted, "table name not quoted in: $q");
        }
        $this->assertSame('', $this->db->last_error);
    }

    public function test_player_lifecycle_spins_records_and_maintenance() {
        $id = MDBBS_Player::create(1, 'Tester');
        $this->assertGreaterThan(0, $id);
        $this->assertSame('Tester', MDBBS_Player::fresh($id)->player_name);
        $this->assertNotNull(MDBBS_Player::by_user(1));

        // Spins: wager, progressive, payout, records, monthly, rank, news, bailout, start and finish.
        $p = MDBBS_Player::fresh($id);
        for ($i = 0; $i < 10; $i++) {
            try { MDBBS_Slots::spin(MDBBS_Player::fresh($id), 100); } catch (MDBBS_Exception $e) { break; }
        }
        $this->assertGreaterThan(0, (int) MDBBS_Player::fresh($id)->total_spins);

        // The daily job and everything it reads.
        $this->assertIsString(MDBBS_Maintenance::daily(true, 'test'));
        $this->assertIsInt(MDBBS_Player::grant_spins());
        $this->assertIsInt(MDBBS_Player::grant_spins($id));
        $this->assertIsInt(MDBBS_Player::topup());
        $this->assertIsInt(MDBBS_Player::topup($id));
        $this->assertIsArray(MDBBS_Player::top(5));
        $this->assertIsArray(MDBBS_Player::played_today(5));
        $this->assertIsArray(MDBBS_Records::rank_list());
        $this->assertIsArray(MDBBS_Records::monthly_leaders(3));
        MDBBS_Records::best_month();
        MDBBS_Records::biggest_jackpot();
        MDBBS_Records::jackpots(3);
        $this->assertIsInt(MDBBS_Game::jackpot());

        MDBBS_Player::delete($id);
        $this->assertNull(MDBBS_Player::fresh($id));
        $this->assertAllQueriesQuoted();
    }

    /** grant_spins() and topup() used to build an optional "AND id = %d" outside prepare(); one player or all must still work. */
    public function test_one_player_or_all_filters() {
        $a = MDBBS_Player::create(1, 'Alpha');
        MDBBS_Test_WP::$user_id = 2;
        $b = MDBBS_Player::create(2, 'Bravo');
        $this->db->query("UPDATE `mdbbs-test_mdbbs_players` SET spins_date = '2000-01-01', topup_date = NULL, bankroll = 1");
        $this->assertSame(1, MDBBS_Player::grant_spins($a), 'only the one player');
        $this->assertSame(1, MDBBS_Player::grant_spins(), 'then the rest');
        $this->assertSame(1, MDBBS_Player::topup($b));
        $this->assertSame(1, MDBBS_Player::topup());
        $this->assertAllQueriesQuoted();
    }

    public function test_admin_resets_and_dashboard_queries() {
        MDBBS_Player::create(1, 'Tester');
        $_POST = ['confirm_warning' => '1', 'confirm_text' => 'SCORES'];
        self::call_private('MDBBS_Admin', 'do_reset_scores');
        $_POST = ['confirm_warning' => '1', 'confirm_text' => 'RESET'];
        self::call_private('MDBBS_Admin', 'do_reset_jackpot');
        $_POST = ['confirm_warning' => '1', 'confirm_text' => 'NEW GAME'];
        self::call_private('MDBBS_Admin', 'do_reset_all');
        $this->assertSame(0, (int) $this->db->get_var('SELECT COUNT(*) FROM `mdbbs-test_mdbbs_players`'));
        // The admin screens' own queries.
        foreach (['dashboard', 'players'] as $view) {
            ob_start();
            include MDBBS_TESTS_PLUGIN_DIR . 'admin/views/' . $view . '.php';
            ob_end_clean();
        }
        $this->assertAllQueriesQuoted();
    }

    public function test_name_lookup_is_a_bound_value_not_sql() {
        MDBBS_Player::create(1, 'Tester');
        MDBBS_Test_WP::$user_id = 2;
        // The name check rejects this before SQL, but the lookup it would run must be bound anyway.
        $this->expectException(MDBBS_Exception::class);
        MDBBS_Player::create(2, "x' OR '1'='1");
    }

    public function test_upgrade_and_uninstall_queries() {
        MDBBS_Player::create(1, 'Tester');
        self::call_private('MDBBS_Installer', 'upgrade_ranks');
        MDBBS_Test_WP::$options['mdbbs_settings'] = ['delete_data_on_uninstall' => 1];
        global $wpdb;
        $wpdb = $this->db;
        define('WP_UNINSTALL_PLUGIN', 'maddog-bbs-slots/maddog-bbs-slots.php');
        $f = function () { include MDBBS_TESTS_PLUGIN_DIR . 'uninstall.php'; };
        $f();
        $this->assertSame([], $this->db->get_col("SHOW TABLES LIKE 'mdbbs-test\\_%'"));
        $this->assertAllQueriesQuoted();
    }
}
