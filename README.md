# Camper-pitch reservation system

Online booking system for a motorhome parking area: a multilingual booking form, server-side price verification, Stripe payment, confirmation and reminder emails, and GDPR-oriented data retention.

> This is a sanitized portfolio copy of a production project. The business name, domain, contact details, server paths, logo and images were replaced with placeholders (`Example Camper Area`, `example.com`, `D:/inetpub/webs/example-site`). No credentials were ever committed: secrets are read from `.env` files outside the web root.

## Stack

- Frontend: single-page HTML form, vanilla JavaScript, Tailwind CSS (self-hosted, compiled once), self-hosted fonts (no third-party requests from public pages).
- Backend: PHP 8, PDO with prepared statements, MySQL.
- Integrations: Stripe Checkout and webhooks, Gmail API (OAuth) for email.
- Hosting target: Windows / IIS (`web.config` files).
- Languages in the UI: Italian, English, French, German, Spanish.

## What it demonstrates

| Area | Where |
|---|---|
| Per-vehicle pricing, 7A/10A electricity surcharges, flat online fee, mirrored in front and back end | `main/new_one3.html`, `main/form_to_db.php`, `main/fees.php` |
| Server never trusts the browser's price: the amount is re-read from the database before Stripe is called | `main/create_stripe_checkout_session.php` |
| Stripe signature verification, DB-based idempotency, transactional activation | `main/stripe_webhook.php` |
| CSRF token via server session, HTTPS-only guard | `main/csrf.php`, `main/require_https.php` |
| Pitch capacity logic across shared pools of vehicle lengths, with overflow and reserves | `main/new_one3.html`, `tests/capacity/` |
| Availability config merged from hand-made and engine-written rules | `main/config2.php`, `tests/config2/` |
| Single timezone source of truth (Italian wall-clock time) | `main/clock.php` |
| Log retention: no emails in logs, one file per day, 90-day deletion | `main/log_retention.php` |
| Daily reminder job authenticated by a hashed token | `main/same_day.php` |
| Privacy notice and house rules in five languages | `main/v112026.html`, `main/regolamento_112026.html` |
| Reproducible CSS/font build that removes third-party requests | `build/` |

## Tests

No database or Stripe account is needed. Requires PHP 8 and Node.js.

```bash
php tests/config2/run.php        # availability config merge
node tests/capacity/run.js       # pitch capacity rules
node tests/departure/run.js      # departure-time checks
node tests/pricing/run.js        # front/back pricing parity, plus deliberately broken variants ("mutants") that must be caught
```

The pricing suite starts a local PHP server, computes prices in the browser-side code and in the PHP code for the same inputs, and fails if they differ. It also edits copies of the code on purpose to confirm the tests detect each change.

## Rebuilding CSS and fonts

See [`build/README.md`](build/README.md).

## What is not included

- `db.env`, `stripe.env`, Gmail `credentials.json` / `token.json`, `cacert.pem` (all ignored by `.gitignore`).
- The database schema and the separate pitch-management application that writes `config2.json`.
- The booking form cannot run end to end without them; the tests above do not need them.
