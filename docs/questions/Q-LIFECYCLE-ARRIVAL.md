# Q-LIFECYCLE-ARRIVAL — how does a REVOKED / SUPERSEDED invoice reach the Cloud?

Status: **OPEN — decision needed from the PM (and the Hub lane).** Raised 2026-12-11 by PHP-B while
executing T-005 (M-040), the "returns event" theme of `docs/PRODUCT-LOGIC.md` §3.

## What is already true

- The Hub's domain model keeps the canonical lifecycle `DRAFT · EXTRACTED · VALIDATED · ISSUED ·
  REVOKED · SUPERSEDED`; after `ISSUED`, content is immutable and a correction is `REVOKED` or
  `SUPERSEDED` **plus a replacement invoice** (`original_invoice_id`). A "return" is an inventory
  movement (`RETURN`), not an edit of the issued invoice.
- The C# Cloud contract says the public snapshot of a revoked/superseded invoice **remains immutable
  with an explicit lifecycle status**, and the public/customer filters already accept all three values.
- The PHP Cloud now handles those states truthfully wherever they can appear (customer list, page,
  badges, announcement refusal) and pins it in `tests/Unit/CustomerLifecycleSurfaceDatabaseTest.php`.

## The gap

The frozen projection is derived **only** from `operation_type == invoice.issue`; nothing in the
contract or the mirrored documents says which operation entry carries a post-issue revocation or a
supersede, nor what its `payload` / `response_snapshot` looks like. So today a `REVOKED` row can only
exist if something writes it directly (a restore, a seed, an operator); a real cancellation on the Hub
would leave the Cloud showing the invoice as live for the customer.

This lane did **not** invent that shape: guessing an `invoice.cancel` / `invoice.revoke` envelope would
put an unverified structure into a frozen contract, and the Hub side would be free to disagree.

## The ask (choose one)

1. **Name the entry** — give the `operation_type`, the `payload` fields and the `response_snapshot`
   shape the Hub emits when an issued invoice is revoked or superseded, and the Cloud projects it
   (immutable snapshot kept, `lifecycle_status` updated, entry hash chain unchanged). A vector pair
   (issue → revoke) is enough; PHP will replay it.
2. **Defer past MVP-1** — say so explicitly, and the PHP Cloud keeps exhibiting the state faithfully
   but never transitions it; the customer keeps seeing the last snapshot the Hub sent.
3. **Something else** — for example a correction always arriving as a *new* invoice (supersede) and
   revocation being a Hub-only state that the Cloud deliberately never learns.

Related, and also unanswered: should a returned sale (inventory `RETURN`) ever change what the customer
sees on an already-issued invoice, or is that strictly a new invoice plus a stock event?

## What the client lane has to know either way

- `lifecycle_status` is public on the detail route and, with `?include=badges`, on the list. The badge
  set is `paid · balance_due · new · revoked · superseded`; a cancelled invoice never carries a money
  badge and never appears in the "new invoice from <store>" banner.
- A revocation message ("this invoice was cancelled") is **not** defined by this lane.

## Evidence

- `src/Customer/InvoiceBadges.php`, `src/Sms/AnnouncementService.php`, `src/Customer/CustomerAuth.php`.
- `tests/Unit/CustomerLifecycleSurfaceDatabaseTest.php`.
- `docs/CUSTOMER-AUTH-P-14.md`, `docs/SMS-P-08.md`.
