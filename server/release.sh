#!/usr/bin/env bash
# Puts a commit on this server:   server/release.sh COMMIT
# And back to the one before:     server/back.sh
set -euo pipefail
. "$(dirname "$0")/common.sh"
alone

[ $# = 1 ] || stop "which commit? server/release.sh COMMIT"
new=$(fetch "$1")
now=$(commit_at 1)
[ "$new" != "$now" ] || stop "this release runs already."

say "1 of 6: building ${new:0:9}"
make "$new"

say "2 of 6: settings"
with "$new" up -d --wait postgres valkey visitors
if [ -z "${POSHORA_TRIAL:-}" ]; then
  with "$new" run --rm -T --no-deps app php artisan live:check || stop "the settings are not fit. Nothing was changed."
fi

read -r step made <<< "$(table_step "$new")"
files=$(ls "$ROOT/releases/$new"/database/migrations/*.php | wc -l)
waiting=$((files - made))
[ "$waiting" -ge 0 ] || stop "the database is newer than this release. Going back is server/back.sh."

# The list of deleted shops begins with the first release and never again. So a restore sees when it is lost.
if [ -z "$now" ]; then tool "$new" sh -c 'mkdir -p storage/app/private/gone && touch storage/app/private/gone/begun'; fi

say "3 of 6: saving the database"
if [ "$made" -gt 0 ]; then dump "$new" "before-${new:0:9}"; else say "it is still empty"; fi

say "4 of 6: $waiting changes of the tables"
if [ "$waiting" -gt 0 ]; then
  if [ -n "$now" ]; then close "$now"; fi
  if ! tool "$new" php artisan migrate --database=owner --force; then
    read -r after _ <<< "$(table_step "$new")"
    if [ "$after" -gt "$step" ] && [ "$step" -gt 0 ]; then tool "$new" php artisan tables:back --sure || say "some changes stayed. The dump of step 3 is the way back."; fi
    if [ -n "$now" ]; then with "$now" up -d --wait; open "$now"; fi
    stop "the tables could not be changed. The release before goes on."
  fi
fi

say "5 of 6: switching over"
publish "$new"
switched=yes
with "$new" up -d --wait --remove-orphans || switched=no
if [ "$switched" = yes ] && [ "$waiting" -gt 0 ] && [ -n "$now" ]; then open "$new"; fi

say "6 of 6: looking"
if [ "$switched" = no ] || ! well "$new"; then
  if [ -n "$now" ] && [ "$waiting" = 0 ]; then
    publish "$now"
    with "$now" up -d --wait --remove-orphans
    stop "the new release does not work. The one before runs again."
  fi
  echo "$(date +%Y-%m-%dT%H:%M:%S) $new $step" >> "$HISTORY"
  stop "the new release does not work, and the tables were changed. Back: server/back.sh"
fi
echo "$(date +%Y-%m-%dT%H:%M:%S) $new $step" >> "$HISTORY"

# Releases that nobody goes back to. Only names from our own list.
cut -d' ' -f2 "$HISTORY" | awk '!seen[$0]++' > "$ROOT/all"; tail -n "$KEEP" "$HISTORY" | cut -d' ' -f2 > "$ROOT/kept"
{ grep -vxFf "$ROOT/kept" "$ROOT/all" || true; } | while read -r old; do
  docker image rm "poshora-app:$old" > /dev/null 2>&1 || true
  if [ ${#old} = 40 ]; then rm -rf -- "$ROOT/releases/$old"; fi
done
rm -f "$ROOT/all" "$ROOT/kept"
say "DONE: ${new:0:9} is live. Back to the one before: server/back.sh"
