#!/usr/bin/env bash
# Back to the release before this one, with its tables:   server/back.sh
# If the newer tables already hold something the older release does not know, it says no and everything stays.
set -euo pipefail
. "$(dirname "$0")/common.sh"
alone

[ "$(lines)" -ge 2 ] || stop "there is no release before this one."
now=$(commit_at 1); before=$(commit_at 2)
step=$(tail -n 1 "$HISTORY" | cut -d' ' -f3)
[ -d "$ROOT/releases/$before" ] || stop "the release before is not here any more."

say "from ${now:0:9} to ${before:0:9}"
publish "$before"
read -r at _ <<< "$(table_step "$now")"
if [ "$at" -gt "$step" ]; then
  dump "$now" "back-from-${now:0:9}"
  close "$now"
  while [ "$at" -gt "$step" ]; do
    if ! tool "$now" php artisan tables:back --sure; then
      with "$now" up -d --wait; open "$now"
      stop "the tables can not go back, so ${now:0:9} goes on. Repair forward with a new release."
    fi
    read -r at _ <<< "$(table_step "$now")"
  done
  with "$before" up -d --wait --remove-orphans
  open "$before"
else
  with "$before" up -d --wait --remove-orphans
fi
well "$before" || stop "${before:0:9} runs, but something in it does not move. See: docker compose -p $PROJECT ps"

sed '$d' "$HISTORY" > "$HISTORY.new"; mv "$HISTORY.new" "$HISTORY"
say "DONE: ${before:0:9} is live again."
