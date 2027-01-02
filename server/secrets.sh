#!/usr/bin/env bash
# Once, on a new server: makes the folder of passwords with new ones in it. What is there already is never touched.
set -euo pipefail
umask 077
to=${POSHORA_SECRETS:-/etc/poshora}
here=$(cd "$(dirname "$0")" && pwd)
mkdir -p "$to"
[ ! -e "$to/app.env" ] || { echo "$to/app.env is there already. Nothing was changed."; exit 1; }
word() { openssl rand -hex 24; }
owner=$(word); app=$(word); memory=$(word)
printf 'POSTGRES_PASSWORD=%s\nDB_OWNER_PASSWORD=%s\nDB_APP_PASSWORD=%s\n' "$(word)" "$owner" "$app" > "$to/db.env"
printf 'DB_OWNER_PASSWORD=%s\n' "$owner" > "$to/owner.env"
printf 'REDIS_PASSWORD=%s\n' "$memory" > "$to/valkey.env"
sed -e "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" -e "s|^DB_PASSWORD=.*|DB_PASSWORD=$app|" -e "s|^REDIS_PASSWORD=.*|REDIS_PASSWORD=$memory|" "$here/live.env.example" > "$to/app.env"
cat > "$to/backup.env" <<END
RESTIC_REPOSITORY=
RESTIC_PASSWORD=$(word)
AWS_ACCESS_KEY_ID=
AWS_SECRET_ACCESS_KEY=
AWS_DEFAULT_REGION=auto
END
chmod 600 "$to"/*.env
echo "Made: $to/app.env, db.env, owner.env, valkey.env, backup.env. Fill the empty lines of app.env and backup.env now."
echo "Then keep a copy of the whole folder in a safe place away from this server. Without RESTIC_PASSWORD nobody can open"
echo "the copy outside, and without APP_KEY nobody can read the keys of the shops in it."
