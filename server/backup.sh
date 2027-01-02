#!/usr/bin/env bash
# backup always                       runs for ever: change log and files go outside every five minutes
# backup practice                     brings the copy outside back into an empty place and counts
# backup bring here|outside WHEN      the real thing, used by server/restore.sh. WHEN is a time or "newest"
#
# What is done is written down as a time in /reports. The watch of the website reads that and calls us when it gets old.
set -uo pipefail
umask 077
export PGHOST=/var/run/postgresql PGUSER=postgres PGDATABASE=poshora RESTIC_CACHE_DIR=/cache
DATA=/var/lib/postgresql/18/docker
EVERY=${BACKUP_EVERY:-300}

say() { printf '%s  %s\n' "$(date '+%F %T')" "$*"; }
mark() { date +%s > "/reports/.$1" && chmod 0644 "/reports/.$1" && mv "/reports/.$1" "/reports/$1"; }
# age NAME: seconds since that was done, a very large number if never
age() { [ -s "/reports/$1" ] && echo $(($(date +%s) - $(cat "/reports/$1"))) || echo 999999999; }
day() { [ -s "/reports/$1" ] && date -d "@$(cat "/reports/$1")" +%F || echo never; }
pgb() { gosu postgres pgbackrest --stanza=poshora "$@"; }
sql() { psql -v ON_ERROR_STOP=1 -tAc "$1"; }

ready_outside() {
  [ -n "${RESTIC_REPOSITORY:-}" ] || { say "no place outside is set in backup.env"; return 1; }
  restic cat config > /dev/null 2>&1; local code=$?
  # 10 is "nothing is there yet". Anything else is trouble, and then nothing new is begun over it.
  [ $code = 10 ] && { say "the place outside is new"; restic init --quiet; code=$?; }
  return $code
}

# The change log arrives: nothing failed after the last good one, and nothing waits for long.
log_moves() {
  [ "$(sql "select count(*) from pg_stat_archiver where last_failed_time > coalesce(last_archived_time, '-infinity')")" = 0 ] \
    && [ -z "$(find "$DATA/pg_wal/archive_status" -name '*.ready' -mmin +10 2> /dev/null | head -n 1)" ]
}

copy_outside() {
  local code
  for _ in 1 2; do
    restic backup --quiet --host poshora --exclude '/files/framework' /backup /files /photos; code=$?
    # 3: a file went away while it was read. Once more, then it is a fault.
    [ $code = 3 ] || break
  done
  return $code
}

base() {
  say "base backup: $1"
  pgb backup --type="$1" || return 1
  [ "$1" = full ] && mark full
  mark base
}

clean() {
  # Nothing younger than 15 days is touched: the lock of the place outside would not let it go anyway.
  say "old copies go: all of 15 days stay, then one for each of 30 days"
  restic forget --quiet --host poshora --keep-within 15d --keep-daily 30 --prune && restic check --quiet --read-data-subset=2% && mark cleaned
}

# restore_db FOLDER_OF_BACKUP DATA_FOLDER WHEN ...
restore_db() {
  local from=$1 to=$2 when=$3; shift 3
  install -d -o postgres -g postgres -m 0700 "$to"
  if [ "$when" = newest ]; then
    pgb --repo1-path="$from" --pg1-path="$to" "$@" restore
  else
    pgb --repo1-path="$from" --pg1-path="$to" --type=time --target="$when" --target-action=promote "$@" restore
  fi
}

practice() {
  local at from=/practice/outside to=/practice/data begun rows live back result=1
  begun=$(date +%s)
  at=$(date -u -d '-15 minutes' '+%F %T+00')
  say "practice: everything from outside, as it was at $at"
  find /practice -mindepth 1 -delete
  chmod 0755 /practice
  install -d -o postgres -g postgres -m 0700 /practice/socket
  if restic restore latest --quiet --host poshora --include /backup --target "$from" && chmod 0755 "$from" \
    && restore_db "$from/backup" "$to" "$at" --archive-mode=off; then
    gosu postgres postgres -D "$to" -c listen_addresses= -c unix_socket_directories=/practice/socket -c archive_mode=off \
      -c shared_buffers=128MB -c max_connections="$(sql 'show max_connections')" > /practice/log 2>&1 &
    for _ in $(seq 1 600); do
      [ "$(PGHOST=/practice/socket sql 'select pg_is_in_recovery()' 2> /dev/null)" = f ] && break
      sleep 1
    done
    rows="select (select count(*) from migrations) || ' ' || (select count(*) from shops where created_at <= '$at') || ' ' || (select count(*) from orders where created_at <= '$at')"
    live=$(sql "$rows"); back=$(PGHOST=/practice/socket sql "$rows")
    say "steps of tables, shops, orders: here $live, brought back ${back:-nothing}"
    # Since then an old order can have been deleted here, so the copy may hold more, but never less.
    if awk -v a="$live" -v b="$back" 'BEGIN { n = split(a, x, " "); m = split(b, y, " "); if (m != 3 || n != 3) exit 1; for (i = 1; i <= 3; i++) if (y[i] + 0 < x[i] + 0) exit 1 }'; then
      result=0
      mark practiced
      printf '%s  %s  %s s\n' "$(date '+%F %T')" "$back" $(($(date +%s) - begun)) >> /reports/practices
      chmod 0644 /reports/practices
    fi
    gosu postgres pg_ctl -D "$to" -m fast -w stop > /dev/null
  fi
  [ $result = 0 ] && say "practice: good, $(($(date +%s) - begun)) seconds" || { say "PRACTICE FAILED"; tail -n 20 /practice/log 2> /dev/null; }
  find /practice -mindepth 1 -delete
  return $result
}

bring() {
  local from=$1 when=$2 kept
  if [ "$from" = outside ]; then
    say "from outside: change log, files and photos"
    restic restore latest --host poshora --target / --include /backup --include /files --include /photos || return 1
  fi
  if [ -n "$(ls -A "$DATA" 2> /dev/null)" ]; then
    kept="$DATA.before-$(date +%Y%m%d-%H%M%S)"
    mv "$DATA" "$kept"
    say "the database that was here is kept: $kept"
  fi
  install -d -o postgres -g postgres -m 0755 "$(dirname "$DATA")"
  restore_db /backup "$DATA" "$when" && say "the database lies ready"
}

always() {
  local begun
  trap 'exit 0' TERM INT
  [ -s /reports/begun ] || mark begun
  while :; do
    begun=$(date +%s)
    # Only locks whose owner is dead. One of those would stop every copy after it.
    restic unlock --quiet 2> /dev/null
    if sql 'select 1' > /dev/null 2>&1; then
      pgb stanza-create
      if [ "$(day base)" = never ]; then base full
      elif [ "$(day base)" != "$(date +%F)" ] && [ "$(date +%-H)" -ge 2 ]; then base "$([ "$(date +%u)" = 5 ] || [ "$(date +%F -d "-7 days")" \> "$(day full)" ] && echo full || echo incr)"; fi
      # The change log of this minute is closed first and has to arrive, or the copy would end some minutes ago.
      pgb check || say "the newest change log does not arrive"
      if ready_outside && copy_outside; then
        if log_moves; then mark copied; else say "THE CHANGE LOG STANDS STILL"; fi
        [ "$(day cleaned)" != "$(date +%F)" ] && [ "$(date +%-H)" -ge 3 ] && clean
        [ "$(age practiced)" -gt 2419200 ] && [ "$(age begun)" -gt 7200 ] && [ "$(date +%-H)" -ge 3 ] && [ "$(date +%-H)" -lt 6 ] && practice
      else
        say "THE COPY OUTSIDE FAILED"
      fi
    else
      say "the database does not answer"
    fi
    sleep $((begun + EVERY > $(date +%s) ? begun + EVERY - $(date +%s) : 1)) & wait $!
  done
}

case "${1:-}" in
  always) always ;;
  practice) practice ;;
  bring) bring "$2" "$3" ;;
  *) exec "$@" ;;
esac
