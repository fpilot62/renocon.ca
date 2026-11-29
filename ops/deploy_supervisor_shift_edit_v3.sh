#!/bin/bash
# Supervisors and site managers can add and edit shifts, and open Staff
# Audit, only when Menu Manager already grants that page. They are limited
# to assigned_site_ids, or to active sites in their own org when that list
# is empty. Admins and superadmins are unchanged.
#
# Live hashes measured on prod (deploy_audit_v2 and the v2 check) and the
# copies on main at f5e81ae99720d7918b6c1a6815f3ccc3d733b54c are both
# accepted for the five files that matched. Anything else is DRIFT and
# check stops.
#   edit_shift.php                         50a2600ce55affb20b334e469327aed5
#                                          1e9c6b4502f2963635f4bb4af2cdf2ca
#   manual_attendance.php                  7e5d87d817bf97a76b48dc9ac46ebd6f
#                                          76e056f9b7a1747228f81de837be6b30
#   staff_audit.php                        1884d5f42e2651ef87bbbe2cf2b71e03
#                                          4408aa25f1a005d7682e180606acacc9
#   engine/update_shift_time.php           739215f79dd69924c05df89ed4519ee4
#                                          1aad8cc86d8965057daa68f6aaa983d0
#   engine/MENU_MIN_ROLE.php               c886440c441faf334f9a5a98681e88b5
#     live file. Not a git blob. Staff menu hides Alarm (1000).
#   engine/attendance_integrity_lib.php    6e788961f4ff73a2c95f5bb69d0e149b
#     git blob of 16a625682383e3d72f95e1416332a9646ea05fc1. The pin is that
#     file plus the menu-grant helpers. The audit-log lines from 5c798d6
#     are not on the server and are not installed.
#
#   bash deploy_supervisor_shift_edit_v3.sh check|dry|diffonly|go|rollback <ts>
# dry does not write. diffonly writes each live-vs-base diff to
# /root/supervisor-shift-edit-work/<file>.diff and prints its line count.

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
WORK=${SHIFT_EDIT_WORK:-/root/supervisor-shift-edit-v3-work}
DIFFDIR=${SHIFT_EDIT_DIFFDIR:-/root/supervisor-shift-edit-work}
RAW=${SHIFT_EDIT_RAW:-https://raw.githubusercontent.com/fpilot62/renocon.ca}
PIN=${SHIFT_EDIT_PIN:-24a90480915e1f3cf2a2862b79ec160470853b65}
BASE=${SHIFT_EDIT_BASE:-f5e81ae99720d7918b6c1a6815f3ccc3d733b54c}
ATT_BASE=${SHIFT_EDIT_ATT_BASE:-16a625682383e3d72f95e1416332a9646ea05fc1}

FILES='edit_shift.php
manual_attendance.php
staff_audit.php
engine/update_shift_time.php
engine/MENU_MIN_ROLE.php
engine/attendance_integrity_lib.php'

if [[ ${SHIFT_EDIT_ALLOW_NONROOT:-0} != 1 && ${EUID:-1} -ne 0 ]]; then
  echo "Run as root."
  exit 1
fi

md() { md5sum "$1" | cut -c1-32; }

expect_git_md() {
  case $1 in
    edit_shift.php) printf '%s\n' '1e9c6b4502f2963635f4bb4af2cdf2ca' ;;
    manual_attendance.php) printf '%s\n' '76e056f9b7a1747228f81de837be6b30' ;;
    staff_audit.php) printf '%s\n' '4408aa25f1a005d7682e180606acacc9' ;;
    engine/update_shift_time.php) printf '%s\n' '1aad8cc86d8965057daa68f6aaa983d0' ;;
    engine/MENU_MIN_ROLE.php) printf '\n' ;;
    engine/attendance_integrity_lib.php) printf '%s\n' '6e788961f4ff73a2c95f5bb69d0e149b' ;;
    *) printf '\n' ;;
  esac
}

live_ok() {
  case $1 in
    edit_shift.php)
      [[ $2 == 50a2600ce55affb20b334e469327aed5 || $2 == 1e9c6b4502f2963635f4bb4af2cdf2ca ]] ;;
    manual_attendance.php)
      [[ $2 == 7e5d87d817bf97a76b48dc9ac46ebd6f || $2 == 76e056f9b7a1747228f81de837be6b30 ]] ;;
    staff_audit.php)
      [[ $2 == 1884d5f42e2651ef87bbbe2cf2b71e03 || $2 == 4408aa25f1a005d7682e180606acacc9 ]] ;;
    engine/update_shift_time.php)
      [[ $2 == 739215f79dd69924c05df89ed4519ee4 || $2 == 1aad8cc86d8965057daa68f6aaa983d0 ]] ;;
    engine/MENU_MIN_ROLE.php)
      [[ $2 == c886440c441faf334f9a5a98681e88b5 ]] ;;
    engine/attendance_integrity_lib.php)
      [[ $2 == 6e788961f4ff73a2c95f5bb69d0e149b ]] ;;
    *) return 1 ;;
  esac
}

base_sha() {
  case $1 in
    engine/attendance_integrity_lib.php) printf '%s\n' "$ATT_BASE" ;;
    *) printf '%s\n' "$BASE" ;;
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

neighbour_spec() {
  local dest=$1
  local ref=$dest
  if [[ ! -e $ref ]]; then
    ref=$(find "$(dirname "$dest")" -maxdepth 1 -type f -print -quit || true)
  fi
  if [[ -z $ref || ! -e $ref ]]; then
    ref=$(dirname "$dest")
  fi
  stat -c '%u:%g:%a' "$ref"
}

apply_spec() {
  local dest=$1 spec=$2
  local u g mode
  IFS=: read -r u g mode <<< "$spec"
  chown "$u:$g" "$dest"
  chmod "$mode" "$dest"
}

restore_files() {
  local ts=$1
  local tgz=$BK/pre-supervisor-shift-v3-$ts-files.tgz
  [[ -f $tgz ]] || { echo "Missing $tgz"; return 1; }
  tar -xzpf "$tgz" -C "$APP"
  local rel
  while IFS= read -r rel; do
    [[ -z $rel ]] && continue
    if ! tar -tzf "$tgz" | grep -qx "$rel"; then
      rm -f "$APP/$rel"
    fi
  done <<< "$FILES"
}

check() {
  if [[ -z $PIN || $PIN == "$BASE" ]]; then
    echo "PIN is not set."
    return 1
  fi
  rm -rf "$WORK"
  mkdir -p "$WORK/base" "$WORK/pin" "$WORK/live"
  local bad=0 rel live pin base
  echo "BASE=$BASE"
  echo "ATT_BASE=$ATT_BASE"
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
    local pin_md git_want sha
    pin_md=$(md "$pin")
    git_want=$(expect_git_md "$rel")
    sha=$(base_sha "$rel")
    if [[ -n $git_want ]]; then
      if ! fetch_sha "$sha" "$rel" "$base"; then
        echo "FETCH_FAIL base $rel $sha"
        bad=1
        continue
      fi
      local base_md
      base_md=$(md "$base")
      if [[ $base_md != "$git_want" ]]; then
        echo "BASE_HASH_FAIL $rel base=$base_md expected=$git_want sha=$sha"
        bad=1
        continue
      fi
    fi
    if [[ ! -e $live ]]; then
      echo "MISSING $rel (will be added on go)"
      continue
    fi
    mkdir -p "$(dirname "$WORK/live/$rel")"
    cp -f "$live" "$WORK/live/$rel"
    local live_md
    live_md=$(md "$live")
    if [[ $live_md == "$pin_md" ]]; then
      echo "MATCH_PIN $rel $live_md"
    elif live_ok "$rel" "$live_md"; then
      echo "MATCH_BASE $rel $live_md"
    else
      echo "DRIFT $rel live=$live_md pin=$pin_md"
      if [[ -f $base ]]; then
        diff -u "$base" "$live" | sed -n '1,40p' || true
      fi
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

rollback_cmd() {
  local ts=$1
  [[ -n $ts ]] || { echo "Usage: bash $0 rollback <ts>"; exit 2; }
  restore_files "$ts"
  echo "ROLLBACK DONE"
  echo "ROLLBACK POINT=$ts"
  echo "$BK/pre-supervisor-shift-v3-$ts.sql.gz"
  echo "$BK/pre-supervisor-shift-v3-$ts-files.tgz"
}

go() {
  check || { echo "go refused: check did not pass. Nothing was changed."; exit 1; }
  local ts rel
  ts=$(date +%Y%m%d-%H%M%S)
  mkdir -p "$BK"
  chmod 700 "$BK" || true
  while IFS= read -r rel; do
    [[ -z $rel ]] && continue
    if [[ $rel == *.php ]] && ! php -l "$WORK/pin/$rel" >/dev/null 2>&1; then
      echo "php -l failed on temp $rel. Nothing was installed."
      exit 1
    fi
  done <<< "$FILES"
  mysqldump --single-transaction "$DB" | gzip > "$BK/pre-supervisor-shift-v3-$ts.sql.gz"
  : > "$BK/pre-supervisor-shift-v3-$ts-files.list"
  while IFS= read -r rel; do
    [[ -z $rel ]] && continue
    if [[ -e $APP/$rel ]]; then
      echo "$rel" >> "$BK/pre-supervisor-shift-v3-$ts-files.list"
    fi
  done <<< "$FILES"
  if [[ -s $BK/pre-supervisor-shift-v3-$ts-files.list ]]; then
    tar -czpf "$BK/pre-supervisor-shift-v3-$ts-files.tgz" -C "$APP" -T "$BK/pre-supervisor-shift-v3-$ts-files.list"
  else
    tar -czpf "$BK/pre-supervisor-shift-v3-$ts-files.tgz" --files-from=/dev/null
  fi
  echo "ROLLBACK POINT=$ts"
  while IFS= read -r rel; do
    [[ -z $rel ]] && continue
    mkdir -p "$APP/$(dirname "$rel")"
    local spec
    spec=$(neighbour_spec "$APP/$rel")
    \cp -f "$WORK/pin/$rel" "$APP/$rel"
    apply_spec "$APP/$rel" "$spec"
    if [[ $rel == *.php ]] && ! php -l "$APP/$rel"; then
      echo "php -l failed on $rel"
      restore_files "$ts"
      echo "ROLLBACK POINT=$ts"
      exit 1
    fi
  done <<< "$FILES"
  echo "DEPLOY OK"
  echo "ROLLBACK POINT=$ts"
  echo "$BK/pre-supervisor-shift-v3-$ts.sql.gz"
  echo "$BK/pre-supervisor-shift-v3-$ts-files.tgz"
  echo "rollback: bash /root/deploy_supervisor_shift_edit_v3.sh rollback $ts"
}

diffonly() {
  mkdir -p "$DIFFDIR"
  local bad=0 rel live base sha git_want out lines live_md base_md
  while IFS= read -r rel; do
    [[ -z $rel ]] && continue
    out=$DIFFDIR/$rel.diff
    mkdir -p "$(dirname "$out")"
    live=$APP/$rel
    if [[ ! -e $live ]]; then
      printf 'MISSING %s\n' "$rel" > "$out"
      lines=$(wc -l < "$out" | tr -d ' ')
      echo "$rel $lines"
      bad=1
      continue
    fi
    git_want=$(expect_git_md "$rel")
    sha=$(base_sha "$rel")
    live_md=$(md "$live")
    if [[ -z $git_want ]]; then
      printf 'NO_GIT_BASE %s live=%s\n' "$rel" "$live_md" > "$out"
      lines=$(wc -l < "$out" | tr -d ' ')
      echo "$rel $lines"
      continue
    fi
    base=$WORK/diffbase/$rel
    if ! fetch_sha "$sha" "$rel" "$base"; then
      echo "FETCH_FAIL base $rel $sha"
      bad=1
      continue
    fi
    base_md=$(md "$base")
    if [[ $base_md != "$git_want" ]]; then
      echo "BASE_HASH_FAIL $rel base=$base_md expected=$git_want sha=$sha"
      bad=1
      continue
    fi
    diff -u "$base" "$live" > "$out" || true
    lines=$(wc -l < "$out" | tr -d ' ')
    echo "$rel $lines"
  done <<< "$FILES"
  if [[ $bad -eq 0 ]]; then
    return 0
  fi
  return 1
}

dry() {
  echo "Read-only. No file or database is changed."
  echo "The Access Denied line on edit_shift.php was imported in 12d4f5bd on 2026-11-20."
  echo "Nov 23-27 deploys did not install edit_shift.php, manual_attendance.php, or staff_audit.php."
  echo "Files this script would replace:"
  while IFS= read -r rel; do
    [[ -z $rel ]] && continue
    if [[ -e $APP/$rel ]]; then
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
  diffonly) diffonly ;;
  *)
    echo "Usage: bash $0 check|go|rollback <ts>|dry|diffonly"
    exit 2
    ;;
esac
