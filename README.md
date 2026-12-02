# Image Studio

A take-home assessment: an image generation app on the simulated
[Pixelforge API](https://pixelforge.promptedit.dev/docs), built with Laravel, Inertia and Vue.

**Live app:** <https://image-studio-vtni.onrender.com>. It runs on a free host that sleeps when idle, so the first
request can take 50 seconds or more.

## What was asked, and how it is covered

The requirements below are summarised in my own words.

| Requirement | How |
|---|---|
| Users sign in and generate images from a prompt, size, quality and optional reference URLs | Generate page, validated against the provider's limits |
| Show the cost before submitting | Live estimate with an expected and a maximum price |
| Charge Pixelforge's cost plus 25%, and record the actual cost | Exact integer pricing, one ledger entry per successful generation |
| Failed generations cost nothing | No ledger entry, zero price |
| History with live status, estimated and actual cost, and the image | History page, refreshing while anything is unfinished |
| Verify webhooks; cope with duplicate and out-of-order events | Signature check, unique event id, forward-only state machine |
| Deploy publicly | Render, one Docker container with Postgres |

The stretch goals (admin report, credit balances) are not built.

## Money

- All amounts are whole **nanodollars** ($1 = 1,000,000,000) in 64-bit integers. Pixelforge's money strings
  are parsed without floats.
- Provider cost is the sum of tokens × rate across the four token types, with a single division at the end.
- The user pays the provider cost × 1.25, **rounded up to the next nanodollar** (at most $0.000000001, in the
  business's favour).
- Billing uses the rates fixed on the generation, not the current price list.
- The screen shows six decimals; hover for the exact nine. Rounded values are never stored or summed.

**The estimate** knows image and output tokens exactly. It assumes one text token per four characters and the
middle of the reasoning range. The maximum adds 15% to text tokens and takes the top of the reasoning range.

## How a generation works

1. The app stores the row with its estimate, then queues a job.
2. The job calls Pixelforge with the row's UUID as the `Idempotency-Key` and in `metadata`.
3. The create response, webhooks and polling all go through one state machine. It locks the row, only moves
   status forward, never leaves `succeeded` or `failed`, and writes the charge in the same transaction as
   success. A unique ledger key backs that up.

A webhook that arrives before the create call returns is matched by the UUID in `metadata`. Such a match is
refused and logged if the row already holds a different Pixelforge id.

## Decisions for the awkward cases

**A timeout is not a failure.** Pixelforge may have accepted a request whose response was lost. The app records
that doubt *before* sending. A request in doubt is never failed just because retries ran out: it is retried
with the same key and shown as "Awaiting confirmation". A rejected prompt or invalid parameters (400, 422)
do fail it. A 408 or 409 never fails a row.

**Retries are bounded.** Up to 8 attempts with growing delays that respect `Retry-After`. Waiting on a rate or
concurrency limit is counted separately (up to 40 waits). When every attempt provably created nothing, the
generation fails for free with the reason.

**Automatic recovery has an end.** Sending stops one hour after the request, so a long outage cannot create a
charge days later. Polling stops 24 hours after acceptance. Such a generation shows "Needs review" and is
logged; it is not marked failed, and a late webhook still completes and charges it. An operator can resend an
unaccepted one:

```bash
php artisan generations:resend {id}
```

It warns about the possible charge and asks for confirmation.

**Webhooks** are verified (HMAC-SHA256 over the raw body, five-minute window), then stored and applied in one
transaction. If applying fails, nothing is stored and Pixelforge's retry starts clean.

**Polling fallback.** Every minute, accepted generations with no news for 60 seconds are polled (at most 20 a
run). One bad record does not block the others.

**Account deletion is removed**, and foreign keys restrict deletes, so charge records are not lost.

## Run it locally

Needs PHP 8.3+ with SQLite, Composer and Node.js.

```bash
touch database/database.sqlite
composer run setup
```

Add a Pixelforge API key to `.env` as `PIXELFORGE_API_KEY`. Then run each in its own terminal:

```bash
php artisan serve
php artisan queue:work
php artisan schedule:work
```

**Run exactly one queue worker.** The job's uniqueness lock can expire while a job waits; with several
workers, one could fail a generation while another's request is still unanswered.

Pixelforge cannot send webhooks to localhost, so locally the status arrives by polling and can take a minute
or two. To receive webhooks, expose the app through a tunnel, set the API key's webhook URL to
`/webhooks/pixelforge`, and put its signing secret in `PIXELFORGE_WEBHOOK_SECRET`.

The prompt keywords from the Pixelforge docs, such as `[succeed]`, `[fail]`, `[blocked]`, `[overloaded]` and
`[slow]`, exercise the failure paths.

## Deployment

The `Dockerfile` builds one image. In its container, a supervisor runs the web server (Apache), one queue
worker and the scheduler. On each start it caches the configuration, runs database migrations and then starts
the three processes. A failed migration stops the start. The health check path is `/up`.

| Setting | Use |
|---|---|
| `APP_KEY` | Required. Laravel's encryption key, in the `base64:` format |
| `APP_URL` | Required. The public address of the app |
| `DB_URL` | Required. Postgres connection string |
| `PIXELFORGE_API_KEY` | Needed to submit and poll generations. Use a separate key per environment |
| `PIXELFORGE_WEBHOOK_SECRET` | Needed for webhooks: that key's signing secret |
| `PORT` | Port the web server listens on. Defaults to 10000 |

Set that key's webhook URL to `/webhooks/pixelforge` on the app's address. The image sets production defaults
for the rest. Cookies are marked secure, so serve the app over HTTPS.

The app expects to sit behind a proxy that ends HTTPS. It trusts the forwarded scheme, port and client
address, but not the forwarded host, because password reset links are built from the host.

**One queue worker:** if the host starts a new container before stopping the old one, two workers can run
briefly during a redeployment. Redeploy when no generation is waiting to be sent, and submit nothing until it
finishes.

**Sleeping hosts:** while a host has the app asleep, the queue and scheduler are stopped too.

## Tests

```bash
php artisan test
```

They use in-memory SQLite. Any HTTP request without a fake throws, and the test database and Pixelforge
settings override `.env` and shell variables.

## Checked so far

- Local end-to-end run against the Pixelforge API, with status by polling.
- Every successful charge from that run recalculated from token usage and rates, and provider totals matched to
  Pixelforge's usage page.
- In Docker with a temporary Postgres 18 database: the image builds, migrations run, the health page responds,
  forwarded HTTPS produces HTTPS links, a forged forwarded host is ignored, a scheduled sync runs, its
  "needs review" warning reaches the container logs, and the container stops cleanly.
- On the deployed app: one successful generation, one `[fail]` generation (not charged) and one `[duplicate]`
  generation (charged once), with real webhook deliveries accepted and an unsigned request refused. The two
  charges matched Pixelforge's usage total plus 25%, shown to six decimals.
- Not yet checked: two requests waiting on the same row lock (SQLite, used by the tests, does not lock rows).

## Known limitations

- After a hard kill during a sync run, the fallback can pause for up to 10 minutes until the overlap lock expires.
- The live estimate counts untrimmed text, and shows the previous price briefly while updating.
- Pricing errors are not cached, and the poller does not use `Retry-After`.
- History shows the newest 50 generations without pagination.
- Accepted generations that need review have no operator command.
- Password reset does not send email: the image sets `MAIL_MAILER=log`, so reset links are written to the logs.
- Image links expire after 24 hours; images are not copied to the app's own storage.
- There is no global rate limiter, and the design assumes one queue worker.
