# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

`rwp` runs real WP-CLI on WordPress sites reachable only by SFTP/FTP (no shell). The client uploads a temporary PHP agent with a fresh key, sends it HMAC-signed HTTPS requests, streams the output back, then deletes the agent. README.md is the user-facing reference (usage, transports, security model, planned work).

Two files make up the whole tool:
- `rwp`: the client. One Python 3.9+ script, **standard library only** (no dependencies, no packaging). Symlinked from `~/.local/bin/rwp`, so edits take effect right away.
- `agent/rwp-agent.template.php`: the agent, PHP 7.4+. It must stay a single self-contained file that runs on cheap shared hosts.

Installing on a new computer: `install/install.sh` (macOS/Linux) and `install/install.ps1` (Windows) put `rwp` in `~/.local/bin`, put it on PATH and call `install/agent_section.py`. That script imports the client, takes `agent_guide()` (what `rwp guide` prints: `install/agent-guide.md` with this computer's details) and writes it between `<!-- rwp:begin -->`/`<!-- rwp:end -->` markers into the global instruction file of each agent whose folder exists: `~/.claude/CLAUDE.md`, `$CODEX_HOME`/`~/.codex/AGENTS.md`, `~/.gemini/GEMINI.md` (`--agents`/`-Agents` picks them explicitly and creates the folders). rwp must keep working with any agent that runs shell commands, so nothing in the client may depend on a particular agent. `INSTALL.md` is the step list an agent follows. Keep both installers idempotent, and update `agent-guide.md` when usage that agents rely on changes. On Windows the installer writes `rwp.cmd` in the OEM code page (cmd.exe reads batch files in it) and an `rwp` sh script for Git Bash that sets `MSYS_NO_PATHCONV=1`, so `/remote/paths` aren't turned into `C:/…`. Keep `install.ps1` ASCII (PowerShell 5.1 reads BOM-less files as ANSI) and don't put double quotes in arguments to native programs (5.1 drops them).

## Development

There is no build step or linter. GitHub Actions (`.github/workflows/checks.yml`) checks the Python 3.9 grammar of the client, `php -l` of the agent on PHP 7.4 and 8.4, both installers (macOS, Linux, Windows with cmd/PowerShell/Git Bash) and runs `tests/windows_transports.py` (it passes on GitHub's Windows runner, Credential Manager included). Branch protection on `main` requires all five job names of `checks.yml` as status checks (the owner can still push directly; force pushes and deleting `main` are blocked). `main` requires linear history, and the repo allows only squash merging (commit title = PR title, body = PR description; branches are deleted after merge). So write the PR title as the commit subject, and open every PR against `main`: if one PR builds on another, rebase it onto `main` and change its base after the first is merged, or it merges into the old branch instead of `main`. If you rename, add or remove a job, update the list too: `gh api repos/PetrJ-v/rwp-remote-wp-cli/branches/main/protection` shows it, and a PUT to the same path changes it. Otherwise pull requests wait forever for a check that never runs. `CONTRIBUTING.md` is the human version of the rules here; keep the two in step. The end-to-end test `tests/windows_transports.py` checks the file commands and transports and runs on Windows only. It needs `pip install asyncssh pyftpdlib pyopenssl` and a password-logon session; see its docstring. Check other changes by hand:

```
python3 -m py_compile rwp                     # syntax check the client
php -l agent/rwp-agent.template.php           # syntax check the agent
rwp site add test --transport local --local-dir "<WP root>" --url https://<site>.local
rwp test probe
rwp test -- option get home                   # read-only path
rwp test --write -- cache flush               # write path
rwp test cleanup
```

The `local` transport copies the agent into a LocalWP site's WordPress root (under `~/Local Sites/<site>/app/public`); `.local`/`.test` URLs get `--insecure` automatically. Use a Local site for testing, never a client live site.

Env overrides: `RWP_CONFIG` (config dir, default `~/.config/rwp/`) and `RWP_TEMPLATE` (agent template path). Point `RWP_CONFIG` at a scratch dir to test without touching real site config.

## Architecture

**Session lifecycle (client).** `up()` fills the template's three placeholders (`__RWP_KEY__`, `__RWP_EXPIRES__`, `__RWP_MODE__`; each must occur exactly once), writes the session to `~/.config/rwp/sessions/<site>.json` *before* uploading (so `down` can always clean up), uploads under a random `rwp-<hex>.php` name, then pings. If the upload fails (no write permission), `up()` tries `wp-content/` (`FALLBACK_AGENT_DIR`) and saves the folder that worked as the site's `agent_dir`; with `agent_dir` set, only that folder is used. The session's `file` is then relative to the site folder (`wp-content/rwp-….php`), and the transports split it into folder and name. The agent's `rwpWpRoot()` looks for `wp-load.php` in its own folder and one level up, and uses that for `--path`, the working dir and `probe`. `down()` sends a `destroy` request and also deletes the file through the transport, checking it is gone. A one-shot `rwp NAME -- …` does up → run → down in a `try/finally`. `up`/`down` keep one agent alive across commands; `cmd_target` reuses a live session if there is one.

**Transports.** `transport_list/put/delete` dispatch on `site["transport"]`: `sftp` (shells out to system `sftp` in batch mode; passwords via `SSH_ASKPASS`, never argv), `ftp`/`ftps` (`ftplib`), `local` (file copy) and `manual` (writes to `~/.config/rwp/outbox/` and waits for the user). Passwords (`secret_get/set/del`) live in the macOS Keychain (service `rwp`, via `security` with secrets on stdin), in Windows Credential Manager (`advapi32` through `ctypes`, target `rwp:<account>`), or elsewhere in a plain `secrets.json`.

**sftp invocation.** `_sftp` runs `sftp -o LogLevel=ERROR`, not `-q`: `-q` silences ssh completely, so a changed host key surfaced only as "Connection closed". `_sftp_err` drops sftp's "Connected to HOST." line from stderr.

**File commands** (`ls`/`get`/`put`, `cmd_files`) bypass the agent and use the transport directly. `put` needs `--write`. `sftp` without `-b` keeps going after a failed command and still exits 0, so results are checked by size: an `ls -ln` in the same session is parsed (`_sftp_block`, `_ls_size`). Paths in sftp batch lines go through `_sftp_q`. Inside double quotes OpenSSH sftp takes `* ? [` literally and unescapes `\x`, so only `\` and `"` are escaped (verified against a real sftp-server; escaping glob characters breaks paths). Recursive copies (`_get_tree`/`_put_tree`) walk the tree (`_remote_walk`, `_local_walk`), plan with `_plan` (same size = unchanged, different size = conflict unless `--force`), transfer over up to `--jobs` sessions/connections at once (`_split_jobs` balances groups by size plus `PER_FILE_COST`, `_run_parallel` runs one thread per group, `_Progress` is the shared counter), then verify every size. Files missing after the parallel pass are sent again over as many connections as got through (servers cap concurrent logins: OpenSSH `MaxStartups`, FTP per-user limits); `_remote_walk` lists each level's folders over the same number of sessions and retries refused ones. `MAX_JOBS` stays below OpenSSH's default `MaxStartups` of 10. To test the retries, run the throwaway sshd below with `MaxStartups 3` and use `--jobs 8`. `_sftp(on_line=…)` streams stdout so progress can be shown.

To test sftp without a real server: run a throwaway `/usr/sbin/sshd -f <config>` on `127.0.0.1` with its own host key, `AuthorizedKeysFile`, `UsePAM no` and `Subsystem sftp /usr/libexec/sftp-server`, then add a site with `--ssh-key`, `--ftp-port` and `--remote-dir`. `rwp` adds the host key to `~/.ssh/known_hosts` (accept-new), so back that file up first and restore it afterwards.

**Cross-platform.** The client runs on macOS, Windows and Linux. Read and write files with an explicit `encoding="utf-8"`; write the agent as bytes so Windows doesn't turn LF into CRLF; pass local paths to `sftp` with `Path.as_posix()`. On Windows the askpass helper is a `.cmd` that runs `sys.executable`, and `rwp.cmd` is the launcher. `.gitattributes` keeps `rwp.cmd` CRLF and everything else LF. Use `_is_terminal()`, never bare `isatty()`: on Windows `isatty()` is also true for `NUL` (`< NUL`, scheduled tasks), which once made `site add` prompt and hang. `_utf8_pipes()` switches non-console stdout/stderr to UTF-8 on Windows; without it, printing a Cyrillic file name to a pipe crashed with cp1252. Credential Manager fails with error 1312 in a logon session without a password (SSH with a key), so test password storage in a password logon. All file commands and transports were verified on Windows 11 (Python 3.12, OpenSSH 9.5) against local SFTP (asyncssh), FTP/FTPS (pyftpdlib) and `local`; the agent's HTTP side was not.

**Wire protocol.** The request is a POST with a JSON body `{ts, nonce, action, ...}` and header `X-Rwp-Signature` = hex HMAC-SHA256(body, key). The agent answers anything invalid (bad signature, ts outside ±300 s, reused nonce, expired, unconfigured template) with a plain 404. The response is a stream of frames `<type><length>\n<bytes>`: `O` stdout, `E` stderr, `J` JSON, `X` exit code (always last). Changing the framing or the request fields means changing both files together.

**Agent actions:** `ping` (cheap liveness check), `probe` (host capabilities + WP-CLI discovery), `wp` (run WP-CLI), `destroy` (delete self + state dir), `purge` (used by `cleanup`: remove every `rwp-*` temp dir owned by this user, including the cached `wp-cli.phar`, then self). The client's `cleanup` then lists the site folder through the transport and deletes every `rwp-<12 hex>.php` left by interrupted runs, in the site folder and in `wp-content`/`agent_dir` (`_remove_stray_agents`; the exact name pattern is `AGENT_NAME`, so keep it in sync with `up()`).

**Agent state** lives in `sys_get_temp_dir()/rwp-<hash>/`, outside the web root: nonce files and the cached `wp-cli.phar` (checked against its SHA-512). The temp dir is shared with other users of the host, and the phar cache (`rwp-cache-<hash of user>`) has a predictable name, so `rwpPharPath` uses it only if `rwpIsPrivate` holds for the folder and the file (no symlink, owned by `rwpEuid()`, not group/other-writable); otherwise that run downloads into its own state dir. `purge` and `rwpRemoveDir` never follow symlinks: `glob` and `fileowner` do, so a link to the site's own folder would pass the owner check and get emptied. Once the cached phar is older than `RWP_PHAR_MAX_AGE` (30 days), `rwpRefreshPhar` fetches only the `.sha512`: same build → `touch`, new build → download; if the check fails, the cached phar is used.

**Running WP-CLI** (`rwpFindWp`): `proc_open` with an argv array, never a shell. The runner is `system` (`wp` on PATH) or `phar` (a PHP CLI binary, preferring the site's PHP version, plus the cached phar). `--path=<agent dir>` is added unless the caller passed one.

**Read-only guard** (`rwpIsReadOnly` in the agent): deny-by-default. A command passes only if its first positionals contain a known read verb and no write verb, with special cases for `db`, `search-replace`, `eval`/`shell`/`import`/`export` and `--exec`/`--require`. It is enforced **on the server** from `RWP_MODE`, so the client's `--write` flag only picks which mode the agent is uploaded with. When adding support for a new command, keep it conservative: an unknown verb must be refused.

## Conventions

- Client errors are raised as `RwpError` and printed as `rwp: …` with exit code 2. Status messages go to stderr; stdout carries only WP-CLI output, so things like `db export - > file.sql` stay byte-clean.
- Every up/run/down/cleanup is appended to `~/.config/rwp/log/<site>.log`.
- User-facing text (README, help, messages) uses plain, short sentences.
