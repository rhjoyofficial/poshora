#!/usr/bin/env bash
# A command for us, in the release that runs now:   server/tool.sh php artisan bills:look
# And for the backup:                               server/tool.sh backup practice
set -euo pipefail
. "$(dirname "$0")/common.sh"
release=$(commit_at 1)
[ -n "$release" ] || stop "nothing runs here yet."
[ $# -gt 0 ] || stop "which command?"
more=(); [ -t 0 ] || more=(-T)
if [ "$1" = backup ]; then with "$release" exec "${more[@]}" backup "$@"; else with "$release" run --rm "${more[@]}" --no-deps tools "$@"; fi
