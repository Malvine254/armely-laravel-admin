# Authentication security

Login defaults to five failed attempts per normalized email and 20 attempts per
IP per 15 minutes. A successful login clears only the account failure counter.
Password-reset requests default to three per normalized email and 20 per IP
per hour. Exceeding a limit returns HTTP 429 with `Retry-After`.

The cache store selected by `cache.limiter` (or the default cache store) must
support atomic locks and counters and be shared by all application instances.
Process-local stores such as `array` are suitable only for tests. The locks
expire after 60 seconds; behavior under slow or concurrent production requests
has not been validated. Verify trusted-proxy settings for the actual ingress;
do not trust client-supplied forwarding headers.

The main-site administrator login and both store login screens require Google
reCAPTCHA on every attempt. Each application needs its own configured
`CAPTURE_SITE_KEY` and `CAPTURE_SERVER_SIDE_KEY` (or the same pair if it is
authorized for both domains). Verification fails closed if configuration or
the provider is unavailable; `RECAPTCHA_BYPASS` does not bypass login checks.
Configure and test the keys before deploying, then rebuild and deploy the store
frontend assets. The store registration bypass retains its existing behavior.

The account lockout can still be triggered by an attacker who completes
challenges and knows an email address. There is no adaptive challenge or
administrative unlock interface yet.
Password-reset links, including administrator activation links using the same
token table, expire after 30 minutes by default.
