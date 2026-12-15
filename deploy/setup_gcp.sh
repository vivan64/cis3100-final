#!/usr/bin/env bash
# ListingLab: one-time Google Cloud setup + first deploy.
# Run it in Cloud Shell from the project folder:
#     bash deploy/setup_gcp.sh
# Safe to run again. Anything that already exists is reused, so a second run just redeploys.
#
# What it builds:
#   Cloud SQL (PostgreSQL 16 + pgvector) . private Cloud Storage bucket . Pub/Sub topic + push subscription
#   Artifact Registry . Secret Manager secrets . 4 least-privilege service accounts
#   Cloud Run: app-processor (public) and ai-worker (private, only Pub/Sub can call it)
#   Workload Identity Federation so GitHub Actions can deploy without any key file
set -euo pipefail

# ---------- Settings (override any of them like this: REGION=us-east1 bash deploy/setup_gcp.sh) ----------
PROJECT_ID="${PROJECT_ID:-$(gcloud config get-value project 2>/dev/null)}"
REGION="${REGION:-us-central1}"
SQL_INSTANCE="${SQL_INSTANCE:-assets-db}"
DB_NAME="${DB_NAME:-listinglab}"
DB_USER="${DB_USER:-appuser}"
AR_REPO="${AR_REPO:-listinglab}"
BUCKET="${BUCKET:-${PROJECT_ID}-listinglab-uploads}"
TOPIC="${TOPIC:-asset-uploads}"
SUBSCRIPTION="${SUBSCRIPTION:-asset-uploads-push}"
ADMIN_EMAIL="${ADMIN_EMAIL:-$(gcloud config get-value account 2>/dev/null)}"
GITHUB_REPO="${GITHUB_REPO:-$(git config --get remote.origin.url 2>/dev/null | sed -E 's#^(git@github\.com:|https://github\.com/)##; s#\.git$##')}"
TAG="${TAG:-$(git rev-parse --short HEAD 2>/dev/null || date +%s)}"

say()  { printf '\n\033[1;36m==> %s\033[0m\n' "$*"; }
ok()   { printf '    \033[32mOK\033[0m  %s\n' "$*"; }
warn() { printf '    \033[33m!!\033[0m  %s\n' "$*"; }
# New service accounts take a few seconds to exist everywhere, so IAM changes get a few tries.
retry() {
    local n=1
    until "$@"; do
        [ "$n" -ge 6 ] && return 1
        warn "Not ready yet, trying again in 10 seconds ($n/5)..."
        sleep 10
        n=$((n + 1))
    done
}

[ -n "$PROJECT_ID" ] || { echo "No project selected. Run: gcloud config set project YOUR_PROJECT_ID"; exit 1; }
[ -f app-processor/Dockerfile ] || { echo "Run this from the project folder (the one that has docker-compose.yml)."; exit 1; }
command -v docker >/dev/null || { echo "Docker isn't available here. Run this script in Google Cloud Shell."; exit 1; }

gcloud config set project "$PROJECT_ID" >/dev/null 2>&1
PROJECT_NUMBER="$(gcloud projects describe "$PROJECT_ID" --format='value(projectNumber)')"
SQL_CONN="${PROJECT_ID}:${REGION}:${SQL_INSTANCE}"
REGISTRY="${REGION}-docker.pkg.dev/${PROJECT_ID}/${AR_REPO}"
APP_SA="app-processor-sa@${PROJECT_ID}.iam.gserviceaccount.com"
WORKER_SA="ai-worker-sa@${PROJECT_ID}.iam.gserviceaccount.com"
INVOKER_SA="pubsub-invoker-sa@${PROJECT_ID}.iam.gserviceaccount.com"
DEPLOY_SA="github-deployer-sa@${PROJECT_ID}.iam.gserviceaccount.com"
echo "Project: ${PROJECT_ID} (#${PROJECT_NUMBER})   Region: ${REGION}   GitHub repo: ${GITHUB_REPO:-not detected}"

# ------------------------------------------------------------------------------------------------
say "1/11  Turning on the Google Cloud APIs"
gcloud services enable run.googleapis.com artifactregistry.googleapis.com sqladmin.googleapis.com \
    secretmanager.googleapis.com pubsub.googleapis.com storage.googleapis.com aiplatform.googleapis.com \
    iam.googleapis.com iamcredentials.googleapis.com sts.googleapis.com cloudresourcemanager.googleapis.com
ok "APIs on"

# ------------------------------------------------------------------------------------------------
say "2/11  Cloud SQL database (PostgreSQL 16)"
if ! gcloud sql instances describe "$SQL_INSTANCE" >/dev/null 2>&1; then
    gcloud sql instances create "$SQL_INSTANCE" --database-version=POSTGRES_16 --edition=enterprise \
        --tier=db-f1-micro --region="$REGION" --storage-size=10 --async
fi
printf '    Waiting for %s to be RUNNABLE (about 10 minutes the very first time)' "$SQL_INSTANCE"
until [ "$(gcloud sql instances describe "$SQL_INSTANCE" --format='value(state)')" = "RUNNABLE" ]; do
    printf '.'
    sleep 20
done
echo
gcloud sql databases describe "$DB_NAME" --instance="$SQL_INSTANCE" >/dev/null 2>&1 \
    || gcloud sql databases create "$DB_NAME" --instance="$SQL_INSTANCE" >/dev/null
ok "Instance ${SQL_INSTANCE}, database ${DB_NAME}"

# ------------------------------------------------------------------------------------------------
say "3/11  Secrets (stored only in Secret Manager, never in the code)"
secret_exists() { gcloud secrets describe "$1" >/dev/null 2>&1; }
put_secret() {
    if secret_exists "$1"; then
        printf '%s' "$2" | gcloud secrets versions add "$1" --data-file=- >/dev/null
    else
        printf '%s' "$2" | gcloud secrets create "$1" --replication-policy=automatic --data-file=- >/dev/null
    fi
}

if secret_exists listinglab-db-password; then
    DB_PASSWORD="$(gcloud secrets versions access latest --secret=listinglab-db-password)"
else
    DB_PASSWORD="$(openssl rand -base64 30 | tr -dc 'A-Za-z0-9' | cut -c1-24)"
    put_secret listinglab-db-password "$DB_PASSWORD"
fi
if gcloud sql users list --instance="$SQL_INSTANCE" --format='value(name)' | grep -qx "$DB_USER"; then
    gcloud sql users set-password "$DB_USER" --instance="$SQL_INSTANCE" --password="$DB_PASSWORD" >/dev/null
else
    gcloud sql users create "$DB_USER" --instance="$SQL_INSTANCE" --password="$DB_PASSWORD" >/dev/null
fi
ok "Database user ${DB_USER} (random password, kept in listinglab-db-password)"

if secret_exists listinglab-smtp-user && secret_exists listinglab-smtp-host && [ "${RESET_SMTP:-0}" != "1" ]; then
    ok "Email (SMTP) login already saved (run with RESET_SMTP=1 to change it)"
else
    echo "    Paste your Mailtrap SMTP login (Mailtrap > Sandboxes > your inbox > Integration > SMTP)."
    echo "    Press Enter on the first two to accept the value in [brackets]."
    read -rp  "    SMTP server [sandbox.smtp.mailtrap.io]: " SMTP_HOST_IN
    read -rp  "    SMTP port [2525]: " SMTP_PORT_IN
    read -rp  "    SMTP username: " SMTP_USER_IN
    read -rsp "    SMTP password (you won't see it as you paste): " SMTP_PASS_IN
    echo
    put_secret listinglab-smtp-host "${SMTP_HOST_IN:-sandbox.smtp.mailtrap.io}"
    put_secret listinglab-smtp-port "${SMTP_PORT_IN:-2525}"
    put_secret listinglab-smtp-user "$SMTP_USER_IN"
    put_secret listinglab-smtp-password "$SMTP_PASS_IN"
    ok "Email login saved"
fi

NEW_ADMIN_PASSWORD=""
if ! secret_exists listinglab-admin-password; then
    NEW_ADMIN_PASSWORD="Ll$(openssl rand -base64 30 | tr -dc 'A-Za-z0-9' | cut -c1-14)7"
    put_secret listinglab-admin-password "$NEW_ADMIN_PASSWORD"
fi
ok "First admin password saved (listinglab-admin-password)"

# ------------------------------------------------------------------------------------------------
say "4/11  Private Cloud Storage bucket + Artifact Registry"
gcloud storage buckets describe "gs://${BUCKET}" >/dev/null 2>&1 \
    || gcloud storage buckets create "gs://${BUCKET}" --location="$REGION" --uniform-bucket-level-access --public-access-prevention
gcloud artifacts repositories describe "$AR_REPO" --location="$REGION" >/dev/null 2>&1 \
    || gcloud artifacts repositories create "$AR_REPO" --repository-format=docker --location="$REGION" --description="ListingLab images"
ok "gs://${BUCKET} (not public) and ${REGISTRY}"

# ------------------------------------------------------------------------------------------------
say "5/11  Service accounts (each part only gets the permissions it needs)"
make_sa() {
    gcloud iam service-accounts describe "$1@${PROJECT_ID}.iam.gserviceaccount.com" >/dev/null 2>&1 \
        || gcloud iam service-accounts create "$1" --display-name="$2" >/dev/null
}
make_sa app-processor-sa   "ListingLab web app"
make_sa ai-worker-sa       "ListingLab AI worker"
make_sa pubsub-invoker-sa  "Pub/Sub push to the AI worker"
make_sa github-deployer-sa "GitHub Actions deployer"

project_role() { retry gcloud projects add-iam-policy-binding "$PROJECT_ID" --member="serviceAccount:$1" --role="$2" --condition=None --quiet >/dev/null; }
bucket_role()  { retry gcloud storage buckets add-iam-policy-binding "gs://${BUCKET}" --member="$1" --role="$2" >/dev/null; }
secret_role()  { retry gcloud secrets add-iam-policy-binding "$1" --member="serviceAccount:$2" --role=roles/secretmanager.secretAccessor >/dev/null; }

project_role "$APP_SA"    roles/cloudsql.client
project_role "$APP_SA"    roles/aiplatform.user          # embeddings for search
project_role "$WORKER_SA" roles/cloudsql.client
project_role "$WORKER_SA" roles/aiplatform.user          # Gemini + embeddings
bucket_role "serviceAccount:${APP_SA}"    roles/storage.objectAdmin    # upload / show / delete files
bucket_role "serviceAccount:${WORKER_SA}" roles/storage.objectViewer   # read files only
for s in listinglab-db-password listinglab-smtp-host listinglab-smtp-port listinglab-smtp-user listinglab-smtp-password listinglab-admin-password; do
    secret_role "$s" "$APP_SA"
done
secret_role listinglab-db-password "$WORKER_SA"
project_role "$DEPLOY_SA" roles/run.developer
project_role "$DEPLOY_SA" roles/artifactregistry.writer
for sa in "$APP_SA" "$WORKER_SA"; do
    retry gcloud iam service-accounts add-iam-policy-binding "$sa" --member="serviceAccount:${DEPLOY_SA}" \
        --role=roles/iam.serviceAccountUser >/dev/null
done
ok "app-processor-sa, ai-worker-sa, pubsub-invoker-sa, github-deployer-sa"

# ------------------------------------------------------------------------------------------------
say "6/11  Google's own service agents (Vertex AI, Pub/Sub, Cloud Storage)"
gcloud beta services identity create --service=aiplatform.googleapis.com --project="$PROJECT_ID" >/dev/null 2>&1 || true
gcloud beta services identity create --service=pubsub.googleapis.com --project="$PROJECT_ID" >/dev/null 2>&1 || true
VERTEX_AGENT="service-${PROJECT_NUMBER}@gcp-sa-aiplatform.iam.gserviceaccount.com"
PUBSUB_AGENT="service-${PROJECT_NUMBER}@gcp-sa-pubsub.iam.gserviceaccount.com"
GCS_AGENT="$(gcloud storage service-agent --project="$PROJECT_ID")"
bucket_role "serviceAccount:${VERTEX_AGENT}" roles/storage.objectViewer \
    && ok "Gemini can read gs:// uploads" \
    || warn "Couldn't give Vertex AI read access to the bucket. The worker will send file bytes instead."
retry gcloud iam service-accounts add-iam-policy-binding "$INVOKER_SA" --member="serviceAccount:${PUBSUB_AGENT}" \
    --role=roles/iam.serviceAccountTokenCreator >/dev/null || true
ok "Service agents ready"

# ------------------------------------------------------------------------------------------------
say "7/11  Pub/Sub topic + Cloud Storage upload notifications"
for t in "$TOPIC" "${TOPIC}-dead-letter"; do
    gcloud pubsub topics describe "$t" >/dev/null 2>&1 || gcloud pubsub topics create "$t" >/dev/null
done
gcloud pubsub subscriptions describe "${TOPIC}-dead-letter-sub" >/dev/null 2>&1 \
    || gcloud pubsub subscriptions create "${TOPIC}-dead-letter-sub" --topic="${TOPIC}-dead-letter" >/dev/null
# Google creates the Cloud Storage service agent the first time it's asked for, and in a brand-new
# project it can take a few minutes before IAM knows it exists. Wait up to ~4 minutes for it.
GCS_OK=0
# Already connected on an earlier run? Then there's nothing to wait for.
if gcloud storage buckets notifications list "gs://${BUCKET}" 2>/dev/null | grep -q "topics/${TOPIC}\b"; then GCS_OK=1; fi
for i in $(seq 1 24); do
    [ "$GCS_OK" = "1" ] && break
    if gcloud pubsub topics add-iam-policy-binding "$TOPIC" --member="serviceAccount:${GCS_AGENT}" \
        --role=roles/pubsub.publisher >/dev/null 2>&1; then
        GCS_OK=1
        break
    fi
    [ "$i" = "1" ] && printf '    Waiting for Google to finish creating the Cloud Storage service agent (a few minutes in new projects)'
    printf '.'
    sleep 10
done
echo
[ "$GCS_OK" = "1" ] || warn "Cloud Storage's agent still isn't ready. The next command will try to grant it; if it fails, wait 5 minutes and re-run the script."
if ! gcloud storage buckets notifications list "gs://${BUCKET}" 2>/dev/null | grep -q "topics/${TOPIC}\b"; then
    gcloud storage buckets notifications create "gs://${BUCKET}" --topic="$TOPIC" --event-types=OBJECT_FINALIZE --payload-format=json >/dev/null
fi
ok "Every new file in gs://${BUCKET} publishes an OBJECT_FINALIZE message to ${TOPIC}"

# ------------------------------------------------------------------------------------------------
say "8/11  Building and pushing the two images (5-8 minutes the first time)"
gcloud auth configure-docker "${REGION}-docker.pkg.dev" --quiet >/dev/null 2>&1
image_exists() { gcloud artifacts docker images describe "$1" >/dev/null 2>&1; }
# Cloud Shell's connection to the registry sometimes drops mid-upload, so each push gets several tries.
push_image() {
    local n
    for n in 1 2 3 4 5 6; do
        docker push "$1" && return 0
        warn "Upload didn't go through (network hiccup). Trying again in 20 seconds ($n/6)..."
        sleep 20
    done
    return 1
}
# Last resort: let Google Cloud Build build and upload the image from inside Google's network.
cloud_build() {   # cloud_build IMAGE DOCKERFILE [TARGET]
    local cfg extra=""
    cfg="$(mktemp --suffix=.yaml)"
    [ -n "${3:-}" ] && extra=", '--target', '$3'"
    printf "steps:\n- name: gcr.io/cloud-builders/docker\n  args: ['build', '-f', '%s'%s, '-t', '%s', '.']\nimages: ['%s']\n" "$2" "$extra" "$1" "$1" > "$cfg"
    gcloud builds submit --config "$cfg" .
}
build_and_push() {   # build_and_push IMAGE DOCKERFILE [TARGET]
    local image="$1" dockerfile="$2" target="${3:-}"
    if image_exists "$image"; then
        ok "${image##*/} is already uploaded"
        return 0
    fi
    if [ -n "$target" ]; then
        docker build -f "$dockerfile" --target "$target" -t "$image" .
    else
        docker build -f "$dockerfile" -t "$image" .
    fi
    push_image "$image" && return 0
    warn "Cloud Shell couldn't upload ${image##*/}. Building it with Cloud Build instead (3-5 minutes)..."
    gcloud services enable cloudbuild.googleapis.com >/dev/null
    cloud_build "$image" "$dockerfile" "$target" || {
        echo "Couldn't upload ${image}. Wait a few minutes and run the script again."
        exit 1
    }
}
build_and_push "${REGISTRY}/app-processor:${TAG}" app-processor/Dockerfile production
build_and_push "${REGISTRY}/ai-worker:${TAG}" ai-worker/Dockerfile
ok "Images tagged ${TAG}"

# ------------------------------------------------------------------------------------------------
say "9/11  Finding the Vertex AI models this project can use"
TOKEN="$(gcloud auth print-access-token)"
probe() {   # probe LOCATION MODEL METHOD JSON  -> prints the HTTP status
    local host="${1}-aiplatform.googleapis.com"
    [ "$1" = "global" ] && host="aiplatform.googleapis.com"
    curl -s -o /dev/null -w '%{http_code}' -X POST -H "Authorization: Bearer ${TOKEN}" -H "Content-Type: application/json" \
        "https://${host}/v1/projects/${PROJECT_ID}/locations/${1}/publishers/google/models/${2}:${3}" -d "$4"
}
GEN_BODY='{"contents":[{"role":"user","parts":[{"text":"Reply with the word ok."}]}]}'
GEMINI_MODEL="${GEMINI_MODEL:-}"
GEMINI_LOCATION="${GEMINI_LOCATION:-$REGION}"
try_gemini() {
    local m loc code
    for m in "$@"; do
        for loc in "$REGION" global; do
            code="$(probe "$loc" "$m" generateContent "$GEN_BODY")"
            if [ "$code" = "200" ]; then GEMINI_MODEL="$m"; GEMINI_LOCATION="$loc"; return 0; fi
            echo "    ${m} @ ${loc}: HTTP ${code}"
        done
    done
    return 1
}
if [ -z "$GEMINI_MODEL" ]; then
    try_gemini gemini-3-flash gemini-2.5-flash gemini-3-flash-preview gemini-2.5-flash-lite gemini-2.0-flash-001 || {
        # None of the usual names worked (models get renamed), so ask Google for the current list of Flash models.
        LISTED="$(curl -s -H "Authorization: Bearer ${TOKEN}" -H "x-goog-user-project: ${PROJECT_ID}" \
            "https://${REGION}-aiplatform.googleapis.com/v1beta1/publishers/google/models?pageSize=300" \
            | grep -o 'publishers/google/models/gemini-[a-z0-9.-]*flash[a-z0-9.-]*' | sed 's#.*/##' | sort -urV | head -8)"
        # shellcheck disable=SC2086
        [ -n "$LISTED" ] && try_gemini $LISTED || true
    }
fi
if [ -n "$GEMINI_MODEL" ]; then ok "Gemini: ${GEMINI_MODEL} (${GEMINI_LOCATION})"; else
    GEMINI_MODEL="gemini-2.5-flash"; warn "No Gemini model answered. Using ${GEMINI_MODEL}; change GEMINI_MODEL later if uploads fail."
fi

EMB_BODY='{"instances":[{"content":"red sneakers"}],"parameters":{"outputDimensionality":768}}'
TEXT_EMBED_MODEL="${TEXT_EMBED_MODEL:-}"
if [ -z "$TEXT_EMBED_MODEL" ]; then
    for m in text-embedding-005 gemini-embedding-001 text-embedding-004; do
        code="$(probe "$REGION" "$m" predict "$EMB_BODY")"
        if [ "$code" = "200" ]; then TEXT_EMBED_MODEL="$m"; break; fi
        echo "    ${m}: HTTP ${code}"
    done
fi
TEXT_EMBED_MODEL="${TEXT_EMBED_MODEL:-text-embedding-005}"
ok "Text embeddings: ${TEXT_EMBED_MODEL} (768 numbers)"
MM_BODY='{"instances":[{"text":"red sneakers"}],"parameters":{"dimension":1408}}'
code="$(probe "$REGION" multimodalembedding@001 predict "$MM_BODY")"
[ "$code" = "200" ] && ok "Image embeddings: multimodalembedding@001 (1408 numbers)" \
    || warn "multimodalembedding@001 answered HTTP ${code}. Visual search may stay empty."

# ------------------------------------------------------------------------------------------------
say "10/11 Deploying to Cloud Run"
WORKER_ENV="$(mktemp)"
cat > "$WORKER_ENV" <<EOF
ENV_MODE: "CLOUD"
APP_ENV: "production"
AI_MODE: "vertex"
GCP_PROJECT: "${PROJECT_ID}"
GCS_BUCKET: "${BUCKET}"
GEMINI_MODEL: "${GEMINI_MODEL}"
GEMINI_LOCATION: "${GEMINI_LOCATION}"
EMBED_LOCATION: "${REGION}"
TEXT_EMBED_MODEL: "${TEXT_EMBED_MODEL}"
MM_EMBED_MODEL: "multimodalembedding@001"
DB_SOCKET: "/cloudsql/${SQL_CONN}"
DB_NAME: "${DB_NAME}"
DB_USER: "${DB_USER}"
EOF
APP_ENV_FILE="$(mktemp)"
cat "$WORKER_ENV" > "$APP_ENV_FILE"
cat >> "$APP_ENV_FILE" <<EOF
MAIL_FROM: "noreply@listinglab.app"
INITIAL_ADMIN_EMAIL: "${ADMIN_EMAIL}"
MAX_UPLOAD_MB: "15"
UPLOADS_PER_MINUTE: "10"
EOF

gcloud run deploy ai-worker --image "${REGISTRY}/ai-worker:${TAG}" --region "$REGION" \
    --service-account "$WORKER_SA" --no-allow-unauthenticated \
    --add-cloudsql-instances "$SQL_CONN" --env-vars-file "$WORKER_ENV" \
    --set-secrets "DB_PASSWORD=listinglab-db-password:latest" \
    --memory 1Gi --cpu 1 --concurrency 4 --timeout 300 --min-instances 0 --max-instances 3 --quiet
WORKER_URL="$(gcloud run services describe ai-worker --region "$REGION" --format='value(status.url)')"
retry gcloud run services add-iam-policy-binding ai-worker --region "$REGION" \
    --member="serviceAccount:${INVOKER_SA}" --role=roles/run.invoker >/dev/null
ok "ai-worker: ${WORKER_URL} (private: only pubsub-invoker-sa may call it)"

gcloud run deploy app-processor --image "${REGISTRY}/app-processor:${TAG}" --region "$REGION" \
    --service-account "$APP_SA" --allow-unauthenticated \
    --add-cloudsql-instances "$SQL_CONN" --env-vars-file "$APP_ENV_FILE" \
    --set-secrets "DB_PASSWORD=listinglab-db-password:latest,SMTP_HOST=listinglab-smtp-host:latest,SMTP_PORT=listinglab-smtp-port:latest,SMTP_USER=listinglab-smtp-user:latest,SMTP_PASSWORD=listinglab-smtp-password:latest,INITIAL_ADMIN_PASSWORD=listinglab-admin-password:latest" \
    --memory 512Mi --cpu 1 --concurrency 40 --timeout 120 --min-instances 0 --max-instances 3 --quiet
APP_URL="$(gcloud run services describe app-processor --region "$REGION" --format='value(status.url)')"
rm -f "$WORKER_ENV" "$APP_ENV_FILE"
ok "app-processor: ${APP_URL}"

# ------------------------------------------------------------------------------------------------
say "11/11 Connecting Pub/Sub to the worker, and GitHub Actions to Google Cloud"
PUSH_FLAGS=(--push-endpoint="${WORKER_URL}/" --push-auth-service-account="$INVOKER_SA" --ack-deadline=300
            --min-retry-delay=10s --max-retry-delay=600s
            --dead-letter-topic="${TOPIC}-dead-letter" --max-delivery-attempts=10)
if gcloud pubsub subscriptions describe "$SUBSCRIPTION" >/dev/null 2>&1; then
    gcloud pubsub subscriptions update "$SUBSCRIPTION" "${PUSH_FLAGS[@]}" >/dev/null
else
    gcloud pubsub subscriptions create "$SUBSCRIPTION" --topic="$TOPIC" "${PUSH_FLAGS[@]}" >/dev/null
fi
retry gcloud pubsub topics add-iam-policy-binding "${TOPIC}-dead-letter" --member="serviceAccount:${PUBSUB_AGENT}" --role=roles/pubsub.publisher >/dev/null
retry gcloud pubsub subscriptions add-iam-policy-binding "$SUBSCRIPTION" --member="serviceAccount:${PUBSUB_AGENT}" --role=roles/pubsub.subscriber >/dev/null
ok "Push subscription ${SUBSCRIPTION} -> ${WORKER_URL}/ (signed OIDC token, retries with backoff, dead-letter after 10 tries)"

WIF_PROVIDER=""
if [ -n "$GITHUB_REPO" ]; then
    gcloud iam workload-identity-pools describe github-pool --location=global >/dev/null 2>&1 \
        || gcloud iam workload-identity-pools create github-pool --location=global --display-name="GitHub Actions" >/dev/null
    gcloud iam workload-identity-pools providers describe github-provider --location=global --workload-identity-pool=github-pool >/dev/null 2>&1 \
        || gcloud iam workload-identity-pools providers create-oidc github-provider --location=global --workload-identity-pool=github-pool \
            --display-name="GitHub" --issuer-uri="https://token.actions.githubusercontent.com" \
            --attribute-mapping="google.subject=assertion.sub,attribute.repository=assertion.repository,attribute.ref=assertion.ref" \
            --attribute-condition="assertion.repository=='${GITHUB_REPO}'" >/dev/null
    retry gcloud iam service-accounts add-iam-policy-binding "$DEPLOY_SA" --role=roles/iam.workloadIdentityUser \
        --member="principalSet://iam.googleapis.com/projects/${PROJECT_NUMBER}/locations/global/workloadIdentityPools/github-pool/attribute.repository/${GITHUB_REPO}" >/dev/null
    WIF_PROVIDER="projects/${PROJECT_NUMBER}/locations/global/workloadIdentityPools/github-pool/providers/github-provider"
    ok "Only ${GITHUB_REPO} can deploy, and only as github-deployer-sa"
else
    warn "Couldn't tell which GitHub repo this is, so CI/CD deploys weren't set up. Re-run with GITHUB_REPO=you/repo."
fi

# ------------------------------------------------------------------------------------------------
HEALTH="$(curl -s -o /dev/null -w '%{http_code}' "${APP_URL}/healthz.php" || true)"
cat <<EOF

=====================================================================
 ListingLab is live:  ${APP_URL}        (health check: HTTP ${HEALTH})
=====================================================================

 First admin login:  ${ADMIN_EMAIL}
EOF
if [ -n "$NEW_ADMIN_PASSWORD" ]; then
    echo " Admin password:     ${NEW_ADMIN_PASSWORD}      <- save this now"
else
    echo " Admin password:     gcloud secrets versions access latest --secret=listinglab-admin-password"
fi
if [ -n "$WIF_PROVIDER" ]; then
cat <<EOF

 Turn on automatic deploys: on GitHub open your repo > Settings > Secrets and variables > Actions >
 Variables tab > "New repository variable", and add these four:

   GCP_PROJECT_ID     ${PROJECT_ID}
   GCP_REGION         ${REGION}
   GCP_WIF_PROVIDER   ${WIF_PROVIDER}
   GCP_DEPLOY_SA      ${DEPLOY_SA}
EOF
fi
echo
