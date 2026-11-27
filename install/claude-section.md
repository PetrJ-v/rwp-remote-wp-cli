## WP-CLI on remote sites without SSH: use `rwp`

- For a remote WordPress site that has SFTP/FTP access but no shell (SSH) access, use `rwp` (remote wp). It is our own tool, in development, at `{RWP_DIR}` (a git repo) and on PATH via `~/.local/bin/rwp` (on Windows also `rwp.cmd` there, for cmd and PowerShell). See its README.md.
- `rwp` uploads a temporary agent by SFTP (the default) or FTP that is signed with HMAC and expires on its own. It runs real WP-CLI through `proc_open`, then deletes the agent. Usage: `rwp site add …`, `rwp <site> probe`, `rwp <site> -- <wp-cli args>`. It is read-only by default; add `--write` for changes. Use `up`/`down` for a series of commands. When work on a site is finished, run `rwp <site> cleanup`: it removes the cached wp-cli.phar and every rwp temp file from the server.
- Config, sessions and logs are in `~/.config/rwp/`. FTP/SFTP passwords are in the {SECRET_STORE}.
- Never type or ask for a password in chat. `rwp site add` for a password login must be run by the user in a real terminal (your shell has no TTY, so it stops with "Missing value"). A site with an SSH key can be added with options (`--ssh-key`, `--ftp-host`, `--ftp-user`, `--remote-dir`).
- Treat client live sites as read-only unless the user asks for a change. Confirm with the user before any `--write` run on a live site.
- To improve the tool, work in `{RWP_DIR}`, not in client projects. To move it, move the folder and run its installer again (`install/install.sh`, or `install/install.ps1` on Windows).
