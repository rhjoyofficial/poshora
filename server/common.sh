# Shared by the scripts next to it. Not started by itself.
umask 077
ROOT=${POSHORA_HOME:-/srv/poshora}        # releases, dumps, the history
SECRETS=${POSHORA_SECRETS:-/etc/poshora}  # passwords and keys, outside the code
CODE=${POSHORA_CODE:-$ROOT/code}          # a clone of the repository
PROJECT=${POSHORA_PROJECT:-poshora-live}
HISTORY=$ROOT/history                     # one line for each release: time, commit, last step of the tables before it
KEEP=4
export SECRETS
# Parts that are switched on with a word, like "tunnel".
export COMPOSE_PROFILES=${POSHORA_PARTS-tunnel}

say() { printf '%s  %s\n' "$(date +%H:%M:%S)" "$*"; }
stop() { printf '\nSTOPPED: %s\n' "$*" >&2; exit 1; }

[ -f "$SECRETS/app.env" ] || stop "$SECRETS/app.env is missing. See server/README.md."
# Sizes of this server, if they differ from the usual ones.
if [ -f "$SECRETS/sizes.env" ]; then set -a; . "$SECRETS/sizes.env"; set +a; fi
APP_HOST=$(sed -n 's|^APP_URL=https\{0,1\}://\([^/:]*\).*|\1|p' "$SECRETS/app.env" | tail -1)
export APP_HOST
TUNNEL_ID=$(sed -n 's|.*"TunnelID" *: *"\([0-9a-f-]*\)".*|\1|p' "$SECRETS/tunnel.json" 2>/dev/null || true)
export TUNNEL_ID
[ -n "$APP_HOST" ] || stop "APP_URL is missing in app.env."

mkdir -p "$ROOT/releases" "$ROOT/dumps"
touch "$HISTORY"

# One at a time.
alone() {
  mkdir "$ROOT/busy" 2>/dev/null || stop "another release is running. If not, remove the empty folder $ROOT/busy."
  trap 'rmdir "$ROOT/busy" 2>/dev/null || true' EXIT
}

# with COMMIT ...: docker compose as that release describes it
# The front server and the database are named after the files they are made of. Same files, same name: then a release
# leaves them alone.
mark_of() { (cd "$ROOT/releases/$1" && shift && sha256sum "$@" | sha256sum | cut -c1-12); }
with() {
  local release=$1 db; shift
  db=$(mark_of "$release" server/db.Dockerfile server/pgbackrest.conf docker/postgres/01-roles.sh)
  RELEASE=$release DB=$db FRONT=$(mark_of "$release" server/front.Dockerfile server/Caddyfile) \
  BACKUP=$(mark_of "$release" server/db.Dockerfile server/pgbackrest.conf server/backup.Dockerfile server/backup.sh) \
  docker compose -p "$PROJECT" -f "$ROOT/releases/$release/server/compose.yaml" ${POSHORA_MORE:+-f "$POSHORA_MORE"} "$@"
}
# fetch WORD: the full number of a commit that may run here
fetch() {
  local found
  if [ -z "${POSHORA_TRIAL:-}" ]; then git -C "$CODE" fetch --quiet origin; fi
  found=$(git -C "$CODE" rev-parse --verify --quiet "$1^{commit}") || stop "there is no commit $1."
  if [ -z "${POSHORA_TRIAL:-}" ]; then
    git -C "$CODE" merge-base --is-ancestor "$found" origin/main || stop "this commit is not on main, so nobody has checked it."
  fi
  echo "$found"
}
# make COMMIT: unpacks and builds it
make() {
  if [ ! -d "$ROOT/releases/$1" ]; then
    # From the commit itself and not from a folder in which somebody may have changed something.
    rm -rf "$ROOT/releases/.new"; mkdir "$ROOT/releases/.new"
    git -C "$CODE" archive "$1" | tar -x -C "$ROOT/releases/.new"
    mv "$ROOT/releases/.new" "$ROOT/releases/$1"
  fi
  local part image
  for part in app front postgres backup; do
    image=$(with "$1" config --format json | sed -n 's|.*"image": "\(poshora-'"${part/postgres/db}"':[^"]*\)".*|\1|p' | head -n 1)
    docker image inspect "$image" > /dev/null 2>&1 || with "$1" build "$part"
  done
}
publish() { tool "$1" publish; }

tool() { local release=$1; shift; with "$release" run --rm -T --no-deps tools "$@"; }

commit_at() { tail -n "$1" "$HISTORY" | head -n 1 | cut -d' ' -f2; }
lines() { grep -c . "$HISTORY" || true; }

sql() { with "$1" exec -T postgres psql -U postgres -d poshora -v ON_ERROR_STOP=1 -tAc "$2" | tr -d '\r'; }
# table_step COMMIT: number of the last change of the tables, and how many there are
table_step() {
  if [ "$(sql "$1" "select to_regclass('public.migrations') is not null")" = t ]; then
    sql "$1" "select coalesce(max(batch), 0) || ' ' || count(*) from migrations"
  else
    echo "0 0"
  fi
}

dump() {
  local file; file="$ROOT/dumps/$(date +%Y%m%d-%H%M%S)-$2.dump"
  with "$1" exec -T postgres pg_dump -U postgres -Fc poshora > "$file.part"
  [ -s "$file.part" ] || stop "the dump of the database is empty."
  mv "$file.part" "$file"
  say "database saved: $file"
  # Names of ours only, the newest five stay.
  ls -1t "$ROOT"/dumps/*.dump | tail -n +6 | while read -r old; do rm -f -- "$old"; done
}

# Buyers see one page that says "in a moment", and no job runs while the tables change.
close() { with "$1" exec -T app php artisan down --retry=30; with "$1" stop -t 330 horizon slow-worker clock; }
open() { with "$1" exec -T app php artisan up; }

# well COMMIT: the website answers and the clock and all workers move
well() {
  local i
  for i in $(seq 1 20); do
    with "$1" exec -T front wget -qO /dev/null --header "Host: $APP_HOST" http://127.0.0.1:8080/up 2>/dev/null && break
    [ "$i" = 20 ] && return 1
    sleep 1
  done
  say "the website answers"
  for i in $(seq 1 40); do
    with "$1" exec -T front wget -qO /dev/null --header "Host: $APP_HOST" http://127.0.0.1:8080/up/work 2>/dev/null && { say "clock and workers move"; return 0; }
    sleep 5
  done
  return 1
}
