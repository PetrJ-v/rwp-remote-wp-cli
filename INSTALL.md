# Installing rwp on a new computer

This file is written for an AI coding agent that can run shell commands: Claude Code, Codex, Gemini CLI, Cursor, GitHub Copilot or another one. The user only has to say:

> Install rwp following <path to the rwp folder>/INSTALL.md

(README.md shows the same line under "Install".)

Steps for the agent. Report each result to the user in short plain sentences.

## 1. Ask where to install

Ask the user for the folder where rwp should live, as a full path. Don't choose or suggest a folder yourself: the user decides. The whole repo stays in that folder, and `~/.local/bin/rwp` will point into it, so it must be a folder the user keeps (not Downloads or a temp folder). Repeat the resolved absolute path back to them before going on.

## 2. Put the code there

- **The files are already on this computer** (you are reading this INSTALL.md from them): if that is the chosen folder, go on. If not, check that the chosen folder doesn't exist yet or is empty, then move the whole folder there (with `.git`) and work from the new place.
- **The files are not on this computer:** clone the repo into the chosen folder: `git clone https://github.com/PetrJ-v/rwp-remote-wp-cli.git "<folder>"`. If cloning fails (no access, no network), ask the user to copy the whole `rwp` folder from the other computer (AirDrop or a zip, with the `.git` folder) into the chosen folder, and wait until they confirm.

Never overwrite or merge into a folder that already has other files in it; ask the user instead.

## 3. Run the installer

With the chosen folder in place of `<folder>`:

```
sh "<folder>/install/install.sh"                                                  # macOS, Linux
powershell -NoProfile -ExecutionPolicy Bypass -File "<folder>\install\install.ps1"   # Windows
```

The installer uses the rwp folder it sits in; it doesn't move anything. It is safe to run more than once, and running it from a new folder points everything at the new folder. It checks Python 3.9+, puts `rwp` in `~/.local/bin` and that folder on PATH, and adds the rwp section to the instruction files of the AI agents it finds (see step 4).

- macOS/Linux: `~/.local/bin/rwp` is a symlink; PATH is set in `~/.zshrc` (or the bash profile).
- Windows: `~/.local/bin` gets `rwp.cmd` (for cmd and PowerShell) and `rwp` (for Git Bash, which Claude Code uses on Windows); PATH is set for the user, no admin rights needed. It needs Python from python.org (with the `py` launcher). If it says cmd.exe can't read the folder name, ask the user for a folder whose path has only plain Latin letters.

- If it says the Xcode Command Line Tools are missing: run `xcode-select --install`, tell the user to finish the dialog that opens, wait for them to confirm, then run the installer again.
- If it says PATH changed: tell the user to quit their editor or terminal app completely (for example VS Code) and open it again, then continue in the new session. Until then, call the client by its full path in `~/.local/bin`.

## 4. Teach the agents

`rwp guide` prints the rules an agent needs: when to use rwp, read-only by default, no passwords in chat, `cleanup` at the end. The installer writes the same text into the global instruction file of each agent whose settings folder exists:

| Agent | File |
|---|---|
| Claude Code | `~/.claude/CLAUDE.md` |
| Codex | `~/.codex/AGENTS.md` (or `$CODEX_HOME/AGENTS.md`) |
| Gemini CLI | `~/.gemini/GEMINI.md` |

It sits between `<!-- rwp:begin -->` and `<!-- rwp:end -->`, so later runs refresh it in place. The installer prints one `ok:` line per file.

- **You are one of these agents, but your file isn't in the output:** run the installer again with your agent named, e.g. `sh "<folder>/install/install.sh" --agents codex` (Windows: `-Agents codex`). Ask the user whether they want it for other agents too (`--agents all`).
- **You are another agent** (Cursor, GitHub Copilot, Windsurf, …), or the installer says no agent settings were found: these agents keep global rules in their own settings, which the installer can't write. Ask the user to add this line to the global (user) rules in your settings, and show them where it is if you know:

  > For WordPress sites without SSH, use the `rwp` command. Run `rwp guide` first and follow it.

- In every case, run `rwp guide` now and follow it for the rest of this session.

## 5. Check

```
~/.local/bin/rwp site list
```

It should run without errors (an empty list is fine on a new computer).

## 6. Sites

Ask the user whether they want to bring over sites from another computer.

- **Copy from the old computer:** the user copies `~/.config/rwp/sites.json` from the old computer to the same path here. Only that file; `sessions/`, `log/` and `outbox/` are not needed. Passwords are not in that file (they are in the old computer's Keychain), so each site with a password login needs it entered again.
- **Password logins:** never ask for a password in chat, and don't run `rwp site add` yourself for them: your shell has no terminal, so it stops with "Missing value". Tell the user to open a terminal (in VS Code: Ctrl+`) and run `rwp site add <name>` there. Enter keeps the saved values; only the password has to be typed.
- **FileZilla export:** if the user has the site in FileZilla, ask them to export it (Site Manager → right-click → Export) and run `rwp site add <name> --url <URL> --filezilla <file.xml>` yourself; it reads the password from the file. Add `--filezilla-name "<server>"` if the file holds several servers. Don't open or print the file: it contains the password.
- **SSH key logins:** you can add them yourself with options, e.g. `rwp site add client-live --url https://www.example.com --ftp-host sftp.example.com --ftp-user deploy --remote-dir public_html --ssh-key ~/.ssh/id_ed25519`. The key file (and `~/.ssh/config`, if it uses host aliases) must already be on this computer.
- After adding a site, `rwp <name> probe` checks it end to end. Finish with `rwp <name> cleanup`.

## 7. Permissions

Don't suggest a rule that approves every `rwp` command automatically (in Claude Code that would be `Bash(rwp:*)`). Such rules can't tell a `--write` run from a read-only one, and the approval prompt is the user's last look at a write before it reaches a live site.
