# ListingLab

**AI product listings for small online sellers.** Upload a product photo, a spec-sheet PDF, a voice note or a short video, and ListingLab writes a marketplace-ready listing for it: title, description, tags, category, specs and a suggested price range, in the style of the marketplace you sell on (eBay, Etsy, Amazon, Shopify or Facebook Marketplace).

CIS 3100 (Containerization and App Dev) final project, Fall 2026. Vivan Dave.

**Live on Google Cloud Run:** https://app-processor-u7ii7axcrq-uc.a.run.app/

---

## What it does

1. You log in with your password **and** an authenticator-app code (the login + 2FA system from Labs 3 and 4).
2. You drop a file on the dashboard and pick the marketplace you're selling on.
3. The upload returns right away (HTTP 202). The file goes to a private Cloud Storage bucket, and that fires an event into Pub/Sub.
4. Pub/Sub pushes the event to a separate **AI worker** service. The worker sends the file to **Gemini on Vertex AI** (native PHP SDK) and asks for a JSON answer.
5. The worker parses that JSON into real columns in **Cloud SQL (PostgreSQL)**, and also stores two embeddings with **pgvector**: a 768-number text embedding and a 1408-number image embedding.
6. The dashboard polls every 3 seconds, so you watch the asset go `PENDING → PROCESSING → COMPLETED` live. Click it to see the listing, copy it, or find similar items.
7. Search works by meaning, not keywords, and it's cross-modal: typing "red running shoes" also compares your words against the photos themselves.

## Architecture

```mermaid
flowchart LR
    U[Seller's browser] -->|HTTPS, login + 2FA| A[app-processor<br/>Cloud Run, public]
    A -->|1. save PENDING row| DB[(Cloud SQL<br/>PostgreSQL 16 + pgvector)]
    A -->|2. upload file| GCS[(Cloud Storage<br/>private bucket)]
    GCS -->|3. OBJECT_FINALIZE| PS[[Pub/Sub topic<br/>asset-uploads]]
    PS -->|4. push + OIDC token| W[ai-worker<br/>Cloud Run, private]
    W -->|5. generateContent + embeddings| V[Vertex AI<br/>Gemini + embedding models]
    W -->|6. JSON -> columns + vectors| DB
    A -->|status polling + vector search| DB
    SM[Secret Manager] -.->|DB + SMTP passwords| A & W
    GH[GitHub Actions] -.->|CI tests, build, deploy on main| AR[Artifact Registry] -.-> A & W
```

Locally the same two containers run with Docker Compose. Instead of Cloud Storage they share a Docker volume, and instead of Pub/Sub the worker polls Postgres with `FOR UPDATE SKIP LOCKED` (so the table works as a job queue). The AI is simulated locally so it's free and works offline. One environment variable, `ENV_MODE=LOCAL|CLOUD`, switches between the two.

## How it covers the rubric

| Requirement | Where |
|---|---|
| Multi-stage builds | `app-processor/Dockerfile` (composer → base → test → production) and `ai-worker/Dockerfile` (composer → runtime). Composer and build tools never end up in the final images. |
| Non-root containers | Both images run as `appuser` (uid 1000) on port 8080. CI checks `id -u` isn't 0. |
| docker-compose | `docker-compose.yml`: Postgres + pgvector, app-processor, ai-worker, and a `tests` profile |
| Zero synchronous blocking | `upload.php` stores the file and answers 202 right away. All AI work happens in the worker, triggered by Pub/Sub. |
| Cloud Run | Two services: `app-processor` (public) and `ai-worker` (`--no-allow-unauthenticated`) |
| Pub/Sub | GCS `OBJECT_FINALIZE` → topic `asset-uploads` → push subscription with an OIDC token, retry backoff (10s to 600s) and a dead-letter topic |
| Native Vertex AI SDK | `google/cloud-ai-platform` `PredictionServiceClient`: `generateContent` with JSON mode, plus `predict` for embeddings (`shared/ai.php`) |
| JSON parsed into Cloud SQL | `normalize_listing()` validates Gemini's JSON; `complete_asset()` writes `title`, `category`, `tags TEXT[]`, `summary`, `price_low/high` and the full cleaned JSON in `extracted_metadata JSONB` |
| No hardcoded secrets + IAM | All settings come from env vars. Passwords live in Secret Manager. There are 4 service accounts with only the roles they need. GitHub deploys through Workload Identity Federation, so no JSON key exists anywhere. |
| CI/CD on main | `.github/workflows/ci.yml`: tests + image builds on every push; build, push and deploy to Cloud Run on pushes to `main` |
| Unsupported files + rate limits | Real file-type check (not the extension); unsupported files are logged as FAILED with a reason. 429 `RESOURCE_EXHAUSTED` is retried with exponential backoff + jitter, then handed back to Pub/Sub, then gives up after 5 tries. Damaged files fail before an AI call is paid for. Per-user upload limit is 10 per minute. |
| Dashboard of asset states | `dashboard.php`: live counters + table (PENDING / PROCESSING / RETRYING / COMPLETED / FAILED), detail pop-up, search |
| Advanced: pgvector | `vector(768)` text + `vector(1408)` multimodal embeddings, HNSW cosine indexes, semantic search, cross-modal image search, "find similar" |
| Secured behind Labs 1-4 login | Registration, email verification codes, password reset, TOTP 2FA, admin RBAC, CSRF tokens, sessions stored in Postgres so the containers stay stateless |

## Extra credit: services and business model

ListingLab is meant to be something a reseller would actually pay for. Writing one good listing by hand takes me 10-15 minutes. This drafts it in about 10 seconds from stuff the seller already has.

**Four services** (picked automatically from the file type):

| Service | Input | Output |
|---|---|---|
| Photo to Listing | JPG, PNG, WEBP, HEIC | Title, description, tags, category, colors, condition, price range |
| Spec Sheet to Product Page | PDF | Summary, key features, clean specs table |
| Voice Note to Listing | MP3, WAV, M4A, OGG, FLAC | Transcript + full listing draft |
| Product Video to Listing | MP4, MOV, WEBM | Listing based on what's shown and said |

**Marketplace targeting:** the title length and writing style change per marketplace. For example, eBay titles are capped at 80 characters and are keyword-first, while Etsy listings are warmer and can have up to 13 tags.

**Plans** (`plans.php`). The quota is enforced in `upload.php` and returns HTTP 402 when it's used up:

| Plan | Price | Listings / month | Extras |
|---|---|---|---|
| Starter | $0 | 25 | All services, semantic search |
| Seller Pro | $19 | 500 | CSV export for bulk upload, visual "find similar" |
| Business | $79 | 5,000 | Team seats and API (planned) |

Switching plans is free in this demo (no payment is taken). The admin panel shows plan counts and a demo MRR number, and admins can change a customer's plan. The CSV export protects against spreadsheet formula injection.

## Project layout

```
app-processor/          web front end (Cloud Run service #1)
  Dockerfile            multi-stage: composer -> base -> test -> production
  public/               the only folder Apache serves
    index.php           landing page + login (step 1)
    setup_2fa.php, verify_2fa.php, register.php, adminRegister.php, verify_email.php, reset.php, logout.php
    dashboard.php       upload, live status, search, details pop-up
    upload.php          202 Accepted; stores the file, never waits for AI
    status.php, asset.php, search.php, file.php, export.php, plans.php, admin.php, healthz.php
    assets/app.js       jQuery front end (polling, upload progress, modal, search)
ai-worker/              background worker (Cloud Run service #2)
  Dockerfile            multi-stage: composer -> runtime
  public/index.php      Pub/Sub push endpoint
  worker/poller.php     local-mode job loop
shared/                 code both services use
  ai.php                Vertex AI SDK client (Gemini + embeddings), backoff, simulated AI
  assets.php            asset state machine, processing, pgvector search
  storage.php           local volume or Cloud Storage
  worker.php            Pub/Sub push handling + local poller
  auth.php, session.php, csrf.php, mailer.php, migrate.php, catalog.php, views/
db/migrations/          001_schema.sql (users, sessions, assets, pgvector, HNSW)
bin/initialize.php      runs migrations + creates the first admin on container start
bin/sdk_check.php       offline check that the Google SDK requests are built correctly
deploy/setup_gcp.sh     one-time Google Cloud setup + first deploy (run in Cloud Shell)
tests/                  109 PHPUnit tests (unit + integration against real Postgres + pgvector)
.github/workflows/ci.yml
docker-compose.yml
```

## Run it on your computer

You need Docker Desktop.

```bash
cp .env.example .env          # then fill in POSTGRES_PASSWORD, the admin login and your Mailtrap SMTP login
docker compose up -d --build
```

Open http://localhost:8080. Log in with `INITIAL_ADMIN_EMAIL` / `INITIAL_ADMIN_PASSWORD` from `.env`, or register a new account (the verification code goes to your Mailtrap inbox).

Locally the AI is simulated. It reads hints from the file name (try `red_canvas_sneakers.jpg`) and makes real vectors from the words, so search still works. Two demo file names:

* a name containing `ratelimit` fakes two 429 rate-limit errors before succeeding (watch it go RETRYING → COMPLETED)
* a name containing `corrupt` fakes a permanent failure

Useful commands:

```bash
docker compose logs -f ai-worker                  # watch the worker pick up jobs
docker compose --profile test run --rm tests      # run all PHPUnit tests in a container
docker compose exec ai-worker php bin/sdk_check.php   # check the Vertex AI SDK is installed right
docker compose down -v                            # delete the local database and uploads
```

## Deploy to Google Cloud

In Cloud Shell:

```bash
git clone https://github.com/<you>/<repo>.git && cd <repo>
bash deploy/setup_gcp.sh
```

The script is safe to run more than once. It:

* turns on the APIs
* waits for Cloud SQL and creates the database and user
* stores secrets in Secret Manager (it asks for the Mailtrap login once)
* creates the private bucket, Artifact Registry and 4 service accounts with least-privilege roles
* sets up Pub/Sub + the bucket notification
* builds and pushes both images
* checks which Gemini and embedding models the project can use (model names change over time, so nothing is hardcoded)
* deploys both Cloud Run services and wires the push subscription to the worker
* sets up Workload Identity Federation for GitHub

At the end it prints the live URL, the first admin login, and 4 GitHub repository variables. Add those under **Settings → Secrets and variables → Actions → Variables**, and from then on every push to `main` is tested and deployed automatically.

## Configuration

Everything is an environment variable. Locally the values come from `.env`. On Cloud Run they come from `--env-vars-file`, and the secrets from Secret Manager.

| Variable | Local | Cloud |
|---|---|---|
| `ENV_MODE` | `LOCAL` | `CLOUD` |
| `AI_MODE` | `simulate` | `vertex` |
| `DB_HOST` / `DB_SOCKET` | `db` | `/cloudsql/PROJECT:REGION:INSTANCE` |
| `DB_NAME`, `DB_USER`, `DB_PASSWORD` | from `.env` | env + Secret Manager |
| `GCS_BUCKET`, `GCP_PROJECT` | (not used) | set by the script |
| `GEMINI_MODEL`, `GEMINI_LOCATION` | (not used) | whatever the script's model check found |
| `TEXT_EMBED_MODEL`, `MM_EMBED_MODEL`, `EMBED_LOCATION` | (not used) | e.g. `text-embedding-005`, `multimodalembedding@001` |
| `SMTP_*`, `MAIL_FROM` | Mailtrap | Mailtrap (password in Secret Manager) |
| `INITIAL_ADMIN_EMAIL`, `INITIAL_ADMIN_PASSWORD` | `.env` | env + Secret Manager |
| `MAX_UPLOAD_MB`, `UPLOADS_PER_MINUTE` | 15, 10 | 15, 10 |

## Resilience, in a bit more detail

* **Upload side:** the file type comes from the bytes (`finfo`), not the file name. Unsupported types get a 415 and a FAILED row so you can see what happened. Too big gets a 413, too fast a 429, over quota a 402.
* **Before the AI call:** damaged images and PDFs without a PDF header fail right away, so we don't pay Gemini to look at junk.
* **During the AI call:** `RESOURCE_EXHAUSTED`, `UNAVAILABLE` and timeouts are retried in-process with exponential backoff + jitter (about 1s, 2s, 4s). If it's still failing, the asset goes to `RETRYING`, the worker answers 503, and Pub/Sub redelivers later with its own backoff. After 5 attempts it's marked FAILED and the message is acknowledged, so a bad file can't loop forever.
* **Duplicates:** Pub/Sub delivers at least once, so claiming a job is one atomic `UPDATE ... WHERE status IN ('PENDING','RETRYING') RETURNING`. A second delivery gets nothing. A job stuck in PROCESSING for 10 minutes (crashed worker) can be claimed again.
* **Model changes:** if a Gemini model is retired, the client falls back to the next model in its list. If Vertex can't read the `gs://` file, it falls back to sending the bytes inline.

## Security notes

* Login needs password + TOTP. The email codes and reset codes are stored only as bcrypt hashes and lock after 5 wrong tries.
* Admin access requires approval by an existing admin (RBAC from Lab 4). Every request rechecks the database, so a revoke takes effect right away.
* CSRF tokens are on every form and every AJAX POST (`X-CSRF-Token` header).
* Sessions are stored in Postgres with strict mode, HttpOnly + SameSite cookies, and `Secure` on HTTPS.
* There's a Content-Security-Policy, and the CDN scripts are pinned with SRI hashes.
* Every asset query includes the user's id, so you can't read, search, download or delete someone else's files. The bucket isn't public; files only come out through `file.php` after that check.
* The worker can only be called by Pub/Sub's service account (Cloud Run IAM), and it ignores events from any other bucket.

## Cost / cleanup

Cloud SQL is the only part that costs money while idle (db-f1-micro). Cloud Run scales to zero. To pause everything after grading:

```bash
gcloud sql instances patch assets-db --activation-policy=NEVER     # stop the database
gcloud sql instances patch assets-db --activation-policy=ALWAYS    # start it again
```
