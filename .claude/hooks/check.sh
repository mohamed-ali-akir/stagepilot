#!/usr/bin/env bash
# Stop hook: Claude cannot end its turn while the verification fails.
# - nothing changed in the working tree      -> nothing to check
# - only Markdown files changed               -> nothing to check
# - PHP side changed (anything outside ml/)   -> composer test (Pint + PHPStan + Pest)
# - ml/ changed                               -> make -C ml check (ruff + mypy + pytest)
# Exit code 2 blocks the stop and sends stderr back to Claude.
set -uo pipefail
cd "$(git rev-parse --show-toplevel)" || exit 0

changed=$(git status --porcelain --untracked-files=all | cut -c4- | sed 's/.* -> //')
[ -z "$changed" ] && exit 0

code=$(printf '%s\n' "$changed" | grep -v '\.md$' || true)
[ -z "$code" ] && exit 0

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
if printf '%s\n' "$code" | grep -q '^ml/' && [ -f ml/Makefile ]; then
    run "make -C ml check" make -C ml check || failed=1
fi

[ "$failed" -eq 0 ] || exit 2
exit 0
