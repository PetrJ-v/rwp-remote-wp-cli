# rwp — remote WP-CLI without SSH

Runs real WP-CLI on a WordPress site that you can reach only by FTP. `rwp` uploads a
temporary PHP agent with a fresh key, sends it signed HTTPS requests, streams the
output back, and deletes the agent when the task is done.

```
rwp site add                                  # asks step by step, then checks the login
rwp site add client-live --url https://www.client.com \
    --ftp-host sftp.client.com --ftp-user deploy --remote-dir public_html  # same, as options (sftp is the default)
rwp client-live probe                         # what the host allows
rwp client-live -- plugin list                # one-shot: upload → run → delete
rwp client-live --write -- cache flush        # writes need --write
rwp client-live -- db export - > live.sql     # binary-safe streaming to stdout

rwp client-live up --write --ttl 30           # keep an agent up for a series of commands
rwp client-live -- option get home
rwp client-live down

rwp client-live cleanup                       # done with the site: remove the cached wp-cli.phar too

rwp client-live ls wp-content/uploads         # files: no agent, straight over the transport
rwp client-live get wp-config.php ./backup/   # download one file (or "-" for stdout)
rwp client-live put fix.css wp-content/themes/x/ --write   # upload one file; writes need --write

rwp client-live get -r wp-content/themes/x ./site --exclude node_modules   # folder → ./site/x
rwp client-live put -r ./build/x wp-content/themes --write --dry-run       # preview the upload
```

`ls`, `get` and `put` don't use the agent. They work over `sftp`, `ftp`/`ftps` and `local`, with paths relative to the site's folder (`--remote-dir`) unless absolute. A single-file `get` or `put` refuses to overwrite an existing file unless you add `--force`, and checks the size after the transfer.

With `-r`, a folder is copied **into** the target folder (default: the current folder for `get`, the site's folder for `put`):
- A file that already exists with the **same size** counts as unchanged and is skipped, so a rerun resumes an interrupted copy. A file with a different size stops the whole run before anything is copied. `--force` copies every file again, including same-size ones (use it when a change didn't alter the size).
- `--dry-run` lists what would be copied. `put -r --dry-run` doesn't need `--write`.
- `--exclude PAT` (repeatable) is a glob matched against the relative path and the bare name, so `node_modules`, `*.map` or `cache/*` all work. An excluded folder isn't descended into.
- Symlinks are skipped and listed. Empty folders are created.
- Each file's size is checked after the transfer. Failures are listed and the exit code is 1. Over sftp, the tree is listed one level per connection.

Between commands, only the downloaded `wp-cli.phar` stays on the server (if the host's own WP-CLI was unusable). It sits in the system temp dir outside the web root, so it can't be reached from the web, and it saves a re-download every time. `cleanup` removes it, every rwp temp dir owned by the site user and the agent, so nothing from rwp is left.

`--url` is the URL of the folder that holds `wp-load.php`, and `--remote-dir` is the same folder as seen over FTP.

## Transports
- `ftp` / `ftps` upload and delete automatically. The password is stored in the macOS Keychain (service `rwp`), in Windows Credential Manager (entries `rwp:<site>:…`), or on other systems in `~/.config/rwp/secrets.json` (plain text, mode 600).
- `sftp` (file transfer over SSH) uses the system `sftp`. It authenticates with `--ssh-key`, ssh-agent or the stored password; the password goes through `SSH_ASKPASS`, never through argv. `--ftp-host` may be an alias from `~/.ssh/config`. New host keys are accepted on first use.
- `manual` writes the agent to `~/.config/rwp/outbox/<site>/` and waits for you to upload it.
- `local` copies the agent into a local WordPress root, for testing against Local sites. `.local`/`.test` domains get `--insecure` automatically because their certificates are self-signed.

Running `rwp site add NAME` again edits the site, with the current values offered as defaults. After saving, `site add` logs in and checks that `wp-load.php` is in the chosen folder.

## Windows
- Needs Python 3.9+ from python.org (it installs the `py` launcher). Put this folder on `PATH` and run `rwp …`: `rwp.cmd` starts the client.
- `sftp` uses the OpenSSH client that ships with Windows 10/11. Password login needs OpenSSH 8.4+ (`ssh -V`), because the password is passed through `SSH_ASKPASS_REQUIRE`. With an older version, use an SSH key or ssh-agent.
- Passwords are kept in Windows Credential Manager. It is available only in a session with a password logon (a normal desktop session). In an SSH session that logged in with a key, saving a password fails; use an SSH key for the site there.
- Output sent to a pipe or a file is UTF-8 (the console shows Unicode directly).
- `db export - > dump.sql`: run it from `cmd.exe` or PowerShell 7.4+. Windows PowerShell 5.1 re-encodes redirected output and corrupts the dump.

## How WP-CLI runs on the host
The agent starts WP-CLI with `proc_open` (an argv array, no shell):
1. `system`: a `wp` already on the account's PATH;
2. `phar`: a PHP CLI binary (one matching the site's PHP version is preferred) plus `wp-cli.phar`. The phar is downloaded once from the official wp-cli builds, checked against its SHA-512, and cached in the system temp dir, outside the web root.

Use `--runner system|phar` to force one. If the host disables `proc_open`, the agent cannot start WP-CLI; `probe` reports this.

## Security
- The agent has a random file name and a fresh 256-bit key on each upload, and expires on its own (default 15 min). After expiry it deletes itself on the next hit.
- Each request is signed with HMAC-SHA256 and carries a timestamp (±5 min) and a single-use nonce, so a captured request can't be replayed. The key is never sent. Anything invalid gets a plain 404.
- Read-only by default: a conservative deny-by-default check of the command. `eval`, `shell`, `db query/import/reset`, `search-replace` without `--dry-run`, `--exec`/`--require` and anything with a write verb are refused unless the agent was uploaded with `--write`.
- `db export` in read-only mode is allowed only to stdout (`-`), never to a file on the server.
- Every command is logged locally in `~/.config/rwp/log/<site>.log`.
- The unconfigured template in this folder is inert (404).

## Files
- `rwp`: the client (Python 3.9+, standard library only).
- `rwp.cmd`: launcher for Windows (uses `py -3`, or `python` if the launcher is missing).
- `tests/windows_transports.py`: end-to-end test of the file commands over SFTP, FTP, FTPS and `local` on Windows, against throwaway servers on 127.0.0.1. Run it with `py -3 tests\windows_transports.py`.
- `agent/rwp-agent.template.php`: the agent (PHP 7.4+).
- Config, sessions and logs: `~/.config/rwp/` (override with `RWP_CONFIG`).

## Planned
- `rwp NAME sync`: pull DB and uploads into a Local site (port of `sobold-2026/sync-from-live`), with a pure-PHP DB export for hosts without `mysqldump`.
- A built-in fallback command set for hosts where `proc_open` is disabled.
