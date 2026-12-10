# T-003 / PHP-B — second unit: the declined-number case end-to-end over demo HTTP

**Selection (stated here and in the PR body; due 2026-12-11 12:00 UTC):** extend the HTTP demo journey to
the declined-number case — OTP is never issued for a declined invoice and no customer page renders one —
the selection T-003 recommends, which closes R-028 §2 row 2 on the server side and pairs with
C-AND-CUST's client guard (#144).

- Branch `arena/ea520cdb-kandoo-cloud-php`, base `90ff163` (PR #56 open, untouched by this unit)
- First code commit under evidence: `d161022658673b826f0b1ab73d9db2003136908d`
- Code head with green CI: `c2500e6e647840dc852d9dd1b4934199a42885d5` — [run 48542399460](https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/48542399460) (all three jobs; step 12, the P-23 replay that executes `check-pages.php`, succeeded), Local kit [48542399427](https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/48542399427)
- `#55` (`arena/9b8769d0`, head `5f1ccd4c`) stays frozen: not this lane's branch, nothing pushed to it,
  no review comments to answer (0 issue comments / 0 reviews on 2026-12-10)

## What the journey now proves, over real HTTP on the demo profile

`tests/HubReplay/check-pages.php` (already executed by CI in the P-23 replay step on PHP 8.1 + MariaDB —
no workflow change, no `[skip ci]`):

| claim | assertion |
|---|---|
| a declined invoice (customer-number switch OFF ⇒ `customer_phone = NULL`) is never announced | `AnnouncementService::send()` returns `INVALID`; zero `cloud_sms_announcements` and zero `cloud_sms_delivery_requests` rows; the demo outbox gains no line |
| no OTP is issued because of it | the only OTP that can exist is the one the *announced* invoice grants; a number with no invoice gets `429 TELEGRAM` and no outbox line |
| the customer page never renders it | after a real OTP login through the demo outbox: `GET /v1/customer/invoices` and `GET /account/invoices` carry the customer's own invoice and never the declined one; `GET /v1/customer/invoices/{store}/{declined}` and `GET /account/invoices/{store}/{declined}` both 404 |

`docs/DEMO-REPLAY-P23.md` records the new coverage and keeps the previous boundaries honest.

## What CI found on the way (fixed in this unit)

The first head asked for an OTP after `AnnouncementService::send()` alone. A send only records
`cloud_sms_delivery_requests`; the `cloud_sms_announcements` row that grants the two-code budget is
written by `confirmDelivery()` — the operator's delivery confirmation, which the demo kit performs from
its outbox. The server therefore answered, correctly, `429 TELEGRAM`. The journey now confirms delivery
first and the assertion holds. Found by CI step 12 (P-23 replay), fixed in `c2500e6`.

## Commands

```sh
php tests/HubReplay/check-pages.php     # what the CI P-23 step runs, with the synthetic KANDOO_CONFIG
python3 tools/ci/validate_docs.py
```

The authoring sandbox has no PHP/MariaDB, so the authoritative result for this head is the CI run in the
PR body; a failure here fails the PHP 8.1 job, not a skipped step.

## Not claimed

- Not a real Windows Hub, phone, LAN or provider run; the OTP code is read from the demo outbox.
- The client-side half of R-028 row 2 lives in C-AND-CUST (#144); this lane pins the server behaviour only.
- The public `/i/{token}` page of a declined invoice is not asserted either way — §3 speaks about the
  digital invoice and the customer surfaces, and no token is ever delivered for such a sale.
