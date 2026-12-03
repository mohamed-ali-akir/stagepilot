#!/usr/bin/env bash
# PostToolUse (Edit|Write): formats the file Claude just changed. Never blocks.
cd "${CLAUDE_PROJECT_DIR:-$(git rev-parse --show-toplevel)}" || exit 0
file=$(jq -r '.tool_input.file_path // empty')
[ -n "$file" ] && [ -f "$file" ] || exit 0

ruff_bin=ruff
[ -x ml/.venv/bin/ruff ] && ruff_bin=ml/.venv/bin/ruff

case "$file" in
    *.php)
        [ -x vendor/bin/pint ] && vendor/bin/pint --quiet "$file" >/dev/null 2>&1
        ;;
    *.py)
        command -v "$ruff_bin" >/dev/null 2>&1 || [ -x "$ruff_bin" ] || exit 0
        "$ruff_bin" format --quiet "$file" >/dev/null 2>&1
        "$ruff_bin" check --fix --quiet "$file" >/dev/null 2>&1
        ;;
esac
exit 0
