<?php
if (!defined('ABSPATH')) exit;

/**
 * Install health: what to warn an administrator about when the plugin was not installed
 * from a release zip.
 *
 * Plenty of people will take GitHub's "Download ZIP", or copy a working clone, and upload
 * that. It runs, but it brings two problems that are invisible until they bite: the folder is
 * named after the branch, so the next proper install becomes a second copy of the plugin; and a
 * clone carries a .git directory that some servers will happily serve. Documentation only helps
 * the people who read it, so the plugin checks itself and says so in wp-admin.
 */
class MDBBS_Health {
    /** The folder name a release zip unpacks to, and the one updates will use. */
    const SLUG = 'maddog-bbs-slots';

    /**
     * @return array list of ['level' => 'error'|'warning', 'title' => string, 'body' => string (HTML)]
     */
    public static function issues() {
        $out = [];
        foreach ([self::check_migration(), self::check_legacy(), self::check_duplicates(), self::check_git(), self::check_folder(), self::check_stale_files(), self::check_dev_files(), self::check_git_files(), self::check_integrity(), self::check_file_edit()] as $issue) {
            if ($issue) $out[] = $issue;
        }
        return $out;
    }

    /** The folder this copy lives in, e.g. "Imperial-Barons-Online-main". */
    public static function folder() {
        return basename(untrailingslashit(MDBBS_PATH));
    }

    /**
     * A second copy of the plugin in wp-content/plugins. Both copies share one set of tables and
     * one set of scheduled jobs, and WordPress will happily update or deactivate the wrong one.
     */
    private static function check_duplicates() {
        $others = self::other_copies();
        if (!$others) return null;
        $list = '<code>' . implode('</code>, <code>', array_map('esc_html', $others)) . '</code>';
        return [
            'level' => 'error',
            'title' => 'There is more than one copy of this plugin installed',
            'body'  => '<p>This copy is running from <code>' . esc_html(self::folder()) . '</code>, and these other copies'
                . ' are also in <code>wp-content/plugins</code>: ' . $list . '.</p>'
                . '<p>Every copy shares the same database tables and the same scheduled jobs, and WordPress treats them'
                . ' as separate plugins, so an update or a deactivation can easily land on the wrong one. Keep the copy'
                . ' in <code>' . esc_html(self::SLUG) . '</code>, and delete the others from the'
                . ' <a href="' . esc_url(admin_url('plugins.php')) . '">Plugins</a> screen. Deleting a plugin copy does'
                . ' not touch the game data: the tables belong to the site, not to the folder.</p>',
        ];
    }

    /** The old plugin's data could not be moved here (see MDBBS_Migration). */
    private static function check_migration() {
        $error = MDBBS_Migration::last_error();
        if ($error === '') return null;
        return [
            'level' => 'error',
            'title' => 'The game data could not be moved from ' . MDBBS_Migration::LEGACY_NAME,
            'body'  => '<p>' . esc_html($error) . '</p><p>Nothing was changed: the old tables and settings are as they'
                . ' were. Deactivate ' . esc_html(MDBBS_GAME_NAME) . ', fix the cause (usually a database user without'
                . ' the ALTER privilege), then activate it again.</p>',
        ];
    }

    /**
     * The old WP BBS Slots plugin, still installed after its data moved to this one. It is
     * deactivated by the move; this asks for it to be deleted, so it cannot be switched back on.
     */
    private static function check_legacy() {
        $others = self::other_copies(dirname(MDBBS_Migration::LEGACY_PLUGIN) . '.php');
        if (!$others) return null;
        $list = '<code>' . implode('</code>, <code>', array_map('esc_html', $others)) . '</code>';
        $moved = get_option(MDBBS_Migration::DONE_OPTION) !== false;
        return [
            'level' => 'warning',
            'title' => 'The old ' . MDBBS_Migration::LEGACY_NAME . ' plugin is still installed',
            'body'  => '<p>' . esc_html(MDBBS_GAME_NAME) . ' is the same game under its new name. The old copy is in '
                . $list . ' in <code>wp-content/plugins</code>.</p>'
                . ($moved
                    ? '<p>Its players, scores and settings have already been moved here and it has been deactivated.'
                        . ' Delete it from the <a href="' . esc_url(admin_url('plugins.php')) . '">Plugins</a> screen;'
                        . ' that removes only its files. Do not activate it again: it would start an empty game of its own.</p>'
                    : '<p>Deactivate it, then deactivate and activate ' . esc_html(MDBBS_GAME_NAME) . ' to move its data'
                        . ' across, before deleting it.</p>'),
        ];
    }

    /** A .git directory inside the plugin means the whole project history is sitting in the web root. */
    private static function check_git() {
        if (!is_dir(MDBBS_PATH . '.git')) return null;
        $reachable = self::git_reachable();
        $htaccess = file_exists(MDBBS_PATH . '.htaccess');
        $body = '<p>This copy was installed from a git clone, so <code>' . esc_html(self::folder())
            . '/.git</code> sits inside <code>wp-content/plugins</code>. That directory holds the project\'s entire'
            . ' history, and on many servers it can be read by anyone who knows the path.</p>';
        if ($reachable === true) {
            $body .= '<p><strong>It is readable over the web on this site right now.</strong> The plugin ships an'
                . ' <code>.htaccess</code> that blocks it, but your server is not applying it'
                . ($htaccess ? ' (nginx does not read <code>.htaccess</code> at all).' : ', and the file is missing from this copy.')
                . '</p>';
        } elseif ($reachable === false) {
            $body .= '<p>A request for it from outside was refused, so your server is not serving it today. That can'
                . ' change with a server or host configuration change, which is why it is worth removing anyway.</p>';
        } else {
            $body .= '<p>Whether your server serves it could not be checked from here.</p>';
        }
        $body .= '<p>The fix is to not keep <code>.git</code> on the server: install the release zip, or build one with'
            . ' <code>git archive</code> as the README describes, and upload'
            . ' that. Deleting the <code>.git</code> directory by hand works too, and leaves the game untouched.</p>';
        return [
            'level' => $reachable === true ? 'error' : 'warning',
            'title' => $reachable === true ? 'The repository history is exposed on this site' : 'This copy contains a .git directory',
            'body'  => $body,
        ];
    }

    /** Installed under a branch-named folder, which makes the next proper install a second copy. */
    private static function check_folder() {
        if (self::folder() === self::SLUG) return null;
        return [
            'level' => 'warning',
            'title' => 'The plugin folder is not named ' . self::SLUG,
            'body'  => '<p>This copy is installed as <code>wp-content/plugins/' . esc_html(self::folder()) . '</code>,'
                . ' which is what GitHub\'s <em>Download ZIP</em> produces: it names the folder after the branch.</p>'
                . '<p>The game runs perfectly well like this, but WordPress identifies a plugin by its folder, so'
                . ' installing a release zip later adds a <em>second</em> copy rather than updating this one, and you'
                . ' end up with two plugins sharing one set of tables. Rename the folder to <code>'
                . esc_html(self::SLUG) . '</code> and activate it again: deactivate the plugin first, rename the folder'
                . ' over FTP, SFTP or your host\'s file manager, then activate <strong>' . esc_html(MDBBS_GAME_NAME)
                . '</strong> on the Plugins screen. Your game data is in the database and is not affected.</p>',
        ];
    }

    /**
     * Any other git file or folder anywhere in the plugin: .gitattributes, .gitignore, .github,
     * .gitmodules, .gitkeep and the like. None belongs on a web server, and a release zip has none.
     * (A .git directory itself is reported by check_git(), with its own reachability test.)
     */
    private static function check_git_files() {
        $found = self::git_files();
        if (!$found) return null;
        $shown = array_slice($found, 0, 10);
        $list = '<code>' . implode('</code>, <code>', array_map('esc_html', $shown)) . '</code>'
            . (count($found) > count($shown) ? sprintf(' and %d more', count($found) - count($shown)) : '');
        return [
            'level' => 'warning',
            'title' => 'Repository files are installed with the plugin',
            'body'  => '<p>This copy contains ' . $list . '. They belong to the source repository, not to the plugin: a'
                . ' release zip has none of them. They usually arrive when a copy of the repository, or GitHub\'s'
                . ' <em>Download ZIP</em>, is uploaded instead of a built zip.</p>'
                . '<p>They are not dangerous on their own, but they have no business on a web server. Delete them over'
                . ' FTP, SFTP or your host\'s file manager, or reinstall from a zip built as the README describes, with'
                . ' <em>Replace current with uploaded</em>. The game does not use them, and your game data is in the database.</p>',
        ];
    }

    /**
     * Development files from the repository: the GitHub Actions workflow, Composer and its vendor
     * folder, the coding-standards and test configuration, the tests and the build tools. A release
     * zip has none of them (tools/build-zip.php and .gitattributes leave them out).
     *
     * A vendor/ or node_modules/ folder is an error rather than a warning: dependency folders hold
     * third-party PHP and scripts that were never meant to be reachable over the web (PHPUnit's
     * eval-stdin.php, CVE-2017-9841, is the classic example).
     */
    private static function check_dev_files() {
        return self::dev_issue(self::dev_files());
    }

    /** The notice for a list of development files from dev_files(), or null for none. */
    private static function dev_issue(array $found) {
        if (!$found) return null;
        $dangerous = array_values(array_intersect($found, self::DEPENDENCY_DIRS));
        $list = '<code>' . implode('</code>, <code>', array_map('esc_html', $found)) . '</code>';
        $workflows = array_values(array_filter($found, function ($f) { return strpos($f, '.github/workflows/') === 0; }));
        return [
            'level' => $dangerous ? 'error' : 'warning',
            'title' => $workflows ? 'The GitHub workflow and other development files are installed with the plugin'
                : 'Development files are installed with the plugin',
            'body'  => '<p>This copy contains ' . $list . '. They are the repository\'s build, test and continuous'
                . ' integration files, not part of the plugin, and a release zip has none of them.'
                . ($workflows ? ' The workflow files describe how the project is built and checked; they do nothing on a'
                    . ' web server, but there is no reason to publish them from one.' : '')
                . '</p>'
                . ($dangerous ? '<p><strong>' . implode(' and ', array_map(function ($d) { return '<code>' . esc_html($d) . '</code>'; }, $dangerous))
                    . ' holds third-party code that was never meant to be reachable over the web.</strong> Delete it first.</p>' : '')
                . '<p>Delete them over FTP, SFTP or your host\'s file manager, or reinstall from a release zip with'
                . ' <em>Replace current with uploaded</em>. The game does not use them, and your game data is in the database.</p>',
        ];
    }

    /** Dependency folders: third-party code, an error if present. */
    const DEPENDENCY_DIRS = ['vendor/', 'node_modules/'];

    /** Development files and folders, by path from the plugin folder; a trailing slash marks a folder. */
    const DEV_FILES = [
        'composer.json', 'composer.lock', 'phpcs.xml.dist', 'phpcs-security.xml.dist', 'phpunit.xml.dist',
        '.phpunit.result.cache', 'package.json', 'package-lock.json',
        'vendor/', 'node_modules/', 'tests/', 'tools/', 'tmp-build/',
    ];

    /**
     * Development files present in this copy, by path from the plugin folder: each file in
     * .github/workflows by name (so the workflow itself is named), then the entries of DEV_FILES
     * that exist.
     */
    public static function dev_files($root = null) {
        $root = untrailingslashit($root === null ? MDBBS_PATH : $root);
        $found = [];
        $workflows = $root . '/.github/workflows';
        if (is_dir($workflows) && !is_link($workflows)) {
            foreach ((array) @scandir($workflows) as $entry) {
                if ($entry === '.' || $entry === '..' || !is_string($entry)) continue;
                $found[] = '.github/workflows/' . $entry;
            }
        }
        foreach (self::DEV_FILES as $path) {
            $is_dir = substr($path, -1) === '/';
            $full = $root . '/' . rtrim($path, '/');
            if ($is_dir ? is_dir($full) : file_exists($full)) $found[] = $path;
        }
        return $found;
    }

    /** Paths, relative to the plugin folder, of every file or folder whose name starts with ".git", except .git itself. */
    public static function git_files() {
        $root = untrailingslashit(MDBBS_PATH);
        $found = [];
        $walk = function ($dir, $rel) use (&$walk, &$found) {
            $entries = @scandir($dir);
            if (!$entries) return;
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..' || $entry === '.git') continue;
                $path = $dir . '/' . $entry;
                if (stripos($entry, '.git') === 0) {
                    $found[] = $rel . $entry . (is_dir($path) ? '/' : '');
                } elseif (is_dir($path) && !is_link($path)) {
                    $walk($path, $rel . $entry . '/');
                }
            }
        };
        $walk($root, '');
        sort($found);
        return $found;
    }

    /**
     * Files changed, missing or added since the release was built (see MDBBS_Integrity). Files that
     * another check here already reports are left out, so each problem is described once.
     */
    private static function check_integrity() {
        $dev = self::dev_files();
        $git = self::git_files();
        $is_clone = $dev || $git || is_dir(MDBBS_PATH . '.git');
        $result = MDBBS_Integrity::check(null, array_merge(['.git/', '.git'], $dev, $git, self::STALE_FILES));
        return self::integrity_issue($result, $is_clone);
    }

    /**
     * The built-in file editors are the commonest way a stolen administrator login becomes edited
     * PHP. Recommend switching them off.
     */
    private static function check_file_edit() {
        if (defined('DISALLOW_FILE_EDIT') && DISALLOW_FILE_EDIT) return null;
        if (defined('DISALLOW_FILE_MODS') && DISALLOW_FILE_MODS) return null;
        return [
            'level' => 'warning',
            'title' => 'The WordPress file editors are switched on',
            'body'  => '<p>Anyone who gets into an administrator account can rewrite plugin code from <em>Plugins &rarr;'
                . ' Plugin File Editor</em>. Add this line to <code>wp-config.php</code>, above "That\'s all, stop editing":</p>'
                . '<p><code>define(\'DISALLOW_FILE_EDIT\', true);</code></p>'
                . '<p>See <em>Hardening</em> in README.md for the other recommendations.</p>',
        ];
    }

    /** The notice for a result from MDBBS_Integrity::check(), or null for none. */
    private static function integrity_issue(array $result, $is_clone) {
        $reinstall = '<p>If you did not make the change yourself, treat it as a possible break-in: keep a copy of the'
            . ' folder to examine, then reinstall from a release zip whose SHA-256 you have checked, with <em>Replace current'
            . ' with uploaded</em>, and look over the rest of the site too. An interrupted update, an edit made on the'
            . ' server, or an FTP upload in text mode can also cause this. Your game data is in the database and is not'
            . ' affected by a reinstall.</p>';
        if ($result['status'] === 'ok') return null;
        if ($result['status'] === 'missing') {
            // A clone never has the list, and the checks above already say it is a clone.
            if ($is_clone) return null;
            return [
                'level' => 'warning',
                'title' => 'The plugin\'s files cannot be checked for changes',
                'body'  => '<p>Release zips carry <code>' . esc_html(MDBBS_Integrity::LIST_FILE) . '</code>, a list of what'
                    . ' every file should contain, and this copy does not have it. Either it was not built with'
                    . ' <code>tools/build-zip.php</code>, or the list has been deleted. Reinstall from a release zip to put it back.</p>',
            ];
        }
        if ($result['status'] === 'invalid') {
            return [
                'level' => 'error',
                'title' => 'The plugin\'s file list is damaged',
                'body'  => '<p><code>' . esc_html(MDBBS_Integrity::LIST_FILE) . '</code> cannot be read or is not a valid list,'
                    . ' so the plugin\'s files cannot be checked for changes.</p>' . $reinstall,
            ];
        }
        $body = '';
        foreach (['changed' => 'Changed', 'missing' => 'Missing', 'unexpected' => 'Not part of the release'] as $kind => $label) {
            if (!$result[$kind]) continue;
            $shown = array_slice($result[$kind], 0, 10);
            $body .= '<p><strong>' . $label . ':</strong> <code>' . implode('</code>, <code>', array_map('esc_html', $shown)) . '</code>'
                . (count($result[$kind]) > count($shown) ? sprintf(' and %d more', count($result[$kind]) - count($shown)) : '') . '</p>';
        }
        if ($result['truncated']) $body .= '<p>The plugin folder holds far more files than a release does, so not all of it was checked.</p>';
        $code = array_filter($result['unexpected'], function ($f) { return (bool) preg_match('/\.(php\d*|phtml|phar|inc)$|(^|\/)\.(htaccess|user\.ini)$/i', $f); });
        $serious = $result['changed'] || $result['missing'] || $result['truncated'] || $code;
        return [
            'level' => $serious ? 'error' : 'warning',
            'title' => $result['changed'] || $result['missing'] ? 'The plugin\'s files do not match the release'
                : 'There are extra files in the plugin folder',
            'body'  => '<p>Compared with the list made when version ' . esc_html($result['version']) . ' was built:</p>' . $body . $reinstall,
        ];
    }

    /**
     * Files that earlier versions shipped and this one does not. Updating by copying files over the
     * old folder (FTP, a file manager) leaves them behind, where a server may still serve them.
     * WordPress's own "Replace current with uploaded" removes them.
     */
    const STALE_FILES = ['sql/install.sql'];

    private static function check_stale_files() {
        $stale = [];
        foreach (self::STALE_FILES as $file) {
            if (file_exists(MDBBS_PATH . $file)) $stale[] = $file;
        }
        if (!$stale) return null;
        $list = '<code>' . implode('</code>, <code>', array_map('esc_html', $stale)) . '</code>';
        return [
            'level' => 'warning',
            'title' => 'Files left over from an older version',
            'body'  => '<p>This copy still contains ' . $list . ', which the current version no longer uses. It was'
                . ' probably updated by copying the new files over the old folder, which leaves removed files behind.</p>'
                . '<p>Delete ' . (count($stale) === 1 ? 'it' : 'them') . ' over FTP, SFTP or your host\'s file manager.'
                . ' Nothing in the game depends on ' . (count($stale) === 1 ? 'it' : 'them') . ', and your game data is in'
                . ' the database. Next time, update with <em>Plugins &rarr; Add New &rarr; Upload Plugin</em> and'
                . ' <em>Replace current with uploaded</em>, which clears out old files.</p>',
        ];
    }

    /** Other directories in wp-content/plugins holding this plugin's main file. */
    /** Folders in wp-content/plugins, other than this one, holding $main (this plugin's main file by default). */
    private static function other_copies($main = null) {
        $main = $main ?: self::SLUG . '.php';
        $dir = defined('WP_PLUGIN_DIR') ? WP_PLUGIN_DIR : WP_CONTENT_DIR . '/plugins';
        $here = self::folder();
        $found = [];
        $entries = @scandir($dir);
        if (!$entries) return $found;
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === $here) continue;
            if (!is_dir($dir . '/' . $entry)) continue;
            if (file_exists($dir . '/' . $entry . '/' . $main)) $found[] = $entry;
        }
        return $found;
    }

    /**
     * Asks this site, over HTTP, whether it will serve the clone's .git/HEAD.
     * Cached for a day: it is one request, but there is no reason to repeat it on every page.
     *
     * @return bool|null true served, false refused, null could not tell
     */
    public static function git_reachable($fresh = false) {
        $key = 'mdbbs_git_reachable';
        if (!$fresh) {
            $cached = get_transient($key);
            if ($cached !== false) return $cached === 'yes' ? true : ($cached === 'no' ? false : null);
        }
        $url = plugins_url('.git/HEAD', MDBBS_PATH . self::SLUG . '.php');
        // Follow redirects, or a site that sends http to https would look safe when it is not.
        // The certificate is verified: a TLS failure lands in the "could not tell" branch below,
        // rather than letting someone on the network path answer for the site and make it look safe.
        $response = wp_remote_get($url, ['timeout' => 5, 'redirection' => 3]);
        if (is_wp_error($response)) {
            $result = null;
        } else {
            $code = (int) wp_remote_retrieve_response_code($response);
            if ($code === 200 && strpos((string) wp_remote_retrieve_body($response), 'ref:') === 0) {
                $result = true;                                  // served: the file came back
            } elseif (in_array($code, [401, 403, 404, 410, 451], true)) {
                $result = false;                                 // refused outright
            } else {
                $result = null;                                  // something else answered; do not guess
            }
        }
        set_transient($key, $result === true ? 'yes' : ($result === false ? 'no' : 'unknown'), DAY_IN_SECONDS);
        return $result;
    }

    /** The admin notice, on the Plugins screen and the game's own screens. */
    public static function notice() {
        if (!current_user_can('manage_options')) return;
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $id = $screen ? $screen->id : '';
        if ($id !== 'plugins' && strpos($id, 'mdbbs_') === false) return;
        foreach (self::issues() as $issue) {
            printf('<div class="notice notice-%s"><p><strong>%s &mdash; %s</strong></p>%s</div>',
                $issue['level'] === 'error' ? 'error' : 'warning',
                esc_html(MDBBS_GAME_NAME), esc_html($issue['title']), wp_kses_post($issue['body']));
        }
    }
}
