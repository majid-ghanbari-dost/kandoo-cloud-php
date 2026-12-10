# T-004 evidence — PHP-B, §5 customer list badges and the new-invoice banner

Task: `docs/tasks/PHP-B/T-004.md` (M-039 round). Branch `arena/ea520cdb-kandoo-cloud-php`, PR #56.
Selection stated **before coding** on #55: comment 7588442993 (unit 1 = the outstanding T-003
declined-number journey, already green at `c2500e6`; unit 2 = this work).

## What this unit claims, and the assertion that holds it

| Claim (PRODUCT-LOGIC §5, last bullet) | Where it is proven |
| --- | --- |
| The list after login is grouped by store (already true) and each invoice carries a badge | `tests/Unit/CustomerInvoiceBadgesDatabaseTest.php` (JSON `?include=badges`, HTML page) |
| `paid` / `balance due` come only from the **recorded** `remaining_balance`; no recorded balance ⇒ no money badge | same test (0 ⇒ `paid`, 5000 ⇒ `balance_due`, null ⇒ `[]`) + pure rules test |
| `new` means the customer never opened that invoice | same test (badge present before opening, gone after) |
| Opening an invoice — never listing it — writes the first view | same test (list leaves the table empty; the detail route writes one row) |
| The "new invoice from <store>" banner names each store once and is data too (`new_from_stores`) | same test (two stores, one with two new invoices) |
| Someone else's invoice is 404 and records nothing | same test (`cloud_customer_invoice_views` count stays 0) |
| Reopening keeps the first view (idempotent), so "new" cannot come back | same test (clock advanced, `first_viewed_at` unchanged, one row) |
| The default JSON list body does not change (accepted vectors pin it) | same test step 0 pins the exact key order with and without the opt-in |
| The journey works over real HTTP, not only in unit tests | `tests/HubReplay/check-pages.php` (P-23 step): page marks `جدید` + `فاکتور جدید از`, opening the invoice answers 200, the next render has no banner |

Schema: `migrations/0014_customer_invoice_views.sql` — one row per (number, store, invoice) the customer
opened, FK to `public_invoices` with `ON DELETE CASCADE`. Retention: classified RETAINED in
`tests/Unit/RetentionCoverageTest.php` with the reason (pruning it would resurrect old invoices as "new").

## What CI caught (and why the shape changed)

First head `ea8f91f` was red on both PHPUnit jobs: `CustomerThrottleVectorTest` failed twice. The
accepted cross-lane vectors (C-AND-CUST, Q-P34-02, artifact `81b156d9…`) pin the list body **exactly**,
and the first version had added the new keys to the default body. The fix in `47e2d13` keeps the default
body byte-identical and makes the new keys opt-in (`?include=badges`); the page always shows them, because
§5 is about what the customer sees and the page is not part of the frozen JSON contract. No accepted
artifact was edited.

## Heads and runs

- First code head of this unit: `ea8f91ff67b80a2ce0fa62eaf0d620212c223a1e` — CI 48562893079 **red** (2
  failures in `CustomerThrottleVectorTest`, both jobs; Local kit 48562893075 green).
- **Code head with green CI: `47e2d13a574600dcc3abf713077b644b2d383299`** — CI
  [48563804463](https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/48563804463)
  (all three jobs; step 12 P-23 replay and step 35 PHPUnit both success) and Local kit Windows smoke
  [48563804439](https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/48563804439).

## Commands

```
python3 tools/ci/validate_docs.py        # docs/golden self-consistency, green before each push
```

CI runs the PHP side on PHP 8.1 and 8.5 with MariaDB 10.6 (migrations applied by the workflow, so
`0014` is exercised there, not by a hand-run on this machine — there is no PHP or MariaDB here).

## Not claimed

- No design work: the badges and the banner are plain inline text with no new CSS; the "paper receipt"
  look and the final Persian wording of the labels remain C-DESIGN's (M-016, PRODUCT-LOGIC §11).
- The Java/Android client does not read the opt-in yet; that needs its own replay/acceptance
  (`docs/CONTRACT-ADDENDUM-V1-2-CUSTOMER-PROPOSAL.md` states this as a proposal).
- No real host, phone, SMS, Windows Hub or production data; every fixture is synthetic and lives in the
  test database or the demo kit's temporary directory.
