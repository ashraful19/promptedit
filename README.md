# PromptEdit image generation (take-home)

A Laravel 13 + Vue 3 (Inertia) app where users sign in, generate images through the
[Pixelforge](https://pixelforge.promptedit.dev/docs) API, and are charged exactly what each
image cost plus a 25% markup.

- **Generate** (`/generate`): prompt, size, quality and up to 4 reference image URLs, with a live
  price (an expected estimate and the maximum it can cost) before submitting.
- **History** (`/generations`): every generation with live status, image, estimated and charged
  cost, and the reason a generation failed.
- **Credits**: a balance per user, a fake "Buy credits" button, and generations the user can't afford are blocked.
- **Admin report** (`/admin/report`): credit spend, provider cost and profit per UTC day and per user,
  checked day by day against Pixelforge's `GET /v1/usage`.

## Running it locally

Requires Docker (the app runs on [Laravel Sail](https://laravel.com/docs/sail) with Postgres).

```bash
cp .env.example .env
composer install
./vendor/bin/sail up -d
./vendor/bin/sail artisan key:generate
./vendor/bin/sail artisan migrate
npm install && npm run build

./vendor/bin/sail artisan queue:work      # sends generations to Pixelforge
./vendor/bin/sail artisan schedule:work   # recovers results whose webhooks were lost
```

The app is at http://localhost:8000.

Configure Pixelforge in `.env` (create a separate API key per environment):

```dotenv
PIXELFORGE_API_KEY=...
PIXELFORGE_WEBHOOK_SECRET=whsec_...
ADMIN_EMAILS=you@example.com   # who can open the admin report
```

Pixelforge can't reach `localhost`, so expose the app with `./vendor/bin/sail share` (or ngrok /
Cloudflare Tunnel) and set the key's webhook URL to `https://<tunnel>/api/webhooks/pixelforge`.

Tests run against Postgres: `./vendor/bin/sail test`.

## How the money works

**Amounts are integer nanodollars** (1 USD = 10⁹). Pixelforge prices are exact decimals with up to
nine places, so floats are never used; strings from the API are parsed digit by digit
(`App\Support\Money`) and the browser only ever receives formatted strings.

**Provider cost** is computed from the generation's own `usage` and the `rates` Pixelforge stored on
it when it was created (rates can change later): `Σ tokens × rate ÷ 1,000,000`. With rates of at
most three decimals this is always a whole number of nanodollars; if a rate ever breaks that, the
code refuses rather than silently rounding.

**User price** is provider cost × 1.25, rounded **up** to the next nanodollar. That rounding is at
most $0.000000001 per generation, and in our favour, so we never lose money.

**Price shown before submitting.** Output and reference-image tokens are known exactly; text tokens
(±15% of `ceil(characters / 4)`) and reasoning tokens (a range per quality) are not. The page shows:

- an **estimate**: expected text tokens and the middle of the reasoning range, and
- a **maximum**: text +15% (rounded up) and the top of the reasoning range.

Quotes use the live rates from `GET /v1/pricing` (cached for 10 minutes); the token rules come from
the same response rather than being hard-coded.

**Holds instead of debt.** Submitting holds the *maximum* from the user's balance in the same
transaction that creates the generation, with the user row locked, so two quick clicks can't spend
the same credits. When the result arrives, the hold is swapped for the exact price (`balance +=
held − price`). Failed generations cost nothing, and their hold is returned in full.

## Handling Pixelforge's behaviour

| Pixelforge does | The app |
| --- | --- |
| Rate limits, concurrency limits, overloads (429 / 503) | The submit job waits `Retry-After` (at least an exponential backoff with jitter) and retries for up to 15 minutes, because waiting for one of the 3 concurrency slots is normal when slow generations are ahead. The history shows "Waiting for capacity" meanwhile, then fails the generation for free if it never gets through. |
| Network errors and timeouts | Retried with the **same `Idempotency-Key`**, so a request that actually got through is never created or billed twice. |
| Daily quota used up, content policy, validation | Not retried; the generation fails for free with a clear message. |
| Webhooks delivered twice | Each event id is stored with a primary key, in the same transaction that applies it. A repeat is a no-op. |
| Webhooks out of order | Statuses only move forward (`pending → queued → processing → succeeded/failed`); a late `processing` after `succeeded` is ignored. |
| A webhook before the create call returns | Each generation's UUID travels in `metadata`, so results are matched by our key (and must also agree with the Pixelforge id we stored). A UUID is never reused, unlike an auto-increment id after a database reset. |
| Webhooks lost entirely | `generations:sync` (every minute) polls generations that have been quiet for 2 minutes, in batches small enough to respect the 60 req/min limit. |
| Image URLs expire after 24 hours | Expired links aren't sent to the browser; the history shows "Image link expired". |

Every status change goes through `GenerationUpdater`, which locks the generation row. Webhooks, polls
and the create response can race each other and still charge exactly once. Webhooks are verified
with HMAC-SHA256 over the raw body, compared in constant time, and rejected if the timestamp is more
than 5 minutes old.

## Decisions on details the brief left open

- **Fractions of a cent** are kept exactly and shown in full (e.g. `$0.3818875`). Rounding each
  generation up to a whole cent would add up to 43% to the cheapest image ($0.014 → $0.02), and
  rounding to the nearest cent would lose us money.
- **The estimate shown in History** is the expected price at submission; the charged amount is exact.
- **Reference images** are validated as `http(s)` URLs only. Pixelforge doesn't download them, so neither do we.
- **We gave up, but Pixelforge created it anyway.** If our submit job gives up after network errors
  while Pixelforge had in fact accepted the request, a later webhook or poll still records the
  generation and charges for it, because we were billed for it.
- **Generations stuck before submission** (for example, a lost queue job) are re-queued by
  `generations:sync` after 20 minutes, past the job's own retry window; the idempotency key keeps that safe.
- **Deleted users**: their generations are kept (with `user_id` set to null) because they are
  financial records, and the admin report must still match Pixelforge.
- **Admin access** is a comma-separated `ADMIN_EMAILS` setting rather than roles, which is enough
  for a single operator page.
- **Webhooks are handled inline** rather than in a queued job: applying one is a couple of row
  updates inside a transaction, well within Pixelforge's 10-second timeout, and it keeps "record the
  event" and "apply the event" atomic.

## Known limitations

- **A balance can dip below zero in two rare cases**: Pixelforge raises its rates between our quote
  and the moment it accepts the generation (the hold was sized with the old rates), or a
  generation we gave up on turns out to have been created after all. We charge what Pixelforge
  charged us; a negative balance blocks new generations until credits are added.
- **If we give up submitting after network errors *and* every webhook for that generation is
  lost**, we never learn that Pixelforge created it: we can't poll without its id, and re-sending
  could create a new one. The admin report would then show a mismatch for that day.
- **Pending generations hold credits for up to 15 minutes** while Pixelforge is at capacity; the
  history explains this while it happens.

## Deploying

`compose.production.yaml` runs everything: the web app (which migrates on start), a queue worker, the
scheduler and Postgres. On [Dokploy](https://dokploy.com) or any Docker host:

1. Set `APP_KEY` (`php artisan key:generate --show`), `APP_URL`, `DB_PASSWORD`, `PIXELFORGE_API_KEY`,
   `PIXELFORGE_WEBHOOK_SECRET` and `ADMIN_EMAILS`.
2. Run `docker compose -f compose.production.yaml up -d --build`, with an HTTPS proxy in front of
   port 8080 of `web`.
3. Point the Pixelforge key's webhook at `https://<domain>/api/webhooks/pixelforge`.

Use a Pixelforge key dedicated to that environment, so its `GET /v1/usage` matches the admin report.

## Where to look

| | |
| --- | --- |
| Money parsing and formatting | `app/Support/Money.php` |
| Pricing, quotes and markup | `app/Services/Pixelforge/Pricing.php` |
| Status changes and charging | `app/Services/Pixelforge/GenerationUpdater.php` |
| Sending to Pixelforge, retries | `app/Jobs/SubmitGeneration.php` |
| Webhooks | `app/Http/Controllers/PixelforgeWebhookController.php` |
| Lost-webhook recovery | `app/Console/Commands/SyncStaleGenerations.php` |
| Admin report | `app/Http/Controllers/AdminReportController.php` |
| Pages | `resources/js/Pages/Generations`, `resources/js/Pages/Admin` |
