#!/bin/bash
# Read-only smoke after deploy_erp_token_v2.sh go.
# Compares live HTTP responses to the baseline saved before files were swapped.
# No credentials and no punches.
#
#   bash smoke_erp_token_v2.sh <ts>

set -euo pipefail
_ops_dir=$(cd "$(dirname "$0")" && pwd)
if [[ -f $_ops_dir/deploy_target.inc.sh ]]; then
  # shellcheck disable=SC1091
  source "$_ops_dir/deploy_target.inc.sh"
fi
unset _ops_dir

TS=${1:-}
APP=${PAYROLL_APP:-/home/renocon/public_html/payroll}
BK=${PAYROLL_BK:-/root/payroll-daily}
URL=${PAYROLL_URL:-https://payroll.renocon.ca}

TOUCHED='api/erp_token.php
api/payroll_login_response.php
engine/erp_sso_lib.php
erp_sso.php'

SAME='login_get
api_login_get
api_login_post
kiosk_get
sw_get
erp_sso_get'

if [[ ${ERP_TOKEN_ALLOW_NONROOT:-0} != 1 && ${EUID:-1} -ne 0 ]]; then
  echo "Run as root."
  exit 1
fi
if [[ -z $TS ]]; then
  echo "Usage: bash $0 <ts>"
  exit 2
fi

BASELINE=$BK/pre-erp-token-v2-$TS/baseline.txt
if [[ ! -f $BASELINE ]]; then
  echo "SMOKE DIFF missing baseline $BASELINE"
  exit 1
fi

bad=0
note() {
  echo "SMOKE DIFF $*"
  bad=1
}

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
    echo "SMOKE DIFF $name curl failed" >&2
    bad=1
    return 0
  fi
  b64=$(head -c 200 "$body" | base64 -w 0)
  printf '%s %s %s\n' "$name" "$code" "$b64"
  rm -f "$body"
}

rel=
while IFS= read -r rel; do
  [[ -z $rel ]] && continue
  if [[ ! -f $APP/$rel ]]; then
    note "php -l missing $rel"
    continue
  fi
  if ! php -l "$APP/$rel" >/dev/null 2>&1; then
    note "php -l failed $rel"
  fi
done <<< "$TOUCHED"

now=$(mktemp)
probe_line login_get GET "$URL/login.php" >> "$now"
probe_line api_login_get GET "$URL/api/login.php" >> "$now"
probe_line api_login_post POST "$URL/api/login.php" '' >> "$now"
probe_line kiosk_get GET "$URL/kiosk.php" >> "$now"
probe_line sw_get GET "$URL/sw.js" >> "$now"
probe_line erp_sso_get GET "$URL/erp_sso.php" >> "$now"
probe_line erp_token_post POST "$URL/api/erp_token.php" '' >> "$now"
probe_line erp_token_get GET "$URL/api/erp_token.php" >> "$now"

field() {
  local file=$1 name=$2 n=$3
  awk -v name="$name" -v n="$n" '$1 == name { print $n; exit }' "$file"
}

name=
while IFS= read -r name; do
  [[ -z $name ]] && continue
  old_code=$(field "$BASELINE" "$name" 2)
  new_code=$(field "$now" "$name" 2)
  old_body=$(field "$BASELINE" "$name" 3)
  new_body=$(field "$now" "$name" 3)
  if [[ -z $old_code || -z $new_code ]]; then
    note "$name missing code baseline=$old_code now=$new_code"
    continue
  fi
  if [[ $old_code != "$new_code" ]]; then
    note "$name code baseline=$old_code now=$new_code"
  fi
  if [[ $old_body != "$new_body" ]]; then
    note "$name first 200 bytes differ"
  fi
done <<< "$SAME"

token_post_code=$(field "$now" erp_token_post 2)
token_post_body=$(field "$now" erp_token_post 3)
token_post_text=$(printf '%s' "$token_post_body" | base64 -d 2>/dev/null || true)
if [[ $token_post_code != 400 ]]; then
  note "erp_token empty POST code=$token_post_code expected=400"
elif [[ $token_post_text != *'"success":false'* && $token_post_text != *'"success": false'* ]]; then
  note "erp_token empty POST is not JSON success false"
fi

token_get_code=$(field "$now" erp_token_get 2)
if [[ $token_get_code != 405 ]]; then
  note "erp_token GET code=$token_get_code expected=405"
fi

rm -f "$now"
if [[ $bad -eq 0 ]]; then
  echo "SMOKE OK"
  exit 0
fi
exit 1
