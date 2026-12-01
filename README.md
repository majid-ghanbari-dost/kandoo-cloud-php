# kandoo-cloud-php

Production Cloud for **فاکتور دیجیتال کندو (Kandoo Digital Invoice)** — PHP 8.1+ / MariaDB 10.6
re-implementation of the frozen Kandoo Cloud contract, built for a shared host (no shell, no
Composer on the host; deploy by copy/upload). The existing .NET Cloud in
`majid-ghanbari-dost/Kandoo` stays **frozen as-is**; this repo is the new production Cloud
built strictly to the same contract (decision D2).

No legal or tax claims are made anywhere in this product, and there is **no tax-authority
integration**. The Cloud stores only the compact **public projection** of each invoice; the
local Hub holds the master copy (D5).

## What lives here

| Path | Purpose |
|---|---|
| `docs/CLOUD-CONTRACT.md` | The extracted contract (FROZEN from creation, task P-01). Every endpoint, the replication protocol, public-token rules, data model, the proposed v1.1 extension, and the UNCONFIRMED register. |
| `docs/DECISIONS.md` | Recorded decisions D1–D5 (PM ORDER 9). |
| `docs/schemas/` | JSON Schemas for every request/response body (+ proposed v1.1). |
| `docs/golden/` | Golden request/response pairs — all values are FAKE synthetic fixtures. Replayed by contract tests in CI. |
| `public/` | The web root: front controller + `.htaccess` + local assets (added in P-02). |
| `src/`, `bin/`, `migrations/`, `config.example.php` | Application code, CLI tools, ordered SQL migrations, example config (added in P-02). Real `config.php` lives **outside** the web root and is never committed. |
| `tests/` | PHPUnit tests, including the golden-pair contract tests (P-04). |
| `bin/` (operator kit) | `preflight.php` (read-only host gate, `--strict`, `--backup-dir=…`), `host-diagnostics.php` (key-gated, output is private), `backup.php` (logical dump + `restore-test` into an isolated `TEST_RESTORE_` database, HMAC-signed when `backup_hmac_key` is set), `cron.php` (rate-limit + retention pruning + heartbeat), `selftest.php --sample`, `migrate.php`. |
| `docs/SHARED-HOST-P30-FA.md` | Host runbook: preflight gate, secret host self-test, backup/restore, cron heartbeat, and what must NOT be claimed before real-host verification. |
| `docs/SECURITY-REVIEW-2026-12-01.md` | 2026-12-01 round-1 dispatch, second P-34 pass: two high findings fixed (body limit was declared, not measured; body buffered whole before any check), lower findings documented with file/line + reproduction, and the areas re-audited as sound. |
| `docs/SECURITY-REVIEW-P34.md` | Security + local load review (findings fixed, findings listed) — including what is **not** verified (host proxy/logging, distributed attacker, pen test). |
| `docs/vectors/` | Language-neutral replay vectors; the throttle set is **accepted for replay** by the client lane (Q-P34-02) while the API itself stays a proposal. |
| `tools/ci/` | CI-side validation scripts. |

## Deployment layout (shared host, no shell)

```
<app root>/            ← uploaded tree; NOT the document root
├── config.php         ← real config, created from config.example.php (never committed)
├── config.example.php ← obviously FAKE placeholders only
├── src/  bin/  migrations/  docs/  tests/  tools/   ← denied by .htaccess (defense in depth)
└── public/            ← the host's DOCUMENT ROOT points here
    ├── index.php      ← front controller (everything routes through it)
    ├── .htaccess      ← rewrite-all except real files under /assets/
    └── assets/fonts/  ← local Vazirmatn (OFL), byte-pinned — no CDN, no external requests
```

`config.php` sits **one level above the web root** and the bootstrap fails **closed** with a
plain error when it is missing. `base_url` in the config is the single source of every
absolute link (D4) — no domain is hardcoded anywhere.

## Ground rules

- **CREATE-ONLY workflow:** work happens on the session branch with one commit group + one new
  tag per task (`stable-p-01`, `stable-p-02`, `stable-p-03`, `stable-p-04`, `stable-h-p1`).
  Merges/approvals/closes happen only on the PM/Product-Owner side. Never push to `main`.
- **No credentials in this repo, ever.** Docs, tests and golden examples use obviously fake
  values (`TEST-…`) and are marked fake.
- All absolute links come from the configured `base_url` (D4) — no domain is ever hardcoded.
- SMS/OTP, customer pages, deployment guide and hosting tests are **deferred** to a later window.

## CI

GitHub Actions (`.github/workflows/ci.yml`): contract-docs/golden validation, and — from P-02 —
PHP 8.1 + a MariaDB 10.6 service running PHPUnit (unit suite; from P-04 also the contract
suite, which replays every golden pair in `docs/golden/` on both the memory and MariaDB
gateways — see `docs/CONTRACT-REPLAY.md`).
