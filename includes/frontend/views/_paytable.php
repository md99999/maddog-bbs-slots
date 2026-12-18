<?php
/**
 * The score table, shared by the home and play pages.
 */
if (!defined('ABSPATH')) exit;
// A template: it is included inside a method (MDBBS_Shortcodes::render() or MDBBS_Admin::render()), so its
// variables are local to that method, not globals.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
// Three of a symbol, as markup that has been through the plugin's own allowlist.
$sym = function ($key, $n = 3) {
    return wp_kses(str_repeat(MDBBS_UI::symbol($key), $n), MDBBS_UI::allowed_html());
};
?>
<div class="mdbbs-table-wrap">
<table class="mdbbs-table mdbbs-paytable">
    <thead><tr><th>Combination</th><th>Score</th></tr></thead>
    <tbody>
        <tr class="mdbbs-pay-jackpot"><td><?php echo wp_kses($sym('jackpot'), MDBBS_UI::allowed_html()); ?></td><td><strong>Progressive Jackpot</strong></td></tr>
        <tr><td><?php echo wp_kses($sym('seven'), MDBBS_UI::allowed_html()); ?></td><td>500x your wager</td></tr>
        <tr><td><?php echo wp_kses($sym('diamond'), MDBBS_UI::allowed_html()); ?></td><td>250x</td></tr>
        <tr><td><?php echo wp_kses($sym('bar'), MDBBS_UI::allowed_html()); ?></td><td>100x</td></tr>
        <tr><td><?php echo wp_kses($sym('bell'), MDBBS_UI::allowed_html()); ?></td><td>50x</td></tr>
        <tr><td><?php echo wp_kses($sym('lemon'), MDBBS_UI::allowed_html()); ?></td><td>10x</td></tr>
        <tr><td><?php echo wp_kses($sym('cherry'), MDBBS_UI::allowed_html()); ?></td><td>3x</td></tr>
        <tr><td>Any pair on the first two reels</td><td>2x</td></tr>
        <tr><td>A Cherry anywhere (with no other win)</td><td>Bonus Spin</td></tr>
    </tbody>
</table>
</div>
<p class="mdbbs-small mdbbs-dim">Every score also earns a Bonus Spin. A Bonus Spin gives you back the spin you just used; the wager is not returned.</p>
