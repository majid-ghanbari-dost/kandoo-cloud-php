<?php

declare(strict_types=1);
use Kandoo\Cloud\Config;
use Kandoo\Cloud\Database;
require dirname(__DIR__,2).'/src/bootstrap.php';
$config=Config::load()->all();
if ($config['env'] !== 'testing' || !str_starts_with($config['db']['name'],'TEST_') || !in_array($config['db']['host'],['127.0.0.1','localhost'],true)) { throw new RuntimeException('Not isolated local test DB'); }
$db=new Database($config);
$q=$db->pdo()->prepare('SELECT public_token, customer_name, currency_unit, remaining_balance FROM public_invoices WHERE store_id=? AND invoice_id=?');
$q->execute(['11111111-1111-4111-8111-111111111111','77777777-7777-4777-8777-777777777777']);
$row=$q->fetch();
if (!$row || $row['customer_name'] !== 'TEST customer' || $row['currency_unit'] !== 'toman' || (int)$row['remaining_balance'] !== 17) { throw new RuntimeException('Missing v1.1 projection'); }
$url='http://127.0.0.1:18083/i/'.rawurlencode($row['public_token']);
$html=file_get_contents($url); $json=file_get_contents($url.'?format=json'); $view=json_decode($json,true,512,JSON_THROW_ON_ERROR);
if (!str_contains($html,'TEST customer') || ($view['remaining_balance'] ?? null)!==17) { throw new RuntimeException('Public page mismatch'); }
// Real HTTP proof from the synthetic demo outbox, not a live SMS delivery.
if (getenv('KANDOO_BLOCK_REAL_SMS') !== '1') { throw new RuntimeException('SMS isolation required'); }
$demo=$config; $demo['env']='demo'; $demo['base_url']='http://127.0.0.1:18083'; $demo['faraz_sms']=['enabled'=>false];
$dir=sys_get_temp_dir().'/p36-outbox-'.bin2hex(random_bytes(8));
if (!mkdir($dir,0700)) { throw new RuntimeException('Cannot create synthetic outbox'); }
try {
    $clock=new \Kandoo\Cloud\Support\SystemClock();
    $sms=new \Kandoo\Cloud\Demo\DemoSms($demo,$db,$clock,$dir);
    $service=new \Kandoo\Cloud\Sms\AnnouncementService($db,$sms,$clock);
    $status=$service->send('dddddddd-dddd-4ddd-8ddd-dddddddddddd','11111111-1111-4111-8111-111111111111','77777777-7777-4777-8777-777777777777');
    if ($status !== 'ACCEPTED') { throw new RuntimeException('Synthetic announcement failed'); }
    $line=json_decode(trim((string)file_get_contents($dir.'/sms.log')),true,512,JSON_THROW_ON_ERROR);
    if (!str_ends_with((string)$line['body'],$url)) { throw new RuntimeException('Outbox URL mismatch'); }
    $fromOutbox=file_get_contents($url);
    if (!is_string($fromOutbox) || !str_contains($fromOutbox,'TEST customer') || !str_contains($fromOutbox,'class="brand-header"')) { throw new RuntimeException('Outbox public HTTP page mismatch'); }
    echo "P-36 synthetic demo outbox -> public invoice HTTP PASS; no live SMS.\n";
} finally { if (is_file($dir.'/sms.log')) { unlink($dir.'/sms.log'); } rmdir($dir); }
// Exercise the actual demo profile over the runner's private IPv4 interface, not loopback.
// This is still one CI machine and a Cloud-generated synthetic outbox, not a phone or Hub outbox.
$addresses = gethostbynamel(gethostname()) ?: [];
$lanIp = null;
foreach ($addresses as $candidate) {
    if (\Kandoo\Cloud\Demo\Lan::privateIp($candidate)) { $lanIp = $candidate; break; }
}
if ($lanIp === null) { throw new RuntimeException('No private IPv4 interface available for demo HTTP check'); }
$probe = stream_socket_server('tcp://'.$lanIp.':0', $errno, $error);
if ($probe === false) { throw new RuntimeException('Cannot reserve a synthetic demo port'); }
$port = (int) substr(strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);
$lanBase = 'http://'.$lanIp.':'.$port;
$demo['base_url'] = $lanBase;
$dir = sys_get_temp_dir().'/p36-lan-'.bin2hex(random_bytes(8));
if (!mkdir($dir, 0700)) { throw new RuntimeException('Cannot create private demo test directory'); }
$server = null;
$otherInvoice = \Kandoo\Cloud\Support\RandomToken::uuidV4();
try {
    $lanConfig = $dir.'/config.php';
    file_put_contents($lanConfig, "<?php\nreturn ".var_export($demo, true).";\n", LOCK_EX);
    chmod($lanConfig, 0600);
    $env = getenv(); $env['KANDOO_CONFIG'] = $lanConfig; $env['KANDOO_DEMO_DIR'] = $dir;
    $root = dirname(__DIR__, 2);
    $server = proc_open([PHP_BINARY, '-S', $lanIp.':'.$port, '-t', $root.'/public', $root.'/public/index.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $root, $env);
    if (!is_resource($server)) { throw new RuntimeException('Could not start synthetic demo server'); }
    $ready = false;
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $socket = @stream_socket_client('tcp://'.$lanIp.':'.$port, $errno, $error, 0.2);
        if ($socket !== false) { fclose($socket); $ready = true; break; }
        if (!proc_get_status($server)['running']) { break; }
        usleep(100000);
    }
    if (!$ready) { throw new RuntimeException('Synthetic demo server did not bind its private interface'); }
    $sms = new \Kandoo\Cloud\Demo\DemoSms($demo, $db, new \Kandoo\Cloud\Support\SystemClock(), $dir);
    $service = new \Kandoo\Cloud\Sms\AnnouncementService($db, $sms, new \Kandoo\Cloud\Support\SystemClock());
    if ($service->send('eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', '11111111-1111-4111-8111-111111111111', '77777777-7777-4777-8777-777777777777') !== 'ACCEPTED') {
        throw new RuntimeException('Synthetic LAN announcement failed');
    }
    $outbox = json_decode(trim((string) file_get_contents($dir.'/sms.log')), true, 512, JSON_THROW_ON_ERROR);
    $prefix = 'فاکتور نمایشی در کندو ثبت شد. ';
    if (!str_starts_with((string) ($outbox['body'] ?? ''), $prefix)) { throw new RuntimeException('Synthetic outbox body mismatch'); }
    $link = substr($outbox['body'], strlen($prefix));
    if ($link !== $lanBase.'/i/'.rawurlencode($row['public_token'])) { throw new RuntimeException('Synthetic outbox link mismatch'); }
    $context = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]);
    $page = file_get_contents($link, false, $context);
    if (!str_contains($http_response_header[0] ?? '', ' 200 ') || !is_string($page)
        || !str_contains($page, 'TEST customer') || !str_contains($page, 'class="brand-header"')) {
        throw new RuntimeException('Synthetic demo outbox link did not render the public page over private IPv4');
    }
    echo "P-36 demo-profile private IPv4 Cloud outbox -> HTTP 200 invoice page PASS (single CI host, synthetic; no real SMS).\n";

    // The outbox itself is not proof of delivery; explicit confirmation simulates the
    // local operator's demo decision before granting an OTP budget.
    if ($service->confirmDelivery('eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee') !== 'CONFIRMED') {
        throw new RuntimeException('Synthetic announcement confirmation failed');
    }
    $request = static function (string $path, ?array $form = null, string $cookie = '') use ($lanBase): array {
        $headers = ['Connection: close'];
        if ($cookie !== '') { $headers[] = 'Cookie: '.$cookie; }
        if ($form !== null) { $headers[] = 'Content-Type: application/x-www-form-urlencoded'; }
        $options = ['method' => $form === null ? 'GET' : 'POST', 'header' => implode("\r\n", $headers),
            'timeout' => 5, 'ignore_errors' => true, 'follow_location' => 0];
        if ($form !== null) { $options['content'] = http_build_query($form); }
        $body = file_get_contents($lanBase.$path, false, stream_context_create(['http' => $options]));
        if (!is_string($body)) { throw new RuntimeException('Synthetic customer HTTP request failed'); }
        return [$body, $http_response_header ?? []];
    };
    $value = static function (string $pattern, string $text): string {
        if (preg_match($pattern, $text, $match) !== 1) { throw new RuntimeException('Synthetic customer response missing expected field'); }
        return $match[1];
    };
    // PRODUCT-LOGIC §10: test first-party shell copy on synthetic fixtures only; never
    // constrain user-supplied store/customer/invoice text based on these labels.
    $assertCustomerShell = static function (string $html): void {
        if (!str_contains($html, '<html lang="fa" dir="rtl">')
            || !str_contains($html, 'فاکتور دیجیتال کندو')
            || str_contains($html, 'رسید') || str_contains($html, 'فاکتور رسمی')) {
            throw new RuntimeException('Synthetic customer shell does not match Persian RTL/product wording');
        }
    };
    $assertCustomerShell($page);
    $storeId = '11111111-1111-4111-8111-111111111111';
    $detailPath = '/account/invoices/'.$storeId.'/77777777-7777-4777-8777-777777777777';
    [, $anonymousHeaders] = $request($detailPath);
    if (!str_contains($anonymousHeaders[0] ?? '', ' 303 ')
        || !preg_grep('/^Location:\s*\/account\/login\s*$/i', $anonymousHeaders)) {
        throw new RuntimeException('Anonymous account detail did not redirect to login');
    }
    // A second, synthetic customer owns an issued invoice in the SAME store.
    // A random identity avoids colliding with any earlier test fixture.
    $otherToken = \Kandoo\Cloud\Support\RandomToken::generate();
    (new \Kandoo\Cloud\Store\MariaDbGateway($db))->seedProjection([
        'public_token'=>$otherToken, 'public_token_hash'=>hash('sha256', $otherToken),
        'digital_invoice_id'=>\Kandoo\Cloud\Support\RandomToken::uuidV4(),
        'invoice_id'=>$otherInvoice, 'store_id'=>$storeId, 'store_name'=>'TEST Store',
        'display_number'=>987, 'lifecycle_status'=>'ISSUED', 'issued_at'=>'2026-01-02 03:04:05',
        'issued_payload'=>'{}', 'issued_content_sha256'=>str_repeat('a', 64),
        'payable_rials'=>1000, 'line_items'=>'[]', 'customer_phone'=>'+989120000002',
        'customer_name'=>'TEST Other Customer',
    ]);
    [$loginPage, $loginHeaders] = $request('/account/login');
    if (!str_contains($loginHeaders[0] ?? '', ' 200 ')) { throw new RuntimeException('Synthetic login page failed'); }
    $assertCustomerShell($loginPage);
    $csrf = $value('/name="csrf" value="([A-Za-z0-9_-]+)"/', $loginPage);
    $key = $value('/name="key" value="([A-Za-z0-9_-]+)"/', $loginPage);
    $csrfCookie = $value('/^Set-Cookie:\s*(kandoo_csrf=[A-Za-z0-9_-]+)/mi', implode("\n", $loginHeaders));
    [$verifyPage, $verifyHeaders] = $request('/account/login', ['phone'=>'+989120000001', 'csrf'=>$csrf, 'key'=>$key], $csrfCookie);
    if (!str_contains($verifyHeaders[0] ?? '', ' 200 ')) { throw new RuntimeException('Synthetic OTP issue failed'); }
    $challenge = $value('/name="challenge" value="([a-f0-9-]+)"/', $verifyPage);
    $lines = file($dir.'/sms.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $otpLine = json_decode((string) end($lines), true, 512, JSON_THROW_ON_ERROR);
    if (($otpLine['kind'] ?? '') !== 'otp') { throw new RuntimeException('Synthetic OTP not present in demo outbox'); }
    $code = $value('/([0-9]{6})$/', (string) ($otpLine['body'] ?? ''));
    [, $sessionHeaders] = $request('/account/verify', ['csrf'=>$csrf, 'challenge'=>$challenge, 'code'=>$code], $csrfCookie);
    if (!str_contains($sessionHeaders[0] ?? '', ' 303 ')
        || !preg_grep('/^Location:\s*\/account\/invoices\s*$/i', $sessionHeaders)) {
        throw new RuntimeException('Synthetic OTP verification did not redirect to invoices');
    }
    $sessionCookie = $value('/^Set-Cookie:\s*(kandoo_session=[A-Za-z0-9_-]+)/mi', implode("\n", $sessionHeaders));
    [$list, $listHeaders] = $request('/account/invoices', null, $csrfCookie.'; '.$sessionCookie);
    $otherPath = '/account/invoices/'.$storeId.'/'.$otherInvoice;
    if (!str_contains($listHeaders[0] ?? '', ' 200 ') || !str_contains($list, 'TEST Store') || !str_contains($list, $detailPath)) {
        throw new RuntimeException('Synthetic customer list did not group the issued invoice under its store');
    }
    if (str_contains($list, $otherInvoice) || str_contains($list, 'TEST Other Customer') || str_contains($list, 'فاکتور شماره 987')) {
        throw new RuntimeException('Synthetic customer list exposed another customer invoice');
    }
    [, $otherHeaders] = $request($otherPath, null, $csrfCookie.'; '.$sessionCookie);
    if (!str_contains($otherHeaders[0] ?? '', ' 404 ')) {
        throw new RuntimeException('Synthetic customer session could open another customer account detail');
    }
    $assertCustomerShell($list);
    [$detail, $detailHeaders] = $request($detailPath, null, $csrfCookie.'; '.$sessionCookie);
    if (!str_contains($detailHeaders[0] ?? '', ' 200 ') || !str_contains($detail, 'TEST customer')) {
        throw new RuntimeException('Synthetic customer invoice detail did not render');
    }
    $assertCustomerShell($detail);
    // A forged logout must not revoke the session; a valid logout must revoke the
    // server-side token, not merely clear the browser cookie. Reuse the old cookie
    // after logout to test that distinction without printing any secret.
    [, $forgedLogout] = $request('/account/logout', ['csrf'=>str_repeat('Z', 43)], $csrfCookie.'; '.$sessionCookie);
    if (!str_contains($forgedLogout[0] ?? '', ' 403 ')) {
        throw new RuntimeException('Synthetic logout accepted an invalid CSRF token');
    }
    [, $stillLoggedIn] = $request($detailPath, null, $csrfCookie.'; '.$sessionCookie);
    if (!str_contains($stillLoggedIn[0] ?? '', ' 200 ')) {
        throw new RuntimeException('Invalid logout unexpectedly revoked the synthetic session');
    }
    [, $logoutHeaders] = $request('/account/logout', ['csrf'=>$csrf], $csrfCookie.'; '.$sessionCookie);
    if (!str_contains($logoutHeaders[0] ?? '', ' 303 ')
        || !preg_grep('/^Location:\s*\/account\/login\s*$/i', $logoutHeaders)
        || !preg_grep('/^Set-Cookie:\s*kandoo_session=;.*Max-Age=0/i', $logoutHeaders)) {
        throw new RuntimeException('Synthetic logout did not clear the session cookie and redirect');
    }
    [, $staleHeaders] = $request($detailPath, null, $csrfCookie.'; '.$sessionCookie);
    if (!str_contains($staleHeaders[0] ?? '', ' 303 ')
        || !preg_grep('/^Location:\s*\/account\/login\s*$/i', $staleHeaders)) {
        throw new RuntimeException('Revoked synthetic session still accesses account detail');
    }
    echo "PRODUCT-LOGIC §5 synthetic HTTP logout: CSRF guard and server-side session revocation PASS.\n";
    echo "P-36 demo-profile HTTP OTP -> store-grouped list -> invoice detail PASS (synthetic; operator-confirmed announcement; no real SMS).\n";
    echo "PRODUCT-LOGIC §10 synthetic public/login/list/detail: Persian RTL and product wording PASS.\n";
    echo "PRODUCT-LOGIC §2/§5 synthetic account isolation: anonymous redirect and other customer 404 PASS.\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    $cleanup = $db->pdo()->prepare('DELETE FROM public_invoices WHERE store_id=? AND invoice_id=?');
    $cleanup->execute(['11111111-1111-4111-8111-111111111111', $otherInvoice]);
    foreach (['sms.log', 'config.php'] as $file) { if (is_file($dir.'/'.$file)) { unlink($dir.'/'.$file); } }
    rmdir($dir);
}
$login=file_get_contents('http://127.0.0.1:18083/account/login');
if (!str_contains($login,'ورود مشتری')) { throw new RuntimeException('Customer login page mismatch'); }
echo "P-23 public HTML/JSON and customer login page PASS; recorded v1.1 fields preserved.\n";
