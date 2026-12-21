#!/usr/bin/env bash
# SEC-20 live smoke (DF-033): CSRF cannot be exercised inside PHPUnit
# (PreventRequestForgery short-circuits when runningUnitTests()), so
# this probes a running stack over HTTP instead.
#
# Usage: BASE_URL=http://127.0.0.1:8000 bash infrastructure/scripts/csrf-smoke.sh
# Expected: POST without _token -> 419; GET control -> 200.
set -u

BASE_URL="${BASE_URL:-http://127.0.0.1:8000}"

post_code=$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE_URL/login" \
  -H 'Content-Type: application/x-www-form-urlencoded' \
  -d 'email=smoke@example.test&password=whatever-password')
get_code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE_URL/login")

echo "POST /login (no CSRF token): $post_code (expected 419)"
echo "GET  /login (control):       $get_code (expected 200)"

if [ "$post_code" = "419" ] && [ "$get_code" = "200" ]; then
  echo "SEC-20 OK"
  exit 0
fi

echo "SEC-20 FAILED"
exit 1
