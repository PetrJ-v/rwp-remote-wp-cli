"""Adds or refreshes the rwp section in the global instruction files of AI coding agents.

Used by install.sh and install.ps1:

    python3 agent_section.py <rwp folder>                      # every agent found here
    python3 agent_section.py <rwp folder> --agents claude,codex  # these, even if not found

Agents and files:
    claude  Claude Code  ~/.claude/CLAUDE.md
    codex   Codex        $CODEX_HOME/AGENTS.md (default ~/.codex)
    gemini  Gemini CLI   ~/.gemini/GEMINI.md

Without --agents, an agent counts as found when its folder exists; no folders are created.
The text comes from `rwp guide` (install/agent-guide.md). It sits between
<!-- rwp:begin --> and <!-- rwp:end -->, so a rerun replaces it in place. An older section
without markers (its heading up to the next "## " heading) is replaced too. The file's
line endings (LF or CRLF) are kept.
"""
import importlib.machinery
import importlib.util
import os
import re
import sys
from pathlib import Path

AGENTS = {
    "claude": ("Claude Code", lambda: Path.home() / ".claude", "CLAUDE.md"),
    "codex": ("Codex", lambda: Path(os.environ.get("CODEX_HOME") or Path.home() / ".codex"), "AGENTS.md"),
    "gemini": ("Gemini CLI", lambda: Path.home() / ".gemini", "GEMINI.md"),
}
MARKED = re.compile(r"<!-- rwp:begin -->.*?<!-- rwp:end -->\n?", re.S)
UNMARKED = re.compile(r"^## WP-CLI on (?:remote|WordPress) sites without SSH.*?(?=^## |\Z)", re.S | re.M)


def load_guide(rwp_dir):
    """Imports the rwp client (a file without .py) and asks it for the rendered guide."""
    sys.dont_write_bytecode = True  # no __pycache__ in the rwp folder
    loader = importlib.machinery.SourceFileLoader("rwp_client", str(rwp_dir / "rwp"))
    spec = importlib.util.spec_from_loader("rwp_client", loader)
    mod = importlib.util.module_from_spec(spec)
    loader.exec_module(mod)
    return mod.agent_guide()


def update(target, block):
    raw = ""
    if target.exists():
        with open(target, encoding="utf-8", newline="") as fh:  # newline="": keep CRLF visible
            raw = fh.read()
    crlf = "\r\n" in raw
    text = raw.replace("\r\n", "\n")
    if MARKED.search(text):
        new, how = MARKED.sub(lambda m: block, text, count=1), "refreshed"
    elif UNMARKED.search(text):
        new, how = UNMARKED.sub(lambda m: block + "\n", text, count=1), "replaced the old section"
    else:
        new, how = (text.rstrip("\n") + "\n\n" if text.strip() else "") + block, "added"
    if new == text:
        return "already up to date"
    if crlf:
        new = new.replace("\n", "\r\n")
    target.parent.mkdir(parents=True, exist_ok=True)
    with open(target, "w", encoding="utf-8", newline="") as fh:
        fh.write(new)
    return how


def main(argv):
    if not argv:
        sys.exit("usage: agent_section.py <rwp folder> [--agents claude,codex,gemini|all]")
    rwp_dir = Path(argv[0]).resolve()
    wanted = None
    if len(argv) >= 3 and argv[1] == "--agents":
        wanted = list(AGENTS) if argv[2] == "all" else [a.strip() for a in argv[2].split(",") if a.strip()]
        unknown = [a for a in wanted if a not in AGENTS]
        if unknown:
            sys.exit(f"unknown agent: {', '.join(unknown)} (known: {', '.join(AGENTS)}, all)")
    elif len(argv) > 1:
        sys.exit(f"unknown option: {' '.join(argv[1:])}")

    block = "<!-- rwp:begin -->\n" + load_guide(rwp_dir).strip() + "\n<!-- rwp:end -->\n"
    done = 0
    for key, (label, home, name) in AGENTS.items():
        if wanted is not None and key not in wanted:
            continue
        folder = home()
        if wanted is None and not folder.is_dir():
            continue
        target = folder / name
        print(f"ok: {label}: {target}: {update(target, block)}")
        done += 1
        if key == "codex":
            override = folder / "AGENTS.override.md"
            if override.exists() and override.read_text(encoding="utf-8").strip():
                print(f"warning: {override} exists, and Codex then ignores AGENTS.md; "
                      "copy the rwp section into it.")
    if not done:
        print("note: no AI agent settings found (~/.claude, ~/.codex, ~/.gemini). Tell your agent to run "
              "`rwp guide`, or run the installer again with --agents claude,codex,gemini.")


if __name__ == "__main__":
    main(sys.argv[1:])
