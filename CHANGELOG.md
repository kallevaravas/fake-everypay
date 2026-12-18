# Changelog

All notable changes to this project are written down here. Versions follow [Semantic Versioning](https://semver.org).

## [0.1.0] - 2026-12-18

The first release.

- EveryPay's payment API v4: one-off payments, the payment's state, refunds, captures and voids, processing accounts with their payment methods, and shops. The other endpoints answer 501.
- EveryPay's checks on requests: Basic auth and `api_username`, the timestamp's ±5 minute window, nonces, amounts, order references, `customer_url`, `locale`, `preferred_country`, `email` and `phone_number`, with EveryPay's error shape and codes.
- A payment page with a card, PayPal and the open banking banks of Estonia, Latvia and Lithuania. Its buttons pay, decline, cancel, or let a bank confirm or reject later.
- Callbacks as EveryPay sends them, before the customer returns (`sync`) or after (`async`), with retries.
- A test control API under `/_fake`: find payments, put one in any state, send a callback again, run the worker's round, reset.
- A dashboard with the latest payments and callbacks.
- A Docker image with the worker built in.

[0.1.0]: https://github.com/kallevaravas/fake-everypay/releases/tag/v0.1.0
