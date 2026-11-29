#!/bin/bash
# Missing .php files are answered by PHP-FPM with plain "File not found."
# before Apache ever runs ErrorDocument. This appends a rewrite so a
# request for a missing file, including .php, is served by /404.php.
# 404.php sends status 404. Existing rules stay above the new block.
# Real files, directories, and /api/ are not rewritten.
#
# Live .htaccess is the 839-byte file plus the history v2 append
# (a blank line, the comment, and "ErrorDocument 404 /404.php").
# That original content is not in git, so check prints the live md5
# and stops unless the ErrorDocument line appears exactly once.
#   404.php base  40cdd18d84ced1732104ad38877f0f9e
#   404.php pin   0764494bc7a9aa279748b153fab1ff5b
#
#   bash deploy_styled_404_v1.sh check|dry|go|rollback <ts>
# go backs up under /root/payroll-daily/pre-styled-404-<ts>, then
# smoke-tests a missing .php and an existing page. A failed smoke
# rolls the files back.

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
WORK=${STYLED404_WORK:-/root/styled-404-work}
RAW=${STYLED404_RAW:-https://raw.githubusercontent.com/fpilot62/renocon.ca}
PIN=${STYLED404_PIN:-cfacbf5f45227995491066629f153043c73c0c7d}
BASE=${STYLED404_BASE:-03cc2d204e767aeb7544234bc9d1bd36304400e2}
URL=${PAYROLL_URL:-https://payroll.ecommi.com}
HT='.htaccess'
PAGE='404.php'
MARKER='# BEGIN styled-404-rewrite v1'
EDLINE='ErrorDocument 404 /404.php'
PAGE_BASE='40cdd18d84ced1732104ad38877f0f9e'

if [[ ${STYLED404_ALLOW_NONROOT:-0} != 1 && ${EUID:-1} -ne 0 ]]; then
  echo "Run as root."
  exit 1
fi

md() { md5sum "$1" | cut -c1-32; }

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

count_fixed() {
  grep -F -c "$1" "$2" || true
}

run_dir() { printf '%s\n' "$BK/pre-styled-404-$1"; }

write_flags() {
  local dir=$1
  cat > "$dir/created.txt" <<EOF
htaccess_appended=${htaccess_appended:-0}
updated_404=${updated_404:-0}
EOF
}

read_flags() {
  htaccess_appended=0
  updated_404=0
  # shellcheck disable=SC1090
  source "$1/created.txt"
}

append_rewrite() {
  cat >> "$APP/$HT" <<'EOF'

# BEGIN styled-404-rewrite v1
<IfModule mod_rewrite.c>
RewriteEngine On
# Missing files, including .php, are served here before PHP-FPM can
# answer with plain text. Rules already in this file run first.
# Real files, directories, and /api/ are not rewritten.
RewriteCond %{ENV:REDIRECT_STATUS} ^$
RewriteCond %{REQUEST_URI} !^/api(/|$)
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^ /404.php [L]
</IfModule>
# END styled-404-rewrite v1
EOF
}

check() {
  [[ -n $PIN && $PIN != "$BASE" ]] || { echo "PIN is not set."; return 1; }
  rm -rf "$WORK"
  mkdir -p "$WORK/pin" "$WORK/base"
  local bad=0 ht=$APP/$HT page=$APP/$PAGE
  echo "BASE=$BASE"
  echo "PIN=$PIN"
  echo "APP=$APP"
  echo "URL=$URL"
  if [[ ! -f $ht ]]; then
    echo "MISSING .htaccess"
    return 1
  fi
  local ht_md ht_bytes ed_count mark_count
  ht_md=$(md "$ht")
  ht_bytes=$(wc -c < "$ht" | tr -d ' ')
  ed_count=$(count_fixed "$EDLINE" "$ht")
  mark_count=$(count_fixed "$MARKER" "$ht")
  echo "LIVE .htaccess $ht_md $ht_bytes bytes"
  echo "ErrorDocument count=$ed_count"
  if [[ $ed_count != 1 ]]; then
    echo "DRIFT .htaccess ErrorDocument 404 /404.php count=$ed_count"
    bad=1
  elif [[ $mark_count == 0 ]]; then
    echo "MATCH_BASE .htaccess $ht_md"
  elif [[ $mark_count == 1 ]]; then
    echo "MATCH_PIN .htaccess $ht_md"
  else
    echo "DRIFT .htaccess rewrite marker count=$mark_count"
    bad=1
  fi

  local pin=$WORK/pin/$PAGE base=$WORK/base/$PAGE
  if ! fetch_sha "$PIN" "$PAGE" "$pin"; then
    echo "FETCH_FAIL pin $PAGE $PIN"
    bad=1
  elif ! php -l "$pin" >/dev/null 2>&1; then
    echo "PHP_L_FAIL pin $PAGE"
    bad=1
  elif ! grep -q 'http_response_code(404)' "$pin"; then
    echo "PIN $PAGE does not send status 404"
    bad=1
  else
    if ! fetch_sha "$BASE" "$PAGE" "$base"; then
      echo "FETCH_FAIL base $PAGE $BASE"
      bad=1
    else
      local base_md
      base_md=$(md "$base")
      if [[ $base_md != "$PAGE_BASE" ]]; then
        echo "BASE_HASH_FAIL $PAGE base=$base_md expected=$PAGE_BASE"
        bad=1
      fi
    fi
    if [[ ! -f $page ]]; then
      echo "MISSING $PAGE"
      bad=1
    else
      local live_md pin_md
      live_md=$(md "$page")
      pin_md=$(md "$pin")
      echo "LIVE $PAGE $live_md"
      if [[ $live_md == "$pin_md" ]]; then
        echo "MATCH_PIN $PAGE $live_md"
      elif [[ $live_md == "$PAGE_BASE" ]]; then
        echo "MATCH_BASE $PAGE $live_md"
      else
        echo "DRIFT $PAGE live=$live_md pin=$pin_md"
        bad=1
      fi
    fi
  fi
  if [[ $bad -eq 0 ]]; then
    echo "CHECK OK"
    return 0
  fi
  echo "CHECK FAILED"
  return 1
}

http_code() {
  curl -sS -o "$2" -w '%{http_code}' --max-time 30 --connect-timeout 10 "$1" || true
}

restore_files() {
  local ts=$1
  local dir
  dir=$(run_dir "$ts")
  [[ -f $dir/files.tgz ]] || { echo "Missing $dir/files.tgz"; return 1; }
  tar -xzpf "$dir/files.tgz" -C "$APP"
  read_flags "$dir"
  if [[ ${updated_404:-0} == 1 ]] && ! grep -qx "$PAGE" "$dir/files.list"; then
    rm -f "$APP/$PAGE"
  fi
}

rollback_cmd() {
  local ts=$1
  [[ -n $ts ]] || { echo "Usage: bash $0 rollback <ts>"; exit 2; }
  restore_files "$ts"
  echo "ROLLBACK DONE"
  echo "ROLLBACK POINT=$ts"
  echo "$(run_dir "$ts")/files.tgz"
}

smoke() {
  local ts=$1
  local body code page_path page_before page_after api_body api_code
  body=$(mktemp)
  api_body=$(mktemp)
  page_path=$APP/.styled404-smoke-page
  page_before=$(http_code "$URL/login.php" "$body")
  if [[ $page_before != 200 && $page_before != 301 && $page_before != 302 ]]; then
    page_before=$(http_code "$URL/index.php" "$body")
    page_path=index.php
  else
    page_path=login.php
  fi
  echo "SMOKE before $page_path $page_before"
  code=$(http_code "$URL/nonexistent-xyz-$ts.php" "$body")
  echo "SMOKE missing php $code"
  if [[ $code != 404 ]] || ! grep -q '<strong>File not found.</strong>' "$body"; then
    echo "SMOKE FAIL missing php status=$code"
    rm -f "$body" "$api_body"
    return 1
  fi
  if grep -qx 'File not found.' "$body"; then
    echo "SMOKE FAIL missing php is still the plain PHP-FPM message"
    rm -f "$body" "$api_body"
    return 1
  fi
  code=$(http_code "$URL/nonexistent-xyz-$ts.txt" "$body")
  echo "SMOKE missing txt $code"
  if [[ $code != 404 ]] || ! grep -q '<strong>File not found.</strong>' "$body"; then
    echo "SMOKE FAIL missing txt status=$code"
    rm -f "$body" "$api_body"
    return 1
  fi
  api_code=$(http_code "$URL/api/nonexistent-xyz-$ts.php" "$api_body")
  echo "SMOKE api $api_code"
  if grep -q '<strong>File not found.</strong>' "$api_body"; then
    echo "SMOKE FAIL api path was sent to the styled 404"
    rm -f "$body" "$api_body"
    return 1
  fi
  page_after=$(http_code "$URL/$page_path" "$body")
  echo "SMOKE after $page_path $page_after"
  if [[ $page_after != "$page_before" || ( $page_after != 200 && $page_after != 301 && $page_after != 302 ) ]]; then
    echo "SMOKE FAIL $page_path changed from $page_before to $page_after"
    rm -f "$body" "$api_body"
    return 1
  fi
  rm -f "$body" "$api_body"
  echo "SMOKE OK"
  return 0
}

go() {
  check || { echo "go refused: check did not pass. Nothing was changed."; exit 1; }
  if ! php -l "$WORK/pin/$PAGE" >/dev/null 2>&1; then
    echo "php -l failed on temp $PAGE. Nothing was installed."
    exit 1
  fi
  local ts dir
  ts=$(date +%Y%m%d-%H%M%S)
  dir=$(run_dir "$ts")
  mkdir -p "$dir"
  chmod 700 "$BK" || true
  htaccess_appended=0
  updated_404=0
  : > "$dir/files.list"
  echo "$HT" >> "$dir/files.list"
  if [[ -f $APP/$PAGE ]]; then
    echo "$PAGE" >> "$dir/files.list"
  else
    updated_404=1
  fi
  tar -czpf "$dir/files.tgz" -C "$APP" -T "$dir/files.list"
  write_flags "$dir"
  echo "ROLLBACK POINT=$ts"

  if [[ ! -f $APP/$PAGE ]] || [[ $(md "$APP/$PAGE") != $(md "$WORK/pin/$PAGE") ]]; then
    cp -f "$WORK/pin/$PAGE" "$APP/$PAGE"
    updated_404=1
    write_flags "$dir"
    if ! php -l "$APP/$PAGE"; then
      echo "php -l failed on $PAGE"
      restore_files "$ts"
      echo "ROLLBACK POINT=$ts"
      exit 1
    fi
  fi
  if [[ $(count_fixed "$MARKER" "$APP/$HT") == 0 ]]; then
    append_rewrite
    htaccess_appended=1
    write_flags "$dir"
  fi
  if ! smoke "$ts"; then
    echo "SMOKE FAILED. Rolling back."
    restore_files "$ts"
    echo "ROLLBACK POINT=$ts"
    exit 1
  fi
  echo "DEPLOY OK"
  echo "ROLLBACK POINT=$ts"
  echo "$dir/files.tgz"
  echo "rollback: bash /root/deploy_styled_404_v1.sh rollback $ts"
}

dry() {
  echo "Read-only. No file is changed."
  if [[ -f $APP/$HT ]]; then
    echo "  .htaccess $(md "$APP/$HT") $(wc -c < "$APP/$HT" | tr -d ' ') bytes"
    echo "  ErrorDocument count=$(count_fixed "$EDLINE" "$APP/$HT")"
    echo "  rewrite marker count=$(count_fixed "$MARKER" "$APP/$HT")"
  else
    echo "  .htaccess MISSING"
  fi
  if [[ -f $APP/$PAGE ]]; then
    echo "  $PAGE $(md "$APP/$PAGE")"
  else
    echo "  $PAGE MISSING"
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
