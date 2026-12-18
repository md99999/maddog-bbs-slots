<?php
/**
 * The no-monetary-value notice at the foot of the home and play pages.
 */
if (!defined('ABSPATH')) exit;
// A template: it is included inside a method (MDBBS_Shortcodes::render() or MDBBS_Admin::render()), so its
// variables are local to that method, not globals.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
?>
<div class="mdbbs-panel mdbbs-notice" role="note">
    <p>This game has no monetary value, Players play against other players for high score points to get on the
        <a href="<?php echo esc_url(MDBBS_UI::url('hof')); ?>">Hall of Fame</a> page.</p>
</div>
