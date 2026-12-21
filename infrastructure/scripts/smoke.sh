#!/usr/bin/env bash
# Post-deploy smoke (DF-034 chunk 1; implements docs/DEPLOYMENT.md §8 automated checks).
#
# Usage: BASE_URL=http://127.0.0.1:8000 bash infrastructure/scripts/smoke.sh
# Optional: METRICS_TOKEN=... to also verify the bearer-authenticated /metrics scrape.
# Exit 0 only if every check passes.
set -u

BASE_URL="${BASE_URL:-http://127.0.0.1:8000}"
fail=0

check() {
  local expect="$1" desc="$2" code
  shift 2
  code=$(curl -s -o /dev/null -w '%{http_code}' "$@")
  if [ "$code" = "$expect" ]; then
    echo "OK   $desc -> $code"
  else
    echo "FAIL $desc -> $code (expected $expect)"
    fail=1
  fi
}

check 200 "/up liveness"                 "$BASE_URL/up"
check 200 "/healthz readiness"           "$BASE_URL/healthz"
check 200 "login page renders"           "$BASE_URL/login"
check 401 "unsigned webhook rejected"    -X POST "$BASE_URL/webhooks/github" -H 'Content-Type: application/json' -d '{}'

# Metrics gate must fail closed without a bearer token (401 or 404).
code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE_URL/metrics")
if [ "$code" = "401" ] || [ "$code" = "404" ]; then
  echo "OK   /metrics unauthenticated blocked -> $code"
else
  echo "FAIL /metrics unauthenticated -> $code (expected 401 or 404)"
  fail=1
fi

if [ -n "${METRICS_TOKEN:-}" ]; then
  check 200 "/metrics with bearer token" -H "Authorization: Bearer $METRICS_TOKEN" "$BASE_URL/metrics"
fi

if [ "$fail" -eq 0 ]; then
  echo "SMOKE OK"
else
  echo "SMOKE FAILED"
fi
exit "$fail"
