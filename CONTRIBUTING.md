# Contributing to rwp

Thanks for helping. Bug reports, fixes and ideas are all welcome.

## Reporting a problem

Open an issue with:
- what you ran (the `rwp …` command, with names and passwords removed);
- what happened and what you expected;
- your system (macOS, Windows, Linux), the transport (`sftp`, `ftp`, `ftps`, `local`, `manual`), and the output of `rwp <site> probe` if the problem is on the server side.

`~/.config/rwp/log/<site>.log` shows what rwp did. Check it for host names and paths before you paste it.

**Security problems go through private reporting, not issues**: see [SECURITY.md](SECURITY.md).

## The rules that matter

rwp has to run on any computer and on cheap shared hosting. These rules keep it that way, and a change that breaks one will be asked to change:

- **The client (`rwp`) is one Python 3.9+ file and uses the standard library only.** No `pip install`, no packaging.
- **The agent (`agent/rwp-agent.template.php`) is one self-contained PHP 7.4+ file.** No Composer, no extra files. It must work on hosts that disable many PHP functions.
- **The read-only check is deny-by-default.** The agent allows a command in read-only mode only if it is known to be safe. When you add support for a command, an unknown verb must still be refused. If in doubt, require `--write`.
- **The agent starts WP-CLI with `proc_open` and an argument list, never through a shell.**
- **The client and the agent change together.** The request fields and the response frames are described in `CLAUDE.md`. If you change them, change both files in the same pull request.
- **stdout carries only WP-CLI output.** Status messages go to stderr, so `rwp site -- db export - > dump.sql` stays byte-clean.
- **Cross-platform:** read and write files with `encoding="utf-8"`, pass local paths to `sftp` with `Path.as_posix()`, and use `_is_terminal()` instead of `isatty()`. `install/install.ps1` must stay ASCII.
- **Text is plain and short.** Messages, help and docs use short, simple sentences.

`CLAUDE.md` has the full architecture: session lifecycle, transports, wire protocol, agent actions. Read it before larger changes.

## Checking your change

There is no build step. Before you open a pull request:

```
python3 -m py_compile rwp
php -l agent/rwp-agent.template.php
```

Then try it on a local WordPress site, never on a live site you don't own. [Local](https://localwp.com/) works well with the `local` transport:

```
export RWP_CONFIG=/tmp/rwp-test        # keeps your real site list untouched
rwp site add test --transport local --local-dir "<WordPress root>" --url https://<site>.local
rwp test probe
rwp test -- option get home            # read-only path
rwp test --write -- cache flush        # write path
rwp test cleanup
```

For changes to the file commands or transports on Windows, run `tests/windows_transports.py` (see its docstring).

GitHub Actions checks every pull request: syntax of the client (Python 3.9 grammar) and the agent (PHP 7.4 and 8.4), both installers on Linux and Windows, and the Windows end-to-end test. `install.sh` is not run on macOS in CI: if you change the installer, run it on a Mac yourself (the steps are in the `install-unix` job of `.github/workflows/checks.yml`).

## Pull requests

- Keep each pull request to one change, and say how you tested it.
- Pull requests are squash-merged: each becomes one commit on `main`, with the PR title as its subject. Write the title as a commit subject ("Add X", "Fix Y").
- Open pull requests against `main`.
- Update `README.md` when you change how rwp is used, and `CLAUDE.md` when you change how it works.
- If you change something AI agents rely on (commands, options, read-only rules), update `install/agent-guide.md` too (it is what `rwp guide` prints and what the installer gives to agents).

By contributing, you agree that your contribution is licensed under the [MIT License](LICENSE).
