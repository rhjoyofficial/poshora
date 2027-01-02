# An alarm came. What now?

First: `server/tool.sh php artisan watch:look` says everything that is wrong at this moment. Then the line below. `TOOL` stands for `/srv/poshora/code/server/tool.sh`.

To see what a part says: `docker logs --tail 100 poshora-live-app-1` (or `front-1`, `horizon-1`, `slow-worker-1`, `clock-1`, `postgres-1`, `backup-1`, `tunnel-1`). Errors of the website: `TOOL sh -c 'tail -n 100 storage/logs/laravel-*.log'`. They hold no phone numbers and no addresses, and they have to stay so.

| The SMS says | Look at | What helps |
|---|---|---|
| **nothing, but the watcher outside calls** | `docker ps`, then `curl -I https://APP/up` | All parts are up: the tunnel or Cloudflare. Parts are missing: `server/release.sh` says what runs, `docker start NAME`. The computer is gone: "The server is lost" in README.md |
| The queue ... stands still | `docker logs poshora-live-horizon-1` | `docker restart poshora-live-horizon-1` (imports: `slow-worker-1`). Waiting jobs are kept and go on |
| The SMS company / Steadfast / Pathao / RedX does not work just now | the page of that company | Wait. Orders go on, and parcels and letters are tried again by themselves. Nobody can sign in without SMS: if it lasts longer than an hour, tell the sellers in the Facebook group |
| ... errors in the last minutes | the log of the website | Began with a release: `server/back.sh`. Else repair forward |
| ... wrong sign-in codes within an hour | the list of visits: `docker exec poshora-live-front-1 tail -n 500 /var/log/visits/visits.log` | One network: block it in Cloudflare. Many: switch on "Under Attack" there |
| The memory for sign-ins and queues is ... full | Is a queue long? `TOOL php artisan horizon:status`, `TOOL php artisan queue:monitor redis:default,redis:couriers,redis:messages` | `VALKEY_MEMORY` up in `sizes.env`, then release the same commit again |
| The disk is ... full | `df -h`, `docker system df`, `du -sh /srv/poshora/dumps` | `docker image prune -a` (never `volume prune`), then `TOOL php artisan files:sweep` |
| ... jobs broke within an hour | `TOOL php artisan queue:failed` | When the cause is gone: `TOOL php artisan queue:retry all`. Nothing is paid, booked or sent twice by that |
| ... shops invite people who do not know them | the numbers in the SMS | Their invitations have stopped already. Talk to the shop |
| ... names could not be closed outside | the table `names_to_close` | Usually the key of Cloudflare is old |
| ... payments of plans that nobody could settle | `TOOL php artisan bills:look` | Look into the page of bKash, then `bills:ask` or `bills:never` |
| ... names paid and not there | `TOOL php artisan names:look` | `names:give-back`: the seller gets the money back |
| ... calls without an end | `TOOL php artisan calls:look` | Usually the telephone company forgot to say it. They cost nothing more |
| The copy outside is not fresh | `docker logs poshora-live-backup-1` | The key of R2, or no space there. Nothing is lost as long as this server lives, but repair it today |
| There was no base backup last night | the same | `docker restart poshora-live-backup-1` |
| Bringing the backup back was not practised | the same | `TOOL backup practice` |

## Somebody broke in, or data got out
1. Close the door: `TOOL php artisan down`, or stop the tunnel: `docker stop poshora-live-tunnel-1`. Do not delete anything, it is needed to see what happened.
2. Write down when it was seen and by whom.
3. New passwords and keys: all files in `/etc/poshora`, the keys at Cloudflare, bKash, the SMS company, Meta and the couriers. A new `APP_KEY` makes the keys of the shops unreadable, so the old one goes to `APP_PREVIOUS_KEYS`.
4. Everybody signs in anew: `TOOL php artisan cache:clear` is not enough, so `docker exec poshora-live-valkey-1 sh -c 'REDISCLI_AUTH=$REDIS_PASSWORD valkey-cli FLUSHALL'`, and in the database `update users set signed_out_at = now()`.
5. Which shops, which rows, since when: the list `audit_entries`, the visits, the log.
6. Ask the legal adviser the same day whether and how the sellers, their buyers and the authority have to be told.
7. Only then open again.

## Once a week, ten minutes
- `TOOL php artisan watch:look` is empty.
- `df -h` under 70 %.
- `TOOL sh -c 'tail -n 3 storage/reports/practices'`: the last practice is not older than a month.
- GitHub: the checks of the night are green.
- `apt update && apt upgrade`, and a restart of the computer when it asks for one. Everything comes up by itself.
