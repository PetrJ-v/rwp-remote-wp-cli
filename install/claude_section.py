"""Adds or refreshes the rwp section in the user's ~/.claude/CLAUDE.md.

Used by install.sh and install.ps1:  python3 claude_section.py <rwp folder> <CLAUDE.md path>

The section sits between <!-- rwp:begin --> and <!-- rwp:end -->, so a rerun replaces it
in place. An older hand-copied section without markers (its heading up to the next "## "
heading) is replaced too. The file's line endings (LF or CRLF) are kept.
"""
import os
import re
import sys
from pathlib import Path

rwp_dir, target = Path(sys.argv[1]).resolve(), Path(sys.argv[2])
here = Path(__file__).resolve().parent

if sys.platform == "win32":
    shown = str(rwp_dir)
    store = "Windows Credential Manager (entries `rwp:<site>:…`)"
else:
    home = str(Path.home())
    shown = "~" + str(rwp_dir)[len(home):] if str(rwp_dir).startswith(home + os.sep) else str(rwp_dir)
    store = ("macOS Keychain (service `rwp`)" if sys.platform == "darwin"
             else "file `~/.config/rwp/secrets.json` (plain text, mode 600)")

section = (here / "claude-section.md").read_text(encoding="utf-8")
section = section.replace("{RWP_DIR}", shown).replace("{SECRET_STORE}", store)
block = "<!-- rwp:begin -->\n" + section.strip() + "\n<!-- rwp:end -->\n"

raw = ""
if target.exists():
    with open(target, encoding="utf-8", newline="") as fh:  # newline="": keep CRLF visible
        raw = fh.read()
crlf = "\r\n" in raw
text = raw.replace("\r\n", "\n")
marked = re.compile(r"<!-- rwp:begin -->.*?<!-- rwp:end -->\n?", re.S)
unmarked = re.compile(r"^## WP-CLI on remote sites without SSH.*?(?=^## |\Z)", re.S | re.M)
if marked.search(text):
    new, how = marked.sub(lambda m: block, text, count=1), "refreshed"
elif unmarked.search(text):
    new, how = unmarked.sub(lambda m: block + "\n", text, count=1), "replaced the old section"
else:
    new, how = (text.rstrip("\n") + "\n\n" if text.strip() else "") + block, "added"

if new == text:
    print(f"ok: {target}: already up to date")
else:
    if crlf:
        new = new.replace("\n", "\r\n")
    target.parent.mkdir(parents=True, exist_ok=True)
    with open(target, "w", encoding="utf-8", newline="") as fh:
        fh.write(new)
    print(f"ok: {target}: {how}")
