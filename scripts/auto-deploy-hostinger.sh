#!/usr/bin/env bash
# =============================================================================
# auto-deploy-hostinger.sh — run by cron every 5 minutes on the server. When the
# main branch of the backend or the web app has a new commit, that commit's
# scripts/deploy-hostinger.sh is run. Without a new commit nothing happens.
#
# Log: ~/apps/auto-deploy/deploy.log. A commit that fails 3 times is left alone
# until the next push. To pause: touch ~/apps/auto-deploy/PAUSED
# =============================================================================
set -uo pipefail
export PATH="/usr/local/bin:/usr/bin:/bin:${PATH:-}" GIT_TERMINAL_PROMPT=0

BRANCH=main
STATE_DIR="$HOME/apps/auto-deploy"
LOG="$STATE_DIR/deploy.log"
MAX_TRIES=3

say() { printf '%s  %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*" >> "$LOG"; }

check_app() { # NAME DIR
  local name="$1" dir="$2" done_file="$STATE_DIR/$1.deployed" fail_file="$STATE_DIR/$1.failed"
  local latest deployed failed_sha="" tries=0 script status
  [[ -d "$dir/.git" ]] || { say "$name: $dir not found, skipped"; return; }
  [[ -s "$done_file" ]] || git -C "$dir" rev-parse HEAD > "$done_file"
  # Background clean-up of one fetch must not collide with the next one ("shallow file has changed since we read it").
  git -C "$dir" config gc.auto 0
  git -C "$dir" config maintenance.auto false

  latest="$(timeout 60 git -C "$dir" ls-remote origin "refs/heads/$BRANCH" 2>/dev/null | cut -f1)"
  [[ "$latest" =~ ^[0-9a-f]{40}$ ]] || return   # GitHub not reachable: try again next time
  deployed="$(cat "$done_file")"
  [[ "$latest" != "$deployed" ]] || return
  if [[ -s "$fail_file" ]]; then read -r failed_sha tries < "$fail_file"; fi
  if [[ "$failed_sha" != "$latest" ]]; then tries=0; fi
  (( tries < MAX_TRIES )) || return

  say "$name: new commit ${latest:0:7} (live: ${deployed:0:7}), deploying"
  script="$STATE_DIR/$name-deploy.sh"
  status=0
  { timeout 120 git -C "$dir" fetch -q --depth 1 origin "$latest" \
      && git -C "$dir" show "$latest:scripts/deploy-hostinger.sh" > "$script" \
      && timeout 1200 bash "$script"; } < /dev/null >> "$LOG" 2>&1 || status=$?

  if (( status == 0 )); then
    git -C "$dir" rev-parse HEAD > "$done_file"; rm -f "$fail_file"
    say "$name: DONE $(cut -c1-7 "$done_file")"
  else
    echo "$latest $((tries + 1))" > "$fail_file"
    say "$name: FAILED ${latest:0:7} (exit $status, try $((tries + 1)) of $MAX_TRIES)"
  fi
}

main() {
  mkdir -p "$STATE_DIR"; chmod 700 "$STATE_DIR"
  [[ ! -e "$STATE_DIR/PAUSED" ]] || exit 0
  exec 9> "$STATE_DIR/lock"
  flock -n 9 || exit 0                          # the previous run is still deploying
  if [[ -f "$LOG" && "$(wc -c < "$LOG")" -gt 2000000 ]]; then mv "$LOG" "$LOG.old"; fi
  check_app backend  "$HOME/apps/api-advocate.risodev.com/advocate_backend"
  check_app frontend "$HOME/apps/advocatemate.risodev.com/advocate_frontend"
  exit 0
}
main "$@"
