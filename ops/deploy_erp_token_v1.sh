#!/bin/bash
# Exchange a 60-second ERP token for a payroll JWT.
# Does not replace login.php, api/login.php, api/punch.php, kiosk.php,
# sw.js, or the AlarmPulse API. go checks those hashes before and after.
#
#   erp_sso.php    0f10005ce4a3cdcfc003455b0e3deaf3
#   api/erp_token.php, api/payroll_login_response.php, engine/erp_sso_lib.php
#     are new. Absent on the server is the expected base.
#
#   bash deploy_erp_token_v1.sh check|dry|go|rollback <ts>
# go backs up under /root/payroll-daily/pre-erp-token-<ts>.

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
WORK=${ERP_TOKEN_WORK:-/root/erp-token-work}
RAW=${ERP_TOKEN_RAW:-https://raw.githubusercontent.com/fpilot62/renocon.ca}
PIN=${ERP_TOKEN_PIN:-675f3f7d489d4d1e3974b6f2cbde48077d208a12}
BASE=${ERP_TOKEN_BASE:-6e0878a7bf00a804054d83f1552817a984160c53}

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

expect_base_md() {
  case $1 in
    erp_sso.php) printf '%s\n' '0f10005ce4a3cdcfc003455b0e3deaf3' ;;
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

run_dir() { printf '%s\n' "$BK/pre-erp-token-$1"; }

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
    want=$(expect_base_md "$rel")
    if [[ -n $want ]]; then
      if ! fetch_sha "$BASE" "$rel" "$base"; then
        echo "FETCH_FAIL base $rel $BASE"
        bad=1
        continue
      fi
      base_md=$(md "$base")
      if [[ $base_md != "$want" ]]; then
        echo "BASE_HASH_FAIL $rel base=$base_md expected=$want"
        bad=1
        continue
      fi
    fi
    if [[ ! -f $live ]]; then
      if [[ -n $want ]]; then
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
    elif [[ -n $want && $live_md == "$want" ]]; then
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
  echo "rollback: bash /root/deploy_erp_token_v1.sh rollback $ts"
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
