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
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    foreach (['sms.log', 'config.php'] as $file) { if (is_file($dir.'/'.$file)) { unlink($dir.'/'.$file); } }
    rmdir($dir);
}
$login=file_get_contents('http://127.0.0.1:18083/account/login');
if (!str_contains($login,'ورود مشتری')) { throw new RuntimeException('Customer login page mismatch'); }
echo "P-23 public HTML/JSON and customer login page PASS; recorded v1.1 fields preserved.\n";
