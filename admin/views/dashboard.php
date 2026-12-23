<?php
if (!defined('ABSPATH')) exit;
// A template: it is included inside a method (MDBBS_Shortcodes::render() or MDBBS_Admin::render()), so its
// variables are local to that method, not globals.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
$players = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', MDBBS_DB::t('players')));
$today = count(MDBBS_Player::played_today(1000));
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
$jackpots = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', MDBBS_DB::t('jackpots')));
$ids = get_option('mdbbs_page_ids', []);
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, which have no WordPress API; see MDBBS_DB.
$log = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY id DESC LIMIT %d', MDBBS_DB::t('admin_log'), 15));
$locations = get_registered_nav_menus();
?>
<div class="mdbbs-cards">
    <div class="mdbbs-card">Players<strong><?php echo esc_html(MDBBS_Game::fmt($players)); ?></strong></div>
    <div class="mdbbs-card">Played today<strong><?php echo esc_html(MDBBS_Game::fmt($today)); ?></strong></div>
    <div class="mdbbs-card">Progressive jackpot<strong><?php echo esc_html(MDBBS_Game::fmt(MDBBS_Game::jackpot())); ?></strong></div>
    <div class="mdbbs-card">Jackpots won<strong><?php echo esc_html(MDBBS_Game::fmt($jackpots)); ?></strong></div>
</div>

<?php $mdbbs_issues = MDBBS_Health::issues(); ?>
<div class="mdbbs-box"<?php echo $mdbbs_issues ? ' style="border-left:4px solid #d63638"' : ''; ?>>
    <h2>Install health</h2>
    <p class="description">How this copy of the plugin was installed, and whether that will cause trouble later.
        Installed from <code><?php echo esc_html(MDBBS_Health::folder()); ?></code>.</p>
    <?php if (!$mdbbs_issues) : ?>
        <p style="color:#008a20"><strong>Nothing to report.</strong> The plugin is in the folder updates expect, there is only
            one copy of it, no repository metadata is sitting in your web root, and its files match the list made when the
            release was built.</p>
    <?php else : foreach ($mdbbs_issues as $issue) : ?>
        <h3 style="margin-bottom:4px;color:<?php echo $issue['level'] === 'error' ? '#d63638' : '#996800'; ?>">
            <?php echo esc_html($issue['title']); ?>
        </h3>
        <?php echo wp_kses_post($issue['body']); ?>
    <?php endforeach; endif; ?>
    <p class="description">Building an installable zip from the repository is covered in the plugin's
        <code>README.md</code>, under <em>Building a release zip</em>.</p>
</div>

<div class="mdbbs-box">
    <h2>Game pages</h2>
    <table class="widefat striped">
        <thead><tr><th>Page</th><th>Shortcode</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach (MDBBS_UI::PAGES as $key => $def) :
            $page_id = !empty($ids[$key]) ? (int) $ids[$key] : 0;
            if (!$page_id) {
                $found = get_page_by_path($def[1]);
                $page_id = $found ? (int) $found->ID : 0;
            }
            $page_status = $page_id ? get_post_status($page_id) : false; ?>
            <tr>
                <td><?php echo esc_html($def[0]); ?></td>
                <td><code>[<?php echo esc_html($def[2]); ?>]</code></td>
                <td><?php if ($page_status === 'publish') : ?>
                        <a href="<?php echo esc_url(get_permalink($page_id)); ?>" target="_blank" rel="noopener">View</a>
                    <?php else : ?>
                        <em>missing</em>
                    <?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php echo wp_kses(MDBBS_Admin::form_open('setup_pages'), MDBBS_UI::allowed_html()); ?>
        <p>Creates any missing pages, each holding its shortcode. Pages that already exist with these slugs are kept and renamed
            to the "Maddog BBS Slots - ..." titles.</p>
        <p><label for="mdbbs-menu-location">Add the "<?php echo esc_html(MDBBS_GAME_NAME); ?>" home page to a menu:</label>
            <select id="mdbbs-menu-location" name="menu_location">
                <option value="">Don't add it to a menu</option>
                <option value="block_header">Theme header (block themes such as Twenty Twenty-Five)</option>
                <?php foreach ($locations as $slug => $label) : ?>
                    <option value="<?php echo esc_attr($slug); ?>"><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select></p>
        <p class="description">Only the home page goes in the menu. Players reach Play, the Gazette and the Hall of Fame from the
            game's own navigation bar.</p>
        <?php submit_button('Create pages', 'primary', 'submit', false); ?>
    </form>
</div>

<div class="mdbbs-box">
    <h2>Widgets</h2>
    <p>Add a <strong>Shortcode</strong> block to a sidebar or footer (Appearance &rarr; Widgets, or the Site Editor on block themes) and paste:</p>
    <p><code>[mdbbs-gazette limit=10 compact=1]</code> the progressive and the top 10 scores<br>
        <code>[mdbbs-hof limit=10 compact=1]</code> the Hall of Fame records and the top 10 scores (the old <code>[wpbs-...]</code> names from before the rename still work)</p>
</div>

<div class="mdbbs-box">
    <h2>Recent admin activity</h2>
    <?php if (!$log) : ?>
        <p>Nothing yet.</p>
    <?php else : ?>
        <table class="widefat striped">
            <thead><tr><th>When</th><th>Who</th><th>What</th></tr></thead>
            <tbody>
            <?php foreach ($log as $row) :
                $u = get_userdata($row->user_id); ?>
                <tr>
                    <td><?php echo esc_html($row->created_at); ?></td>
                    <td><?php echo $u ? esc_html($u->user_login) : '<em>system</em>'; ?></td>
                    <td><?php echo esc_html($row->message); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
