# بازبینی امنیت و بار — ۲۰۲۶-۱۲-۰۱ (PHP-B، P-34 دور دوم)

محدوده: احراز هویت، محدودسازی OTP، مدیریت session، اعتبارسنجی ورودی، مرزهای اختیار و بار نماینده.
روش: خواندن کد روی `main` (`43ee175` و پس از آن) + آزمون‌های CI روی PHP 8.1 و 8.5 با MariaDB 10.6.
هیچ دادهٔ واقعی، سرویس پولی، میزبان واقعی یا پیامک واقعی در این دور به کار نرفته است؛ همهٔ مقادیر
ساختگی‌اند. این کار ممیزی شخص ثالث یا penetration test نیست و ادعای ظرفیت تولید نمی‌کند.

## یافته‌ها

| کد | شدت | وضعیت | محل |
|---|---|---|---|
| PB-S1 حد بدنهٔ درخواست فقط «اعلام‌شده» بود، نه اندازه‌گیری‌شده | **بالا** | اصلاح شد | `src/Service/IngestService.php:107`، `src/Http/Request.php:85` |
| PB-S2 بدنهٔ درخواست پیش از هر سقفی کامل در حافظه بافر می‌شد | **بالا** | اصلاح شد | `src/Http/Request.php:85` |
| PB-S3 `DELETE /v1/customer/session` محدودکنندهٔ نرخ ندارد | پایین | مستند شد | `src/Customer/CustomerPages.php:113` |
| PB-S4 توکن CSRF پنل با هر GET بازتولید می‌شود (تب دوم ۴۰۳ می‌گیرد) | پایین | مستند شد | `src/Service/AdminService.php:96` |
| PB-S5 `Html::e()` بایت‌های UTF-8 نامعتبر را عبور می‌دهد | پایین | مستند شد | `src/Http/Html.php:248` |
| PB-S6 مسیر درخواست پیش از تطبیق `rawurldecode` می‌شود (`%2F` جداکننده می‌شود) | اطلاعاتی | بررسی شد، بی‌اثر | `src/Http/Request.php:48` |
| PB-S7 آستانهٔ تازگی heartbeat در سه جای مختلف سه عدد بود (۲۶ ساعت / ۱۰ دقیقه / «چند دقیقه») | پایین | اصلاح شد | `bin/preflight.php:246`، `src/Operations/HostDiagnostics.php:23`، `docs/DEPLOY-GUIDE-FA.md:30` |

### PB-S1 (بالا، اصلاح شد) — سقف ۱ مگابایتی فقط یک ادعا بود

قرارداد می‌گوید batch بیش از `1048576` بایت باید `413 PAYLOAD_TOO_LARGE` بگیرد. گام ۲ فقط
`Content-Length` **اعلام‌شده** را می‌سنجید و `Request::bodyLength()` در هیچ جای `src/` فراخوانده نمی‌شد
(`grep -rn 'bodyLength()' src/` پیش از اصلاح هیچ نتیجه‌ای جز تعریف خودش ندارد). نتیجه: کلاینتی که هدر را
حذف کند (`Transfer-Encoding: chunked`) یا عدد کوچک‌تر اعلام کند، بدنهٔ هر اندازه‌ای را از این دروازه رد
می‌کرد و batch آن پارس، hash و ذخیره می‌شد.

اصلاح: همان گام ۲ (جای مقرر در قرارداد) اکنون اندازهٔ **دریافت‌شده** را هم می‌سنجد و بدنهٔ سرریزشده را
هم ۴۱۳ می‌کند (`src/Service/IngestService.php:112-116`)؛ دامنهٔ تغییر به یک شرط محدود است و ترتیب
مرحله‌ها دست نمی‌خورد.

بازتولید خودکار (اجراشده در همین PR): `IngestFlowTest::testBodyOverTheByteLimitIsRejectedWithoutAClaimedLength`
بدنه‌ای ~۱٫۲ مگابایتی با یک entry و **بدون** `content-length` می‌سازد و از `Kernel` می‌گذراند؛
`testAnUnderstatedContentLengthDoesNotBuyALargerBatch` همان بدنه را با هدر دروغین `content-length: 100`
می‌فرستد؛ `testAnOverflowedReadIsAnsweredAsTooLarge` حالتی را می‌پوشاند که خواندن بدنه به سقف خورده است؛
و `testABatchJustUnderTheLimitIsStillAccepted` نشان می‌دهد batch مجازِ زیر سقف دست‌نخورده پذیرفته می‌شود.
روی کد پیش از اصلاح (`git show 43ee175:src/Service/IngestService.php`، گام ۲) همین بدنه‌ها از دروازه رد
می‌شدند.

بازتولید دستی روی میزبان (برای اپراتور؛ `curl` با `--data-binary` بدنهٔ بزرگ را chunked می‌فرستد):

```sh
python3 - <<'EOF' > /tmp/big-batch.json
import json
print(json.dumps({"batch_id":"TEST-repro-1","store_id":"TEST-store","writer_device_id":"TEST-device",
 "writer_epoch":1,"entries":[{"payload":{"store_name":"A"*1200000}}]}))
EOF
# بدون Content-Length (chunked): انتظار ۴۱۳ PAYLOAD_TOO_LARGE، نه ۲۰۰
curl -sS -X POST "$BASE/v1/stores/TEST-store/operation-batches" \
  -H 'Authorization: Bearer TEST-synthetic-secret' \
  -H 'Idempotency-Key: TEST-repro-1' \
  -H 'Transfer-Encoding: chunked' \
  --data-binary @/tmp/big-batch.json -w '%{http_code}\n'
```

### PB-S2 (بالا، اصلاح شد) — بافر کامل بدنه پیش از هر سقفی

`Request::fromGlobals()` با `file_get_contents('php://input')` کل بدنه را می‌خواند، **پیش از** هر
بررسی اندازه. برای درخواست بدون `Content-Length`، این یعنی مصرف حافظه تا `memory_limit` توسط
درخواستی که حتی احراز هویت هم نشده است (روی هاست اشتراکی با ۱۲۸–۲۵۶ مگابایت: ۵۰۰ یا کندی شدید).
اصلاح: `Request::readLimitedBody()` حداکثر `MAX_BODY_BYTES + 1` بایت می‌خواند و سرریز را با پرچم
`bodyOverflowed()` گزارش می‌کند؛ طول رشتهٔ بازگشتی هرگز از سقف بیشتر نیست
(`tests/Unit/RequestBodyCapTest.php`). مرز باقی‌مانده: خود PHP ممکن است بدنهٔ chunked را در لایهٔ
SAPI بافر کند؛ سقف ما مصرف حافظهٔ برنامه را می‌بندد، نه حافظهٔ وب‌سرور را — کنترل آن با
`LimitRequestBody`/`client_max_body_size` روی میزبان است و در `docs/DEPLOY-GUIDE-FA.md` جزو
کارهای میزبان می‌ماند.

### PB-S3 (پایین، مستند) — `DELETE /v1/customer/session` بدون محدودکننده

`src/Customer/CustomerPages.php:113`. مسیر DELETE ابتدا توکن را اعتبارسنجی می‌کند و فقط session
خودِ دارنده را باطل می‌کند، پس افشا یا تقویت حمله‌ای ندارد؛ اما مثل GET هزینهٔ دیتابیس دارد و
هیچ سقفی ندارد. بازتولید: ۱۰۰۰ درخواست DELETE با یک Bearer معتبر در یک دقیقه → همه ۲۰۰ و همه
`SELECT`+`DELETE` اجرا می‌شوند (بدون ۴۲۹). پیشنهاد: همان `allowReadSession` روی این مسیر یا یک
محدودکنندهٔ نوشتن؛ چون نیاز به تصمیم در مورد قرارداد native نیست، در این دور فقط مستند شد.

### PB-S4 (پایین، مستند) — بازتولید توکن CSRF در هر بارگذاری صفحهٔ پنل

`src/Service/AdminService.php:96` هر GET یک `kandoo_admin_csrf` تازه ست می‌کند. دو تب باز →
توکن تب اول دیگر با کوکی نمی‌خواند و POST آن ۴۰۳ می‌شود. این ایمنی را کم نمی‌کند (همیشه یک توکن
معتبر در کوکی است و مقایسه `hash_equals` است) و فقط آزاردهنده است.

### PB-S5 (پایین، مستند) — UTF-8 نامعتبر در `Html::e()`

`src/Http/Html.php:248` با `str_replace` جایگزینی می‌کند (ترتیب درست است: `&` اول) و بایت‌های
نامعتبر UTF-8 را عبور می‌دهد، در حالی که پاسخ `charset=utf-8` اعلام می‌کند. XSS نیست (هیچ دنباله‌ای
از تبدیل فرار نمی‌کند) و مرورگر بایت نامعتبر را با U+FFFD جایگزین می‌کند؛ برای سخت‌گیری می‌توان
`mb_convert_encoding`/`ENT_SUBSTITUTE` را جایگزین کرد — تغییر رفتار خروجی golden است، پس در این دور
فقط ثبت شد.

### PB-S6 (اطلاعاتی) — رمزگشایی مسیر پیش از تطبیق

`src/Http/Request.php:48`. مسیر با `rawurldecode` رمزگشایی و بعد تطبیق داده می‌شود، پس `%2F`
جداکنندهٔ مسیر می‌شود. بررسی شد: هیچ مسیری از این راه قابل دسترسی نمی‌شود که مستقیم نباشد
(`/admin`, `//admin`, `/admin/../admin`, `/%61dmin` همه همان پاسخ مستقیم را می‌دهند) و هیچ فایلی از
روی مسیر خوانده نمی‌شود؛ پس بی‌اثر است، ولی اگر روزی مسیری با پارامتر شامل `/` اضافه شود باید
دوباره دیده شود.

### PB-S7 (پایین، اصلاح شد) — یک عدد، سه روایت

این یکی از بازبینی جفتی PRهای #44–#50 (`docs/PHP-B-44-50-PAIR-REVIEW-DRAFT.md`، PR #51) آمد و تأیید شد:
`bin/preflight.php:246` آستانه را ۹۳٫۶۰۰ ثانیه (۲۶ ساعت) می‌گرفت و در گذر می‌نوشت «within 26h»،
`HostDiagnostics::run()` پیش‌فرض ۶۰۰ ثانیه داشت، `docs/SHARED-HOST-P30-FA.md:16` می‌گفت ۲۶ ساعت و
`docs/DEPLOY-GUIDE-FA.md:30` می‌گفت «چند دقیقه». روی هاستی که cron آن از کار افتاده، دروازهٔ
`--strict` می‌توانست یک شبانه‌روز کامل سبز بماند و همان چیزی را که برای دیدنش ساخته شده بود نبیند؛
یعنی اپراتور به عدد راهنما تکیه می‌کرد و ابزار عدد دیگری را می‌سنجید.

اصلاح: یک ثابت `CronHeartbeat::MAX_AGE_SECONDS = 1800` (۳۰ دقیقه در برابر cron هر دقیقه‌ای —
سی اجرای ازدست‌رفته، بسیار فراتر از drift و مکث کانتینر، و روشن‌کنندهٔ خرابی cron) و هر سه مصرف‌کننده
از همان می‌خوانند؛ پیام PASS هم از خود ثابت ساخته می‌شود. بازتولید پیش از اصلاح:

```sh
grep -n '93600' bin/preflight.php                      # 26h
grep -n 'heartbeatMaxAge = ' src/Operations/HostDiagnostics.php   # 600 (10m)
grep -n 'چند دقیقه' docs/DEPLOY-GUIDE-FA.md             # "a few minutes"
```

مرز: انتخاب ۳۰ دقیقه یک تصمیم عملیاتی است، نه نتیجهٔ سنجش روی میزبان واقعی؛ اگر cron هاست کندتر از
هر دقیقه اجرا می‌شود، عدد باید آگاهانه و در همین یک جا بازتنظیم شود. `CronHeartbeatDatabaseTest`
کرانه‌ها را قفل می‌کند (دقیقاً ۱۸۰۰ ثانیه تازه، ۱۸۰۱ ثانیه کهنه).

## حوزه‌هایی که بررسی و پاک یافت شدند

- **احراز هویت ingest**: مقایسهٔ secret با `hash_equals`، دستگاه محدود به یک store، ردکردن
  `revoked_at`، Bearer معتبرِ نامعتبر که هرگز به کوکی/legacy برنمی‌گردد، و `replication_auth_bypass`
  که `Config::validate` فقط در `development/testing` می‌پذیرد (`src/Service/IngestService.php:69`).
- **fencing نویسنده**: مقایسهٔ epoch و device پیش از همهٔ بررسی‌های شکلی (CLOUD-008) و در همان
  تراکنشِ قفلِ ردیف store.
- **OTP**: سهمیهٔ اعلان تأییدشده، `max_attempts` با `SELECT … FOR UPDATE` (اثبات‌شده در PR #47:
  ۴۰ کد غلط هم‌زمان = دقیقاً ۳ تلاش)، idempotency با کلید یکتا (PR #48: ۲۰ درخواست هم‌زمان = یک
  پیامک، پس از اصلاح deadlock)، سقف شماره‌ها در روز به ازای دستگاه.
- **session**: توکن ۴۳ کاراکتری تصادفی، ذخیرهٔ HMAC-SHA256 با pepper، انقضا با `expires_at > now`،
  ابطال صریح، توکن تازه در هر ورود (بدون fixation)، کوکی `HttpOnly; SameSite=Strict` و
  `Secure` بیرون از دمو.
- **مرزهای اختیار**: `CustomerAuth::invoice()` با `customer_phone` محدود می‌شود؛ پنل مسیر جدا با
  Basic auth و محدودکنندهٔ per-peer **پیش از** بررسی رمز؛ گارد دمو فقط peer محلی/خصوصی و پنل فقط
  از loopback یا همان host؛ `trusted_proxies` فقط برای محدودکننده‌های public/customer.
- **اعتبارسنجی ورودی**: عمق JSON ۶۴، بازهٔ عدد صحیح، نرمال‌سازی UUID، الگوی E.164 برای تلفن، کد
  عددی با طول پیکربندی، device با الگوی ۴۳ کاراکتری، `reason` حداکثر ۲۵۵، POST پنل حداکثر ۴۰۹۶ بایت.
- **SQL و XSS**: همهٔ کوئری‌ها پارامتری‌اند؛ تنها درج رشته‌ای نام جدول‌های نرخ‌سنجی است که از یک
  نقشهٔ ثابت می‌آید (`MariaDbGateway::tableFor`). خروجی HTML از یک مسیر escape می‌گذرد و پنل CSP با
  nonce دارد.

## بار (نماینده، همان اجراهای CI)

| سنجش | نتیجهٔ ثبت‌شده | مرز |
|---|---|---|
| public burst: بودجهٔ ۱۰/دقیقه، ۴۰ درخواست هم‌زمان | دقیقاً ۱۰ سرو، ۳۰ × ۴۲۹ با `Retry-After`، صفر ۵xx | loopback، runner مشترک |
| جعل `X-Forwarded-For` مقابل بودجه | دقیقاً ۱۰ سرو (هدر سطل نمی‌سازد) | پروکسی افزاینده فرض شده |
| چرخش نشانی با یک Bearer | دقیقاً ۱۰ خواندن (بودجهٔ session) | همان |
| ۴۰ کد غلط هم‌زمان OTP | دقیقاً ۳ تلاش، چالش مصرف‌نشده | همان |
| یک کلید idempotency، ۲۰ درخواست | یک ۲۰۱، ۱۹ `DUPLICATE`، یک ردیف چالش | همان |
| یک batch، ۲۰ تحویل هم‌زمان | یک `ACCEPTED`، ۱۹ `DUPLICATE`، watermark +۱ | همان |
| throughput با ۴ زنجیرهٔ مستقل | ≈۴۲۵ batch پذیرفته‌شده در ثانیه، بالاترین p95 ۲۲ms | نه php-fpm، نه plan E1 |
| admin با ۱ و ۴ worker | میانهٔ سری ≈۵۳ms (هزینهٔ bcrypt)، p95 ۲۶۹→۱۶۲ms | همان |

فرمان‌ها همان‌هایی هستند که به‌صورت مرحله‌های CI در `.github/workflows/ci.yml` اجرا می‌شوند
(`tools/dev/load-*.py`); اجرای این PR (که با شماره و URL در توضیح PR آمده) همهٔ آن‌ها را دوباره روی
همین هد اجرا می‌کند و آزمون‌های بالا در مرحلهٔ PHPUnit آن سبز شده‌اند.

## آنچه ادعا نمی‌شود

میزبان واقعی، php-fpm، HTTPS/پروکسی واقعی، پیامک واقعی، مهاجم توزیع‌شده با peerهای متعدد،
penetration test و ظرفیت plan E1 — هیچ‌کدام سنجیده نشده‌اند. `PO-OWN-1..4` دست‌نخورده می‌ماند.
