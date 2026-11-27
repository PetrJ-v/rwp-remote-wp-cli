# Security

rwp uploads PHP code to a web server and runs WP-CLI there, so security reports are very welcome.

## Reporting a vulnerability

Please report it privately: on GitHub, open the **Security** tab of this repository and click **Report a vulnerability**. Don't open a public issue for it.

Include what you found, how to reproduce it, and which part is affected (the client `rwp`, the agent `agent/rwp-agent.template.php`, or an installer). Once a fix is out, the report can be made public, with credit to you if you want it.

## Supported versions

rwp is at 0.x. Only the latest version on the `main` branch gets fixes.

## What rwp protects against

The agent is the part that faces the internet. While it is on the server:

- It has a random file name and a fresh 256-bit key on each upload. The key never leaves your computer in a request.
- Every request is signed with HMAC-SHA256 and carries a timestamp (±5 min) and a single-use nonce, so a captured request can't be replayed.
- Anything invalid (no signature, a wrong one, an old timestamp, a reused nonce, an expired agent) gets a plain 404, as if the file wasn't there.
- It expires on its own (15 min by default). After that it does nothing and deletes itself on the next request.
- It starts WP-CLI with `proc_open` and an argument list, never through a shell.
- Read-only by default: the agent itself refuses anything that may change the site, unless it was uploaded with `--write`. The check is deny-by-default: an unknown command is refused.
- The downloaded `wp-cli.phar` is checked against the official SHA-512 and kept outside the web root.

## Known limits

These are by design. Reports that show they are worse than described here are still welcome.

- **Who can read the site folder can use the agent.** The key is inside the agent file. Anyone who can read files in the site folder while the agent is alive (another account on a badly isolated shared host, for example) could sign requests until it expires. Keep the time short (`--ttl`) on hosts you don't trust.
- **Use HTTPS.** With an `http://` site URL, requests are still signed, but the output (including `db export`) travels unencrypted.
- **Plain `ftp` sends the password unencrypted.** Prefer `sftp` or `ftps`.
- **`--insecure` turns off certificate checks.** rwp sets it on its own only for `.local`, `.test` and `.localhost` URLs.
- **Your computer holds the keys.** Active sessions (with agent keys) are in `~/.config/rwp/sessions/`, readable only by you. Passwords are in the macOS Keychain or Windows Credential Manager. On Linux they are in `~/.config/rwp/secrets.json` as plain text (mode 600).
- **A leftover agent stays until it is hit or removed.** If a run is cut off, the agent file can stay in the site folder. It is inert after expiry. `rwp <site> cleanup` finds and deletes such files.
- **`--write` is full WP-CLI.** With it, the agent runs whatever WP-CLI command it is given, `eval` included. Treat a write session like SSH access.
