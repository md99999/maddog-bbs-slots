<?php
if (!defined('ABSPATH')) exit; // Loaded by tests/bootstrap.php only.
use PHPUnit\Framework\TestCase;

/** Base class: resets the WordPress stand-ins, and can set up the game's tables in a scratch database. */
abstract class MDBBS_Test_Case extends TestCase {
    protected function setUp(): void {
        parent::setUp();
        MDBBS_Test_WP::reset();
        $_POST = [];
        $_GET = [];
    }

    /**
     * A database with the game's tables under $prefix, created from sql/schema.php. Skips the test
     * when no test database is reachable. The schema is run with its table names quoted, so prefixes
     * that MySQL only accepts quoted (a hyphen, say) can be used to prove the plugin quotes them too.
     */
    protected function database($prefix) {
        try {
            $wpdb = new MDBBS_Test_Wpdb($prefix);
        } catch (RuntimeException $e) {
            if (getenv('MDBBS_TEST_DB_REQUIRED')) throw $e;
            $this->markTestSkipped($e->getMessage() . ' (set MDBBS_TEST_DB_* to run the database tests)');
        }
        $GLOBALS['wpdb'] = $wpdb;
        foreach (MDBBS_DB::TABLES as $t) $wpdb->query('DROP TABLE IF EXISTS `' . $prefix . 'mdbbs_' . $t . '`');
        $sql = (string) include MDBBS_TESTS_PLUGIN_DIR . 'sql/schema.php';
        $sql = preg_replace('/CREATE TABLE \{prefix\}(\w+)/', 'CREATE TABLE `{prefix}$1`', $sql);
        $sql = str_replace(['{prefix}', '{charset_collate}'], [$prefix, 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'], $sql);
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            if ($wpdb->query($stmt) === false) $this->fail('schema: ' . $wpdb->last_error);
        }
        $wpdb->queries = [];
        return $wpdb;
    }

    /** Calls a private or protected static method. */
    protected static function call_private($class, $method, ...$args) {
        $m = new ReflectionMethod($class, $method);
        $m->setAccessible(true);
        return $m->invoke(null, ...$args);
    }
}
