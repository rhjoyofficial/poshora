#!/bin/sh
# Every container of the app begins here. The settings are read once and kept in memory for as long as it runs.
set -eu
cd /app
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views
php artisan optimize --quiet
exec "$@"
