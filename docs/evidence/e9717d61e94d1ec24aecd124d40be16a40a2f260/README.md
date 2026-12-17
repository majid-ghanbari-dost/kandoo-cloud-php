# T-005 evidence — PHP-B, customer-link pairing through the OTP step (§2 + §5)

Task: `docs/tasks/PHP-B/T-005.md` (M-040 round). Branch `arena/ea520cdb-kandoo-cloud-php`, PR #56.
Stated before coding on #55: comment 7614370804.

## What this unit claims, and the assertion that holds it

| Claim (PRODUCT-LOGIC §2 + §5) | Where it is proven |
| --- | --- |
| A link the customer holds survives the login | `tests/Unit/CustomerLinkPairingDatabaseTest.php` step 3: link → `/account/login` → code → `303` to *that* invoice |
| Opening a link never says whether it exists | same test step 1: valid, unknown and malformed links all get `303 /account/login` with the same headers |
| Only a shape-valid token is remembered, briefly and safely | step 1: cookie asserts `Max-Age=900`, `HttpOnly`, `SameSite=Strict`, `Path=/account`, `Secure` (outside demo); malformed links set no cookie |
| With a session the link opens its own invoice | step 2: `303` to `/account/invoices/{store}/{invoice}` and the target answers 200 |
| Someone else's invoice is the usual uniform 404 | step 2: foreign, unknown and malformed tokens → `404`, no `Location`, `Cache-Control: no-store` |
| The token never leaks into a redirect or a log | step 2 asserts the token is absent from `Location`; the demo journey asserts it again over real HTTP |
| The remembered link cannot hand over another customer's invoice | step 4: a remembered *foreign* link, verified as this number, lands on `/account/invoices` |
| A login without a link behaves exactly as before | step 5 |
| POST is not a way in | step 2: `405` with `Allow: GET` |
| The same budgets apply | route uses `allowReadIp` / `allowReadSession`; `429` carries `Retry-After: 60` (shared customer-surface budget) |
| It works over real HTTP on the demo profile | `tests/HubReplay/check-pages.php` (P-23 step 12): the fixture's public token, anonymous `303`, paired `303`, target 200, token absent from the header |

Deliberately **not** changed: the JSON verify response (`POST /v1/customer/otp/challenges/{id}/verify`),
whose body is pinned by the accepted cross-lane vectors — Android keeps resolving its stored link itself.

## What CI caught

Head `ec3e47d` was red on both PHPUnit jobs with one failure: the pairing test's **first** request
answered `429` instead of `303`. Cause was test hygiene, not the product: the route spends the shared
`customer_read` budget, and a bucket row left behind by an earlier wall-clock test carries a
`window_start` **ahead** of this test's fixed synthetic clock, so the atomic claim (in-window with room,
or an older window) could neither increment nor swap. `e9717d6` clears the customer rate buckets before
and after the test, which makes the suite order-independent.

## Heads and runs

- `ec3e47da57be1ed82c8874b154b07bcccbbfd550` — first code head, CI 48743589112 **red** (one failure,
  both PHPUnit jobs; Local kit 48743589134 green).
- **`e9717d61e94d1ec24aecd124d40be16a40a2f260`** — code head with green CI:
  [48744294191](https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/48744294191)
  (all three jobs; step 12 P-23 replay and step 35 PHPUnit both success) and Local kit Windows smoke
  [48744294254](https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/48744294254).

## Commands

```
python3 tools/ci/validate_docs.py        # docs/golden self-consistency, green before each push
```

PHP itself only runs in CI (PHP 8.1 and 8.5, MariaDB 10.6); there is no PHP or MariaDB on this machine.

## Not claimed

- No new visual design: the login page is unchanged and the new route has no markup of its own (M-016).
- The native JSON flow is untouched, so Android pairing is that lane's decision, not delivered here.
- The route is recorded as a proposal in the addendum, not a frozen-contract decision.
- No real host, phone, SMS, Windows Hub or production data; every token and number here is synthetic.
