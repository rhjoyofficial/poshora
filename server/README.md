# The live server

One computer with Docker. Nothing on it is open to the internet but SSH: visitors come through a Cloudflare tunnel that is opened from the inside.

```
visitor > Cloudflare > tunnel > front (Caddy) > app (PHP) > postgres, valkey, visitors
                                                 horizon, slow-worker, clock
```

| Part | What it does | What it may |
|---|---|---|
| tunnel | brings visitors in | no files, no passwords of ours |
| front | files, limits, list of visits for two weeks | no code, no passwords |
| app | makes the pages | changes only photos, files and logs; does not own the tables |
| horizon | orders, parcels, letters, wishes | the same |
| slow-worker | imports and exports | the same |
| clock | everything with a time | the same |
| backup | copies to a place outside | reads everything, has no way in |
| tools | changes of the tables, commands for us | the only one with the password of the owner |

## A new server
1. Ubuntu with Docker and git. Sign-in only with a key. Firewall: `ufw default deny incoming`, `ufw allow OpenSSH`, `ufw enable`.
2. `git clone https://github.com/rhjoyofficial/poshora.git /srv/poshora/code`
3. `/srv/poshora/code/server/secrets.sh`, then fill in `/etc/poshora/app.env`. Keep a copy of `APP_KEY` away from this server.
4. A tunnel in Cloudflare (`cloudflared tunnel create poshora`). Its file goes to `/etc/poshora/tunnel.json`. The name of the app, `*.SHOP_DOMAIN` and `*.DOMAIN_TARGET` are proxied records that lead to the tunnel. The tunnel is also the fallback origin for the own names of shops. Always Use HTTPS is on.
5. The first release, as below. Then a watcher outside that asks `https://APP/up/work` every minute and calls us when it is not "ok".

The usual sizes are for 8 GB of memory. Others go into `/etc/poshora/sizes.env`: `PHP_CHILDREN` (pages), `PHP_FILE_CHILDREN` (files of sellers), `APP_MEMORY`, `HORIZON_MEMORY`, `PG_SHARED`, `PG_CACHE`, `PG_MEMORY`, `VALKEY_MEMORY`, `VALKEY_LIMIT`.

**Against slow senders.** The front server reads small things to their end before the app hears of them, and files of sellers go to helpers of their own. Somebody with any cookie of our name can still hold those few helpers and keep sellers from sending photos. So set one rate rule in Cloudflare: path begins with `/s/`, method POST, more than 60 in a minute from one address, block for a minute.

## A release
```sh
/srv/poshora/code/server/release.sh COMMIT
```
It builds from the commit, reads the settings, saves the database, changes the tables, switches over and looks whether the website, the clock and all workers move. If the tables did not change, visitors notice nothing, and a release that does not work is taken back by itself. If they did, visitors see "in a moment" while that runs.

## The way back
```sh
/srv/poshora/code/server/back.sh
```
It also takes the tables back. If they already hold something the older release does not know, it says no and everything stays as it is: then a new release repairs it.

## Commands for us
```sh
/srv/poshora/code/server/tool.sh php artisan bills:look
```
`php artisan list` shows the others: `names:look`, `calls:look`, `watch:look`, `watch:try`, `files:sweep`, `help:person`, `plan:give`, `balance:give`.

## Backup
| | Where | How far back | For |
|---|---|---|---|
| 1 | the database itself | now | |
| 2 | the same server, folder of its own | every minute of the last 7 days or more | a mistake |
| 3 | R2, encrypted before it leaves | the same, each copy of the last 15 days and one for each of the last 30 | the server is lost |

Every five minutes the change log is closed and goes outside together with the files, so at most about six minutes can be lost. Once a day there is a base backup, and old copies go. Nothing in any copy is older than 45 days: a shop that was deleted is then gone everywhere.

**The place outside, once:**
1. A bucket of its own in R2, `poshora-backup`, and a key that may only read and write objects of this bucket. Both go into `backup.env`.
2. Locks, so that nobody who has broken into the server can delete the copies. 14 days for each of these beginnings of names, and none for `index/` and `locks/`, which change all the time and can be made again:
```sh
for part in data/ snapshots/ keys/ config; do
  npx wrangler r2 bucket lock add poshora-backup --name "keep-${part%/}" --prefix "$part" --retention-days 14
done
```
3. The folder `/etc/poshora` in a safe place away from the server. Without `RESTIC_PASSWORD` nobody can open the copy.

**Practice.** Once a month the server brings the copy outside back into an empty place, starts it and counts. `server/tool.sh backup practice` does it now. Each good one is a line in `/reports/practices`. If it was not done for 35 days, or a copy is not fresh, we get an SMS.

**A mistake, back to a minute:**
```sh
/srv/poshora/code/server/restore.sh here "2027-01-05 14:20:00+06"
```
**The server is lost.** Steps 1, 2 and 4 of "A new server", put the saved folder to `/etc/poshora`, then:
```sh
/srv/poshora/code/server/restore.sh outside newest COMMIT
```
The database that was there before is never deleted: it stays beside the new one as `docker.before-...`. Delete it after a few days. Afterwards:
- Shops that had been deleted are deleted again at once. Their list lies with the files (`gone`), not in the database.
- Messages that went out after that minute may go out once more, and payments that came after it are missing. `bills:look` and the page of bKash show which.
- Everything that was switched off or taken away after that minute is back: staff who had been removed, a second step that had been turned off, codes for paper that were used, payment numbers, courier accounts and joined phones from before. Write to every owner to look at Staff, Payments and Couriers, and keep the shops closed for orders until then if more than a few hours are missing.
- Somebody broke into the server and the copies look strange: take an older one with `restic snapshots`, but the list `gone` from the newest. If `index/` was deleted, `restic repair index` makes it again.

Something is wrong: [TROUBLE.md](TROUBLE.md).

## Names without www
Most sellers of names cannot point `example.com` at another name, only at a number. `compose.bare.yaml` is a tiny server for that: it has ports 80 and 443 open and only sends people on to `www.example.com`. Put it on a computer of its own, so that the address of this one stays unknown.
