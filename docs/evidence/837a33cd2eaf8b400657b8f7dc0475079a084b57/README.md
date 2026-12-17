# T-002 / PHP-B — second unit: PRODUCT-LOGIC §5 OTP parity vectors

**Selection (stated in the PR body; deadline 2026-12-11 12:00 UTC):** of the two candidates T-002
offered — the OTP/idempotency follow-up and PRODUCT-LOGIC §5 parity vectors — this unit is **§5 parity
vectors**, because the follow-up's server half lands inside this file (`idempotent-issue` scenario:
one Idempotency-Key = one challenge = one SMS), while the parity file is the part still missing for the
client lanes: C-AND-CUST cannot replay an OTP path that has no language-neutral artifact.

- Branch `arena/ea520cdb-kandoo-cloud-php`, base `b3d5f02` (PR #56, green, untouched by this unit)
- First code commit under evidence: `837a33cd2eaf8b400657b8f7dc0475079a084b57`
- Code head with green CI: `20f94a0f2ef53278261a862ea4c3d66520cafb7b` — [run 48524451207](https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/48524451207) (Contract docs & golden, PHPUnit PHP 8.1 + MariaDB 10.6, PHPUnit PHP 8.5 + MariaDB 10.6), Local kit smoke [48524452352](https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/48524452352)
- `#55` (`arena/9b8769d0`, head `5f1ccd4c`) is **not this lane's branch**: nothing was pushed to it, and it
  carries no review comments to answer (0 issue comments, 0 reviews on 2026-12-10). For the record, the
  R-034 table labels are swapped relative to the PR contents: #56 is this lane's PRODUCT-LOGIC §5 work,
  #55 is the PHP-A P-36 demo-journey verification.

## What was added

| artifact | what it pins |
|---|---|
| `docs/vectors/customer-otp-section5-v1-2-proposed.json` | §5 as five deterministic scenarios (eligibility + one generic answer, two codes per notification, idempotent issue, three wrong entries lock with device binding, three numbers per device per UTC day), with limits, step semantics and client obligations in the file |
| `tests/Unit/CustomerOtpSection5VectorTest.php` | replays the file against the real customer surface: DB-backed, synthetic, spy SMS transport, no network |
| `docs/questions/Q-S5-OTP-PARITY.md` | replay request to C-AND-CUST (accept / disagree / decline) |
| `docs/CONTRACT-ADDENDUM-V1-2-CUSTOMER-PROPOSAL.md` | one index sentence so the vector set stays complete |

## What CI found on the way (fixed in this unit)

The replay harness read only the literal `code` key and ignored `code_from` (`sms:N`), so every step that
names a delivered code verified with an empty string: `idempotent-issue.verify-once` failed 400 vs 200 on
the first head. The vector file was right; the harness was not. Fixed in `20f94a0`.

## Why a vector file and not more tests

`CustomerOtpSection5Test` proves §5 for PHP. A vector file proves it *to another language*: same
scenarios, same limits, same expectations, replayable by the client lane. Drift becomes loud — the PHP
replay test fails if the server stops behaving as the file says.

## Commands

```sh
python3 tools/ci/validate_docs.py
php phpunit.phar --configuration phpunit.xml.dist --filter 'CustomerOtpSection5VectorTest|CustomerOtpSection5Test'
```

The authoring sandbox has no PHP/MariaDB, so the authoritative result is the CI run recorded in the PR body.

## Not claimed

- The vectors are **proposed**; no client lane has accepted them yet (Q-S5-OTP-PARITY is open).
- No real SMS, phone, host or production data; every phone/token/invoice is a synthetic marker.
- The accepted happy-path and throttle vectors (Q-P34-02) are untouched; this is a new, separate file.
