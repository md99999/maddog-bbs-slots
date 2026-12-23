=== Maddog BBS Slots ===
Tags: game, slots, leaderboard, bbs, door game
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.9.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A turn-based progressive slot machine score game for WordPress, in the spirit of the old BBS door games. No cash value.

== Description ==

Pull up a stool at the machine. Every player gets a handful of spins a day, a bankroll that carries over for good, and a shot at a progressive jackpot that grows with every pull of the handle until somebody lines up three Jackpots. The Gazette reports the day's play and the Hall of Fame keeps the records.

The game is played in the browser through ordinary WordPress pages. Players sign in to your site, choose a player name and play.

**Credits have no cash value and depict a game score only.** Nothing can be bought, won, sold or redeemed for money or prizes. This is a score-keeping game, not gambling.

* A few spins a day, with unused days caught up for up to a week.
* A progressive jackpot shared by every player.
* The Gazette: who played today, big wins, promotions and jackpots.
* The Hall of Fame: record spins, longest streaks, monthly leaders and the first player to reach each rank.
* Shortcodes for the home, Play, Gazette and Hall of Fame pages, and compact Gazette and Hall of Fame widgets.
* Admin screens for settings, players and the daily maintenance job.

Full documentation, including installation, the system cron option and security notes, is in README.md in the plugin folder and at https://github.com/md99999/maddog-bbs-slots.

You install and run this plugin at your own risk. Report security problems privately as described in SECURITY.md.

== Installation ==

1. In wp-admin, go to Plugins, Add New, Upload Plugin, and upload the release zip.
2. Activate Maddog BBS Slots.
3. Open Maddog BBS Slots, Dashboard, and create the game pages.

== Changelog ==

= 1.9.0 =
* Tamper detection: every release zip carries checksums.json, the SHA-256 of each file, and Install health warns when an installed file has been changed, removed or added.
* Releases are signed. tools/verify-install.php, in the GitHub repository, checks a copy of the installed plugin against the signed release from your own computer.
* Install health warns when the WordPress file editors are switched on.
* New Hardening section in README.md.

= 1.8.2 =
* Security hardening from WordPress Plugin Check and the WordPress Coding Standards security sniffs: every database query names its tables through prepared identifier placeholders, the plugin's own HTML is echoed through an allowlist, posted fields are sanitized where they are read, and the CLI maintenance script is guarded against web requests.
* New health check: warns when development files (the GitHub workflow, Composer and coding standards files, tests) are installed with the plugin.
* Release zips no longer include .htaccess; installs from a git clone keep it.
