#!/bin/sh
# Installs rwp for the current user on macOS or Linux. Safe to run again.
# Uses the rwp folder this script sits in (its parent folder); it doesn't move anything.
#   1. checks python3 (3.9+) and sftp;
#   2. links ~/.local/bin/rwp to this checkout;
#   3. puts ~/.local/bin on PATH in the shell profile;
#   4. adds (or refreshes) the rwp section in the instruction files of the AI agents
#      found here: Claude Code, Codex, Gemini CLI (see install/agent_section.py).
#
# Usage: sh install/install.sh [--agents claude,codex,gemini|all]
#   --agents picks the agents explicitly, and creates their settings folder if needed.
# Windows: use install.ps1 next to this file.
set -eu

DIR=$(cd "$(dirname "$0")/.." && pwd -P)
BIN="$HOME/.local/bin"

say() { printf '%s\n' "$*"; }
fail() { printf 'install: %s\n' "$*" >&2; exit 1; }

[ -f "$DIR/rwp" ] && [ -f "$DIR/install/agent_section.py" ] || fail "run this script from inside the rwp folder (install/install.sh)"

# --- 1. prerequisites ---------------------------------------------------------
if [ "$(uname)" = Darwin ] && ! xcode-select -p >/dev/null 2>&1; then
    fail "Xcode Command Line Tools are missing (python3 and git come with them).
Run: xcode-select --install   — then finish the dialog and run this script again."
fi
command -v python3 >/dev/null 2>&1 || fail "python3 not found. Install Python 3.9 or newer."
python3 -c 'import sys; sys.exit(sys.version_info < (3, 9))' \
    || fail "python3 is $(python3 -V 2>&1 | cut -d' ' -f2); rwp needs 3.9 or newer."
command -v sftp >/dev/null 2>&1 || say "warning: sftp not found; only ftp/ftps/local transports will work."
python3 -c 'import sys; compile(open(sys.argv[1], encoding="utf-8").read(), sys.argv[1], "exec")' "$DIR/rwp" \
    || fail "the rwp client does not compile"
say "ok: $(python3 -V)"

# --- 2. link -------------------------------------------------------------------
mkdir -p "$BIN"
chmod +x "$DIR/rwp"
if [ -e "$BIN/rwp" ] && [ ! -L "$BIN/rwp" ]; then
    fail "$BIN/rwp exists and is not a symlink; move it away and run again."
fi
ln -sfn "$DIR/rwp" "$BIN/rwp"
say "ok: $BIN/rwp -> $DIR/rwp"

# --- 3. PATH -------------------------------------------------------------------
case "$(basename "${SHELL:-sh}")" in
    zsh)  PROFILE="$HOME/.zshrc" ;;
    bash) if [ "$(uname)" = Darwin ]; then PROFILE="$HOME/.bash_profile"; else PROFILE="$HOME/.bashrc"; fi ;;
    *)    PROFILE="" ;;
esac
LINE='export PATH="$HOME/.local/bin:$PATH"'
PATH_CHANGED=0
if [ -z "$PROFILE" ]; then
    say "warning: unknown shell ${SHELL:-?}; add $BIN to PATH yourself."
elif [ -f "$PROFILE" ] && grep -q '\.local/bin' "$PROFILE"; then
    say "ok: $PROFILE already mentions ~/.local/bin"
else
    printf '\n# rwp and other user tools\n%s\n' "$LINE" >> "$PROFILE"
    PATH_CHANGED=1
    say "ok: added ~/.local/bin to PATH in $PROFILE"
fi

# --- 4. AI agents ----------------------------------------------------------------
python3 "$DIR/install/agent_section.py" "$DIR" "$@" || fail "could not update the AI agents' instruction files"

# --- done ------------------------------------------------------------------------
"$BIN/rwp" site list >/dev/null || fail "rwp was linked but does not run"
say ""
say "rwp is installed. 'rwp guide' prints the rules for AI agents."
if [ "$PATH_CHANGED" = 1 ]; then
    say "PATH changed: restart VS Code (or open a new terminal) so 'rwp' is found."
fi
