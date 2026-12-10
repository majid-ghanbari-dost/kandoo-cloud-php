# P-14 customer authentication controls

Customer authentication remains disabled unless explicitly enabled. The existing session cookie is the remembered-device login credential: it is random, hashed server-side, Secure, HttpOnly, SameSite=Strict, has configurable `session_ttl_seconds`, and can be revoked by the CSRF-protected logout action. Expired or revoked sessions cannot access invoices.

The login CSRF/device cookie is random, Secure, HttpOnly, SameSite=Strict, with configurable `device_ttl_seconds` (default 2,592,000). An OTP challenge is bound to its device token; a device may try at most `device_numbers_per_day` distinct phone numbers per UTC day (default 3), including numbers with no invoice. A cookie identifies a browser installation, not tamper-proof hardware: clearing/replacing it resets that identity. Native JSON clients send a securely generated 32-byte base64url token as `X-Kandoo-Device` on both issue and verify requests, and must store and protect it; changing it likewise creates a new identity.

A throttled issue or verify request answers `429` with `Retry-After: 60`, the same shape as the read throttles. Issue and verify have separate configurable per-IP per-minute limits (`issue_ip_limit_per_minute`, default 10; `verify_ip_limit_per_minute`, default 20). The peer `REMOTE_ADDR` is used, never untrusted forwarded headers. Behind a reverse proxy, all clients may share the proxy peer bucket; deploying trusted proxy attribution requires a separate security design. Limits and lifetimes must be tuned on the host; phone numbers and peer addresses are not stored in the new device/IP counters in raw form.

The authenticated, default-off admin page offers an OTP budget reset. It checks Basic credentials, an HTTPS same-origin request and a CSRF token; the reset is serialized with issuance and writes an audit event without recording a phone in the event. It resets the consumed code counter for that number's announcements. OTP request requires an invoice and an actual delivered announcement. A number this service cannot serve — no invoice at all, or an invoice whose notification budget is spent — gets ONE answer: the support outcome (`TELEGRAM`, HTTP 429; the page shows the Telegram/support state). It used to answer 400 for "no invoice" and 429 for "budget spent", which told anyone holding a list of phone numbers which of them are Kandoo customers without sending a single SMS (PRODUCT-LOGIC §5: "otherwise no SMS and a generic reply"). Malformed input stays a 400 client error. The rules of §5, one executable test per sentence, are in `tests/Unit/CustomerOtpSection5Test.php`. Existing `max_attempts` is configurable and should be set to 3, and `codes_per_announcement` cannot exceed 2. API tokens and session cookies must not be logged; real SMS remains separately gated.

## The list after login (PRODUCT-LOGIC §5, last bullet)

After login every invoice of the number is grouped by store on `/account/invoices`, each with badges **paid / balance due / new**, and the page names the stores that have a new invoice — the "new invoice from <store>" banner.

Two rules keep the badges honest. A money badge is derived only from `remaining_balance`, i.e. the balance
the Hub *recorded*; the Cloud never computes amounts, so an invoice without a recorded balance gets no
money badge instead of a guess (a recorded zero, or a credit, is settled). "New" means the customer has
never opened that invoice: `cloud_customer_invoice_views` (migration `0014`) gets one row, with the first
view time, when the **detail** route returns the invoice after the ownership check — listing never marks
anything, a 404 records nothing, and reopening never rewrites the timestamp. The JSON list carries the same only when a client asks for it
(`GET /v1/customer/invoices?include=badges`) — the default body is unchanged because the accepted
cross-lane vectors pin it — and then adds `issued_at`, `badges`, `new_invoice_count` and
`new_from_stores`. The badge rules live in
`src/Customer/InvoiceBadges.php`; the wording of the labels is the designer's call (PRODUCT-LOGIC §11),
and the "paper receipt" look stays with C-DESIGN (M-016): this change adds data and plain text only.
