# Security Policy

> **Found a security issue? Please email [sysop@maddogproductions.online](mailto:sysop@maddogproductions.online).**
> If you find any security problem in Maddog BBS Slots, however small, report it privately to that address
> rather than opening a public issue or posting it anywhere else.

## Reporting a vulnerability

Please report security problems privately, by email, rather than opening a public issue:

**sysop@maddogproductions.online**

Please do not post the details publicly until a fix is available, so that sites running the game
are not exposed in the meantime.

### What to include

- what the problem is, and what an attacker could do with it
- the steps to reproduce it, ideally with the exact request, URL or form involved
- the plugin version (shown on the Plugins screen and in the game's footer)
- WordPress and PHP versions, and anything unusual about the site
- whether the attacker needs to be signed in, and with what role
- any proof-of-concept code, patch or suggested fix you have

### What to expect

This is a hobby project maintained by one person, so please be patient. The aim is to acknowledge
a report within a week, agree what the problem is and how serious it is, fix it and release a new
version, and credit you in the release notes if you would like that. No bounty is offered.

## How input is handled

For anyone auditing the plugin, this is the approach it takes. It is not a claim that the code is
flawless: it is what to check, and where a mistake would most likely be.

- **A player can send only two things:** a player name and a wager.
  - The **player name** goes through `sanitize_text_field()`, is limited to 3 to 20 characters, and
    must match a whitelist of letters, numbers, spaces, dots, dashes and underscores. Names that could
    pass for staff or the game (admin, sysop, moderator and the like) are refused. It is stored once
    and never changed by the player.
  - The **wager** must be plain digits (so `5000 OR 1=1` or `1e3` is refused rather than cast) and
    one of the fixed values in `MDBBS_Game::BETS`; anything else is refused.
- **Every game action carries a WordPress nonce**, checked before anything happens, and requires a
  signed-in user. The spin is a POST to `admin-ajax.php` (`wp_ajax_` only, so never for visitors who
  are not signed in), with a plain form POST as the fallback when JavaScript is off.
- **The server decides every spin** with `random_int()`. The browser only animates the result it is
  sent, so nothing a player sends can choose the symbols or the score.
- **Posted fields are read through one helper** that discards anything which is not a scalar.
- **Every SQL statement goes through `$wpdb->prepare()`**, table names included: they come from a
  fixed list and are passed as `%i` identifiers, so they are quoted too. Values are never
  concatenated into SQL. The tests run every query path against a table prefix MySQL only accepts
  quoted, so a table name concatenated in by mistake fails the build.
- **Posted fields are sanitized where they are read**, and every handler runs only after its nonce
  and capability checks.
- **Output is escaped at the point of printing** with `esc_html()`, `esc_attr()` or `esc_url()`. The
  plugin's own HTML helpers are echoed through `wp_kses()` with an allowlist that has no script,
  style or event-handler attributes. The
  JavaScript builds the reels with `textContent`, never `innerHTML`.
- **No file paths come from user input.** The only dynamic `include` statements use keys from fixed
  lists of pages and admin screens, so directory traversal and file inclusion have nothing to act on.
- **Every folder has an empty `index.php`** and every PHP file exits when loaded directly, so the
  plugin's files cannot be listed or run on their own over the web.
- **Nothing but PHP, CSS and JavaScript needs protecting by the server.** The database schema is a
  PHP file (`sql/schema.php`) that exits when loaded directly, so it is never served on Apache or
  nginx alike; earlier versions shipped it as `sql/install.sql`, which a server that ignores
  `.htaccess` would hand out. The schema holds no data, passwords or site details (the table prefix
  is a placeholder) and is public in the repository anyway, but there is no reason to serve it. The
  Install health panel warns if an old `install.sql` is still on the server. The Markdown files and
  the license are public documentation.
- **No shell, `eval()`, `unserialize()` or dynamic code execution** anywhere in the plugin.
- **Admin functions require `manage_options`** plus their own nonce, and are logged.
- **Redirects are validated** with `wp_validate_redirect()` and `wp_safe_redirect()`.
- **Bankroll, spin and jackpot changes are atomic** single UPDATE statements with the guard in the
  WHERE clause, so a double-submitted spin cannot spend the same spin or credits twice, two players
  cannot both collect the same jackpot, and nobody receives two bailouts or top-ups in a day.

## Release integrity

Release zips carry `checksums.json`, the SHA-256 of every file, signed with the maintainer's Ed25519 key.
The public key is `tools/release-signing-key.pub`; the secret key never leaves the maintainer's computer.
Check an installed copy with `tools/verify-install.php`, from a different computer than the one the site
runs on. See "Hardening" in [README.md](README.md).

## In scope

- a game action that works without being signed in, or for the wrong player
- one player affecting another's bankroll, spins or name
- SQL injection, cross-site scripting, cross-site request forgery, path traversal, file inclusion,
  or a missing capability check
- an administrator-only function reachable by someone who is not an administrator
- a way to gain spins or credits, or to choose a spin's result, that the game's rules do not permit

## Out of scope

- vulnerabilities in WordPress core, other plugins, themes, PHP, MySQL or the web server
- anything that requires an administrator account to exploit
- missing hardening on the site around the plugin, such as weak passwords or no HTTPS
- denial of service through sheer volume of requests

## Supported versions

Only the latest release is supported. Please update before reporting a problem.

## No warranty

As set out in the [README](README.md) and the [GNU General Public License v2](LICENSE), this
software is provided **as is, without warranty of any kind**. You install and run it at your own
risk, and the author accepts no responsibility or liability for any loss, damage or compromise
arising from its use.

## Contact

If you find any security issue in Maddog BBS Slots, please email **sysop@maddogproductions.online**.
