#!/usr/bin/env bash
# =============================================================================
# cloud-start.sh — start the backend in a Claude Code cloud session (or any
# Linux box with Docker) with one command, without installing PHP 8.4.
#
#   ./scripts/cloud-start.sh             # backend on http://localhost:8000
#   ./scripts/cloud-start.sh --with-app  # also the Expo web preview of
#                                        # ../advocate_app on http://localhost:8081
#
# What it does:
#   1. Starts the Docker daemon if it is not running.
#   2. Pulls a PHP 8.4 image (Microsoft dev container image; Docker Hub often
#      rate-limits cloud machines).
#   3. composer install (with the host's Composer if there is one, else in Docker).
#   4. Writes a local .env from .env.example (never committed) for a machine
#      without Redis / MySQL: SQLite, file session + cache, sync queue, log
#      broadcasting, and the OTP test code shown on screen (no SMS is sent).
#   5. Migrates and seeds the database.
#   6. Serves the API on port 8000 (Docker container "advocate-api").
#   7. Creates a test advocate if missing: phone 9876543210, name "Test Advocate".
#
# Optional: APP_NAME=AdvocateMate ./scripts/cloud-start.sh sets the brand name
# in the local .env (the default comes from .env.example).
#
# Development only: never use this setup in production.
# Known gap: the image has no gd extension (PDF generation), so PDF / invoice
# screens may fail; sign-in and the dashboard work.
# =============================================================================
set -euo pipefail

BACKEND_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
APP_DIR="${APP_DIR:-$BACKEND_DIR/../advocate_app}"
IMAGE="${PHP_IMAGE:-mcr.microsoft.com/devcontainers/php:8.4}"
CONTAINER="advocate-api"
PORT="${PORT:-8000}"
TEST_PHONE="${TEST_PHONE:-9876543210}"
WITH_APP=false
[[ "${1:-}" == "--with-app" ]] && WITH_APP=true

log() { printf '\n==> %s\n' "$*"; }

# Runs a command in the backend folder under PHP 8.4.
php84() {
  docker run --rm --network host -e XDEBUG_MODE=off \
    -v "$BACKEND_DIR":/app -w /app "$IMAGE" "$@"
}

# 1. Docker daemon
if ! docker info >/dev/null 2>&1; then
  log "Starting the Docker daemon"
  (dockerd >/tmp/dockerd.log 2>&1 &)
  for _ in $(seq 1 30); do docker info >/dev/null 2>&1 && break; sleep 1; done
  docker info >/dev/null 2>&1 || { echo "Docker did not start; see /tmp/dockerd.log" >&2; exit 1; }
fi

# 2. PHP 8.4 image
log "Pulling $IMAGE"
docker pull -q "$IMAGE" >/dev/null

# 3. Dependencies
if [[ ! -f "$BACKEND_DIR/vendor/autoload.php" ]]; then
  log "Installing PHP dependencies"
  # gd / intl / bcmath / zip are not in the image; only PDF features need gd.
  IGNORE=(--ignore-platform-req=ext-gd --ignore-platform-req=ext-intl
          --ignore-platform-req=ext-bcmath --ignore-platform-req=ext-zip)
  if command -v composer >/dev/null 2>&1; then
    # The host's Composer downloads through the session's proxy; the code runs under 8.4 below.
    (cd "$BACKEND_DIR" && composer install --no-interaction --no-progress --ignore-platform-reqs --no-scripts)
  else
    php84 composer install --no-interaction --no-progress --no-scripts "${IGNORE[@]}"
  fi
  php84 php artisan package:discover --ansi
fi

# 4. Local .env (git-ignored)
cd "$BACKEND_DIR"
if [[ ! -f .env ]]; then
  log "Writing .env from .env.example"
  cp .env.example .env
fi
sed -i -E \
  -e 's/^SESSION_DRIVER=.*/SESSION_DRIVER=file/' \
  -e 's/^CACHE_STORE=.*/CACHE_STORE=file/' \
  -e 's/^QUEUE_CONNECTION=.*/QUEUE_CONNECTION=sync/' \
  -e 's/^BROADCAST_CONNECTION=.*/BROADCAST_CONNECTION=log/' \
  -e 's/^DB_CONNECTION=.*/DB_CONNECTION=sqlite/' \
  -e 's/^AUTH_OTP_EXPOSE_TEST_CODE=.*/AUTH_OTP_EXPOSE_TEST_CODE=true/' .env
if [[ -n "${APP_NAME:-}" ]]; then
  sed -i -E "s/^APP_NAME=.*/APP_NAME=\"${APP_NAME}\"/" .env
fi
if ! grep -qE '^APP_KEY=.+' .env; then
  php84 php artisan key:generate --force
fi

# 5. Database
touch database/database.sqlite
log "Migrating the database"
php84 php artisan migrate --seed --force
php84 php artisan config:clear >/dev/null

# 6. API server
log "Starting the API on port $PORT"
docker rm -f "$CONTAINER" >/dev/null 2>&1 || true
docker run -d --name "$CONTAINER" --network host -e XDEBUG_MODE=off \
  -v "$BACKEND_DIR":/app -w /app "$IMAGE" \
  php artisan serve --host=0.0.0.0 --port="$PORT" >/dev/null
for _ in $(seq 1 30); do
  curl -fs "http://localhost:$PORT/api/v1/health" >/dev/null 2>&1 && break; sleep 1
done
curl -fs "http://localhost:$PORT/api/v1/health" >/dev/null || { docker logs "$CONTAINER" | tail -20; exit 1; }

# 7. Test advocate (only if the phone number is not registered yet)
api() { curl -s -X POST "http://localhost:$PORT/api/v1/$1" -H 'Content-Type: application/json' -H 'Accept: application/json' -d "$2"; }
SEND=$(api auth/otp/send "{\"phone\":\"$TEST_PHONE\",\"purpose\":\"register\"}")
CODE=$(printf '%s' "$SEND" | sed -n 's/.*"test_code":"\([0-9]*\)".*/\1/p')
if [[ -n "$CODE" ]]; then
  api auth/register/mobile "{\"phone\":\"$TEST_PHONE\",\"code\":\"$CODE\",\"name\":\"Test Advocate\",\"role\":\"advocate\"}" >/dev/null
  log "Created test advocate $TEST_PHONE"
else
  log "Test advocate $TEST_PHONE already exists (or OTP rate limit hit)"
fi

# Optional: Expo web preview of the app
if $WITH_APP; then
  if [[ -d "$APP_DIR" ]]; then
    log "Starting the Expo web preview from $APP_DIR"
    cd "$APP_DIR"
    [[ -f .env ]] || cp .env.example .env   # points at http://localhost:8000
    [[ -d node_modules ]] || npm ci --no-audit --no-fund
    (CI=1 nohup npx expo start --web --port 8081 >/tmp/expo-web.log 2>&1 &)
    for _ in $(seq 1 60); do curl -fs http://localhost:8081 >/dev/null 2>&1 && break; sleep 3; done
  else
    echo "No app found at $APP_DIR (set APP_DIR=...); skipping Expo." >&2
  fi
fi

cat <<EOF

Backend ready: http://localhost:$PORT/api/v1/health
Sign in in the app with Mobile OTP, number $TEST_PHONE; the code is shown on screen.
Logs: docker logs -f $CONTAINER     Stop: docker rm -f $CONTAINER
EOF
$WITH_APP && echo "App (Expo web): http://localhost:8081   (log: /tmp/expo-web.log)"
exit 0
