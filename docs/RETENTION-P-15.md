# P-15 retention and PM ruling (15 November 2026)

Cron `bin/cron.php` logs deletion counts without personal data; direct output to a private, rotated log. All intervals are positive configurable seconds in `retention`: OTP challenges 86400 from creation but never while unexpired; expired sessions 2592000 after expiration; OTP idempotency metadata 2592000 from creation; undeliverable SMS 7776000 from creation. Failed-delivery OTP challenges are retained until both OTP and undeliverable intervals pass. Pending sends are never deleted automatically because their outcome can be in flight or uncertain. A key with a surviving challenge is retained. Existing OTP replay data is migrated separately from challenge secrets; duplicate/conflict behavior survives challenge cleanup for the key window.

The existing schema has no separate disposable undeliverable-SMS table. Confirmed announcements and all SMS delivery requests (including uncertain and accepted) are retained indefinitely under the ruling; neither is pruned. Replication batch fingerprints and all audit records are never pruned. Before final launch, retained personal data must be reviewed for minimization by the owner/legal adviser; that review is outside P-15.

## Addendum (2026-11-29) — demo outbox and a coverage test

`cloud_demo_sms_outbox` (migration 0009) was written by every demo OTP and demo announcement and never pruned: the demo kit has no cron, so on the owner's PC it grew without limit, one phone number per row. `DemoSms::write` now deletes rows older than 30 days in the same transaction; the admin page already shows only the newest 100, so nothing visible to the owner is lost. The file `sms.log` stays for the owner to inspect and is not rotated by this change.

`tests/Unit/RetentionCoverageTest.php` reads the live schema and fails if any table is neither pruned nor listed as retained with a reason — the way `cloud_demo_sms_outbox` slipped through in the first place. Each "pruned" table is also checked against the code that prunes it, so a classification cannot describe pruning nobody wrote.
