# Base backups, the copy outside, and the practice of bringing it back.
ARG DB_IMAGE
FROM restic/restic:0.20.0 AS restic
FROM ${DB_IMAGE}
COPY --from=restic /usr/bin/restic /usr/local/bin/restic
COPY --chmod=0755 server/backup.sh /usr/local/bin/backup
ENV TZ=Asia/Dhaka
ENTRYPOINT ["backup"]
CMD ["always"]
