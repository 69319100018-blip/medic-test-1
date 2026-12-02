#!/usr/bin/env bash
set -Eeuo pipefail

NETWORK="medic-ci-net"
DB_CONTAINER="medic-ci-db"
APP_CONTAINER="medic-ci-app"
DB_PASSWORD="ci-only-password"
BASE_URL="http://127.0.0.1:8080"
TMP_BODY="$(mktemp)"

cleanup() {
  docker rm -f "$APP_CONTAINER" "$DB_CONTAINER" >/dev/null 2>&1 || true
  docker network rm "$NETWORK" >/dev/null 2>&1 || true
  rm -f "$TMP_BODY"
}
trap cleanup EXIT

fail() {
  echo "PHP integration test failed: $*" >&2
  if docker ps -a --format '{{.Names}}' | grep -qx "$APP_CONTAINER"; then
    docker logs "$APP_CONTAINER" >&2 || true
  fi
  if docker ps -a --format '{{.Names}}' | grep -qx "$DB_CONTAINER"; then
    docker logs "$DB_CONTAINER" >&2 || true
  fi
  exit 1
}

request() {
  local expected="$1"
  local method="$2"
  local path="$3"
  local token="${4:--}"
  local payload="${5:-}"
  local status
  local -a args

  args=(--silent --show-error --output "$TMP_BODY" --write-out '%{http_code}' --request "$method")
  if [[ "$token" != "-" ]]; then
    args+=(--header "Authorization: Bearer $token")
  fi
  if [[ -n "$payload" ]]; then
    args+=(--header 'Content-Type: application/json' --data-binary "$payload")
  fi

  status="$(curl "${args[@]}" "$BASE_URL$path")" || fail "curl $method $path"
  local response
  response="$(cat "$TMP_BODY")"
  if [[ "$status" != "$expected" ]]; then
    echo "Expected HTTP $expected, received $status for $method $path" >&2
    echo "$response" >&2
    fail "unexpected HTTP status"
  fi
  printf '%s' "$response"
}

echo "Starting disposable PostgreSQL..."
docker network create "$NETWORK" >/dev/null
docker run --detach --name "$DB_CONTAINER" --network "$NETWORK" \
  --env POSTGRES_PASSWORD="$DB_PASSWORD" \
  --env POSTGRES_DB=medic_test \
  postgres:17-alpine >/dev/null

ready=0
for attempt in $(seq 1 30); do
  if docker exec "$DB_CONTAINER" pg_isready -U postgres -d medic_test >/dev/null 2>&1; then
    ready=1
    break
  fi
  sleep 2
done
[[ "$ready" -eq 1 ]] || fail "PostgreSQL did not become ready"

echo "Applying the unchanged project schema to the disposable database..."
docker exec -i "$DB_CONTAINER" psql -U postgres -d medic_test -v ON_ERROR_STOP=1 < schema.sql >/dev/null

echo "Starting PHP / FrankenPHP application..."
docker run --detach --name "$APP_CONTAINER" --network "$NETWORK" \
  --publish 127.0.0.1:8080:80 \
  --env PORT=80 \
  --env DATABASE_URL="postgresql://postgres:${DB_PASSWORD}@${DB_CONTAINER}:5432/medic_test?sslmode=disable" \
  --env JWT_SECRET=ci-only-jwt-secret-change-me-before-deploy \
  medic-shift-log-ci >/dev/null

ready=0
for attempt in $(seq 1 30); do
  status="$(curl --silent --output "$TMP_BODY" --write-out '%{http_code}' "$BASE_URL/api/health" || true)"
  if [[ "$status" == "200" ]]; then
    ready=1
    break
  fi
  sleep 2
done
[[ "$ready" -eq 1 ]] || fail "PHP API health check did not return HTTP 200"
grep -q '"ok":true' "$TMP_BODY" || fail "API health response was malformed"

echo "Checking registration, login, and database-backed permissions..."
request 200 POST /api/register - '{"username":"ci-test-user","displayName":"CI Test User","password":"ci-pass-123"}' >/dev/null
request 200 POST /api/register - '{"username":"ci-test-admin","displayName":"CI Test Admin","password":"ci-pass-456"}' >/dev/null

USER_LOGIN="$(request 200 POST /api/login - '{"username":"ci-test-user","password":"ci-pass-123"}')"
ADMIN_LOGIN="$(request 200 POST /api/login - '{"username":"ci-test-admin","password":"ci-pass-456"}')"
USER_TOKEN="$(printf '%s' "$USER_LOGIN" | jq -r '.token')"
ADMIN_TOKEN="$(printf '%s' "$ADMIN_LOGIN" | jq -r '.token')"
[[ -n "$USER_TOKEN" && "$USER_TOKEN" != "null" ]] || fail "user JWT was not returned"
[[ -n "$ADMIN_TOKEN" && "$ADMIN_TOKEN" != "null" ]] || fail "admin JWT was not returned"

ME="$(request 200 GET /api/me "$USER_TOKEN")"
printf '%s' "$ME" | jq -e '.username == "ci-test-user" and .profile.role == "นักเรียนแพทย์" and .profile.isAdmin == false' >/dev/null \
  || fail "profile did not match the live database user"

request 200 GET /api/fund "$USER_TOKEN" >/dev/null
request 200 POST /api/shift-checkin "$USER_TOKEN" '{}' >/dev/null

echo "Verifying a normal user cannot forge a forced check-out..."
request 403 POST /api/shift-checkout "$USER_TOKEN" '{"isForced":true,"username":"ci-test-user"}' >/dev/null
request 200 POST /api/shift-checkout "$USER_TOKEN" '{"isForced":false}' >/dev/null

echo "Promoting the test admin directly in PostgreSQL and verifying the existing JWT..."
docker exec "$DB_CONTAINER" psql -U postgres -d medic_test -v ON_ERROR_STOP=1 \
  -c "UPDATE users SET is_admin = true, can_view_monitoring = true WHERE username = 'ci-test-admin'" >/dev/null
request 200 GET /api/security-bans "$ADMIN_TOKEN" >/dev/null

echo "Verifying self-demotion protection and authenticated admin actions..."
request 400 POST /api/user-role "$ADMIN_TOKEN" '{"username":"ci-test-admin","isAdmin":0}' >/dev/null
request 200 POST /api/shift-checkin "$USER_TOKEN" '{}' >/dev/null
FORCED_OUT="$(request 200 POST /api/shift-checkout "$ADMIN_TOKEN" '{"isForced":true,"username":"ci-test-user"}')"
printf '%s' "$FORCED_OUT" | jq -e '.isForced == true' >/dev/null || fail "admin forced checkout was not recorded"

echo "Verifying admin demotion takes effect immediately for an existing JWT..."
docker exec "$DB_CONTAINER" psql -U postgres -d medic_test -v ON_ERROR_STOP=1 \
  -c "UPDATE users SET is_admin = false, can_view_monitoring = false WHERE username = 'ci-test-admin'" >/dev/null
request 403 GET /api/security-bans "$ADMIN_TOKEN" >/dev/null

echo "Testing central fund, stock, inventory history, vehicle and doctor APIs..."
request 200 POST /api/fund-tx "$USER_TOKEN" '{"type":"deposit","amount":25,"note":"CI transaction"}' >/dev/null
STOCK="$(request 200 POST /api/stock "$USER_TOKEN" '{"name":"CI item","quantity":3,"minQuantity":1,"source":"CI"}')"
STOCK_ID="$(printf '%s' "$STOCK" | jq -r '.id')"
[[ -n "$STOCK_ID" && "$STOCK_ID" != "null" ]] || fail "stock insert did not return an id"
ADJUSTED="$(request 200 PATCH /api/stock-item "$USER_TOKEN" "{\"id\":$STOCK_ID,\"delta\":-1,\"requester\":\"CI\"}")"
printf '%s' "$ADJUSTED" | jq -e '.quantity == 2' >/dev/null || fail "stock quantity did not update"

# Re-enable the test admin only within this throwaway database for monitor-only routes.
docker exec "$DB_CONTAINER" psql -U postgres -d medic_test -v ON_ERROR_STOP=1 \
  -c "UPDATE users SET is_admin = true, can_view_monitoring = true WHERE username = 'ci-test-admin'" >/dev/null
request 200 GET /api/stock-withdrawals "$ADMIN_TOKEN" >/dev/null
request 200 POST /api/doctors "$ADMIN_TOKEN" '{"name":"CI Doctor","role":"Test","note":"CI"}' >/dev/null
request 200 POST /api/vehicles "$USER_TOKEN" '{"plate":"CI-TEST","model":"Test Vehicle","note":"CI"}' >/dev/null
request 200 GET /api/vehicles "$USER_TOKEN" >/dev/null
request 200 POST /api/device-report "$USER_TOKEN" '{"fingerprint":"ci-test-fingerprint","userAgent":"GitHub Actions","screen":"1x1","platform":"CI","language":"en"}' >/dev/null
request 200 GET /api/security-sessions "$ADMIN_TOKEN" >/dev/null

echo "All PHP/PostgreSQL API integration checks passed."
