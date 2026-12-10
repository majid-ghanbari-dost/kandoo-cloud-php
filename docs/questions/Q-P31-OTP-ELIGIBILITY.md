# Q-P31-OTP-ELIGIBILITY — may the "cannot serve this number" answer change from 400 to the support outcome?

Status: **OPEN — decision needed from the PM/PO (and a client note for C-AND-CUST).**
Raised 2026-12-09 by PHP-B while executing T-001 (server side of the customer OTP path, PRODUCT-LOGIC §5).

## What changed and why

PRODUCT-LOGIC §5 first bullet: *"A number can request a code only if at least one invoice exists for
it; otherwise no SMS and a generic reply."* The server did not send an SMS, but it answered **two
different** things for two numbers the service cannot serve:

| number state | before | after |
|---|---|---|
| no invoice at all | `400 {"status":"INVALID"}` | `429 {"status":"TELEGRAM"}` |
| invoice, notification budget spent (or never delivered) | `429 {"status":"TELEGRAM"}` | unchanged |

The 400-vs-429 pair was an oracle: with nothing but a list of phone numbers and no SMS ever delivered,
anyone could ask which numbers are Kandoo customers — the exact thing "generic reply" exists to prevent.
Both states now answer the support outcome, which is what a customer whose two codes are spent sees
anyway (§5/D-C route them to Telegram support). Malformed input is still a 400 client error, and the
per-IP/per-device/OTP budgets are unchanged.

## The ask (choose one)

1. **Confirm.** §5 says "generic reply"; indistinguishability is the implementation of it. The client
   lane keeps treating `429 TELEGRAM` as "show the support screen" (it already must for the spent case).
2. **Revert to 400 for "no invoice"** and accept the oracle, or specify a different uniform answer
   (for example a single `400` with no support link for *both* states, which would remove the
   Telegram affordance the PO asked for).
3. **Something else** — name the answer body and status for each of the three cases: no invoice,
   invoice without a delivered notification, budget spent.

## What the client lane has to know either way

- `429 {"status":"TELEGRAM"}` and `429 {"status":"RATE_LIMITED"}` are both 429 and neither clears a
  session. `TELEGRAM` = "tell the user to contact support"; `RATE_LIMITED` = "retry after `Retry-After`".
- `400 {"status":"INVALID"}` still means the *request* was malformed (bad phone shape, bad body).
- The answer never contains the phone number, the invoice list, or whether the number exists.

## Evidence

- `src/Customer/CustomerAuth.php` (`issue()`, the eligibility branch).
- `tests/Unit/CustomerOtpSection5Test.php::testRule1_NoInvoiceMeansNoSmsAndOneGenericAnswer`.
- `tests/Unit/CustomerFlowDatabaseTest.php` — the same invariant over HTTP, plus the existing
  three-numbers-per-day and lockout assertions.
