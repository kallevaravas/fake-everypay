<h1 align="center">fake-everypay</h1>

<p align="center">
  <b>EveryPay's payment API, on your own machine.</b><br>
  Build and test your checkout today, without waiting for demo keys.<br>
  One Docker command. No account. No money moves.
</p>

<p align="center">
  <a href="https://github.com/kallevaravas/fake-everypay/actions/workflows/ci.yml"><img src="https://github.com/kallevaravas/fake-everypay/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
  <a href="https://github.com/kallevaravas/fake-everypay/pkgs/container/fake-everypay"><img src="https://img.shields.io/badge/docker-ghcr.io%2Fkallevaravas%2Ffake--everypay-131a15?logo=docker&logoColor=white" alt="Docker image"></a>
  <img src="https://img.shields.io/badge/EveryPay%20API-v4-1b683e" alt="EveryPay API v4">
  <img src="https://img.shields.io/badge/PHP-8.3%20to%208.5-777bb4?logo=php&logoColor=white" alt="PHP 8.3 to 8.5">
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-MIT-faca4b" alt="MIT license"></a>
</p>

<p align="center">
  <img src="docs/images/payment-page.png" width="300" alt="The payment page: the amount, then a card and the banks of Estonia, Latvia and Lithuania">
  &nbsp;&nbsp;&nbsp;
  <img src="docs/images/bank-page.png" width="300" alt="A bank's page: pay, let the bank confirm or reject later, decline or cancel">
</p>

---

Your shop talks to fake-everypay exactly as it would talk to [EveryPay](https://every-pay.com): the same endpoints, the same fields, the same errors. The payment page lets you decide what happens to each payment, and the fake calls your callback URL the way EveryPay does. Point your shop at it, run your checkout end to end, and switch to the real thing when your keys arrive.

## What you can test

- **Every outcome.** Paid, declined, cancelled, and the slow ones: a bank that confirms ten seconds later, or rejects later.
- **Callbacks the way EveryPay sends them.** An unsigned GET, before or after the customer is back, tried again when your shop answers 5xx.
- **The mistakes EveryPay refuses.** A wrong secret, a stale timestamp, a reused nonce, three decimals, an order reference that was already paid, `localhost` as the return address. You meet them on your laptop, not on launch day.
- **The awkward cases.** A payment that settles after your shop gave up on it, the same callback twice, a chargeback, refunds in parts, captures and voids.
- **End-to-end tests.** Stable `data-*` hooks for Playwright and Cypress, a `/_fake` control API, and a dashboard of every payment and callback.

## Quick start

```bash
docker run --rm -p 8080:80 ghcr.io/kallevaravas/fake-everypay
```

Point your shop at it:

| Setting | Value |
|---|---|
| API base URL | `http://localhost:8080/api` |
| API username | `fake-everypay-01` |
| API secret | `fake-everypay-api-secret-1234567` |
| Processing account | `EUR3D1` |

Create a payment and open its `payment_link` in a browser:

```bash
curl -u fake-everypay-01:fake-everypay-api-secret-1234567 \
  -H 'Content-Type: application/json' \
  -d '{
    "api_username": "fake-everypay-01",
    "account_name": "EUR3D1",
    "amount": 12.50,
    "order_reference": "order-1",
    "nonce": "'"$RANDOM$RANDOM"'",
    "timestamp": "'"$(date -u +%Y-%m-%dT%H:%M:%SZ)"'",
    "customer_url": "https://shop.example.com/return"
  }' \
  http://localhost:8080/api/v4/payments/oneoff
```

Beside your shop in Docker Compose:

```yaml
services:
  everypay:
    image: ghcr.io/kallevaravas/fake-everypay
    ports:
      - "8080:80"
    environment:
      # Your shop's callback route, as this container reaches it
      FAKE_EVERYPAY_CALLBACK_URL: http://shop/everypay/callback
      # The fake as the customer's browser reaches it
      FAKE_EVERYPAY_PUBLIC_URL: http://localhost:8080
```

## How a payment goes

```mermaid
sequenceDiagram
    autonumber
    participant Shop
    participant Browser as Customer's browser
    participant Fake as fake-everypay
    Shop->>Fake: POST /api/v4/payments/oneoff
    Fake-->>Shop: payment_reference, payment_link
    Shop->>Browser: redirect to payment_link
    Browser->>Fake: picks a bank, presses Pay
    Fake->>Shop: GET your callback URL (status_updated)
    Fake-->>Browser: redirect to customer_url
    Shop->>Fake: GET /api/v4/payments/{payment_reference}
    Fake-->>Shop: payment_state: settled
```

Neither the callback nor the return proves anything: your shop asks the API for the state, as it must with EveryPay too. Send the customer to `payment_link` for the method choice, or to a method's own link from `payment_methods` to go straight to that bank or the card.

| Button | Methods | The payment becomes | Callback event | `processing_error` |
|---|---|---|---|---|
| **Pay** | all | `settled` (`authorised` for a card with pre-authorisation) | `status_updated` | |
| **Pay, the bank confirms later** | banks | `sent_for_processing`, then `settled` | `status_updated` at each step | |
| **Pay, the bank rejects later** | banks | `sent_for_processing`, then `failed` | `status_updated` at each step | 3501 |
| **Decline** | all | `failed` | `status_updated` | card 3001, bank 3501, PayPal 4999 |
| **Cancel** | all, and the method choice | `abandoned` | `abandoned` | 6000 |

Opening a bank's page puts the payment in `waiting_for_sca`, the card's in `waiting_for_3ds_response`, as when the customer is at the bank or in 3-D Secure. A second click on a payment that is done changes nothing and sends no second callback.

The built-in methods: a card, PayPal, and the open banking banks of Estonia, Latvia and Lithuania (Swedbank, SEB, LHV, Coop Pank, Luminor, Citadele, Artea, URBO, Revolut). Their badges are plain grey with the name, because the real logos belong to their owners.

## Use it in your tests

The pages carry hooks that do not change: `[data-source="card"]` on each method, `[data-outcome="pay"]` (and `processing`, `processing_fail`, `decline`, `cancel`) on the buttons, `[data-state]` and `[data-return]` on the page of a payment that is done.

```ts
// Pay by card, the way a customer would
await page.click('[data-source="card"]');
await page.click('[data-outcome="pay"]');
await page.waitForURL(/\/return\?payment_reference=/);
```

```ts
// The bank settles after your shop already cancelled the order
const { payments } = await (await request.get(`${FAKE}/_fake/payments?order_reference=T-4150`)).json();
await request.post(`${FAKE}/_fake/payments/${payments[0].payment_reference}/state`, { data: { state: 'settled' } });
```

### The control API

`/_fake` belongs to fake-everypay alone; EveryPay has nothing like it.

| Endpoint | What it does |
|---|---|
| `GET /_fake/health` | `{"ok": true, "version": "..."}` |
| `GET /_fake/payments?order_reference=&state=&limit=` | Payments, newest first, as the API shows them, plus the request as sent, the callbacks and the refunds |
| `GET /_fake/payments/{payment_reference}` | One payment the same way |
| `POST /_fake/payments/{payment_reference}/state` | Any state: `{"state": "settled"}`, with optional `error_code`, `error_message`, `event_name` and `"callback": false` |
| `POST /_fake/payments/{payment_reference}/callback` | The callback again, now: `{"event_name": "status_updated"}` |
| `GET /_fake/callbacks?payment_reference=` | Callbacks with every try |
| `POST /_fake/tick` | The worker's round now: due bank answers, due callbacks |
| `POST /_fake/reset` | Forget every payment, nonce and callback |

## See what happened

Open http://localhost:8080 for the address to give your shop, every payment with its state, and every callback with the answer your shop gave.

<p align="center">
  <img src="docs/images/dashboard.png" width="860" alt="The dashboard: the API settings, then the payments with their states (initial, waiting_for_sca, settled, sent_for_processing, failed, refunded, abandoned)">
</p>

## Callbacks

Set `FAKE_EVERYPAY_CALLBACK_URL` to your shop's callback route; without it the fake sends none.

- **`sync`** (the default): the payment page calls your callback before it sends the customer back, so a test knows your shop heard of the payment by the time the browser returns.
- **`async`**: the worker calls it within a second, so the customer may be back first, as can happen with EveryPay.
- **Retries**: a callback without a 2xx answer is tried again after each of `FAKE_EVERYPAY_CALLBACK_RETRY_SECONDS` (EveryPay waits 1 s, 5 min, 1 h, 24 h, 48 h and 72 h), then marked failed.
- **Reaching your shop**: the container must reach the callback address. For a shop on your own machine use `host.docker.internal` (Docker Desktop, OrbStack), or put both in one Compose network.

<details>
<summary><b>The API</b>: endpoints and the checks the fake makes</summary>

<br>

Everything under `/api`, with Basic auth (API username and secret) and `api_username` in the body or the query, as EveryPay asks.

| Endpoint | What it does |
|---|---|
| `POST /v4/payments/oneoff` | Creates a payment; answers 201 with `payment_reference`, `payment_link` and `payment_methods` |
| `GET /v4/payments/{payment_reference}` | The state, `cc_details` or `ob_details`, `processing_error` |
| `POST /v4/payments/refund` | Refunds a settled payment in full or in part; `standing_amount` shows what is left |
| `POST /v4/payments/capture` | Captures an authorised card payment (pre-authorisation) |
| `POST /v4/payments/void` | Voids an authorised card payment |
| `GET /v4/processing_accounts` | The processing accounts |
| `GET /v4/processing_accounts/{account_name}` | One account with its payment methods |
| `GET /v4/shops`, `GET /v4/shops/{id}` | The one e-shop (id 1) |

The other endpoints (CIT, MIT, charge, agreements, tokens, mobile payments) answer 501.

The checks: the credentials, `api_username`, a `timestamp` within ±5 minutes, a `nonce` never sent before, an amount above zero with at most 2 decimals, the order reference's characters (`a-z A-Z 0-9 / - ? : ( ) . , ' +`) and length, a `customer_url` with a full domain name, `locale`, `preferred_country` (`EE`, `LV`, `LT`), `email` and `phone_number`. Once a payment of an order reference is paid, that reference cannot be paid again (EveryPay's default). Errors come in EveryPay's shape, `{"error": {"code": 4997, "message": "..."}}`, with EveryPay's codes where its documentation gives one.

</details>

<details>
<summary><b>Settings</b>: every environment variable</summary>

<br>

| Variable | Default | What it does |
|---|---|---|
| `FAKE_EVERYPAY_API_USERNAME` | `fake-everypay-01` | The API username |
| `FAKE_EVERYPAY_API_SECRET` | `fake-everypay-api-secret-1234567` | The API secret |
| `FAKE_EVERYPAY_ACCOUNTS` | `EUR3D1` | Processing accounts, comma separated; the currency is a name's first three letters |
| `FAKE_EVERYPAY_CALLBACK_URL` | (none) | Your shop's callback route |
| `FAKE_EVERYPAY_CALLBACK_MODE` | `sync` | `sync` or `async` |
| `FAKE_EVERYPAY_CALLBACK_RETRY_SECONDS` | `5,30,120` | Seconds before each new try; `none` for no retries |
| `FAKE_EVERYPAY_CALLBACK_TIMEOUT` | `10` | Seconds a callback may take |
| `FAKE_EVERYPAY_CALLBACK_VERIFY_TLS` | `1` | `0` accepts a shop's self-signed certificate |
| `FAKE_EVERYPAY_PUBLIC_URL` | (the address the shop called) | The fake as the browser reaches it, for `payment_link` and `logo_url`; set it when your shop calls the fake by an internal name |
| `FAKE_EVERYPAY_PROCESSING_SECONDS` | `10` | How long "the bank confirms later" takes |
| `FAKE_EVERYPAY_TIMESTAMP_WINDOW` | `300` | Seconds a request's timestamp may be off; `0` for no check |
| `FAKE_EVERYPAY_ORDER_REFERENCE_CHECK` | `paid` | `paid`: a paid order reference cannot be used again; `any`: no reference twice (error 2050); `off` |
| `FAKE_EVERYPAY_PRE_AUTHORISATION` | `0` | `1`: a card payment is `authorised` and waits for a capture |
| `FAKE_EVERYPAY_ALLOW_LOCAL_CUSTOMER_URL` | `0` | `1` accepts `localhost` and IP addresses as `customer_url` (EveryPay does not) |
| `FAKE_EVERYPAY_METHODS` | (all) | Method sources to offer: `card,swedbank_ob_ee,paypal` |
| `FAKE_EVERYPAY_METHODS_FILE` | (built-in list) | A JSON file with your own list: `[{"source": "nordea_ob_fi", "display_name": "Nordea", "country_code": "FI", "kind": "bank"}]`; `kind` is `card`, `bank` or `paypal` |
| `FAKE_EVERYPAY_DATABASE` | `/data/fake-everypay.sqlite` | The SQLite file; mount `/data` to keep payments over a restart |

</details>

<details>
<summary><b>Not like EveryPay</b>: what the fake leaves out</summary>

<br>

- No Apple Pay, Google Pay or Click to Pay: `applepay_available` and `googlepay_available` are `false`, and the Web SDK and mobile endpoints are missing.
- No saved cards, recurring payments or open banking agreements: `request_token: true` is refused with 4025, as for a shop without token payments.
- No real card form, 3-D Secure or bank login: one page with buttons stands for all of it. The card details are those of the Mastercard test number 5555 5555 5555 4444; the IBANs are zeros.
- One merchant and one e-shop, and no per-method amount limits (`amount` on the processing account is only checked).
- An `initial` payment never expires by itself; make it `abandoned` with `/_fake/.../state`.
- After a partial refund the state is `refunded`, with `standing_amount` showing what is left. EveryPay's own behaviour here is not documented.
- For a refund, capture or void that is not possible, and for an unknown payment, the error codes are the closest ones in EveryPay's list.

</details>

<details>
<summary><b>Without Docker</b></summary>

<br>

PHP 8.3 or newer with `pdo_sqlite`, `curl` and `mbstring`:

```bash
composer install
composer serve     # http://127.0.0.1:8080, PHP's built-in server with 4 workers
composer worker    # in a second terminal: bank answers that come later, callback retries
```

The built-in server needs more than one worker (`PHP_CLI_SERVER_WORKERS`, set by `composer serve`): your shop's callback handler calls the fake back while the payment page is still waiting for it.

</details>

## Development

```bash
composer test       # PHPUnit, the fake in the test's own process
composer analyse    # PHPStan

# One real payment through the Docker image, callback included
docker build -t fake-everypay:dev . && tests/smoke.sh fake-everypay:dev
```

CI runs all three on PHP 8.3, 8.4 and 8.5. A `v*` tag publishes the image to `ghcr.io/kallevaravas/fake-everypay` for amd64 and arm64 and makes the GitHub release.

Issues and pull requests are welcome, most of all where the fake answers differently from the real EveryPay.

## Good to know

fake-everypay is not made by or affiliated with EveryPay AS, Swedbank, SEB or LHV; it follows their public API documentation. Use it for development and tests only, and never expose it to the internet. Before you go live, run your shop once against EveryPay's real demo environment.

## License

MIT, see [LICENSE](LICENSE).
