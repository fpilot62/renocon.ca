#!/bin/bash
# Read-only smoke for the eCommi Demo seed.
#   bash smoke_demo_org_v1.sh <ts>

set -euo pipefail
TS=${1:-}
APP=${PAYROLL_APP:-/home/renocon/public_html/payroll}
BK=${PAYROLL_BK:-/root/payroll-daily}
HERE=$(cd "$(dirname "$0")" && pwd)
PHP_SEED=${DEMO_SEED_PHP:-$HERE/seed_demo_org_v1.php}
if [[ ! -f $PHP_SEED && -f $APP/ops/seed_demo_org_v1.php ]]; then
  PHP_SEED=$APP/ops/seed_demo_org_v1.php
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
