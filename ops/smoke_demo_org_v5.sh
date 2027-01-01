#!/bin/bash
# Read-only smoke for the eCommi Demo seed, v5.
# DEMO_PASS is read only for the login test and is never printed.
# If DEMO_PASS is not set, the HTTP fence test is skipped.
#   DEMO_PASS='...' bash smoke_demo_org_v5.sh <ts>

set -euo pipefail
TS=${1:-}
APP=${PAYROLL_APP:-/home/renocon/public_html/payroll}
BK=${PAYROLL_BK:-/root/payroll-daily}
URL=${DEMO_SMOKE_URL:-https://payroll.ecommi.com}
HERE=$(cd "$(dirname "$0")" && pwd)
PHP_SEED=${DEMO_SEED_PHP:-$HERE/seed_demo_org_v5.php}
if [[ ! -f $PHP_SEED && -f $APP/ops/seed_demo_org_v5.php ]]; then
  PHP_SEED=$APP/ops/seed_demo_org_v5.php
fi

if [[ ${DEMO_ALLOW_NONROOT:-0} != 1 && ${EUID:-1} -ne 0 ]]; then
  echo "Run as root."
  exit 1
fi
if [[ -z $TS ]]; then
  echo "Usage: bash $0 <ts>"
  exit 2
fi

PAYROLL_APP=$APP PAYROLL_BK=$BK php "$PHP_SEED" smoke "$TS"

BASE=$BK/pre-demo-org-v5-$TS/baseline.json
foreign=$(php -r '$j=json_decode(file_get_contents($argv[1]), true); echo (int)($j["foreign_line_id"] ?? 0);' "$BASE")
if [[ $foreign -le 0 ]]; then
  echo "HTTP SKIP no other-org pay line was recorded at check"
  exit 0
fi
if [[ -z ${DEMO_PASS:-} ]]; then
  echo "HTTP SKIP DEMO_PASS not set"
  exit 0
fi

probe=$(mktemp)
chmod 600 "$probe"
jar=$(mktemp)
body=$(mktemp)
passfile=$(mktemp)
chmod 600 "$passfile"
cleanup() { rm -f "$probe" "$jar" "$body" "$passfile"; }
trap cleanup EXIT
printf '%s' "$DEMO_PASS" > "$passfile"

PAYROLL_APP=$APP PAYROLL_BK=$BK php "$PHP_SEED" probe "$foreign" > "$probe"

login_code=$(curl -sS -o /dev/null -w '%{http_code}' --max-time 30 \
  -c "$jar" -b "$jar" \
  --data-urlencode "username=demo_ecommi" \
  --data-urlencode "password@$passfile" \
  "$URL/login.php" || true)
rm -f "$passfile"
if [[ $login_code != 302 && $login_code != 200 ]]; then
  echo "HTTP FAIL login"
  exit 1
fi
ledger_code=$(curl -sS -o /dev/null -w '%{http_code}' --max-time 30 -b "$jar" -c "$jar" \
  "$URL/payroll_master_ledger.php?from_date=2026-12-01&to_date=2026-12-15" || true)
if [[ $ledger_code != 200 ]]; then
  echo "HTTP FAIL login"
  exit 1
fi

curl -sS -o "$body" --max-time 30 -b "$jar" -c "$jar" \
  "$URL/generate_pay_documents.php?doc_part=stubs&doc_line_ids=$foreign" >/dev/null || true

if php -r '
$body = file_get_contents($argv[1]);
$needles = file($argv[2], FILE_IGNORE_NEW_LINES);
foreach ($needles as $needle) {
    if ($needle !== "" && strpos($body, $needle) !== false) {
        exit(1);
    }
}
exit(0);
' "$body" "$probe"; then
  echo "HTTP PASS"
  exit 0
fi
echo "HTTP FAIL"
exit 1
