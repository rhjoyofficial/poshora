#!/bin/sh
# Every container of the app begins here. The settings are read once and kept in memory for as long as it runs.
set -eu
cd /app
# The list of deleted shops is there from the first day, so that a missing one is a fault (see restore.sh).
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/app/private/gone
php artisan optimize --quiet
exec "$@"
