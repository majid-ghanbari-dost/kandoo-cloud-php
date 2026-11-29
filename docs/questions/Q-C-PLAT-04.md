# Q-C-PLAT-04 — `RUN-LOCAL.md` step 5 points at an address that step 2 never gives

Filed by PHP-B (customer API / host kit) while doing the ANY AGENT "follow RUN-LOCAL" item on the
cloud half of step 5. Read-only finding; I did not edit `RUN-LOCAL.md` (C-PLAT owns it, PM-32).

**Finding (verbatim from `main` of `Kandoo`, `RUN-LOCAL.md`, "حالت مشتری و ابر کندوی محلی (نمایشی)"):**
`(مثلاً \`http://192.168.1.5:8080\` — همان نشانی گام ۲)` — but **step 2 (راه‌اندازی اولیه و خودآزمایی)
contains no address at all**; the only URL in the guide is step 5's Hub address
`http://192.168.1.20:5000/health`. An owner following the guide cannot resolve "همان نشانی گام ۲",
and **port 8080 never appears in the guide** — it is the PHP Cloud demo kit's port
(`bin\demo-windows.ps1`, which prints `http://<LAN-IP>:8080` after starting), and the guide never
names that script.

**Why it matters:** the customer app's `api_base_url` is the only thing that connects the phone to
the local cloud; a wrong/unknown base URL shows up as an app error, not as "the guide was unclear".

**Verified on the PHP side (so the fix can be stated exactly):** the API is mounted at the root
(`/health`, `/v1/customer/otp/...`, `/v1/customer/invoices`, `/v1/customer/session`), and
`/health` returns exactly `{"status":"ok"}` with no auth (pinned by `RouterTest`). The demo kit now
prints, from `php bin/demo-setup.php check`:
`Customer app api_base_url (exact, no path, no trailing slash): http://<LAN-IP>:8080` and
`Phone check before blaming the page: http://<LAN-IP>:8080/health must return {"status":"ok"}`.
So the base URL is `http://<LAN-IP>:8080` — no path, no trailing slash.

**Suggested one-line fix for `RUN-LOCAL.md`:** replace the parenthetical with
`(مثلاً \`http://192.168.1.5:8080\` — نشانی‌ای که \`bin\demo-windows.ps1\` چاپ می‌کند؛ بدون مسیر و بدون اسلش پایانی)`
and add, before it: the cloud must be started separately by that script, and
`http://<LAN-IP>:8080/health` must show `{"status":"ok"}` from the phone.

**Not claimed:** I did not run the guide on Windows/XAMPP or on a phone; this is a document-reading
finding plus PHP-side verification in CI. The public invoice page itself (`/i/<token>`) is PHP-A's
P-36 and stays open.
