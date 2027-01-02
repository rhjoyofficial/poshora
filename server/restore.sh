#!/usr/bin/env bash
# Brings the database back.
#   server/restore.sh here "2027-01-05 14:20:00+06"     a mistake: the whole database as it was at that minute
#   server/restore.sh outside newest COMMIT             this is a new server, the old one is lost
# What was written after that time is gone for the shops. The database of now is kept beside it until somebody deletes it.
set -euo pipefail
. "$(dirname "$0")/common.sh"
alone

from=${1:-}; when=${2:-}
case "$from" in here | outside) ;; *) stop "from where? here or outside" ;; esac
[ -n "$when" ] || stop 'to which time? Like "2027-01-05 14:20:00+06", or newest'
[ "$when" = newest ] || date -d "$when" > /dev/null 2>&1 || stop "$when is not a time."
release=$(commit_at 1)
if [ -n "${3:-}" ]; then release=$(fetch "$3"); fi
[ -n "$release" ] || stop "which release? It is the third word."

if [ -z "${POSHORA_YES:-}" ]; then
  printf 'The database goes back to: %s. All that came later is gone for the shops.\nType the word BACK to go on: ' "$when"
  read -r word; [ "$word" = BACK ] || stop "nothing was changed."
fi
begun=$(date +%s)
make "$release"
say "1 of 4: everything stops"
with "$release" stop -t 330 horizon slow-worker clock app backup
with "$release" stop postgres
say "2 of 4: bringing it back"
with "$release" run --rm -T --no-deps restore bring "$from" "$when" || stop "it could not be brought back. The database that was here is kept beside it, see server/README.md."
say "3 of 4: starting the database"
with "$release" up -d --wait postgres valkey visitors
for i in $(seq 1 1800); do [ "$(sql "$release" 'select pg_is_in_recovery()' 2>/dev/null)" = f ] && break; sleep 1; done
# Waiting jobs, counters and sign-ins belong to a time that is gone.
with "$release" exec -T valkey sh -c 'REDISCLI_AUTH=$REDIS_PASSWORD valkey-cli FLUSHALL' > /dev/null
tool "$release" php artisan migrate --database=owner --force
publish "$release"
# Shops that were deleted after that minute are deleted again. Their list lies with the files and not in the database.
# Without the list nothing starts: a seller was promised that the shop is gone.
if [ -z "${POSHORA_NO_LIST:-}" ]; then
  # Without the start script: nothing may make the folder before it is read.
  list=$(with "$release" run --rm -T --no-deps --entrypoint ls tools storage/app/private/gone) && printf '%s\n' "$list" | tr -d '\r' | grep -qx begun || stop "the list of deleted shops (storage/app/private/gone) cannot be read, so deleted shops may be back. Bring the files back first. When there is no list any more: POSHORA_NO_LIST=1, and delete them by hand."
  gone=$(printf '%s\n' "$list" | tr -d '\r' | { grep -xE '[0-9]{1,18}-[0-9]{1,12}' || [ $? = 1 ]; } | sed 's/\(.*\)-\(.*\)/(\1,\2)/' | paste -sd, -)
  say "Shops on the list of deleted ones: $(printf '%s' "$gone" | grep -o '(' | wc -l)"
fi
if [ -n "${gone:-}" ]; then
  sql "$release" "begin;
    alter table shops disable trigger close;
    update shops s set status = 'closed', closed_at = now() - interval '91 days'
      from (values $gone) g(id, born) where s.id = g.id and coalesce(floor(extract(epoch from s.created_at)), 0)::bigint = g.born and s.forgotten_at is null;
    alter table shops enable trigger close;
    select 'deleted again: ' || count(*) from (select forget_shop(id) from unnest(array(select shops_to_forget())) id) x;
    commit;"
fi
say "4 of 4: everything starts"
with "$release" up -d --wait --remove-orphans
well "$release" || stop "it runs, but something in it does not move."
if [ "$(commit_at 1)" != "$release" ]; then read -r step _ <<< "$(table_step "$release")"; echo "$(date +%Y-%m-%dT%H:%M:%S) $release $step" >> "$HISTORY"; fi
say "DONE in $((($(date +%s) - begun) / 60)) minutes."
say "Shops: $(sql "$release" 'select count(*) from shops'), orders: $(sql "$release" 'select count(*) from orders'), newest order: $(sql "$release" 'select max(created_at) from orders')"
