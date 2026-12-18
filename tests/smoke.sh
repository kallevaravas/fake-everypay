#!/usr/bin/env bash
# Runs the Docker image and takes one payment through it end to end: create it over the API, open the payment page,
# press Pay, check the state over the API and that the callback reached a listener. Used by CI.
#
#   tests/smoke.sh fake-everypay:ci
set -euo pipefail

image="${1:?usage: tests/smoke.sh <image>}"
network="fake-everypay-smoke-$$"
fake="fake-everypay-smoke-$$"
shop="fake-everypay-shop-$$"
port="${SMOKE_PORT:-18080}"
user="fake-everypay-01"
secret="fake-everypay-api-secret-1234567"

cleanup() {
  docker rm -f "$fake" "$shop" >/dev/null 2>&1 || true
  docker network rm "$network" >/dev/null 2>&1 || true
}
trap cleanup EXIT

fail() {
  echo "smoke: $*" >&2
  docker logs "$fake" >&2 || true
  exit 1
}

docker network create "$network" >/dev/null
# The "shop": answers the callback and logs the request it got
docker run -d --name "$shop" --network "$network" php:8.5-cli \
  sh -c 'mkdir -p /srv && cd /srv && echo "<?php error_log(\"callback \" . \$_SERVER[\"REQUEST_URI\"]); echo \"ok\";" > index.php && php -S 0.0.0.0:8000 index.php' >/dev/null
docker run -d --name "$fake" --network "$network" -p "127.0.0.1:${port}:80" \
  -e FAKE_EVERYPAY_CALLBACK_URL="http://${shop}:8000/everypay/callback" \
  -e FAKE_EVERYPAY_PUBLIC_URL="http://localhost:${port}" \
  "$image" >/dev/null

for _ in $(seq 1 30); do
  curl -fsS "http://localhost:${port}/_fake/health" >/dev/null 2>&1 && break
  sleep 1
done
curl -fsS "http://localhost:${port}/_fake/health" | grep -q '"ok":true' || fail "the health check did not answer"

timestamp="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
created="$(curl -fsS -u "${user}:${secret}" -H 'Content-Type: application/json' \
  -d "{\"api_username\":\"${user}\",\"account_name\":\"EUR3D1\",\"amount\":12.5,\"order_reference\":\"smoke-$$\",\"nonce\":\"smoke-$$-${RANDOM}\",\"timestamp\":\"${timestamp}\",\"customer_url\":\"https://shop.example.com/return\"}" \
  "http://localhost:${port}/api/v4/payments/oneoff")" || fail "creating the payment failed"
# The first payment_link is the payment's own; each method in payment_methods has one too
reference="$(printf '%s' "$created" | grep -o '"payment_reference":"[a-f0-9]*"' | head -n 1 | cut -d '"' -f 4)"
link="$(printf '%s' "$created" | grep -o '"payment_link":"[^"]*"' | head -n 1 | cut -d '"' -f 4)"
[ -n "$reference" ] && [ -n "$link" ] || fail "no payment_reference or payment_link in: $created"

curl -fsS "${link}?method_source=card" | grep -q 'data-outcome="pay"' || fail "the card page has no Pay button"
location="$(curl -sS -o /dev/null -w '%{redirect_url}' -d 'method_source=card&outcome=pay' "$link")"
case "$location" in
  "https://shop.example.com/return?payment_reference=${reference}&order_reference=smoke-$$") ;;
  *) fail "unexpected return address: $location" ;;
esac

curl -fsS -u "${user}:${secret}" "http://localhost:${port}/api/v4/payments/${reference}?api_username=${user}" | grep -q '"payment_state":"settled"' \
  || fail "the payment is not settled"
curl -fsS "http://localhost:${port}/_fake/callbacks?payment_reference=${reference}" | grep -q '"status":"sent"' \
  || fail "the callback was not delivered"
docker logs "$shop" 2>&1 | grep -q "callback /everypay/callback?payment_reference=${reference}" || fail "the shop did not get the callback"

echo "smoke: ok (payment ${reference:0:12} settled, callback delivered)"
