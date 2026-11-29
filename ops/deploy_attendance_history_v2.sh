#!/bin/bash
# Staff Audit History opens attendance_audit.php. The page follows Menu
# Manager (admins at level 20 and below always pass) and the same store
# scope as shift edit. Bare denial text on these pages is a styled card.
# A payroll 404.php is appended to the live .htaccess. This script does
# not run deploy_audit_v1, v2, or v3.
#
# Live bases. check stops on any other hash.
#   staff_audit.php                        026524ca02f17c54576fd5e1f8a8d6b9
#                                          4607c8c3eedecd0bd9e3fb954f169552
#     second hash is the unreleased history v1 pin. Do not run v1.
#   audit_selfie.php                       c57afb3cc9c6b0503c49ae957f52a0be
#     only git blob, imported 2026-11-20. check prints the live md5.
#   edit_shift.php                         d1fa687b698df68a436add40415283aa
#     confirmed on git pin 24a90480. The 6 is the stored byte.
#   engine/attendance_integrity_lib.php    45152632303f4765839412087f77641d
#   engine/MENU_MIN_ROLE.php               d5ddb31083d43e4f1cf3dc4b1492f9cf
#     asserted only. This script does not replace it.
#   engine/attendance_audit_lib.php        fbdc8951c525be7681026277a10a183f
#     installed only when the live file is missing.
#   attendance_audit.php                   absent, or the pin
#     git base before this patch is 240b0255284e9e2fffe76cc9f50840d3
#
#   bash deploy_attendance_history_v2.sh check|dry|go|rollback <ts>
# dry does not write. go backs up under
# /root/payroll-daily/pre-attendance-history-v2-<ts> then copies, lints,
# runs the audit migration, and inserts the menu row when none exists.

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
DB=${PAYROLL_DB:-admin_payroll}
BK=${PAYROLL_BK:-/root/payroll-daily}
WORK=${ATT_HIST_WORK:-/root/attendance-history-v2-work}
RAW=${ATT_HIST_RAW:-https://raw.githubusercontent.com/fpilot62/renocon.ca}
PIN=${ATT_HIST_PIN:-34bd6d1aa20d4cd03d09191282fc2e5b45c2f2ff}
BASE=${ATT_HIST_BASE:-0d62efae36efc06c5986926a0d1490e4319ba8f0}
HTLINE='ErrorDocument 404 /404.php'

COPY_FILES='attendance_audit.php
edit_shift.php
staff_audit.php
audit_selfie.php
engine/attendance_integrity_lib.php
engine/error_page.php
404.php'

LIB_REL='engine/attendance_audit_lib.php'
MENU_REL='engine/MENU_MIN_ROLE.php'
SQL_REL='migrations/20261120_attendance_audit.sql'

if [[ ${ATT_HIST_ALLOW_NONROOT:-0} != 1 && ${EUID:-1} -ne 0 ]]; then
  echo "Run as root."
  exit 1
fi

md() { md5sum "$1" | cut -c1-32; }

expect_base_md() {
  case $1 in
    attendance_audit.php) printf '%s\n' '240b0255284e9e2fffe76cc9f50840d3' ;;
    edit_shift.php) printf '%s\n' 'd1fa687b698df68a436add40415283aa' ;;
    staff_audit.php) printf '%s\n' '026524ca02f17c54576fd5e1f8a8d6b9' ;;
    audit_selfie.php) printf '%s\n' 'c57afb3cc9c6b0503c49ae957f52a0be' ;;
    engine/attendance_integrity_lib.php) printf '%s\n' '45152632303f4765839412087f77641d' ;;
    engine/MENU_MIN_ROLE.php) printf '%s\n' 'd5ddb31083d43e4f1cf3dc4b1492f9cf' ;;
    engine/attendance_audit_lib.php) printf '%s\n' 'fbdc8951c525be7681026277a10a183f' ;;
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

run_dir() {
  printf '%s\n' "$BK/pre-attendance-history-v2-$1"
}

write_flags() {
  local dir=$1
  cat > "$dir/created.txt" <<EOF
added_attendance_audit=${added_attendance_audit:-0}
added_audit_lib=${added_audit_lib:-0}
added_error_page=${added_error_page:-0}
added_404=${added_404:-0}
htaccess_appended=${htaccess_appended:-0}
created_table=${created_table:-0}
created_created_by=${created_created_by:-0}
created_updated_by=${created_updated_by:-0}
menu_id=${menu_id:-}
EOF
}

read_flags() {
  local dir=$1
  added_attendance_audit=0
  added_audit_lib=0
  added_error_page=0
  added_404=0
  htaccess_appended=0
  created_table=0
  created_created_by=0
  created_updated_by=0
  menu_id=
  # shellcheck disable=SC1090
  source "$dir/created.txt"
}

sql_count() {
  mysql -N -B "$DB" -e "$1"
}

table_on() {
  [[ $(sql_count "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance_audit'") == 1 ]]
}

col_on() {
  [[ $(sql_count "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance' AND COLUMN_NAME = '$1'") == 1 ]]
}

check() {
  if [[ -z $PIN || $PIN == "$BASE" ]]; then
    echo "PIN is not set."
    return 1
  fi
  rm -rf "$WORK"
  mkdir -p "$WORK/base" "$WORK/pin"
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
        echo "BASE_HASH_FAIL $rel base=$base_md expected=$want sha=$BASE"
        bad=1
        continue
      fi
    fi
    if [[ $rel == audit_selfie.php && -e $live ]]; then
      echo "LIVE $rel $(md "$live")"
    fi
    if [[ $rel == attendance_audit.php || $rel == engine/error_page.php || $rel == 404.php ]]; then
      if [[ ! -e $live ]]; then
        echo "MATCH_BASE $rel ABSENT"
      else
        live_md=$(md "$live")
        if [[ $live_md == "$pin_md" ]]; then
          echo "MATCH_PIN $rel $live_md"
        else
          echo "DRIFT $rel live=$live_md pin=$pin_md"
          bad=1
        fi
      fi
      continue
    fi
    if [[ ! -e $live ]]; then
      echo "MISSING $rel"
      bad=1
      continue
    fi
    live_md=$(md "$live")
    if [[ $live_md == "$pin_md" ]]; then
      echo "MATCH_PIN $rel $live_md"
    elif [[ -n $want && $live_md == "$want" ]] || { [[ $rel == staff_audit.php && $live_md == 4607c8c3eedecd0bd9e3fb954f169552 ]]; }; then
      echo "MATCH_BASE $rel $live_md"
    else
      echo "DRIFT $rel live=$live_md pin=$pin_md"
      if [[ -f $base ]]; then
        diff -u "$base" "$live" | sed -n '1,40p' || true
      fi
      bad=1
    fi
  done <<< "$COPY_FILES"

  pin=$WORK/pin/$LIB_REL
  if ! fetch_sha "$PIN" "$LIB_REL" "$pin"; then
    echo "FETCH_FAIL pin $LIB_REL $PIN"
    bad=1
  else
    pin_md=$(md "$pin")
    want=$(expect_base_md "$LIB_REL")
    if [[ $pin_md != "$want" ]]; then
      echo "BASE_HASH_FAIL $LIB_REL pin=$pin_md expected=$want"
      bad=1
    elif [[ ! -e $APP/$LIB_REL ]]; then
      echo "MATCH_BASE $LIB_REL ABSENT"
    else
      live_md=$(md "$APP/$LIB_REL")
      if [[ $live_md == "$want" ]]; then
        echo "MATCH_BASE $LIB_REL $live_md"
      else
        echo "DRIFT $LIB_REL live=$live_md pin=$pin_md"
        bad=1
      fi
    fi
  fi

  if [[ ! -e $APP/$MENU_REL ]]; then
    echo "DRIFT $MENU_REL MISSING"
    bad=1
  else
    live_md=$(md "$APP/$MENU_REL")
    want=$(expect_base_md "$MENU_REL")
    echo "LIVE $MENU_REL $live_md"
    if [[ $live_md == "$want" ]]; then
      echo "MATCH_BASE $MENU_REL $live_md"
    else
      echo "DRIFT $MENU_REL live=$live_md expected=$want"
      bad=1
    fi
  fi

  if [[ ! -f $APP/.htaccess ]]; then
    echo "MISSING .htaccess"
    bad=1
  else
    echo "LIVE .htaccess $(wc -c < "$APP/.htaccess" | tr -d ' ') bytes"
    if grep -qF "$HTLINE" "$APP/.htaccess"; then
      echo "HTACCESS_OK already"
    elif grep -E '^[[:space:]]*ErrorDocument[[:space:]]+404[[:space:]]' "$APP/.htaccess" >/dev/null; then
      echo "DRIFT .htaccess already has a different ErrorDocument 404"
      grep -E '^[[:space:]]*ErrorDocument[[:space:]]+404[[:space:]]' "$APP/.htaccess" || true
      bad=1
    else
      echo "HTACCESS_OK append"
    fi
  fi

  if ! fetch_sha "$PIN" "$SQL_REL" "$WORK/pin/$SQL_REL"; then
    echo "FETCH_FAIL pin $SQL_REL $PIN"
    bad=1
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
  local tgz=$dir/files.tgz
  [[ -f $tgz ]] || { echo "Missing $tgz"; return 1; }
  tar -xzpf "$tgz" -C "$APP"
  read_flags "$dir"
  local rel flag
  rel=attendance_audit.php; flag=$added_attendance_audit
  if [[ $flag == 1 ]] && ! grep -qx "$rel" "$dir/files.list"; then rm -f "$APP/$rel"; fi
  rel=$LIB_REL; flag=$added_audit_lib
  if [[ $flag == 1 ]] && ! grep -qx "$rel" "$dir/files.list"; then rm -f "$APP/$rel"; fi
  rel=engine/error_page.php; flag=$added_error_page
  if [[ $flag == 1 ]] && ! grep -qx "$rel" "$dir/files.list"; then rm -f "$APP/$rel"; fi
  rel=404.php; flag=$added_404
  if [[ $flag == 1 ]] && ! grep -qx "$rel" "$dir/files.list"; then rm -f "$APP/$rel"; fi
  if [[ ${created_table:-0} == 1 ]]; then
    mysql "$DB" -e "DROP TABLE IF EXISTS attendance_audit"
  fi
  if [[ ${created_created_by:-0} == 1 ]]; then
    mysql "$DB" -e "ALTER TABLE attendance DROP COLUMN created_by"
  fi
  if [[ ${created_updated_by:-0} == 1 ]]; then
    mysql "$DB" -e "ALTER TABLE attendance DROP COLUMN updated_by"
  fi
  if [[ ${menu_id:-} =~ ^[0-9]+$ ]]; then
    mysql "$DB" -e "DELETE FROM menu_manager WHERE MenuID = ${menu_id} AND LinkURL = '/attendance_audit.php'"
  fi
}

rollback_cmd() {
  local ts=$1
  [[ -n $ts ]] || { echo "Usage: bash $0 rollback <ts>"; exit 2; }
  restore_files "$ts"
  echo "ROLLBACK DONE"
  echo "ROLLBACK POINT=$ts"
  echo "$(run_dir "$ts")/db.sql.gz"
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
  done <<< "$COPY_FILES"
  if ! php -l "$WORK/pin/$LIB_REL" >/dev/null 2>&1; then
    echo "php -l failed on temp $LIB_REL. Nothing was installed."
    exit 1
  fi

  local ts dir
  ts=$(date +%Y%m%d-%H%M%S)
  dir=$(run_dir "$ts")
  mkdir -p "$dir"
  chmod 700 "$BK" || true
  added_attendance_audit=0
  added_audit_lib=0
  added_error_page=0
  added_404=0
  htaccess_appended=0
  created_table=0
  created_created_by=0
  created_updated_by=0
  menu_id=
  write_flags "$dir"
  mysqldump --single-transaction "$DB" | gzip > "$dir/db.sql.gz"
  : > "$dir/files.list"
  while IFS= read -r rel; do
    [[ -z $rel ]] && continue
    if [[ -e $APP/$rel ]]; then
      echo "$rel" >> "$dir/files.list"
    fi
  done <<< "$COPY_FILES"
  if [[ -e $APP/$LIB_REL ]]; then
    echo "$LIB_REL" >> "$dir/files.list"
  fi
  echo ".htaccess" >> "$dir/files.list"
  tar -czpf "$dir/files.tgz" -C "$APP" -T "$dir/files.list"
  echo "ROLLBACK POINT=$ts"

  [[ -e $APP/attendance_audit.php ]] || added_attendance_audit=1
  [[ -e $APP/engine/error_page.php ]] || added_error_page=1
  [[ -e $APP/404.php ]] || added_404=1
  [[ -e $APP/$LIB_REL ]] || added_audit_lib=1
  write_flags "$dir"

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
  done <<< "$COPY_FILES"
  if [[ $added_audit_lib == 1 ]]; then
    mkdir -p "$APP/engine"
    cp -f "$WORK/pin/$LIB_REL" "$APP/$LIB_REL"
    if ! php -l "$APP/$LIB_REL"; then
      echo "php -l failed on $LIB_REL"
      restore_files "$ts"
      echo "ROLLBACK POINT=$ts"
      exit 1
    fi
  fi

  if ! grep -qF "$HTLINE" "$APP/.htaccess"; then
    printf '\n# Styled payroll 404. Added by deploy_attendance_history_v2.sh\n%s\n' "$HTLINE" >> "$APP/.htaccess"
    htaccess_appended=1
    write_flags "$dir"
  fi

  local before_table=0 before_cb=0 before_ub=0
  table_on && before_table=1 || true
  col_on created_by && before_cb=1 || true
  col_on updated_by && before_ub=1 || true
  if ! mysql "$DB" < "$WORK/pin/$SQL_REL"; then
    echo "SQL failed"
    if [[ $before_table == 0 ]] && table_on; then created_table=1; fi
    if [[ $before_cb == 0 ]] && col_on created_by; then created_created_by=1; fi
    if [[ $before_ub == 0 ]] && col_on updated_by; then created_updated_by=1; fi
    write_flags "$dir"
    restore_files "$ts"
    echo "ROLLBACK POINT=$ts"
    exit 1
  fi
  if [[ $before_table == 0 ]] && table_on; then created_table=1; fi
  if [[ $before_cb == 0 ]] && col_on created_by; then created_created_by=1; fi
  if [[ $before_ub == 0 ]] && col_on updated_by; then created_updated_by=1; fi
  write_flags "$dir"

  local existing cols col
  existing=$(mysql -N -B "$DB" -e "SELECT MenuID, MenuTitle, LinkURL, ParentID, UserRole, IsActive FROM menu_manager WHERE LinkURL LIKE '%attendance_audit.php%'") || {
    echo "menu lookup failed"
    restore_files "$ts"
    exit 1
  }
  if [[ -n $existing ]]; then
    echo "MENU_EXISTS"
    printf '%s\n' "$existing"
  else
    cols=$(mysql -N -B "$DB" -e "SHOW COLUMNS FROM menu_manager" | cut -f1)
    for col in MenuTitle LinkURL ParentID Module UserRole IsActive NavBar SortOrder MenuIcon; do
      if ! grep -qx "$col" <<< "$cols"; then
        echo "MENU_COLUMN_MISSING $col"
        restore_files "$ts"
        echo "ROLLBACK POINT=$ts"
        exit 1
      fi
    done
    menu_id=$(mysql -N -B "$DB" -e "INSERT INTO menu_manager (MenuTitle, LinkURL, ParentID, Module, UserRole, IsActive, NavBar, SortOrder, MenuIcon) VALUES ('Attendance History', '/attendance_audit.php', 12, 'clockin', 30, 1, 'main', 999, 'fa-circle'); SELECT LAST_INSERT_ID();") || menu_id=
    if [[ ! $menu_id =~ ^[0-9]+$ || $menu_id == 0 ]]; then
      echo "MENU_INSERT_FAIL"
      restore_files "$ts"
      echo "ROLLBACK POINT=$ts"
      exit 1
    fi
    write_flags "$dir"
    echo "MENU_INSERTED $menu_id"
  fi

  echo "DEPLOY OK"
  echo "ROLLBACK POINT=$ts"
  echo "$dir/db.sql.gz"
  echo "$dir/files.tgz"
  echo "rollback: bash /root/deploy_attendance_history_v2.sh rollback $ts"
}

dry() {
  echo "Read-only. No file or database is changed."
  echo "Would install attendance history, the styled error page, and a 404."
  echo "Would not replace engine/MENU_MIN_ROLE.php."
  local rel
  while IFS= read -r rel; do
    [[ -z $rel ]] && continue
    if [[ -e $APP/$rel ]]; then
      echo "  $rel $(md "$APP/$rel")"
    else
      echo "  $rel ABSENT"
    fi
  done <<< "$COPY_FILES"
  if [[ -e $APP/$LIB_REL ]]; then
    echo "  $LIB_REL $(md "$APP/$LIB_REL")"
  else
    echo "  $LIB_REL ABSENT"
  fi
  if [[ -e $APP/$MENU_REL ]]; then
    echo "  $MENU_REL $(md "$APP/$MENU_REL")"
  else
    echo "  $MENU_REL ABSENT"
  fi
  if [[ -f $APP/.htaccess ]]; then
    echo "  .htaccess present"
  else
    echo "  .htaccess MISSING"
  fi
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
