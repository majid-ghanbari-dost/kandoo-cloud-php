# T-005 (third unit) evidence — PHP-B, parity vectors for the customer surface (§3 + §5)

Task: `docs/tasks/PHP-B/T-005.md` (M-040 round), the "parity vectors" theme. Branch
`arena/ea520cdb-kandoo-cloud-php`, PR #56. Stated before coding on #55: comment 7615456051 covers the
second unit; this unit is reported there with its heads. Repo report: `docs/reports/ORDER-17-PHP-B-T005.md`.

## What this unit claims, and the assertion that holds it

| Claim | Where it is proven |
| --- | --- |
| The file is a **proposal** for replay, never sold as a frozen contract | `tests/Unit/CustomerSurfaceVectorTest.php` asserts the status text contains both PROPOSED and "not a frozen contract", and that at least six client obligations are stated |
| The declined sale (§3) is invisible everywhere: list, detail, badge counts | scenario `declined-sale-is-invisible` — the list body must not contain the declined id (`absent`), the detail route answers the uniform 404, and a number with no invoice gets the one generic reply `429 TELEGRAM` |
| A declined number never causes an SMS | the harness's fake transport must record **zero** sends |
| The list is grouped by store with paid / balance due / new (§5) | scenario `list-marks-paid-balance-new`: exact store order and per-store `new_invoice_count`, badge arrays compared exactly, money badge only from the recorded `remaining_balance` |
| "New" is cleared by **opening** the invoice, never by listing | same scenario: after the detail route the badge loses `new` and the count drops, while the untouched store keeps its own |
| A cancelled sale is a state, not money, and never in the banner | scenario `cancelled-sale-is-a-state`: `revoked` replaces the money badge, `lifecycle_status` is `REVOKED`, the store's `new_invoice_count` is 0 and it is absent from `new_from_stores` |
| Every step is `Cache-Control: no-store` | asserted for **every** step in the harness, not only where the file says so |
| Each scenario starts from the setup state | the harness clears first-view records before each scenario, and the file's `step_semantics` says exactly that |

## What CI caught

`d20d7c9` was red: scenario 3 expected an invoice to be `new` again after scenario 2 had opened it. The
scenarios share the fixtures, so the harness now clears the "first view" records before each scenario and
the file states it, rather than implying a full re-seed. Fixed in `6280836`.

## Heads and runs

- `d20d7c9` (first head of this unit) — CI 49527853975 **red** (one failure, both PHPUnit jobs; Local kit
  49527853886 green).
- **`6280836fa35d64f2b4e76758acf8bb563c350714`** — code head with green CI:
  [49528762607](https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/49528762607)
  (all three jobs; step 12 P-23 replay and step 35 PHPUnit success) and Local kit Windows smoke
  [49528762694](https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/49528762694).

## Commands

```
python3 tools/ci/validate_docs.py        # docs/golden self-consistency, green before each push
```

PHP only runs in CI (PHP 8.1 / 8.5 + MariaDB 10.6); this machine has neither.

## Not claimed

- No client acceptance yet: the replay request is `docs/questions/Q-S3-S5-SURFACE-PARITY.md` (three options).
- The vectors describe behaviour that already shipped; they add no new server behaviour and change no
  frozen contract. The default list body is untouched, because the accepted throttle vectors pin it.
- No real host, phone, SMS, Windows Hub or production data; every fixture is synthetic.
- No design work (M-016).
