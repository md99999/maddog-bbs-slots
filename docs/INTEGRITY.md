# Tamper detection

Three pieces work together:

| Piece | Where it runs | What it does |
|---|---|---|
| **Signed file list** | your computer, when you build a release | `tools/build-zip.php` puts `integrity.json` (the SHA-256 of every file) in the zip, and signs it with your private key (`integrity.json.sig`, Ed25519) |
| **Integrity checker** | the server, from its own cron job, outside the web root | `tools/integrity-check.php` verifies the signature with your public key, compares every installed file, and emails you about anything changed, missing or added |
| **Install health** | wp-admin | the same comparison without the signature. Catches accidents and careless tampering; someone who can edit the plugin can also edit this check |

It detects changes. It does not prevent them: see [File permissions](#file-permissions) for that.

## 1. Make the signing key (once, on your own computer)

Do this on the computer where you build releases, **never on the web server**. Choose a folder that is
not in a git repository, and preferably not synced to a cloud drive:

```bash
php tools/integrity-key.php /path/to/private/folder/mdbbs-signing.key
```

It asks for a passphrase (12 characters or more) and writes two files:

- `mdbbs-signing.key`: the **private key**, encrypted with the passphrase. Never commit it, email it or
  copy it to the server. Back it up offline.
- `mdbbs-signing.key.pub`: the **public key**. This one goes on the server. It is not a secret.

Note the fingerprint it prints. Each signed build prints it too, so you can see they match.

PHP needs the `sodium` extension. With the winget PHP on Windows, add
`-d extension_dir="<php folder>\ext" -d extension=sodium` (and `-d extension=zip` for the build) after
`php`. If your terminal cannot hide the passphrase, the script says so before you type it.

## 2. Sign each release

From a clean checkout of the commit you are releasing:

```bash
php tools/build-zip.php --sign-key=/path/to/private/folder/mdbbs-signing.key
```

It refuses to sign if anything is uncommitted or not tracked by git, so read what you are
releasing first: the signature vouches for whatever is in the commit. Without `--sign-key` the zip still has
the list, which is enough for Install health but not for the checker. `git archive` makes neither.

Install the signed zip before going on to step 3.

## 3. Set up the checker on the server

You need `tools/integrity-check.php` from the repository and your `.pub` file. Both must sit outside the web
root, where the web server's user cannot change them.

### With root access (recommended)

A separate user runs the check. It can read the plugin but change nothing except its own state folder:

```bash
sudo useradd --system --home-dir /opt/mdbbs-integrity --shell /usr/sbin/nologin mdbbscheck
sudo install -d -o root -g root -m 755 /opt/mdbbs-integrity
sudo install -o root -g root -m 644 integrity-check.php mdbbs-signing.key.pub /opt/mdbbs-integrity/
sudo install -d -o mdbbscheck -g mdbbscheck -m 700 /opt/mdbbs-integrity/state
```

Then create `/etc/cron.d/mdbbs-integrity` with this, as **one line**, using your own paths and address:

```
17 * * * * mdbbscheck /usr/bin/php /opt/mdbbs-integrity/integrity-check.php --plugin=/path/to/wordpress/wp-content/plugins/maddog-bbs-slots --public-key=/opt/mdbbs-integrity/mdbbs-signing.key.pub --state-dir=/opt/mdbbs-integrity/state --email=you@example.com
```

### On shared hosting

Make a folder in your home directory, beside `public_html` and not inside it, with a `state` folder in it.
Copy the two files there and add the same line to your crontab, without the `mdbbscheck` user name.

**This is weaker.** On most shared hosting, PHP on the website runs as the same user that owns your
crontab and home folder, so someone who breaks in through the website could alter the checker too. It
still catches automated attacks that only touch the web folders. The checker prints a note when it and the plugin
have the same owner.

### Try it

Run the same command by hand, as the user cron will use, first with `--test-email` added, to see that mail arrives (look in
the spam folder; `--from=` sets the sender), and then with `--verbose`:

```bash
sudo -u mdbbscheck php /opt/mdbbs-integrity/integrity-check.php --plugin=... --public-key=... --state-dir=... --verbose
```

It should say that all files match. To see an alert, add an empty file to the plugin folder, run it again,
and delete the file.

## What to expect afterwards

- **All well:** silence. Nothing tells you if cron itself stops, so look at `state/last-run.json` now and
  then: it holds the time (UTC) of the last completed check.
- **After an update:** one email saying the checker now follows the new version. If you did not update the
  plugin, somebody else did.
- **Something changed:** an email at once, again each day until it is fixed, and one more when it is.
- **The check could not run** (a missing key, say): an email too. Exit status 2, rather than 1 for a mismatch.
- **Going back to an older release:** reported, because putting back an old version with a known hole
  is a real attack. If it was you, run the command once with `--trust-installed`.
- **A file your host adds**, such as `error_log`: add `--ignore=error_log`. It takes exact paths only, and
  never hides a change to one of the plugin's own files.

Before alerting it waits 30 seconds and looks again, so an update in progress is not reported.

## If you get an alert you cannot explain

1. Keep a copy of the plugin folder, and your access logs, before changing anything.
2. Reinstall from a release zip you have checked, with **Replace current with uploaded**.
3. Look over the rest of the site: `wp core verify-checksums` and `wp plugin verify-checksums --all` (WP-CLI)
   cover WordPress and plugins from WordPress.org. Check for administrators you do not recognise.
4. Change the site's passwords, and the salts in `wp-config.php`.

## If the private key is lost or exposed

Make a new one (step 1), sign a new release with it, install that, replace the `.pub` file on the
server, and run the checker once with `--trust-installed`. Releases signed with the old key are then refused.

## What this does not catch

- Changes to WordPress itself, your theme, other plugins, `wp-config.php` or the database.
- A change made and undone between two runs.
- An attacker with root, or with the user the checker runs as.
- Anything wrong in the commit you sign.

## File permissions

Detection comes after the fact. To stop a web exploit changing the plugin at all, make its files owned
by a user other than the one PHP runs as, and not writable by it:

```bash
sudo chown -R root:root /path/to/wordpress/wp-content/plugins/maddog-bbs-slots
sudo chmod -R u=rwX,go=rX /path/to/wordpress/wp-content/plugins/maddog-bbs-slots
```

The tradeoff is that updating from wp-admin stops working for this plugin until you change it back, or you
update it from the command line instead.
