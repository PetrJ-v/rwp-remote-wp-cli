## WP-CLI on WordPress sites without SSH: use `rwp`

- For a WordPress site that has SFTP/FTP access but no shell (SSH) access, use `rwp` (remote WP-CLI). It is installed at `{RWP_DIR}` (a git repo; see its README.md) and is on PATH as `rwp`. `rwp guide` prints these rules again.
- How it works: `rwp` uploads a temporary PHP agent by SFTP (the default) or FTP. The agent answers only HMAC-signed requests, runs real WP-CLI and expires on its own; `rwp` deletes it after each command.
- Usage: `rwp site list` shows the configured sites. `rwp <site> probe` checks the host. `rwp <site> -- <wp-cli args>` runs one command. It is read-only by default; add `--write` for changes. Use `rwp <site> up` / `down` to keep one agent alive for a series of commands. `rwp <site> ls|get|put` work with files directly. Status messages go to stderr; stdout carries only WP-CLI output, so `rwp <site> -- db export - > dump.sql` is safe.
- When work on a site is finished, run `rwp <site> cleanup`: it removes the cached wp-cli.phar, leftover agents and every rwp temp file from the server.
- Config, sessions and logs are in `~/.config/rwp/`. FTP/SFTP passwords are in the {SECRET_STORE}.
- Never type or ask for a password in chat. `rwp site add` for a password login must be run by the user in a real terminal (your shell has no TTY, so it stops with "Missing value"). A site with an SSH key can be added with options (`--url`, `--ftp-host`, `--ftp-user`, `--remote-dir`, `--ssh-key`).
- Treat client live sites as read-only unless the user asks for a change. Confirm with the user before any `--write` run on a live site.
- To change the tool itself, work in `{RWP_DIR}`, not in client projects. To move it, move the folder and run its installer again (`install/install.sh`, or `install/install.ps1` on Windows).
