#!/bin/bash
# Website sign-in (login.php): level 20 and below open Staff Audit, the
# clock-in view. Everyone else opens kiosk.php, the clock-in screen.
# login_kiosk.php is the shared terminal and is not replaced.
#
#   login.php                    dee9c71257b0847b4e55cbf1ae7fa173
#   engine/login_auth_lib.php    8eea892a52c2fd6962acdfb2803e856e
#
#   bash deploy_login_landing_v1.sh check|dry|go|rollback <ts>
# go backs up under /root/payroll-daily/pre-login-landing-<ts>.
# Anything other than the base or the pin is DRIFT and check stops.

set -euo pipefail
_ops_dir=$(cd "$(dirname "$0")" && pwd)
if [[ -f $_ops_dir/deploy_target.inc.sh ]]; then
  # shellcheck disable=SC1091
  source "$_ops_dir/deploy_target.inc.sh"
fi
unset _ops_dir

MODE=${1:-}
TSARG=${2:-}
APP=${PAYROLL_APP:-/home/renocon/public_html/payroll}
BK=${PAYROLL_BK:-/root/payroll-daily}
WORK=${LOGIN_LANDING_WORK:-/root/login-landing-work}
RAW=${LOGIN_LANDING_RAW:-https://raw.githubusercontent.com/fpilot62/renocon.ca}
PIN=${LOGIN_LANDING_PIN:-eed5f8f89535d2f765857c0865a70edeba763673}
BASE=${LOGIN_LANDING_BASE:-419a5fe567a1bb53855e7772a3f44b124820b478}

FILES='login.php
engine/login_auth_lib.php'

if [[ ${LOGIN_LANDING_ALLOW_NONROOT:-0} != 1 && ${EUID:-1} -ne 0 ]]; then
  echo "Run as root."
  exit 1
fi

md() { md5sum "$1" | cut -c1-32; }

expect_base_md() {
  case $1 in
    login.php) printf '%s\n' 'dee9c71257b0847b4e55cbf1ae7fa173' ;;
    engine/login_auth_lib.php) printf '%s\n' '8eea892a52c2fd6962acdfb2803e856e' ;;
    *) printf '\n' ;;
  esac
}

fetch_sha() {
  local sha=$1 rel=$2 dest=$3
  mkdir -p "$(dirname "$dest")"
  local code
  code=$(curl -fsS -o "$dest" -w '%{http_code}' --retry 3 --max-time 60 \
    "$RAW/$sha/$rel" || true)
  if [[ ! -s $dest || $code != 200 ]]; then
    rm -f "$dest"
    return 1
  fi
  return 0
}

run_dir() { printf '%s\n' "$BK/pre-login-landing-$1"; }

check() {
  [[ -n $PIN && $PIN != "$BASE" ]] || { echo "PIN is not set."; return 1; }
  rm -rf "$WORK"
  mkdir -p "$WORK/pin" "$WORK/base"
  local bad=0 rel live pin base want pin_md base_md live_md
  echo "BASE=$BASE"
  echo "PIN=$PIN"
  echo "APP=$APP"
  while IFS= read -r rel; do
    [[ -z $rel ]] && continue
    live=$APP/$rel
    pin=$WORK/pin/$rel
    base=$WORK/base/$rel
    if ! fetch_sha "$PIN" "$rel" "$pin"; then
      echo "FETCH_FAIL pin $rel $PIN"
      bad=1
      continue
    fi
    if ! php -l "$pin" >/dev/null 2>&1; then
      echo "PHP_L_FAIL pin $rel"
      bad=1
      continue
    fi
    want=$(expect_base_md "$rel")
    if ! fetch_sha "$BASE" "$rel" "$base"; then
      echo "FETCH_FAIL base $rel $BASE"
      bad=1
      continue
    fi
    base_md=$(md "$base")
    pin_md=$(md "$pin")
    if [[ $base_md != "$want" ]]; then
      echo "BASE_HASH_FAIL $rel base=$base_md expected=$want"
      bad=1
      continue
    fi
    if [[ ! -f $live ]]; then
      echo "MISSING $rel"
      bad=1
      continue
    fi
    live_md=$(md "$live")
    echo "LIVE $rel $live_md"
    if [[ $live_md == "$pin_md" ]]; then
      echo "MATCH_PIN $rel $live_md"
    elif [[ $live_md == "$want" ]]; then
      echo "MATCH_BASE $rel $live_md"
    else
      echo "DRIFT $rel live=$live_md pin=$pin_md"
      diff -u "$base" "$live" | sed -n '1,40p' || true
      bad=1
    fi
  done <<< "$FILES"
  if [[ $bad -eq 0 ]]; then
    echo "CHECK OK"
    return 0
  fi
  echo "CHECK FAILED"
  return 1
}

restore_files() {
  local ts=$1
  local dir
  dir=$(run_dir "$ts")
  [[ -f $dir/files.tgz ]] || { echo "Missing $dir/files.tgz"; return 1; }
  tar -xzpf "$dir/files.tgz" -C "$APP"
}

rollback_cmd() {
  local ts=$1
  [[ -n $ts ]] || { echo "Usage: bash $0 rollback <ts>"; exit 2; }
  restore_files "$ts"
  echo "ROLLBACK DONE"
  echo "ROLLBACK POINT=$ts"
  echo "$(run_dir "$ts")/files.tgz"
}

go() {
  check || { echo "go refused: check did not pass. Nothing was changed."; exit 1; }
  local rel
  while IFS= read -r rel; do
    [[ -z $rel ]] && continue
    if ! php -l "$WORK/pin/$rel" >/dev/null 2>&1; then
      echo "php -l failed on temp $rel. Nothing was installed."
      exit 1
    fi
  done <<< "$FILES"
  local ts dir
  ts=$(date +%Y%m%d-%H%M%S)
  dir=$(run_dir "$ts")
  mkdir -p "$dir"
  chmod 700 "$BK" || true
  : > "$dir/files.list"
  while IFS= read -r rel; do
    [[ -z $rel ]] && continue
    echo "$rel" >> "$dir/files.list"
  done <<< "$FILES"
  tar -czpf "$dir/files.tgz" -C "$APP" -T "$dir/files.list"
  echo "ROLLBACK POINT=$ts"
  while IFS= read -r rel; do
    [[ -z $rel ]] && continue
    mkdir -p "$APP/$(dirname "$rel")"
    cp -f "$WORK/pin/$rel" "$APP/$rel"
    if ! php -l "$APP/$rel"; then
      echo "php -l failed on $rel"
      restore_files "$ts"
      echo "ROLLBACK POINT=$ts"
      exit 1
    fi
  done <<< "$FILES"
  echo "DEPLOY OK"
  echo "ROLLBACK POINT=$ts"
  echo "$dir/files.tgz"
  echo "rollback: bash /root/deploy_login_landing_v1.sh rollback $ts"
}

dry() {
  echo "Read-only. No file is changed."
  local rel
  while IFS= read -r rel; do
    [[ -z $rel ]] && continue
    if [[ -f $APP/$rel ]]; then
      echo "  $rel $(md "$APP/$rel")"
    else
      echo "  $rel MISSING"
    fi
  done <<< "$FILES"
}

case $MODE in
  check) check ;;
  go) go ;;
  rollback) rollback_cmd "$TSARG" ;;
  dry) dry ;;
  *)
    echo "Usage: bash $0 check|go|rollback <ts>|dry"
    exit 2
    ;;
esac
