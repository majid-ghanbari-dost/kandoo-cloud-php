# T-005 (second unit) evidence — PHP-B, lifecycle beyond ISSUED: §3 cancelled/replaced sales

Task: `docs/tasks/PHP-B/T-005.md` (M-040 round), the "returns event" theme. Branch
`arena/ea520cdb-kandoo-cloud-php`, PR #56. Stated before coding on #55: comment 7615456051.
First T-005 unit (customer-link pairing) is the previous evidence directory, `e9717d6…`.

## What this unit claims, and the assertion that holds it

| Claim (PRODUCT-LOGIC §3, and the contract's explicit lifecycle) | Where it is proven |
| --- | --- |
| A cancelled/replaced sale is a **state**, not money: `revoked`/`superseded` replace the money badge | `tests/Unit/CustomerLifecycleSurfaceDatabaseTest.php` (a REVOKED row with a recorded balance of 5000 shows `revoked`, never `balance_due`) |
| A cancellation is never advertised as a new invoice | same test: `new_from_stores` and `new_invoice_count` ignore non-ISSUED rows; the page has no banner for that store |
| The page says the state in words | same test: «باطل شده», «جایگزین شده», and «مانده بدهی» absent |
| The list carries the state for clients | same test: `lifecycle_status` on every invoice of the opt-in list |
| A cancelled sale is never announced | same test: `send()` → `INVALID` for REVOKED and SUPERSEDED, with **no** delivery request, **no** cost row, **no** announcement and **no** outbox line; an ISSUED control is still `ACCEPTED` with exactly one line |
| The rules are pure and pinned | same test: `forRow`/`newStores` cases |
| The arrival path is not invented | `docs/questions/Q-LIFECYCLE-ARRIVAL.md` — the frozen projection triggers only on `invoice.issue`, so which entry carries a revocation is a PM/Hub decision, with what a `RETURN` should become |

## What CI caught (twice, both fixed)

1. Head `01a7392` — an **Error** in the new test: `file()` on the demo `sms.log` before anything was
   written raised a warning this suite turns into an error. `440b3dd` reads the outbox through a helper
   that treats a missing file as "nothing was written".
2. Also in `01a7392`'s lineage: a docs patch silently missed its target because the search string used
   double quotes where the file has backticks; fixed in `01a7392`'s follow-up (addendum now states the
   new badge values and `lifecycle_status`).

## Heads and runs

- `07b2356` / `01a7392` — first heads of this unit, CI 48750454366 **red** (one Error, both PHPUnit jobs).
- **`440b3dd53992d98b5654f5623a126fc8d8460e7f`** — code head with green CI:
  [48751206140](https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/48751206140)
  (all three jobs; step 12 P-23 replay and step 35 PHPUnit success) and Local kit Windows smoke
  [48751205969](https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/48751205969).

## Commands

```
python3 tools/ci/validate_docs.py        # docs/golden self-consistency, green before each push
```

PHP only runs in CI (PHP 8.1 / 8.5 + MariaDB 10.6); this machine has neither.

## Not claimed

- The Cloud still cannot *learn* a revocation: no projection change, no invented entry shape. A
  `REVOKED`/`SUPERSEDED` row can only exist through a restore/seed/operator write until the PM names
  the entry (Q-LIFECYCLE-ARRIVAL).
- No client-facing "your invoice was cancelled" message exists; that copy needs a design/PO decision.
- No new styling (M-016): the state is plain text in the existing badge span.
- Synthetic data only; no real host, SMS, phone, Hub or production records.
