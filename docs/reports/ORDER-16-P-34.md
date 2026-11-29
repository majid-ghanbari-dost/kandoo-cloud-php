# P-34 — گزارش مرحله‌ای

| تسک | شاخه | SHA کامل | CI | نتیجه | فایل‌ها |
|---|---|---|---|---|---|
| P-34 | `arena/f729618f-kandoo-cloud-php` | `bc7171b0943f5803bfbfa1cf8910506a7957288e` | [44882947151](https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/44882947151) سبز | PARTIAL؛ بازبینی اولیه، پیکربندی واقعی میزبان و ارزیابی نفوذ تأیید نشده | `docs/SECURITY-REVIEW-P34.md` |

محدودکنندهٔ brute-force مجزا برای admin و اعتبارسنجی تنظیمات proxy/HTTP و لاگ میزبان باید پیش از انتشار بررسی شوند. بنچمارک CI نسخهٔ P-24 فقط lookup ساختگی با یک worker است؛ شبیه‌سازی بار واقعی هاست E1 نیست.

در همین run: ۱۰۰ GET ساختگی، هم‌زمانی ۵۰، ۰ خطا و p95 برابر ۹۷٫۹۶ms در PHP 8.1؛ artifactهای PHPUnit موجودند. این بارِ پیکربندی‌شده مانند هاست هدف یا مجوز امنیتی نیست.

## بازبینی محلی PHP-T2

کنترل admin اجباری per-peer، تست 429 و reset و استقلال IP و مقاومت در برابر header جعلی، و آزمون MariaDB/prune اضافه شد. SHA `c2e9378b19bc1f2dabc7a4781266f7909dacd423`؛ [branch CI 45593387150](https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/45593387150) و [PR CI 45593395767](https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/45593395767) سبز (PHP 8.1/8.5، MariaDB و artifact). محدودیت‌ها و موارد انتشار در `docs/SECURITY-REVIEW-P34.md`؛ این penetration test یا تأیید میزبان واقعی نیست.

PHP-B (2026-11-27): the recorded "no independent limiter on the new list endpoint" finding is closed by `CustomerReadLimitDatabaseTest` (per-peer + per-session 429, isolation, no payload). Local load evidence for the customer read path comes from `tools/dev/load-customer-read.py` (synthetic seed, loopback, single worker, throttle disabled); the number is local latency only — not E1 host capacity and not a security audit.

Measured local evidence (https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/45966232387, PHP 8.1 + MariaDB 10.6, loopback, single worker): customer API read mix (list/detail) requests=200, concurrency=25, errors=0, error_rate=0.00%, p95=44.94 ms; throttle disabled for the measurement. Local latency only — not plan-E1 capacity, not a penetration test.


PHP-B (2026-11-28, PR #8): fixed the two code-level findings — reverse-proxy client address via an explicit `trusted_proxies` list (`PeerAddressTest`, including a Kernel-level proof that two clients behind one trusted proxy keep separate public buckets) and backup authenticity via an optional `backup_hmac_key` that makes `restore-test` refuse a missing/wrong signature before any DDL (`BackupAuthenticityDatabaseTest`). Load evidence is now two-phase in one run (https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/46163877296, PHP 8.1 + MariaDB 10.6, loopback, single worker, requests=200, concurrency=25, errors=0): p95 = 46.11 ms with the read budget off and 78.99 ms with it on (overhead +32.88 ms per request for two atomic bucket claims). Local latency only — not plan-E1 capacity, not a penetration test; host-side proxy/logging/HTTPS review and the pen test remain NOT-VERIFIED.

PHP-B (2026-11-28, PR #11): the OTP half of the "OTP/admin/ingest paths unknown" gap is closed with a measurement rather than prose. https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/46166229601 (PHP 8.1 + MariaDB 10.6, loopback, single worker, dry-run SMS transport, one real challenge then 100 concurrent wrong-code verifications, concurrency 10): 0 server/connection errors, p95 = 33.91 ms, all answers 400 INVALID (the correct answer for a wrong code). The same run repeated the two-phase read measurement and showed the throttle overhead vary between +32.88 ms and +52.58 ms across runs, so that cost is a range on a shared runner, not a constant. Local latency only: not provider delivery, not plan-E1 capacity, and the admin/ingest paths remain unmeasured.

PHP-B (2026-11-29, PR #20): the ingest path is no longer blank. https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/46234965836 (PHP 8.1 + MariaDB 10.6, loopback, single worker, one registered synthetic device, deliberately malformed body, 100 requests, concurrency 10): 0 server/connection errors, p95 = 18.09 ms, all answers 400. This prices the per-store rate-limit claim + device auth + JSON parse only; the accepted-batch write path (canonical hash, transaction, fencing) remains UNMEASURED and the report says so. Admin is now the only unmeasured path. Local latency only — not plan-E1 capacity.
