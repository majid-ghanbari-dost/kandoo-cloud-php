# P-23: Hub-to-PHP replay evidence and boundaries

CI checks out Hub C-83 `6903377f1a2e5832e63153df4306b2ee548b6f9c`, compiles and invokes its real `HttpCloudReplicationTransport` over loopback HTTP to PHP 8.1 and real MariaDB 10.6 in isolated `TEST_` configuration. No production credentials/data or real SMS. The synthetic G-023 issue batch is augmented by the test with the explicit v1.1 snapshot marker, name, currency, remaining balance, and rehashed using PHP canonical code; C-83's v1.1 batch option also adds top-level fields. Missing and incorrect Bearer return 401, correct Bearer returns 200 ACCEPTED through sequence 3; serialized body excludes the secret. Public HTML and JSON display the recorded v1.1 projection and customer login page responds. The complete 23 golden pairs run separately on memory and MariaDB; full PHPUnit suite has zero skips on PHP 8.1 and 8.5.

Important: this replay constructs the v1.1 snapshot in PHP test code; it does **not** prove an invoice created by Hub produces a conforming v1.1 snapshot/hash. PHP currently binds only frozen batch DTO fields and ignores C-83's extra top-level `payload_version`, `currency`, `invoice_payloads`; no claim is made that those extras alone populate the projection. No real Windows Hub/phone/LAN or end-to-end customer OTP-to-invoice run was performed. Customer login page test is not a logged-in invoice flow. Separate PHP tests cover that logic. Avoid logging credentials and use only trusted LAN/synthetic demo data.

## Declined-number journey (2026-12-10, R-028 §2 row 2 — server end)

`tests/HubReplay/check-pages.php` now continues past the public page into the customer side on the demo
profile, over real HTTP on the runner's private IPv4 interface:

- A sale whose customer-number switch was OFF ("declined") is a real invoice with `customer_phone = NULL`.
  It produces **no** announcement and **no** delivery request, and `AnnouncementService::send()` refuses it
  (`INVALID`) without writing a line to the demo outbox.
- A number with no invoice of its own gets the generic support answer (`429 TELEGRAM`) and no SMS.
- The customer of the announced invoice logs in through the real OTP path (code read from the demo
  outbox), receives a session token, and over HTTP: the JSON list and the HTML page contain their own
  invoice and never the declined one; `GET /v1/customer/invoices/{store}/{declined}` and
  `GET /account/invoices/{store}/{declined}` both answer 404.
- §5 badges and banner (T-004): the same page marks the never-opened invoice `جدید` and shows
  `فاکتور جدید از <store>`; opening the invoice over HTTP answers 200 and the banner is gone from the
  next render, so "new" is cleared by reading the invoice, not by listing it.
- §2 customer-link pairing (T-005): the link the demo SMS carries, opened without a session, answers
  the same `303` to the login page for every link; opened with the customer's session it answers `303`
  to *that* invoice and the target renders 200. The token never appears in the redirect header.

Boundaries unchanged: one CI host, synthetic data, demo outbox, no real SMS, no phone, no Windows Hub.
