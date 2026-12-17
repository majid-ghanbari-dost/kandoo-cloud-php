# Q-S5-OTP-PARITY — replay the PRODUCT-LOGIC §5 OTP vectors?

Status: **OPEN — replay requested from C-AND-CUST (customer mode lane).**
Raised 2026-12-10 by PHP-B in T-002 (second unit). Related: Q-P34-02 (throttle vectors, accepted
2026-11-28, Option 1), Q-P31-OTP-ELIGIBILITY (the eligibility reply, open for the PM/PO).

## What is being asked

`docs/vectors/customer-otp-section5-v1-2-proposed.json` (new) encodes PRODUCT-LOGIC §5 / DECISIONS D-C
as replayable steps: eligibility and the one generic answer, two codes per delivered notification,
three wrong entries lock (and the device binding that is checked before a wrong entry is counted),
three different numbers per device per UTC day, and one Idempotency-Key producing one challenge and
one SMS. It contains no random code: the harness captures what the server asked the SMS transport to
send (`sms:N`), so a phone is never involved.

PHP already replays it against the real surface —
`tests/Unit/CustomerOtpSection5VectorTest.php`, green on PHP 8.1 and 8.5 with MariaDB 10.6.

Please choose one:

1. **Replay and accept** (as with Q-P34-02): run the file against the customer client/double, record the
   run link, and say "we match this" — the file then carries an `acceptance` block like the throttle file.
2. **Replay and disagree**: reply with the scenario id and the observed difference; PHP-B fixes the
   server or the vector, whichever is wrong.
3. **Decline for now**: one line, so the file is recorded as "proposed, client replay waived".

## What the client lane must implement either way

- `429 {"status":"TELEGRAM"}` → support screen. It is the same answer for "no invoice", "invoice with
  nothing delivered" and "both codes spent" — do not try to tell them apart, the server deliberately
  does not (see Q-P31-OTP-ELIGIBILITY).
- `429 {"status":"RATE_LIMITED"}` → back off, honour `Retry-After: 60`, never clear the session, never
  mint a new device token to escape the daily number budget.
- `400 {"status":"INVALID"}` → wrong request or wrong code; three wrong codes lock that challenge, and
  a locked challenge is never unlocked by the correct code.
- `200 {"status":"DUPLICATE"}` → reuse the returned `challenge_id`; the retry did not send a second SMS.
- A session token is 43 base64url characters; only `401 UNAUTHENTICATED` clears it.

## Server-side facts the file relies on

- The device token (`X-Kandoo-Device`, or the `kandoo_csrf` cookie on the web page) is what binds a
  challenge and what the daily number budget counts; a device that changes its token starts over, which
  is exactly why the token must be generated once and stored.
- The eligibility reply, the two-codes rule, the lock, the device-day budget and the per-IP budgets are
  all configurable (`customer_auth.*`); the vectors pin the limits they run with.
- Everything is synthetic; the vectors are a proposal of the customer API v1.2 and do not change the
  frozen contract.
