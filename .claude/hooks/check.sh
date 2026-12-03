#!/usr/bin/env bash
# Stop hook: Claude cannot end its turn while the verification fails.
#
# What is checked: every file that differs from the last state that passed the verification
# (stored in .git/claude-last-verified), working tree and new commits included. A broken test that was
# committed before the end of the turn is therefore still checked. Without a stored state, the base is HEAD.
# - nothing changed / only Markdown changed   -> nothing to check
# - anything outside ml/ changed               -> composer test (Pint + PHPStan + Pest)
# - something in ml/ changed                   -> ml/check.py (ruff + mypy + pytest)
# Exit code 2 blocks the stop and sends stderr back to Claude.
set -uo pipefail
cd "${CLAUDE_PROJECT_DIR:-$(git rev-parse --show-toplevel)}" || exit 0

state_file="$(git rev-parse --git-dir)/claude-last-verified"
base=$(cat "$state_file" 2>/dev/null || true)
git cat-file -e "${base:-none}^{commit}" 2>/dev/null || base=HEAD

# NUL-separated paths: no quoting of accented names; --no-renames lists both sides of a rename.
changed=$(
    {
        git diff --name-only --no-renames -z "$base"
        git ls-files --others --exclude-standard -z
    } | tr '\0' '\n' | sort -u
)

record_verified() {
    # The verified state is the current tree, committed or not: a stash-like commit object of the working tree.
    local snapshot
    snapshot=$(git stash create 2>/dev/null)
    [ -z "$snapshot" ] && snapshot=$(git rev-parse HEAD)
    if [ -z "$(git ls-files --others --exclude-standard)" ]; then
        echo "$snapshot" >"$state_file"
    else
        # untracked files are not in a stash commit: keep HEAD so that they are checked again next time
        git rev-parse HEAD >"$state_file"
    fi
}

[ -z "$changed" ] && { record_verified; exit 0; }

code=$(printf '%s\n' "$changed" | grep -v '\.md$' || true)
[ -z "$code" ] && { record_verified; exit 0; }

run() {
    local name=$1; shift
    local log
    log=$(mktemp)
    if ! "$@" >"$log" 2>&1; then
        {
            echo "Vérification en échec : $name"
            tail -n 40 "$log"
        } >&2
        rm -f "$log"
        return 1
    fi
    rm -f "$log"
}

failed=0
if printf '%s\n' "$code" | grep -qv '^ml/'; then
    run "composer test" .claude/hooks/composer.sh test || failed=1
fi
if printf '%s\n' "$code" | grep -q '^ml/' && [ -f ml/check.py ]; then
    run "ml/check.py" python3 ml/check.py || failed=1
fi

if [ "$failed" -ne 0 ]; then
    exit 2
fi
record_verified
exit 0
