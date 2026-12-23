#!/usr/bin/env bash
# =============================================================================
# deploy-hostinger.sh — first deploy and later updates of the API on Hostinger
# shared / business hosting (PHP 8.4, MySQL, no Redis, no Reverb).
#
# Run on the server over SSH. First run: asks for the database name, user and
# password (typed hidden, stored only in .env on the server). Later runs: pull,
# install, migrate and rebuild caches; the existing .env is kept.
# =============================================================================
set -euo pipefail

SITE="${SITE:-api-advocate.risodev.com}"
WEB_APP="${WEB_APP:-advocatemate.risodev.com}"
COOKIE_DOMAIN="${COOKIE_DOMAIN:-.risodev.com}"
REPO="${REPO:-https://github.com/Sonam-Ojha/advocate_backend.git}"
BRANCH="${BRANCH:-main}"
# Hostinger keeps a subdomain either in its own folder or inside the main domain's public_html.
# The code, .env and database dumps always go to a folder that is not served.
MAIN_DOMAIN="${SITE#*.}"
NESTED_ROOT="$HOME/domains/$MAIN_DOMAIN/public_html/${SITE%%.*}"
if [[ -z "${WEB_ROOT:-}" ]]; then
  if [[ -d "$HOME/domains/$SITE" ]]; then WEB_ROOT="$HOME/domains/$SITE/public_html"; else WEB_ROOT="$NESTED_ROOT"; fi
fi
DATA_DIR="${DATA_DIR:-$HOME/apps/$SITE}"
APP_DIR="$DATA_DIR/advocate_backend"
PHP="${PHP:-/opt/alt/php84/usr/bin/php}"

log() { printf '\n==> %s\n' "$*"; }
die() { printf '\nERROR: %s\n' "$*" >&2; exit 1; }

if [[ ! -e "$WEB_ROOT" && ! -L "$WEB_ROOT" ]]; then
  echo "Folders on this server:"; ls -d "$HOME"/domains/* "$HOME/domains/$MAIN_DOMAIN/public_html"/*/ 2>/dev/null || true
  die "Web folder of $SITE not found (looked for $WEB_ROOT); nothing was changed"
fi
echo "Web folder: $WEB_ROOT"
mkdir -p "$DATA_DIR"
[[ -x "$PHP" ]] || die "PHP 8.4 not found at $PHP (set PHP=/path/to/php)"
COMPOSER="${COMPOSER_BIN:-$(command -v composer2 || command -v composer || true)}"
[[ -n "$COMPOSER" ]] || die "Composer not found"

if [[ -d "$APP_DIR/.git" ]]; then
  log "Updating the code ($BRANCH)"
  git -C "$APP_DIR" fetch --depth 1 origin "$BRANCH"
  git -C "$APP_DIR" checkout -q -B "$BRANCH" FETCH_HEAD
else
  log "Downloading the code ($BRANCH)"
  git clone --depth 1 --branch "$BRANCH" "$REPO" "$APP_DIR"
fi
cd "$APP_DIR"

log "Installing PHP packages"
"$PHP" "$COMPOSER" install --no-dev --optimize-autoloader --no-interaction --no-progress --no-scripts

set_env() { # KEY VALUE: replaces the line, or adds it; the value is written as is
  local tmp; tmp="$(mktemp .env.XXXXXX)"
  K="$1" V="$2" awk 'BEGIN{k=ENVIRON["K"];v=ENVIRON["V"]} index($0,k"=")==1{if(!d)print k"="v;d=1;next} {print} END{if(!d)print k"="v}' .env.new > "$tmp"
  mv "$tmp" .env.new
}

if [[ ! -f .env ]]; then
  log "Database details (hPanel > Databases)"
  read -rp  "Database name (u..._...): " DB_NAME </dev/tty
  read -rp  "Database user (u..._...): " DB_USER </dev/tty
  read -rsp "Database password (hidden): " DB_PASS </dev/tty; echo
  [[ -n "$DB_NAME" && -n "$DB_USER" && -n "$DB_PASS" ]] || die "All three values are needed"
  [[ "$DB_PASS" != *[\'\\]* ]] || die "Use a database password without ' or \\"

  echo "If this database was already used by the app (for example from a laptop), paste the APP_KEY of that .env:"
  echo "saved provider keys can only be read with it. For a new database just press Enter."
  read -rsp "APP_KEY (hidden, optional): " OLD_KEY </dev/tty; echo
  [[ -z "$OLD_KEY" || "$OLD_KEY" =~ ^base64:[A-Za-z0-9+/]{43}=$ ]] || die "That is not an APP_KEY (base64:...)"

  umask 077
  cp .env.example .env.new
  while IFS='=' read -r k v; do [[ -n "$k" ]] && set_env "$k" "$v"; done <<VARS
APP_NAME=AdvocateMate
APP_ENV=production
APP_DEBUG=false
APP_URL=https://$SITE
LOG_LEVEL=warning
BRAND_WEBSITE_URL=https://$WEB_APP
FRONTEND_URLS=https://$WEB_APP
FRONTEND_APP_URL=https://$WEB_APP
SANCTUM_STATEFUL_DOMAINS=$WEB_APP
SESSION_DOMAIN=$COOKIE_DOMAIN
SESSION_SECURE_COOKIE=true
SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=database
BROADCAST_CONNECTION=null
DB_CONNECTION=mysql
DB_HOST=${DB_HOST:-localhost}
DB_PORT=${DB_PORT:-3306}
AUTH_MOBILE_OTP_ENABLED=false
DOCUMENTS_OCR_ENGINE=none
VARS
  set_env DB_DATABASE "$DB_NAME"
  set_env DB_USERNAME "$DB_USER"
  set_env DB_PASSWORD "'$DB_PASS'"
  set_env APP_KEY "${OLD_KEY:-base64:$("$PHP" -r 'echo base64_encode(random_bytes(32));')}"
  DB_CHECK_HOST="${DB_HOST:-localhost}" DB_CHECK_PORT="${DB_PORT:-3306}" N="$DB_NAME" U="$DB_USER" P="$DB_PASS" "$PHP" -r '
    try { new PDO("mysql:host=".getenv("DB_CHECK_HOST").";port=".getenv("DB_CHECK_PORT").";dbname=".getenv("N"), getenv("U"), getenv("P")); }
    catch (Throwable $e) { fwrite(STDERR, $e->getMessage()."\n"); exit(1); }' \
    || { rm -f .env.new; die "Could not sign in to the database; check the three values and run again"; }
  mv .env.new .env
  umask 022
fi

log "Preparing the application"
"$PHP" artisan config:clear >/dev/null
"$PHP" artisan package:discover

# Some migrations delete data, so a dump is taken first; without a good dump nothing is migrated.
log "Backing up the database"
env_value() { local v; v="$(grep -m1 "^$1=" .env | cut -d= -f2-)"; v="${v#\'}"; printf '%s' "${v%\'}"; }
DUMP_BIN="$(command -v mariadb-dump || command -v mysqldump || true)"
[[ -n "$DUMP_BIN" ]] || die "mysqldump not found; nothing was migrated"
BACKUP_DIR="$DATA_DIR/db_backups"; mkdir -p "$BACKUP_DIR"; chmod 700 "$BACKUP_DIR"
BACKUP="$BACKUP_DIR/before_migrate_$(date +%Y%m%d%H%M%S).sql.gz"
(umask 077; MYSQL_PWD="$(env_value DB_PASSWORD)" "$DUMP_BIN" --single-transaction --no-tablespaces \
  -h "$(env_value DB_HOST)" -P "$(env_value DB_PORT)" -u "$(env_value DB_USERNAME)" "$(env_value DB_DATABASE)" | gzip > "$BACKUP") \
  || die "The backup failed; nothing was migrated"
echo "Saved: $BACKUP"

"$PHP" artisan migrate --seed --force
"$PHP" artisan storage:link --force >/dev/null || true
"$PHP" artisan config:cache
"$PHP" artisan route:cache
"$PHP" artisan event:cache
"$PHP" artisan queue:restart

# The web folder holds only a copy of public/ whose index.php starts the application; the code and .env stay outside it.
# PHP 8.4 is set in this folder's .htaccess, so that the hosting plan's PHP version (and every other site) is untouched.
publish_web_folder() {
  log "Publishing public/ to the web folder"
  if [[ -L "$WEB_ROOT" ]]; then rm "$WEB_ROOT"; fi
  mkdir -p "$WEB_ROOT"
  if [[ -f "$WEB_ROOT/default.php" ]]; then mv "$WEB_ROOT/default.php" "$DATA_DIR/default.php.old"; fi
  local item
  for item in public/* ; do
    [[ -L "$item" || "$item" == public/index.php ]] || cp -r "$item" "$WEB_ROOT/"
  done
  printf '<?php\n\nrequire %s;\n' "'$APP_DIR/public/index.php'" > "$WEB_ROOT/index.php"
  { printf '<FilesMatch "\\.(php|phtml)$">\nSetHandler application/x-lsphp84\n</FilesMatch>\nDirectoryIndex index.php\n\n'; cat public/.htaccess; } > "$WEB_ROOT/.htaccess"
  ln -sfn "$APP_DIR/storage/app/public" "$WEB_ROOT/storage"
}
publish_web_folder

log "Checking https://$SITE/api/v1/health"
curl -sS -m 20 -H 'Accept: application/json' "https://$SITE/api/v1/health" || true

cat <<DONE


Deployed commit $(git rev-parse --short HEAD).
Cron jobs (hPanel > Advanced > Cron Jobs, both every minute):
  $PHP $APP_DIR/artisan schedule:run
  $PHP $APP_DIR/artisan queue:work --stop-when-empty --max-time=50 --tries=3
First Super Admin (run once):
  cd $APP_DIR && $PHP artisan legalworkspace:create-super-admin
DONE
