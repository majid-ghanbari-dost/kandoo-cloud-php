# T-001 / PHP-B — PRODUCT-LOGIC §5, server side of the customer OTP path

**One-line task choice (reported 2026-12-09):** the server side of the customer OTP path in
PRODUCT-LOGIC §5 — proof that every sentence of §5 is what the running code does, plus the one place
where it was not.

- First code commit (this directory's name): `9b11bc3d270bffc28a4f88caca2f256c076d44cf`
- Code head with green CI: `2d6fd1369cd53ae4b365866f600fa30d7fb525d6` —
  [run 48506316283](https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/48506316283)
  (Contract docs & golden, PHPUnit 8.1 + MariaDB, PHPUnit 8.5 + MariaDB; the job fails on any skipped
  test, so this run proves no skips), Local kit Windows smoke
  [48506316486](https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/48506316486).
- Branch: `arena/ea520cdb-kandoo-cloud-php`, main `fbe4518` merged in (fast-forward, main's parent)
- Task file: `docs/tasks/PHP-B/T-001.md` on `arena/order-15-status` (M-037 §2.2 activation)
- PR: opened from this branch; the CI run URL and pass/fail are in the PR body (agents do not merge,
  M-037 §1 / M-038 §3)

## What §5 asks, and where the evidence is

| §5 sentence | evidence | state |
|---|---|---|
| a number may request a code only when an invoice exists; otherwise no SMS and a generic reply | `CustomerOtpSection5Test::testRule1_NoInvoiceMeansNoSmsAndOneGenericAnswer`; `src/Customer/CustomerAuth.php` eligibility branch | **fixed**: the reply used to distinguish "no invoice" (400) from "budget spent" (429) — an oracle for "is this a Kandoo customer?" |
| each delivered invoice-notification SMS grants that number two codes; then support | `…::testRule2_EachDeliveredNotificationGrantsTwoCodesThenSupport` | already implemented, now pinned |
| the PO resets the counter in the admin page | same test (admin reset restores the budget, writes one audit event, keeps delivery history) | already implemented, now pinned |
| three wrong entries lock | `…::testRule3_ThreeWrongEntriesLockTheChallenge` (attempts stop at 3, correct code refused, page sends to support, the second code of the same notification still works) | already implemented, now pinned |
| one device may try at most three different numbers per day | `…::testRule4_OneDeviceThreeDifferentNumbersPerDay` (repeat of a claimed number is free; another device has its own budget; a new UTC day restores it) | already implemented, now pinned |
| per-IP limits | `…::testRule5_PerIpBudgetsForIssueAndVerify` (issue and verify are separate counters, spent before any lookup, `Retry-After: 60`) | already implemented, now pinned |
| a verified device is remembered | `…::testRule6_VerifiedDeviceIsRememberedAndRevocable` (no second code while the session lives, `expires_at` exact, expires at TTL, revocable) | already implemented, now pinned |
| SMS patterns: notification without variables, OTP with one variable | `FarazAdapterTest::testBothPatternsInDryMode` (announcement `attributes` empty, OTP exactly `code`) | already implemented, pre-existing |

## What CI found on the way (both fixed in this PR)

1. `CustomerOtpSection5Test::count()` collided with `PHPUnit\Framework\TestCase::count()` — fatal before
   a single test ran; the helper is a table row counter and is now `rows()`.
2. The per-IP OTP throttle answered a bare `429` while every read throttle answers `429` **with**
   `Retry-After: 60`. The §5 R5 test asserted the header and found the gap; the issue/verify branch now
   returns the same uniform throttle answer (`src/Customer/CustomerPages.php`).

## The one behaviour change

`src/Customer/CustomerAuth.php::issue()` — no invoice now returns the same support outcome as an
exhausted budget. Rationale, alternatives and the client-lane note: `docs/questions/Q-P31-OTP-ELIGIBILITY.md`.
Malformed input stays `400 INVALID`; every budget, lock and lifetime is untouched.

## Commands

```sh
python3 tools/ci/validate_docs.py               # docs + golden self-consistency
php phpunit.phar --configuration phpunit.xml.dist --filter 'CustomerOtpSection5Test|CustomerFlowDatabaseTest'
```

Result on head `2d6fd13`: 209 tests / 1776 assertions, 0 failures, 0 skipped, both PHP versions.

The suite is DB-backed (`KANDOO_DB_TESTS=1` plus MariaDB 10.6), which CI provides; a sandbox without
PHP/MariaDB cannot run it, so the authoritative result for this head is the CI run recorded in the PR
body. No local run is claimed here.

## Not claimed

- No real host, no php-fpm, no real SMS, no production data (all phones, tokens, invoices and codes in
  the suite are synthetic markers such as `+989120000101` / `TESTTOKEN…`).
- §5's client-side half (badges, "new invoice from <store>" banner, the paper-receipt look) is UI scope
  and is not touched here (M-016: no UI without the owner's approval).
- "Remembered device" is the session (P-14's reading of D-C.4), not a separate device credential.
