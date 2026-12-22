<?php
if (!defined('ABSPATH')) exit;

/**
 * Compares the plugin's files with integrity.json, the list of SHA-256 hashes that
 * tools/build-zip.php puts in every release zip.
 *
 * This runs inside the plugin it is checking, so it finds accidents, half-finished uploads and
 * careless tampering. It cannot prove anything against someone who edits this file or the list as
 * well, and it does not check the list's signature. That is the job of tools/integrity-check.php,
 * which runs from cron, outside the web root, against a public key the web server cannot replace.
 */
class MDBBS_Integrity {
    const LIST_FILE = 'integrity.json';
    const SIGNATURE_FILE = 'integrity.json.sig';
    const FORMAT = 1;
    const MAX_LIST_BYTES = 1048576;
    /** Far more entries than the plugin has; a bound on the work done if something fills the folder. */
    const MAX_ENTRIES = 5000;

    /**
     * @param string|null $root the plugin folder
     * @param array       $skip paths, relative to it, that another check already reports; a trailing slash marks a folder
     * @return array ['status' => 'missing'|'invalid'|'ok'|'differs', 'version' => string,
     *                'changed' => string[], 'missing' => string[], 'unexpected' => string[], 'truncated' => bool]
     */
    public static function check($root = null, array $skip = []) {
        $root = untrailingslashit($root === null ? MDBBS_PATH : $root);
        $out = ['status' => 'missing', 'version' => '', 'changed' => [], 'missing' => [], 'unexpected' => [], 'truncated' => false];
        $file = $root . '/' . self::LIST_FILE;
        if (!file_exists($file) && !is_link($file)) return $out;
        $list = self::read_list($file);
        if ($list === null) {
            $out['status'] = 'invalid';
            return $out;
        }
        $out['version'] = $list['version'];

        $found = [];
        $out['truncated'] = !self::walk($root, '', $skip, $found);
        // Only paths found by walking the folder are opened, never a path taken from the list.
        foreach ($found as $path => $type) {
            if ($path === self::LIST_FILE || $path === self::SIGNATURE_FILE) continue;
            if (!isset($list['files'][$path])) {
                $out['unexpected'][] = $path;
                continue;
            }
            $hash = $type === 'file' && is_readable($root . '/' . $path) ? hash_file('sha256', $root . '/' . $path) : false;
            if ($hash === false || !hash_equals($list['files'][$path], $hash)) $out['changed'][] = $path;
        }
        // After a truncated walk, a file that was not reached is not known to be missing.
        if (!$out['truncated']) $out['missing'] = array_map('strval', array_keys(array_diff_key($list['files'], $found)));
        foreach (['changed', 'missing', 'unexpected'] as $kind) sort($out[$kind], SORT_STRING);
        $out['status'] = $out['changed'] || $out['missing'] || $out['unexpected'] || $out['truncated'] ? 'differs' : 'ok';
        return $out;
    }

    /** The parsed list, or null if it is not a regular, readable, well-formed list for this plugin. */
    private static function read_list($file) {
        if (is_link($file) || !is_file($file) || !is_readable($file) || filesize($file) > self::MAX_LIST_BYTES) return null;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file in the plugin folder, not a URL.
        $data = json_decode((string) file_get_contents($file), true, 8);
        if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT || ($data['plugin'] ?? null) !== MDBBS_Health::SLUG) return null;
        if (!is_string($data['version'] ?? null) || !is_array($data['files'] ?? null) || !$data['files']) return null;
        foreach ($data['files'] as $hash) {
            if (!is_string($hash) || !preg_match('/\A[0-9a-f]{64}\z/', $hash)) return null;
        }
        return $data;
    }

    /** Fills $found with path => 'file' or 'other' (a symlink, a pipe, an unreadable folder). False if it hit MAX_ENTRIES. */
    private static function walk($root, $rel, array $skip, array &$found) {
        $dir = $root . ($rel === '' ? '' : '/' . rtrim($rel, '/'));
        $entries = is_readable($dir) ? scandir($dir) : false;
        if ($entries === false) {
            $found[$rel] = 'other';
            return true;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $rel . $entry;
            $full = $root . '/' . $path;
            $is_dir = is_dir($full) && !is_link($full);
            if (in_array($is_dir ? $path . '/' : $path, $skip, true)) continue;
            if (count($found) >= self::MAX_ENTRIES) return false;
            if ($is_dir) {
                if (!self::walk($root, $path . '/', $skip, $found)) return false;
            } else {
                $found[$path] = is_file($full) && !is_link($full) ? 'file' : 'other';
            }
        }
        return true;
    }
}
