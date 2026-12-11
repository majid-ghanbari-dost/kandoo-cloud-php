<?php

declare(strict_types=1);

namespace Kandoo\Cloud\Customer;

use Kandoo\Cloud\Http\Html;
use Kandoo\Cloud\Http\PeerAddress;
use Kandoo\Cloud\Http\Request;
use Kandoo\Cloud\Http\Response;
use Kandoo\Cloud\Store\StoreGateway;
use Kandoo\Cloud\Support\Clock;
use Kandoo\Cloud\Support\RandomToken;

/** Private pages and OTP API. No token, code or phone is logged. */
final class CustomerPages
{
    /** @param list<string> $trustedProxies validated reverse-proxy addresses (empty = direct peer only) */
    public function __construct(private array $config, private CustomerAuth $auth, private bool $legalGate = false, private ?StoreGateway $gateway = null, private ?Clock $clock = null, private bool $demo = false, private array $trustedProxies = []) {}

    public function handle(Request $request): Response
    {
        if (!($this->config['enabled'] ?? false)) { return Response::emptyBody(404); }
        $path = $request->path(); $method = $request->method();
        if ($method === 'POST') {
            $api = str_starts_with($path, '/v1/customer/otp/');
            $scope = ($path === '/account/login' || $path === '/v1/customer/otp/challenges') ? 'customer_issue'
                : (($path === '/account/verify' || preg_match('#^/v1/customer/otp/challenges/[^/]+/verify$#D', $path) === 1) ? 'customer_verify' : null);
            // Same uniform throttle answer as the read paths: a 429 without `Retry-After` told the
            // client to back off but not for how long.
            if ($scope !== null && !$this->allowIp($request, $scope)) { return $this->tooMany($api); }
        }
        // PRODUCT-LOGIC §2 + §5: a capability link the customer already holds must survive the login.
        // Without a session the answer is the same for a valid, unknown or malformed link — opening a
        // link never says whether it exists — and only a shape-valid token is remembered, in an
        // HttpOnly, SameSite=Strict cookie with a short life. With a session the link opens its own
        // invoice, or answers the usual uniform 404.
        if (preg_match('#^/account/link/([^/]+)$#D', $path, $link) === 1) {
            if ($method !== 'GET') { return Response::emptyBody(405, ['Allow' => 'GET']); }
            if (!$this->allowReadIp($request)) { return $this->tooMany(false); }
            $token = $link[1];
            $session = $this->cookie($request, 'kandoo_session');
            $phone = $this->auth->phoneForToken($session);
            if ($phone === null) {
                $headers = ['Location' => '/account/login', 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'];
                if (RandomToken::hasValidShape($token)) { $headers['Set-Cookie'] = $this->pendingLinkCookie($token); }
                return new Response(303, $headers);
            }
            if (!$this->allowReadSession($session)) { return $this->tooMany(false); }
            $row = $this->auth->invoiceByPublicToken($token);
            if ($row === null || (string) ($row['customer_phone'] ?? '') !== $phone) {
                return Response::emptyBody(404, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
            }
            return new Response(303, ['Location' => self::invoicePath((string) $row['store_id'], (string) $row['invoice_id']),
                'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
        }
        if ($path === '/account/login' && $method === 'GET') {
            if ($this->auth->phoneForToken($this->cookie($request, 'kandoo_session')) !== null) {
                return new Response(303, ['Location' => '/account/invoices', 'Cache-Control' => 'no-store']);
            }
            $csrf = $this->cookie($request, 'kandoo_csrf');
            if (preg_match('/^[A-Za-z0-9_-]{43}$/D', $csrf) !== 1) { $csrf = OtpSecrets::sessionToken(); }
            $key = OtpSecrets::sessionToken();
            return $this->page('<h1>ورود مشتری</h1><form method="post" action="/account/login"><label>شمارهٔ موبایل با پیش‌شمارهٔ بین‌المللی <input name="phone" required autocomplete="tel"></label><input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="key" value="'.$key.'"><button>دریافت کد</button></form>', 200, ['Set-Cookie' => 'kandoo_csrf='.$csrf.'; Path=/account; Max-Age='.($this->config['device_ttl_seconds'] ?? 2592000).$this->cookieSecurity().' HttpOnly; SameSite=Strict']);
        }
        if ($path === '/account/login' && $method === 'POST') {
            $form = $this->form($request);
            if (!$this->validCsrf($request, $form)) { return Response::emptyBody(403, ['Cache-Control' => 'no-store']); }
            $result = $this->auth->issue($form['phone'] ?? '', $form['key'] ?? '', $this->cookie($request, 'kandoo_csrf'));
            if (in_array($result['status'], ['OTP_SENT', 'DUPLICATE'], true)) {
                return $this->page('<h1>تأیید کد</h1><form method="post" action="/account/verify"><label>کد <input name="code" inputmode="numeric" required autocomplete="one-time-code"></label><input type="hidden" name="challenge" value="'.self::e($result['challenge_id']).'"><input type="hidden" name="csrf" value="'.self::e($form['csrf']).'"><button>ورود</button></form>');
            }
            if ($result['status'] === 'TELEGRAM') { return $this->telegram(); }
            return $this->page('<p>درخواست ورود انجام نشد.</p>', $result['status'] === 'UNAVAILABLE' ? 503 : 400);
        }
        if ($path === '/account/verify' && $method === 'POST') {
            $form = $this->form($request);
            if (!$this->validCsrf($request, $form)) { return Response::emptyBody(403, ['Cache-Control' => 'no-store']); }
            $result = $this->auth->verify($form['challenge'] ?? '', $form['code'] ?? '', $this->cookie($request, 'kandoo_csrf'));
            if ($result['status'] !== 'OK') {
                if ($this->auth->challengeLocked($form['challenge'] ?? '', $this->cookie($request, 'kandoo_csrf'))) { return $this->telegram(); }
                return $this->page('<h1>کد معتبر نیست</h1><p>کد نادرست یا منقضی شده است.</p><a href="/account/login">بازگشت به ورود</a>', 400);
            }
            // The remembered link only ever lands on an invoice that belongs to the number that just
            // verified; for any other number it is a no-op and the customer goes to the list as before.
            $landing = self::afterLoginLocation($this->auth->invoiceByPublicToken($this->cookie($request, 'kandoo_pending_link')), $this->auth->phoneForToken($result['token']) ?? '');
            return new Response(303, ['Location' => $landing, 'Cache-Control' => 'no-store', 'Set-Cookie' => 'kandoo_session='.$result['token'].'; Path=/account; Max-Age='.$this->config['session_ttl_seconds'].$this->cookieSecurity().' HttpOnly; SameSite=Strict']);
        }
        if ($path === '/account/logout' && $method === 'POST') {
            $form = $this->form($request);
            if (!$this->validCsrf($request, $form)) { return Response::emptyBody(403, ['Cache-Control' => 'no-store']); }
            $this->auth->revokeSession($this->cookie($request, 'kandoo_session'));
            return new Response(303, ['Location' => '/account/login', 'Cache-Control' => 'no-store', 'Set-Cookie' => 'kandoo_session=; Path=/account; Max-Age=0'.$this->cookieSecurity().' HttpOnly; SameSite=Strict']);
        }
        if ($path === '/account/telegram' && $method === 'GET') { return $this->telegram(); }
        // Session resume for native clients: validates a stored Bearer without exposing invoices,
        // the phone or any token material. Same independent read throttle as the lists.
        if ($path === '/v1/customer/session' && $method === 'GET') {
            if (!$this->allowReadIp($request)) { return $this->tooMany(true); }
            $token = $this->bearer($request);
            $expires = $this->auth->sessionExpiry($token);
            if ($expires === null) { return $this->jsonError(401, 'UNAUTHENTICATED'); }
            if (!$this->allowReadSession($token)) { return $this->tooMany(true); }
            return Response::json(200, ['status' => 'VALID', 'expires_at' => $expires], ['Cache-Control' => 'no-store']);
        }
        $nativeRead = $method === 'GET' && ($path === '/v1/customer/invoices' || preg_match('#^/v1/customer/invoices/([^/]+)/([^/]+)$#D', $path) === 1);
        $pageRead = $method === 'GET' && ($path === '/account/invoices' || preg_match('#^/account/invoices/([^/]+)/([^/]+)$#D', $path) === 1);
        // Independent direct-peer read budget: bounds token guessing and DB work before any lookup.
        if (($nativeRead || $pageRead) && !$this->allowReadIp($request)) { return $this->tooMany($nativeRead); }
        if ($method === 'GET' && ($path === '/account/invoices' || preg_match('#^/account/invoices/([^/]+)/([^/]+)$#D', $path, $m) === 1)) {
            $sessionCookie = $this->cookie($request, 'kandoo_session');
            $phone = $this->auth->phoneForToken($sessionCookie);
            if ($phone === null) { return new Response(303, ['Location' => '/account/login', 'Cache-Control' => 'no-store']); }
            if (!$this->allowReadSession($sessionCookie)) { return $this->tooMany(false); }
            if ($path === '/account/invoices') {
                $html = '';
                $all = $this->auth->invoices($phone);
                $groups = [];
                foreach ($all as $row) { $groups[$row['store_id']][] = $row; }
                if ($groups === []) { $html .= self::emptyState(); } else { $html .= '<h1>فاکتورهای من</h1>'; }
                // §5: "new invoice from <store>" — stores with an invoice this customer never opened.
                foreach (InvoiceBadges::newStores($all) as $storeName) {
                    $html .= '<p class="new-invoice-banner">فاکتور جدید از <b>'.self::e($storeName).'</b></p>';
                }
                foreach ($groups as $rows) {
                    $html .= '<section><h2>'.self::e((string)$rows[0]['store_name']).'</h2><ul>';
                    foreach ($rows as $row) {
                        $html .= '<li><a href="/account/invoices/'.self::e($row['store_id']).'/'.self::e($row['invoice_id']).'">فاکتور شماره '.self::e((string)$row['display_number']).'</a>';
                        foreach (InvoiceBadges::forRow($row) as $badge) {
                            $html .= ' <span class="badge badge-'.self::e($badge).'">'.self::e(self::badgeLabel($badge)).'</span>';
                        }
                        $html .= '</li>';
                    }
                    $html .= '</ul></section>';
                }
                $csrf = $this->cookie($request, 'kandoo_csrf');
                $headers = [];
                if (preg_match('/^[A-Za-z0-9_-]{43}$/D', $csrf) !== 1) {
                    $csrf = OtpSecrets::sessionToken();
                    $headers['Set-Cookie'] = 'kandoo_csrf='.$csrf.'; Path=/account; Max-Age='.($this->config['device_ttl_seconds'] ?? 2592000).$this->cookieSecurity().' HttpOnly; SameSite=Strict';
                }
                $html .= '<form method="post" action="/account/logout"><input type="hidden" name="csrf" value="'.self::e($csrf).'"><button>خروج از این دستگاه</button></form>';
                return $this->page($html, 200, $headers, $groups === [] ? 'empty' : '');
            }
            $row = $this->auth->invoice($phone, $m[1], $m[2]);
            if ($row === null) { return Response::emptyBody(404, ['Cache-Control' => 'no-store']); }
            if ($this->legalGate) { return Response::emptyBody(503, ['Cache-Control' => 'no-store']); }
            // §5: opening the invoice is what clears its "new" badge; the list never does.
            $this->auth->markViewed($phone, $m[1], $m[2]);
            return Response::html(200, Html::renderCustomerInvoicePage($row), ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
        }
        if ($path === '/v1/customer/session' && $method === 'DELETE') {
            $token = $this->bearer($request);
            if ($this->auth->phoneForToken($token) === null) { return $this->jsonError(401,'UNAUTHENTICATED'); }
            $this->auth->revokeSession($token);
            return Response::json(200, ['status'=>'REVOKED'], ['Cache-Control'=>'no-store']);
        }
        // Native clients use the same random, expiring, revocable customer session as the browser.
        if ($method === 'GET' && ($path === '/v1/customer/invoices' || preg_match('#^/v1/customer/invoices/([^/]+)/([^/]+)$#D', $path, $nativeInvoice) === 1)) {
            $token = $this->bearer($request);
            $phone = $this->auth->phoneForToken($token);
            if ($phone === null) { return $this->jsonError(401, 'UNAUTHENTICATED'); }
            if (!$this->allowReadSession($token)) { return $this->tooMany(true); }
            if ($path !== '/v1/customer/invoices') {
                $row = $this->auth->invoice($phone, $nativeInvoice[1], $nativeInvoice[2]);
                if ($row === null) { return $this->jsonError(404, 'NOT_FOUND'); }
                if ($this->legalGate) { return $this->jsonError(503, 'LEGAL_COPY_UNAVAILABLE'); }
                $this->auth->markViewed($phone, $nativeInvoice[1], $nativeInvoice[2]);
                $items = json_decode((string)$row['line_items'], true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($items)) { throw new \UnexpectedValueException('Invalid recorded invoice lines'); }
                $safeItems = [];
                foreach ($items as $item) {
                    if (!is_array($item)) { throw new \UnexpectedValueException('Invalid recorded invoice line'); }
                    $safeItems[] = ['product_name'=>$item['product_name'] ?? '',
                        'quantity_millis'=>$item['quantity_millis'] ?? 0,
                        'unit_price_rials'=>$item['unit_price_rials'] ?? 0,
                        'line_total_rials'=>$item['line_total_rials'] ?? 0];
                }
                $invoice = ['store_id'=>$row['store_id'], 'invoice_id'=>$row['invoice_id'],
                    'store_name'=>$row['store_name'], 'display_number'=>(int)$row['display_number'],
                    'lifecycle_status'=>$row['lifecycle_status'], 'issued_at'=>\Kandoo\Cloud\Service\PublicInvoiceService::formatIssuedAtIso((string)$row['issued_at']),
                    'payable_rials'=>(int)$row['payable_rials'], 'line_items'=>$safeItems];
                foreach (['customer_name','currency_unit','remaining_balance'] as $key) {
                    if (($row[$key] ?? null) !== null) { $invoice[$key] = $key === 'remaining_balance' ? (int)$row[$key] : $row[$key]; }
                }
                if (($row['payments'] ?? null) !== null) {
                    $payments=json_decode((string)$row['payments'],true,512,JSON_THROW_ON_ERROR);
                    if (!is_array($payments)) { throw new \UnexpectedValueException('Invalid recorded payments'); }
                    $invoice['payments']=array_map(static fn(array $payment): array => ['type'=>$payment['type'] ?? '', 'amount'=>$payment['amount'] ?? 0],$payments);
                }
                return Response::json(200, ['invoice'=>$invoice], ['Cache-Control'=>'no-store']);
            }
            // PRODUCT-LOGIC §5 badges are opt-in on the JSON list (`?include=badges`): the accepted
            // cross-lane vectors pin the current list body exactly, so a client asks for the new keys
            // instead of receiving a silent shape change. The page always shows them (§5 asks for it).
            $withBadges = $request->queryParam('include') === 'badges';
            $groups = []; $newStores = [];
            foreach ($this->auth->invoices($phone) as $row) {
                $store = $row['store_id'];
                $badges = InvoiceBadges::forRow($row);
                if (!isset($groups[$store])) {
                    $groups[$store] = $withBadges
                        ? ['store_id'=>$store, 'store_name'=>$row['store_name'], 'new_invoice_count'=>0, 'invoices'=>[]]
                        : ['store_id'=>$store, 'store_name'=>$row['store_name'], 'invoices'=>[]];
                }
                if ($withBadges && in_array(InvoiceBadges::NEW, $badges, true)) {
                    $groups[$store]['new_invoice_count']++;
                    if (!in_array((string)$row['store_name'], $newStores, true)) { $newStores[] = (string)$row['store_name']; }
                }
                $invoice = ['invoice_id'=>$row['invoice_id'], 'display_number'=>(int)$row['display_number']];
                if ($withBadges) {
                    $invoice['issued_at'] = \Kandoo\Cloud\Service\PublicInvoiceService::formatIssuedAtIso((string)$row['issued_at']);
                    $invoice['badges'] = $badges;
                    $invoice['lifecycle_status'] = (string) ($row['lifecycle_status'] ?? 'ISSUED');
                }
                $groups[$store]['invoices'][] = $invoice;
            }
            $body = ['stores'=>array_values($groups)];
            if ($withBadges) { $body['new_from_stores'] = $newStores; }
            return Response::json(200, $body, ['Cache-Control'=>'no-store']);
        }
        // JSON API uses explicit content type, no browser cookies, and exposes no CORS policy.
        if ($method === 'POST' && ($path === '/v1/customer/otp/challenges' || preg_match('#^/v1/customer/otp/challenges/([^/]+)/verify$#D', $path, $m) === 1)) {
            if (strtolower(trim(explode(';', $request->header('content-type') ?? '')[0])) !== 'application/json') { return $this->jsonError(400, 'INVALID'); }
            if (strlen($request->body()) > 4096) { return $this->jsonError(400, 'INVALID'); }
            $input = json_decode($request->body(), true);
            if (!is_array($input)) { return $this->jsonError(400, 'INVALID'); }
            if ($path === '/v1/customer/otp/challenges') {
                $out = $this->auth->issue(is_string($input['phone'] ?? null) ? $input['phone'] : '', $request->header('idempotency-key') ?? '', $request->header('x-kandoo-device') ?? '');
                $status = match ($out['status']) { 'OTP_SENT' => 201, 'DUPLICATE' => 200, 'RATE_LIMITED', 'TELEGRAM' => 429, 'CONFLICT', 'INCOMPLETE' => 409, 'UNAVAILABLE' => 503, default => 400 };
                return Response::json($status, $out, ['Cache-Control' => 'no-store']);
            }
            $out = $this->auth->verify($m[1], is_string($input['code'] ?? null) ? $input['code'] : '', $request->header('x-kandoo-device') ?? '');
            $status = match ($out['status']) { 'OK' => 200, 'UNAVAILABLE' => 503, default => 400 };
            return Response::json($status, $out, ['Cache-Control' => 'no-store']);
        }
        return Response::emptyBody(404);
    }

    private function cookieSecurity(): string { return $this->demo ? ';' : '; Secure;'; }

    /** Short-lived memory of the link the visitor arrived with; never read as a credential. */
    private const PENDING_LINK_TTL_SECONDS = 900;

    private function pendingLinkCookie(string $token): string
    {
        return 'kandoo_pending_link='.$token.'; Path=/account; Max-Age='.self::PENDING_LINK_TTL_SECONDS.$this->cookieSecurity().' HttpOnly; SameSite=Strict';
    }

    private static function invoicePath(string $store, string $invoice): string
    {
        return '/account/invoices/'.rawurlencode($store).'/'.rawurlencode($invoice);
    }

    /**
     * Landing path after a correct code: the linked invoice when it belongs to the number that just
     * verified, the list otherwise. Returns a moment later as a redirect, never as data.
     * @param array<string,mixed>|null $linked
     */
    private static function afterLoginLocation(?array $linked, string $phone): string
    {
        if ($linked === null || $phone === '' || (string) ($linked['customer_phone'] ?? '') !== $phone) { return '/account/invoices'; }
        return self::invoicePath((string) $linked['store_id'], (string) $linked['invoice_id']);
    }

    /** Bearer parser shared by every native customer route (43-char unpadded base64url). */
    private function bearer(Request $request): string
    {
        $authorization = (string) ($request->header('authorization') ?? '');
        return preg_match('/^Bearer ([A-Za-z0-9_-]{43})$/iD', $authorization, $match) === 1 ? $match[1] : '';
    }

    /**
     * Per-client read budget for the customer surface (P-34). 0 disables it, matching the
     * `public_rate_limit_per_minute` convention. The client address comes from `PeerAddress`:
     * the direct peer unless it is an explicitly configured trusted proxy, in which case the
     * right-most untrusted `X-Forwarded-For` hop is used (an untrusted peer cannot spoof it).
     */
    private function allowReadIp(Request $request): bool
    {
        $limit = (int) ($this->config['read_ip_limit_per_minute'] ?? 120);
        if ($limit < 1 || $this->gateway === null || $this->clock === null) { return true; }
        $peer = PeerAddress::effective($request, $this->trustedProxies);
        $key = 'ip:'.($peer !== '' ? $peer : 'unknown');
        return $this->gateway->rateHit('customer_read', hash_hmac('sha256', $key, (string) ($this->config['otp_pepper'] ?? '')), intdiv($this->clock->nowUnix(), 60) * 60, $limit);
    }

    /**
     * Per-session read budget: a stolen-but-valid Bearer cannot be replayed without limit.
     * Keyed by a digest of the presented token, so it also stops one peer fanning out over
     * many sessions while leaving other sessions on the same peer unaffected.
     */
    private function allowReadSession(string $token): bool
    {
        $limit = (int) ($this->config['read_session_limit_per_minute'] ?? 60);
        if ($limit < 1 || $this->gateway === null || $this->clock === null) { return true; }
        $key = 'session:'.$token;
        return $this->gateway->rateHit('customer_read', hash_hmac('sha256', $key, (string) ($this->config['otp_pepper'] ?? '')), intdiv($this->clock->nowUnix(), 60) * 60, $limit);
    }

    /** Uniform throttle answer; carries no invoice data and never reveals whether a bucket matched. */
    private function tooMany(bool $json): Response
    {
        if ($json) { return Response::json(429, ['status' => 'RATE_LIMITED'], ['Cache-Control' => 'no-store', 'Retry-After' => '60']); }
        return $this->page('<p>درخواست‌ها بیش از حد مجاز است؛ کمی بعد دوباره تلاش کنید.</p>', 429, ['Retry-After' => '60']);
    }

    private function allowIp(Request $request, string $scope): bool
    {
        // OTP issue/verify budget key; forwarded headers count only from a trusted proxy (P-34).
        if ($this->gateway === null || $this->clock === null) { return false; }
        $limit = $scope === 'customer_issue' ? ($this->config['issue_ip_limit_per_minute'] ?? 10) : ($this->config['verify_ip_limit_per_minute'] ?? 20);
        $peer = PeerAddress::effective($request, $this->trustedProxies);
        $key = hash_hmac('sha256', $peer !== '' ? $peer : 'unknown', $this->config['otp_pepper']);
        $window = intdiv($this->clock->nowUnix(), 60) * 60;
        return $this->gateway->rateHit($scope, $key, $window, $limit);
    }

    /** §5 badge wording. Final Persian wording is the designer's call (PRODUCT-LOGIC §11). */
    private static function badgeLabel(string $badge): string
    {
        return match ($badge) { InvoiceBadges::PAID => 'پرداخت‌شده', InvoiceBadges::BALANCE_DUE => 'مانده بدهی', InvoiceBadges::NEW => 'جدید', InvoiceBadges::REVOKED => 'باطل شده', InvoiceBadges::SUPERSEDED => 'جایگزین شده', default => $badge };
    }

    private static function emptyState(): string
    {
        return '<section class="empty-state"><svg width="36" height="36" viewBox="0 0 72 72" role="img" aria-label="کندو"><polygon points="36,4 63,20 63,52 36,68 9,52 9,20" fill="#F2A900"/><path d="M24 38l8 8 16-18" fill="none" stroke="#2B1D0E" stroke-width="6" stroke-linecap="round" stroke-linejoin="round"/></svg><h2>هنوز فاکتوری ندارید</h2><p>وقتی از یک فروشگاه کندو خرید کنید و شماره‌ی شما را ثبت کنند، فاکتور همین‌جا ظاهر می‌شود.</p></section>';
    }

    private function telegram(): Response
    {
        $url = $this->config['telegram_url'] ?? null;
        $content = '<section class="locked-state"><h1>ورود نیاز به پشتیبانی دارد</h1><p>درخواست قفل شده یا سهمیه کد تمام شده است. برای ادامه با پشتیبانی تلگرام تماس بگیرید.</p>';
        if (is_string($url)) { $content .= '<p><a rel="noopener noreferrer" href="'.self::e($url).'">تلگرام</a></p>'; }
        $content .= '</section>';
        return $this->page($content, 429, [], 'locked');
    }
    private function page(string $body, int $status = 200, array $headers = [], string $layout = ''): Response
    {
        $css = '@font-face{font-family:vazir;src:url(/assets/fonts/Vazirmatn-Regular.ttf)}*{box-sizing:border-box}body{margin:0;background:#FFF8E7;color:#2B1D0E;font-family:vazir,Tahoma,sans-serif;line-height:1.9}main{max-width:34rem;margin:5vh auto;padding:24px;background:#fff;border:1px solid #ead9b6;border-radius:16px}h1{font-size:1.35rem}label{display:block;font-weight:bold}input{display:block;width:100%;padding:12px;border:1px solid #d4bd91;border-radius:12px;font:inherit;direction:ltr}button{margin-top:16px;padding:12px 20px;background:#F2A900;color:#2B1D0E;border:0;border-radius:12px;font:inherit;font-weight:bold;cursor:pointer}a{color:#256B43}.state-header{background:#2B1D0E;color:#FFF8E7;padding:16px 20px;display:flex;justify-content:space-between;align-items:center;font-size:20px}.state-header span{font-size:13px;background:#F5E9C8;color:#2B1D0E;border-radius:12px;padding:4px 10px}.state-header+main{margin:16px auto}.empty-state{text-align:center;padding:32px 16px;border-radius:16px;background:#fff}.empty-state h2{font-size:18px;margin:10px 0}.empty-state p{font-size:14px;color:#5A4630}.state-logo{font-size:36px;color:#F2A900}.locked-state{border:2px solid #9A3B0A;border-radius:16px;padding:16px}.locked-state h1{color:#9A3B0A}.locked-state a{display:inline-block;background:#F2A900;color:#2B1D0E;padding:12px 20px;border-radius:10px;font-weight:bold}li{padding:10px;background:#F5E9C8;border-radius:16px;margin:8px 0}ul{list-style:none;padding:0}@media(max-width:600px){main{margin:16px;padding:20px}}';
        $heading = $layout === 'empty' ? 'فاکتورهای من' : ($layout === 'locked' ? 'ورود به کندو' : '');
        $header = $heading === '' ? '' : '<header class="state-header"><b>'.self::e($heading).'</b><span>نقش: مشتری</span></header>';
        return Response::html($status, '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>فاکتور دیجیتال کندو</title><style>'.$css.'</style></head><body>'.$header.'<main>'.$body.'</main></body></html>', array_merge(['Cache-Control'=>'no-store', 'Content-Security-Policy'=>"default-src 'none'; style-src 'unsafe-inline'; font-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'", 'Referrer-Policy'=>'no-referrer'], $headers));
    }
    private function form(Request $request): array
    {
        if (strlen($request->body()) > 4096) { return []; }
        parse_str($request->body(), $values);
        return array_filter($values, 'is_string');
    }
    private function validCsrf(Request $request, array $form): bool
    {
        $value = $form['csrf'] ?? ''; $cookie = $this->cookie($request, 'kandoo_csrf');
        return strlen($value) === 43 && strlen($cookie) === 43 && hash_equals($cookie, $value);
    }
    private function cookie(Request $request, string $name): string
    {
        foreach (explode(';', $request->header('cookie') ?? '') as $part) {
            $p = explode('=', trim($part), 2);
            if (count($p) === 2 && $p[0] === $name) { return $p[1]; }
        }
        return '';
    }
    private function jsonError(int $status, string $code): Response { return Response::json($status, ['status' => $code], ['Cache-Control'=>'no-store']); }
    private static function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
