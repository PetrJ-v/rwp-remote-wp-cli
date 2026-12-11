# rwp — remote WP-CLI without SSH

[![checks](https://github.com/PetrJ-v/rwp-remote-wp-cli/actions/workflows/checks.yml/badge.svg)](https://github.com/PetrJ-v/rwp-remote-wp-cli/actions/workflows/checks.yml)

Runs real WP-CLI on a WordPress site that you can reach only by FTP. `rwp` uploads a
temporary PHP agent with a fresh key, sends it signed HTTPS requests, streams the
output back, and deletes the agent when the task is done.

## Why

Many WordPress sites live on hosting that gives you SFTP or FTP but no SSH: cheap shared hosting, managed plans, a client's old server. WP-CLI needs a shell, so on those sites you are left with wp-admin, phpMyAdmin and copying files by hand. `rwp` gives you real WP-CLI there anyway, with nothing installed on the site for good.

Use it to:
- check a site you've just been handed: plugin and theme versions, `wp core verify-checksums`, users, cron, options;
- flush caches, run updates, deactivate a broken plugin, reset a password (with `--write`);
- export the database to your computer (`db export -`) and pull files (`get -r`) to build a local copy;
- let an AI coding agent such as Claude Code work on a site that has no SSH, read-only unless you allow writes.

How it compares:
- **`wp --ssh=` and WP-CLI aliases** need SSH. `rwp` needs only SFTP/FTP and HTTPS.
- **Management plugins and dashboards** stay installed on the site and usually go through a third-party service. `rwp` leaves nothing behind (`cleanup` removes even the cache), and the only parties are your computer and the site.
- **A PHP file manager or web shell** stays on the server and waits for anyone who finds it. The `rwp` agent lives for minutes, answers only signed requests, and is read-only unless you upload it with `--write`.

What the host needs: PHP 7.4+ with `proc_open` allowed, a PHP CLI binary (or `wp` on the account's PATH), and outbound HTTPS once to download `wp-cli.phar` if the host has no usable WP-CLI. `rwp NAME probe` checks all of this. What you need: Python 3.9+, and the system `sftp` for the SFTP transport.

## Install

### With an AI agent (recommended)

Get this folder onto the computer (`git clone https://github.com/PetrJ-v/rwp-remote-wp-cli.git`, or copy the whole folder with `.git`). Then tell your AI coding agent (Claude Code, Codex, Gemini CLI, Cursor, Copilot, …):

```
Install rwp following <path to the rwp folder>/INSTALL.md
```

The agent asks where rwp should live, puts the folder there, runs the installer, checks it, and helps you bring over your sites. Passwords are never typed in chat: for sites with a password login, the agent asks you to run `rwp site add <name>` in the terminal yourself. [INSTALL.md](INSTALL.md) is the step list it follows.

rwp is a plain command-line tool, so it works with any agent that can run shell commands. `rwp guide` prints the rules an agent needs (read-only by default, no passwords in chat, `cleanup` at the end). The installer writes them into the global instruction file of each agent it finds: Claude Code (`~/.claude/CLAUDE.md`), Codex (`~/.codex/AGENTS.md`) and Gemini CLI (`~/.gemini/GEMINI.md`). For other agents, add one line to their global rules: *For WordPress sites without SSH, use the `rwp` command. Run `rwp guide` first and follow it.*

### By hand

Put this folder anywhere you keep it and run its installer:

```
sh install/install.sh                                                  # macOS, Linux
powershell -NoProfile -ExecutionPolicy Bypass -File install\install.ps1   # Windows
```

It puts `rwp` in `~/.local/bin`, puts that folder on PATH and adds the rwp section for the AI agents it finds (pick them yourself with `--agents claude,codex,gemini` or `all`; on Windows `-Agents`). It is safe to run again; after moving the folder, run it again from the new place. If it says PATH changed, open a new terminal (or restart VS Code).

## Quick start

> [!TIP]
> **One command is all the setup you need:**
>
> ```
> rwp site add
> ```
>
> It asks for the site's address and SFTP/FTP login step by step, then checks that it can log in and find WordPress.

Then run WP-CLI on the site, using the short name you gave it:

```
rwp mysite -- plugin list
```

That's it. Everything below is reference.

## Usage

```
rwp site add client-live --url https://www.example.com \
    --ftp-host sftp.example.com --ftp-user deploy --remote-dir public_html  # site add without questions (sftp is the default)
rwp client-live probe                         # what the host allows
rwp client-live -- plugin list                # one-shot: upload → run → delete
rwp client-live --write -- cache flush        # writes need --write
rwp client-live -- db export - > live.sql     # binary-safe streaming to stdout

rwp client-live up --write --ttl 30           # keep an agent up for a series of commands
rwp client-live -- option get home
rwp client-live down

rwp client-live cleanup                       # done with the site: remove wp-cli.phar and leftover agents too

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
- Each file's size is checked after the transfer. Failures are listed and the exit code is 1.
- `--jobs N` (1 to 8, default 4) sets how many connections work at once, over `sftp` and `ftp`/`ftps`. SFTP and FTP move one file at a time per connection, and every file costs several round trips to the server however small it is, so a tree of small files is limited by latency, not bandwidth. Several connections hide that: a plugin with 5,400 small files took about 40 minutes over one connection and 5 over eight (60 ms to the server). Over sftp the tree is listed one level at a time, with each level's folders split over the same connections.
- Some servers limit how many connections may log in at once (OpenSSH drops those beyond `MaxStartups`, 10 by default) or how many one FTP user may hold. Listings that were refused are retried. Files that did not come through are transferred again over as many connections as the server accepted. If a host still complains, use `--jobs 1`.
- For thousands of files, a server-side archive is faster still: with `--write`, `rwp NAME -- eval` can build a zip outside the web root with PHP's `ZipArchive`, then `get` downloads it as one file (delete it afterwards).

### What stays on the server
- **The agent** (`rwp-<random>.php` in the site folder, or in `wp-content`; see below) is deleted after every command, or at `down`. If a run is cut off (lost connection, Ctrl+C, the laptop sleeps), it can stay behind. It is inert then: once it expires (15 min by default) it answers every request with 404 and deletes itself on the first hit. `cleanup` also finds such leftovers in the site folder and in `wp-content` and deletes them (over `sftp`, `ftp`/`ftps` and `local`; with `manual`, check the folder yourself).
- **`wp-cli.phar`**, if the host's own WP-CLI was unusable. It sits in the system temp dir outside the web root, so it can't be reached from the web, and it saves a re-download every time. Once it is 30 days old, the agent compares it with the official build's SHA-512 and downloads a new build if there is one. The temp dir is shared with other users of the server, so the agent uses the cached phar only if its folder and file belong to the site user and nobody else can write to them. Otherwise it downloads a fresh, checked copy for that run and `probe` says why.
- `rwp NAME cleanup` removes all of it: the phar, every rwp temp dir owned by the site user (never a symlink), leftover agents and the current agent. Run it when you are done with a site.

`--url` is the URL of the folder that holds `wp-load.php`, and `--remote-dir` is the same folder as seen over FTP.

### When the WordPress root is not writable
Some hosts make the WordPress root owned by root and leave only `wp-content` writable by the site user. Then the upload to the root fails, and rwp uploads the agent to `wp-content/` instead. The agent finds WordPress one folder up, so WP-CLI works as usual. rwp saves the folder as the site's `agent_dir` and goes straight there next time. To set it yourself, run `rwp site add NAME --agent-dir wp-content`; to go back to the root, run `--agent-dir ""`. It must be a folder directly inside the WordPress root that runs PHP from the web.

## Transports
- `ftp` / `ftps` upload and delete automatically. The password is stored in the macOS Keychain (service `rwp`), in Windows Credential Manager (entries `rwp:<site>:…`), or on other systems in `~/.config/rwp/secrets.json` (plain text, mode 600).
- `sftp` (file transfer over SSH) uses the system `sftp`. It authenticates with `--ssh-key`, ssh-agent or the stored password; the password goes through `SSH_ASKPASS`, never through argv. `--ftp-host` may be an alias from `~/.ssh/config`. New host keys are accepted on first use.
- `manual` writes the agent to `~/.config/rwp/outbox/<site>/` and waits for you to upload it.
- `local` copies the agent into a local WordPress root, for testing against Local sites. `.local`/`.test` domains get `--insecure` automatically because their certificates are self-signed.

### Import from FileZilla

If the site is already in FileZilla, export it (Site Manager → right-click the site → Export, or File → Export) and give the file to `site add`:

```
rwp site add client-live --url https://www.example.com --filezilla ~/Desktop/client-live.xml
```

rwp takes the host, port, protocol, user name and password (or SSH key file) from the file, then finds the WordPress folder itself (see below). Only the site URL is left to type. The password goes straight into the password store. A file with several servers, such as FileZilla's own `sitemanager.xml`, asks which one to use; pick it ahead with `--filezilla-name "Server name"`. Options given on the command line win over the file.

FileZilla protocols map like this: SFTP → `sftp`, FTP with explicit TLS (and "use TLS if available") → `ftps`, plain FTP → `ftp`. Implicit FTPS (port 990) is not supported. A password locked by a FileZilla master password can't be read; then rwp asks for it.

### The WordPress folder

You don't have to know where WordPress is on the server. When you add a new site without `--remote-dir`, rwp logs in and looks for `wp-load.php` in:

- the login folder;
- `public_html`, `www`, `htdocs`, `httpdocs`, `html`, `public`, `web` inside it;
- `domains/*/public_html` (DirectAdmin and similar hosts).

With `--filezilla`, the server's default folder from FileZilla is searched the same way, first. If WordPress is in one place, rwp uses it. If it is in several, rwp asks which one; without a terminal it stops and lists them, so pick one with `--remote-dir`. If it finds nothing, it asks for the folder as before.

Running `rwp site add NAME` again edits the site, with the current values offered as defaults; it doesn't search again unless you pass `--filezilla`. After saving, `site add` logs in and checks that `wp-load.php` is in the chosen folder.

## Windows
- Needs Python 3.9+ from python.org (it installs the `py` launcher). `install\install.ps1` writes `rwp.cmd` (cmd, PowerShell) and `rwp` (Git Bash) to `%USERPROFILE%\.local\bin` and puts that folder on the user PATH. The folder path must be readable in cmd's code page (on English Windows: Latin letters only).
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

Known limits and how to report a vulnerability: [SECURITY.md](SECURITY.md).

## Files
- `rwp`: the client (Python 3.9+, standard library only).
- `LICENSE`: MIT. `SECURITY.md`: what the agent protects against, known limits, reporting. `CONTRIBUTING.md`: rules and how to check a change.
- `.github/workflows/checks.yml`: GitHub Actions checks (syntax, installers on macOS/Linux/Windows, the Windows end-to-end test).
- `install/`: the installers (`install.sh` for macOS/Linux, `install.ps1` for Windows), `agent-guide.md` (the rules `rwp guide` prints) and `agent_section.py`, which both installers use to write those rules into the agents' instruction files. `INSTALL.md`: the steps an agent follows.
- `rwp.cmd`: launcher for Windows (uses `py -3`, or `python` if the launcher is missing).
- `tests/windows_transports.py`: end-to-end test of the file commands over SFTP, FTP, FTPS and `local` on Windows, against throwaway servers on 127.0.0.1. Run it with `py -3 tests\windows_transports.py`.
- `agent/rwp-agent.template.php`: the agent (PHP 7.4+).
- Config, sessions and logs: `~/.config/rwp/` (override with `RWP_CONFIG`).

## Planned
- A built-in fallback command set for hosts where `proc_open` is disabled.
