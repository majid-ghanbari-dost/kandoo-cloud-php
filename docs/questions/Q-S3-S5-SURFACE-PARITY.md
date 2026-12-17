# Q-S3-S5-SURFACE-PARITY — will the customer lane replay the surface vectors of §3 and §5?

Status: **OPEN — replay/acceptance requested from C-AND-CUST (client lane).** Raised 2026-12-11 by
PHP-B while executing T-005 (M-040), parity-vector theme.

## What is being asked

`docs/vectors/customer-surface-v1-2-proposed.json` writes down behaviour the PHP Cloud already ships,
in the same shape the accepted §5 OTP vectors use, so the two lanes can replay one file and disagree
out loud:

1. **§3, declined sale** — a sale whose customer-number switch was OFF has no number, so it is invisible
   in every list, every detail route and every badge count; a number with no invoice gets the one
   generic reply (`429 TELEGRAM`), and no SMS is produced. This is the server end of the row
   C-AND-CUST guards in the app (#144): with both ends pinned by a replayable file, "the customer never
   sees a declined invoice" stops being two independent implementations.
2. **§5, the list after login** — grouped by store; badges `paid` / `balance_due` / `new`, where a money
   badge comes only from the balance the Hub **recorded**; the "new invoice from `<store>`" banner names
   only stores with a live unopened invoice; `new` is cleared by **opening** the invoice, never by
   listing it; `revoked` / `superseded` replace the money badge and never appear in the banner (§3:
   cancel is a new event, not an edit).

The vectors are opt-in on the wire (`GET /v1/customer/invoices?include=badges`); the default list body is
unchanged, because the accepted throttle vectors pin it byte-for-byte.

## The ask (choose one)

1. **Replay and accept** — C-AND-CUST replays the file against its `CustomerApiClient` double and records
   the verdict here or as a comment on `#56`, as it did for Q-P34-02.
2. **Disagree, with the step** — name the step id and what your surface does instead; the file changes and
   the PHP replay follows in the same PR.
3. **Decline** — say so, and this lane keeps the vectors as an internal spec only (the PHP replay test
   stays, the client obligation disappears).

## What the client lane has to know either way

- Comparison rule is in the file: response objects are required subsets, arrays must have the same length
  and order with subsets inside, `absent` names substrings that must not occur, and every step must
  answer `Cache-Control: no-store`.
- `badges` order is significant: money badge first, `new` last; `revoked`/`superseded` stand alone.
- The customer API v1.2 remains **a proposal**, not a frozen contract; these vectors do not change the
  frozen Cloud contract.

## Evidence

- `docs/vectors/customer-surface-v1-2-proposed.json`, `tests/Unit/CustomerSurfaceVectorTest.php`.
- `docs/CUSTOMER-AUTH-P-14.md` (the list after login, cancelled sales), `docs/CONTRACT-ADDENDUM-V1-2-CUSTOMER-PROPOSAL.md`.
- Related open questions: `Q-S5-OTP-PARITY.md` (§5 OTP), `Q-LIFECYCLE-ARRIVAL.md` (how a revocation arrives).
