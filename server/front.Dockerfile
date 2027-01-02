# The part that strangers talk to. No code and no password in it. It changes only when this file or the Caddyfile does,
# so a release of the website does not touch it and nobody is cut off.
FROM caddy:2.11.9-alpine
# The right to open low ports is not needed here, and with it the program does not start when all rights are taken away.
RUN setcap -r /usr/bin/caddy && mkdir -p /var/log/visits /srv/public && chown 1000:1000 /var/log/visits
COPY server/Caddyfile /etc/caddy/Caddyfile
USER 1000:1000
