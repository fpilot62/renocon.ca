#!/bin/bash
# Insert-only seed for the existing eCommi Demo organization, v4.
# Does not create or update org 100011 or sites 180-185.
#
#   bash seed_demo_org_v4.sh check
#   bash seed_demo_org_v4.sh dry
#   bash seed_demo_org_v4.sh go '<bcrypt hash>'
#   bash seed_demo_org_v4.sh rollback <ts>
#
# The hash must come from password_hash($password, PASSWORD_DEFAULT).
# go writes a full mysqldump to /root/payroll-daily/pre-demo-org-v4-<ts>/db.sql
# before any insert.

set -euo pipefail
MODE=${1:-}
ARG=${2:-}
APP=${PAYROLL_APP:-/home/renocon/public_html/payroll}
BK=${PAYROLL_BK:-/root/payroll-daily}
DB=${PAYROLL_DB:-admin_payroll}
HERE=$(cd "$(dirname "$0")" && pwd)
PHP_SEED=${DEMO_SEED_PHP:-$HERE/seed_demo_org_v4.php}
if [[ ! -f $PHP_SEED && -f $APP/ops/seed_demo_org_v4.php ]]; then
  PHP_SEED=$APP/ops/seed_demo_org_v4.php
fi

if [[ ${DEMO_ALLOW_NONROOT:-0} != 1 && ${EUID:-1} -ne 0 ]]; then
  echo "Run as root."
  exit 1
fi

case $MODE in
  check)
    PAYROLL_APP=$APP PAYROLL_BK=$BK php "$PHP_SEED" check
    ;;
  dry)
    PAYROLL_APP=$APP PAYROLL_BK=$BK php "$PHP_SEED" dry
    ;;
  go)
    if [[ -z $ARG ]]; then
      echo "Usage: bash $0 go '<bcrypt hash>'"
      exit 2
    fi
    ts=$(date +%Y%m%d-%H%M%S)
    dir=$BK/pre-demo-org-v4-$ts
    mkdir -p "$dir"
    chmod 700 "$BK" || true
    if [[ ${DEMO_SKIP_DUMP:-0} != 1 ]]; then
      mysqldump --single-transaction --routines --triggers "$DB" > "$dir/db.sql"
      if [[ ! -s $dir/db.sql ]]; then
        echo "Dump failed. Nothing was inserted."
        exit 1
      fi
    fi
    echo "DUMP $dir/db.sql"
    PAYROLL_APP=$APP PAYROLL_BK=$BK php "$PHP_SEED" go "$ARG" "$ts"
    echo "ROLLBACK POINT=$ts"
    echo "rollback: bash /root/seed_demo_org_v4.sh rollback $ts"
    ;;
  rollback)
    if [[ -z $ARG ]]; then
      echo "Usage: bash $0 rollback <ts>"
      exit 2
    fi
    PAYROLL_APP=$APP PAYROLL_BK=$BK php "$PHP_SEED" rollback "$ARG"
    ;;
  *)
    echo "Usage: bash $0 check|dry|go <bcrypt hash>|rollback <ts>"
    exit 2
    ;;
esac
