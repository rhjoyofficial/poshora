#!/bin/sh
# Lays the files of this release beside those of the releases before. Who still has an old page open finds its files too.
set -eu
cd /app
mkdir -p shared/build/assets shared/photos
# The names of these change with what is in them, so one that is there is never written again.
cp -R --update=none public/build/assets/. shared/build/assets/
(cd public/build/assets && find . -type f) | (cd shared/build/assets && xargs touch -c)
find public -mindepth 1 -maxdepth 1 ! -name photos ! -name build ! -name '*.php' ! -name '.*' -exec cp -R --remove-destination {} shared/ \;
find shared/build/assets -type f -mtime +60 -delete
