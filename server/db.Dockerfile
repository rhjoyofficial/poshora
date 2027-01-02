# PostgreSQL with the program that keeps its change log. Its name is made from the files below, so a release of the
# website does not restart the database.
FROM postgres:18.7
RUN apt-get update && apt-get install -y --no-install-recommends pgbackrest && rm -rf /var/lib/apt/lists/* \
    && dpkg --compare-versions "$(pgbackrest version | sed 's/[^0-9.]//g')" ge 2.60.2 \
    && install -d -o postgres -g postgres -m 0750 /backup
COPY server/pgbackrest.conf /etc/pgbackrest/pgbackrest.conf
COPY --chmod=0755 docker/postgres/01-roles.sh /docker-entrypoint-initdb.d/01-roles.sh
