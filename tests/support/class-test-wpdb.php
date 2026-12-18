<?php
if (!defined('ABSPATH')) exit; // Loaded by tests/bootstrap.php only.
/**
 * A minimal stand-in for WordPress's $wpdb over mysqli, for tests that need a real MySQL or
 * MariaDB database. prepare() follows WordPress's rules for %d, %f, %s and %i (identifiers are
 * wrapped in backticks with any backtick doubled), and insert(), update() and delete() quote the
 * table name as wpdb does. Every query is recorded in $queries.
 *
 * Connection settings come from MDBBS_TEST_DB_HOST, _NAME, _USER and _PASS (defaults: 127.0.0.1,
 * wp, wp, wp). Use a scratch database.
 */
class MDBBS_Test_Wpdb {
    public $prefix;
    public $last_error = '';
    public $insert_id = 0;
    /** @var string[] every query run, in order */
    public $queries = [];
    /** @var string|null regex: the next query matching it fails */
    public $fail = null;
    private $db;

    public function __construct($prefix) {
        $this->prefix = $prefix;
        mysqli_report(MYSQLI_REPORT_OFF);
        $env = function ($k, $d) {
            $v = getenv('MDBBS_TEST_DB_' . $k);
            return ($v === false || $v === '') ? $d : $v;
        };
        $this->db = new mysqli($env('HOST', '127.0.0.1'), $env('USER', 'wp'), $env('PASS', 'wp'), $env('NAME', 'wp'), (int) $env('PORT', '3306'));
        if ($this->db->connect_errno) throw new RuntimeException('Could not connect to the test database: ' . $this->db->connect_error);
        $this->db->set_charset('utf8mb4');
    }

    public function prepare($query, ...$args) {
        if (count($args) === 1 && is_array($args[0])) $args = $args[0];
        $expected = preg_match_all('/%[dfsi]/', $query);
        if ($expected !== count($args)) {
            throw new LogicException(sprintf('prepare(): %d placeholders, %d values, in: %s', $expected, count($args), $query));
        }
        $i = 0;
        return preg_replace_callback('/%[dfsi]/', function ($m) use (&$i, $args) {
            $v = $args[$i++];
            switch ($m[0]) {
                case '%d': return (string) (int) $v;
                case '%f': return (string) (float) $v;
                case '%i': return '`' . str_replace('`', '``', (string) $v) . '`';
                default:   return "'" . $this->db->real_escape_string((string) $v) . "'";
            }
        }, $query);
    }

    public function esc_like($s) { return addcslashes($s, '_%\\'); }

    public function query($q) {
        $this->queries[] = $q;
        if ($this->fail && preg_match($this->fail, $q)) {
            $this->fail = null;
            $this->last_error = 'injected failure';
            return false;
        }
        $r = $this->db->query($q);
        if ($r === false) { $this->last_error = $this->db->error; return false; }
        $this->last_error = '';
        if ($r instanceof mysqli_result) {
            $rows = [];
            while ($o = $r->fetch_object()) $rows[] = $o;
            return $rows;
        }
        $this->insert_id = $this->db->insert_id;
        return $this->db->affected_rows;
    }

    public function get_results($q) { $r = $this->query($q); return is_array($r) ? $r : []; }
    public function get_row($q) { $r = $this->get_results($q); return $r[0] ?? null; }
    public function get_var($q) {
        $r = $this->get_row($q);
        if (!$r) return null;
        $a = array_values((array) $r);
        return $a[0];
    }
    public function get_col($q) { return array_map(function ($r) { $a = array_values((array) $r); return $a[0]; }, $this->get_results($q)); }

    private function value($v) { return $v === null ? 'NULL' : "'" . $this->db->real_escape_string((string) $v) . "'"; }
    private function ident($n) { return '`' . str_replace('`', '``', (string) $n) . '`'; }
    private function where(array $w) {
        return implode(' AND ', array_map(function ($k, $v) { return $this->ident($k) . ' = ' . $this->value($v); }, array_keys($w), $w));
    }
    public function insert($t, array $d) {
        $cols = implode(',', array_map([$this, 'ident'], array_keys($d)));
        $vals = implode(',', array_map([$this, 'value'], $d));
        return $this->query('INSERT INTO ' . $this->ident($t) . " ($cols) VALUES ($vals)");
    }
    public function update($t, array $d, array $w) {
        $set = implode(',', array_map(function ($k, $v) { return $this->ident($k) . ' = ' . $this->value($v); }, array_keys($d), $d));
        return $this->query('UPDATE ' . $this->ident($t) . " SET $set WHERE " . $this->where($w));
    }
    public function delete($t, array $w) {
        return $this->query('DELETE FROM ' . $this->ident($t) . ' WHERE ' . $this->where($w));
    }
    public function get_charset_collate() { return 'DEFAULT CHARSET=utf8mb4'; }
}
