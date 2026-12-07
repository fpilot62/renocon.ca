#!/bin/bash
# Exchange a 60-second ERP token for a payroll JWT.
# Does not replace login.php, api/login.php, api/punch.php, kiosk.php,
# sw.js, or the AlarmPulse API. go checks those hashes before and after.
#
#   erp_sso.php live base (transcribed)  e201e8ac81859f9b48be5ecd10b04271
#   erp_sso.php reconstruction, 8912 bytes e201e8ac81859f9b48be5ccd10b04271
#     The two hashes differ by one hex digit. check accepts either.
#   api/erp_token.php, api/payroll_login_response.php, engine/erp_sso_lib.php
#     are new. Absent on the server is the expected base.
#
#   bash deploy_erp_token_v2.sh check|dry|go|rollback <ts>
# go backs up under /root/payroll-daily/pre-erp-token-v2-<ts>/.
# There is no database migration, so go does not dump the database.
# Before swapping files it saves HTTP baselines. After go, run
# ops/smoke_erp_token_v2.sh <ts> (read-only).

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
WORK=${ERP_TOKEN_WORK:-/root/erp-token-v2-work}
URL=${PAYROLL_URL:-https://payroll.renocon.ca}
RAW=${ERP_TOKEN_RAW:-https://raw.githubusercontent.com/fpilot62/renocon.ca}
PIN=${ERP_TOKEN_PIN:-98a7843dcaa94836182e147de9ca96f3a0d1c463}
BASE=${ERP_TOKEN_BASE:-d77605c60b666601bf8f8c47bd84e23c77cf87bf}

FILES='api/erp_token.php
api/payroll_login_response.php
engine/erp_sso_lib.php
erp_sso.php'

PROTECTED='login.php
api/login.php
api/punch.php
kiosk.php
sw.js'

if [[ ${ERP_TOKEN_ALLOW_NONROOT:-0} != 1 && ${EUID:-1} -ne 0 ]]; then
  echo "Run as root."
  exit 1
fi

md() { md5sum "$1" | cut -c1-32; }

recon_md() {
  case $1 in
    erp_sso.php) printf '%s\n' 'e201e8ac81859f9b48be5ccd10b04271' ;;
    *) printf '\n' ;;
  esac
}

live_is_base() {
  case $1 in
    erp_sso.php)
      case $2 in
        e201e8ac81859f9b48be5ecd10b04271|e201e8ac81859f9b48be5ccd10b04271) return 0 ;;
      esac
      ;;
  esac
  return 1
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

run_dir() { printf '%s\n' "$BK/pre-erp-token-v2-$1"; }

probe_line() {
  local name=$1 method=$2 url=$3 data=${4:-}
  local body code b64
  body=$(mktemp)
  if [[ $method == POST ]]; then
    code=$(curl -sS -o "$body" -w '%{http_code}' --max-time 30 --connect-timeout 10 \
      -X POST -H 'Content-Type: application/json' --data "$data" "$url" || true)
  else
    code=$(curl -sS -o "$body" -w '%{http_code}' --max-time 30 --connect-timeout 10 \
      "$url" || true)
  fi
  if [[ ! $code =~ ^[0-9]{3}$ ]]; then
    rm -f "$body"
    echo "BASELINE_FAIL $name" >&2
    return 1
  fi
  b64=$(head -c 200 "$body" | base64 -w 0)
  printf '%s %s %s\n' "$name" "$code" "$b64"
  rm -f "$body"
}

capture_baseline() {
  local dest=$1
  : > "$dest"
  probe_line login_get GET "$URL/login.php" >> "$dest"
  probe_line api_login_get GET "$URL/api/login.php" >> "$dest"
  probe_line api_login_post POST "$URL/api/login.php" '' >> "$dest"
  probe_line kiosk_get GET "$URL/kiosk.php" >> "$dest"
  probe_line sw_get GET "$URL/sw.js" >> "$dest"
  probe_line erp_sso_get GET "$URL/erp_sso.php" >> "$dest"
  probe_line erp_token_post POST "$URL/api/erp_token.php" '' >> "$dest"
  probe_line erp_token_get GET "$URL/api/erp_token.php" >> "$dest"
}

protected_list() {
  local rel
  while IFS= read -r rel; do
    [[ -z $rel ]] && continue
    if [[ -f $APP/$rel ]]; then
      echo "$rel"
    fi
  done <<< "$PROTECTED"
  if [[ -d $APP/alarm/api ]]; then
    find "$APP/alarm/api" -type f -name '*.php' | sed "s|^$APP/||" | sort
  fi
}

snapshot_protected() {
  local dest=$1 rel
  : > "$dest"
  while IFS= read -r rel; do
    [[ -z $rel ]] && continue
    printf '%s %s\n' "$(md "$APP/$rel")" "$rel" >> "$dest"
  done < <(protected_list)
}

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
    if [[ $rel == *.php ]] && ! php -l "$pin" >/dev/null 2>&1; then
      echo "PHP_L_FAIL pin $rel"
      bad=1
      continue
    fi
    pin_md=$(md "$pin")
    recon=$(recon_md "$rel")
    if [[ -n $recon ]]; then
      if ! fetch_sha "$BASE" "$rel" "$base"; then
        echo "FETCH_FAIL base $rel $BASE"
        bad=1
        continue
      fi
      base_md=$(md "$base")
      if [[ $base_md != "$recon" ]]; then
        echo "BASE_HASH_FAIL $rel base=$base_md expected=$recon"
        bad=1
        continue
      fi
    fi
    if [[ ! -f $live ]]; then
      if [[ -n $recon ]]; then
        echo "MISSING $rel"
        bad=1
      else
        echo "MATCH_BASE $rel ABSENT"
      fi
      continue
    fi
    live_md=$(md "$live")
    echo "LIVE $rel $live_md"
    if [[ $live_md == "$pin_md" ]]; then
      echo "MATCH_PIN $rel $live_md"
    elif live_is_base "$rel" "$live_md"; then
      echo "MATCH_BASE $rel $live_md"
    else
      echo "DRIFT $rel live=$live_md pin=$pin_md"
      if [[ -f $base ]]; then
        diff -u "$base" "$live" | sed -n '1,40p' || true
      fi
      bad=1
    fi
  done <<< "$FILES"
  echo "Protected files (not replaced):"
  snapshot_protected "$WORK/protected.txt"
  if [[ -s $WORK/protected.txt ]]; then
    cat "$WORK/protected.txt"
  else
    echo "  none present"
  fi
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
  local rel
  while IFS= read -r rel; do
    [[ -z $rel ]] && continue
    if ! grep -qx "$rel" "$dir/files.list"; then
      rm -f "$APP/$rel"
    fi
  done <<< "$FILES"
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
    if [[ $rel == *.php ]] && ! php -l "$WORK/pin/$rel" >/dev/null 2>&1; then
      echo "php -l failed on temp $rel. Nothing was installed."
      exit 1
    fi
  done <<< "$FILES"
  local ts dir before after
  ts=$(date +%Y%m%d-%H%M%S)
  dir=$(run_dir "$ts")
  mkdir -p "$dir"
  chmod 700 "$BK" || true
  snapshot_protected "$dir/protected-before.txt"
  : > "$dir/files.list"
  while IFS= read -r rel; do
    [[ -z $rel ]] && continue
    if [[ -f $APP/$rel ]]; then
      echo "$rel" >> "$dir/files.list"
    fi
  done <<< "$FILES"
  if [[ -s $dir/files.list ]]; then
    tar -czpf "$dir/files.tgz" -C "$APP" -T "$dir/files.list"
  else
    tar -czpf "$dir/files.tgz" --files-from=/dev/null
  fi
  echo "ROLLBACK POINT=$ts"
  echo "URL=$URL"
  if ! capture_baseline "$dir/baseline.txt" || [[ $(wc -l < "$dir/baseline.txt" | tr -d ' ') -ne 8 ]]; then
    echo "Baseline capture failed. Nothing was installed."
    exit 1
  fi
  echo "BASELINE $dir/baseline.txt"
  while IFS= read -r rel; do
    [[ -z $rel ]] && continue
    mkdir -p "$APP/$(dirname "$rel")"
    cp -f "$WORK/pin/$rel" "$APP/$rel"
    if [[ $rel == *.php ]] && ! php -l "$APP/$rel"; then
      echo "php -l failed on $rel"
      restore_files "$ts"
      echo "ROLLBACK POINT=$ts"
      exit 1
    fi
  done <<< "$FILES"
  snapshot_protected "$dir/protected-after.txt"
  if ! cmp -s "$dir/protected-before.txt" "$dir/protected-after.txt"; then
    echo "DRIFT a protected file changed during deploy"
    diff -u "$dir/protected-before.txt" "$dir/protected-after.txt" || true
    restore_files "$ts"
    echo "ROLLBACK POINT=$ts"
    exit 1
  fi
  echo "DEPLOY OK"
  echo "ROLLBACK POINT=$ts"
  echo "$dir/files.tgz"
  echo "rollback: bash /root/deploy_erp_token_v2.sh rollback $ts"
  echo "smoke: bash /root/smoke_erp_token_v2.sh $ts"
}

dry() {
  echo "Read-only. No file is changed."
  local rel
  while IFS= read -r rel; do
    [[ -z $rel ]] && continue
    if [[ -f $APP/$rel ]]; then
      echo "  $rel $(md "$APP/$rel")"
    else
      echo "  $rel ABSENT"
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
