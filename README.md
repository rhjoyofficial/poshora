# Poshora (পসরা)

A shop builder and back office for people who sell online in Bangladesh. One system holds many shops: each seller gets a shop page, orders, stock, courier work and a clear answer to "what was left today?".

**Status:** built, not open yet. Payments, SMS, messages, ads and calls were tried against stand-ins, not against the real companies.

## What works now
- Sign in with a phone code, or with Google once its keys are set
- Open a shop and pick a free address
- Add staff by phone and set what each person may do
- A change log that the website itself cannot edit
- Products with sizes, stock with a full history, and import from an old site
- A shop page and checkout that work without scripts
- Orders by checkout, by hand or from a pasted message, with printing
- Couriers, SMS to buyers and ad tracking, all against practice versions until a shop puts in its own keys
- Purchases, costs and what was really left, returns, and matching the payments of couriers
- Payment in advance: through bKash, or to the seller's own number with a TrxID that somebody checks. A small Android app (`phone/`) can do the checking
- The look of the shop by hand or in the seller's own words, as a draft first
- Own names for shops, messages and calls in one place, bookings, offers, and a link with a WooCommerce shop
- Plans, a balance, and leaving with all data
- Files of the live server with release, way back, backup and practice: [server/README.md](server/README.md). What to do when something breaks: [server/TROUBLE.md](server/TROUBLE.md). All settings: [server/live.env.example](server/live.env.example)
- Bangla first, with an English switch

## Built with
Laravel 13 on PHP 8.5, PostgreSQL 18, Valkey, React 19 with Inertia, Tailwind CSS 4.

## How shops are kept apart
Two locks, tested separately:
1. Every query for shop data is limited to the current shop in the application.
2. PostgreSQL row rules check it again. The website signs in with a role that owns no tables, so it cannot switch the rules off. If no shop is chosen, the database returns nothing.

What this does not do: the website tells the database which shop is open, so the row rules guard against a forgotten filter in our code. They do not replace safe queries, and they do not help if the database password is stolen. The setting lives on the connection, so do not put a pooler in transaction mode in between.

## Run it on your computer
You need Docker and Node 24.

```sh
cp .env.example .env
docker compose run --rm --no-deps app composer install
docker compose run --rm --no-deps app php artisan key:generate
docker compose up -d
docker compose exec app composer migrate
npm install && npm run build
```

Open http://localhost:43500. Sign-in codes are written to `storage/logs/sms.log`.

## Check it
```sh
docker compose exec app composer check
npm run check
```

## Rights
Copyright Rakibul Hasan Joy. All rights reserved. The code is public to read; it is not open source.
