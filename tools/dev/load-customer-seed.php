<?php

declare(strict_types=1);

/**
 * Synthetic seed for the local customer-API read load test (PHP-B / P-34).
 *
 * Writes a temporary config with customer authentication ENABLED for the local read-only
 * benchmark, seeds ONE synthetic store + invoice + customer session, and prints one JSON
 * line the Python driver reads. Refuses anything but an isolated local demo/TEST database,
 * so it can never touch owner or production data.
 *
 *   php tools/dev/load-customer-seed.php /tmp/load-config.php [read-limit-per-minute] [otp]
 *
 * An `admin` mode prepares the admin-page benchmark (PASSWORD_HASH of a synthetic password plus the
 * highest configurable per-peer budget), used by tools/dev/load-admin.py.
 *
 * An `ingest` mode prepares the device-authenticated ingest benchmark instead (the ingest budget is
 * raised, otherwise a single store would be 429'd after 120 requests and the number would measure
 * nothing). See tools/dev/load-ingest-auth.py.
 *
 * The optional `otp` mode prepares the OTP verify benchmark instead of the read benchmark: the
 * OTP IP budgets are raised (otherwise every request after the 20th would be a 429 and the
 * measurement would say nothing about the verify path), the SMS transport is the FAKE dry-run
 * Faraz adapter, and one synthetic delivered announcement is seeded so `issue` is allowed.
 *
 * The optional third argument sets the customer read budget for BOTH buckets (0 = disabled,
 * the latency baseline). A high value keeps the limiter active without ever tripping, which is
 * how the P-34 "what does the throttle cost" measurement is taken.
 *
 * Every value here is FAKE (TEST-… / placeholder phone and UUIDs). No SMS is sent.
 */

use Kandoo\Cloud\Config;
use Kandoo\Cloud\Customer\OtpSecrets;
use Kandoo\Cloud\Database;
use Kandoo\Cloud\Store\MariaDbGateway;

if (PHP_SAPI !== 'cli' || count($argv) < 2 || count($argv) > 5) { exit(2); }
require dirname(__DIR__, 2).'/src/bootstrap.php';

try {
    $config = Config::load()->all();
    $name = $config['db']['name'];
    if (!in_array($config['db']['host'], ['127.0.0.1', 'localhost'], true)
        || !(($config['env'] === 'testing' && str_starts_with($name, 'TEST_'))
            || ($config['env'] === 'demo' && preg_match('/^kandoo_demo_[0-9a-f]{12}$/D', $name) === 1))) {
        throw new RuntimeException('Not an isolated local demo/test database');
    }
    // Synthetic-only policy values; the read budget comes from argv[2] (default 0 = off), while
    // enforcement itself is proven in tests/Unit/CustomerReadLimitDatabaseTest.php.
    $readLimit = isset($argv[2]) ? (int) $argv[2] : 0;
    if ($readLimit < 0 || $readLimit > 100000000) { throw new RuntimeException('Invalid read limit'); }
    $otpMode = ($argv[3] ?? '') === 'otp';
    $ingestMode = ($argv[3] ?? '') === 'ingest';
    // Throughput needs independent chains: one writer chain is serial by contract, so measuring
    // "batches per second" from a single store measures the contract, not the server.
    $parallelMode = ($argv[3] ?? '') === 'ingest-multi';
    $parallelStores = 0;
    if ($parallelMode) {
        $parallelStores = max(2, min(8, (int) ($argv[4] ?? 4)));
        $config['ingest_rate_limit_per_minute'] = 1000000;
        $ingestMode = true; // reuse the cleanup + config path
    }
    $adminMode = ($argv[3] ?? '') === 'admin';
    // Burst mode: a small public budget makes "exactly N allowed, the rest 429" checkable by hand.
    // limit-proxy: same budget, but the direct peer is a trusted reverse proxy, so the limiter keys on
    // the right-most X-Forwarded-For entry instead of on the proxy itself.
    $proxyMode = ($argv[3] ?? '') === 'limit-proxy';
    $limitMode = ($argv[3] ?? '') === 'limit' || $proxyMode;
    $publicLimit = 10;
    if ($limitMode) {
        $config['public_rate_limit_per_minute'] = $publicLimit;
    }
    if ($proxyMode) {
        $config['trusted_proxies'] = ['127.0.0.1'];
    }
    $adminPassword = null;
    if ($adminMode) {
        // Synthetic only; the password never leaves this temp config and the harness process.
        $adminPassword = 'TEST-only-admin-load-password-'.bin2hex(random_bytes(6));
        $config['admin_password_hash'] = password_hash($adminPassword, PASSWORD_DEFAULT);
        $config['admin_rate_limit_per_minute'] = 1000; // the configured maximum
    }
    if ($ingestMode) {
        // One store, so the per-store ingest budget must not become the thing being measured.
        $config['ingest_rate_limit_per_minute'] = 1000000;
    }
    $config['customer_auth'] = [
        'enabled' => true, 'code_length' => 6, 'code_ttl_seconds' => 300, 'max_attempts' => 3,
        'codes_per_announcement' => 2, 'issue_window_seconds' => 900, 'max_issues_per_window' => 3,
        'session_ttl_seconds' => 3600, 'device_numbers_per_day' => 3, 'device_ttl_seconds' => 2592000,
        'issue_ip_limit_per_minute' => $otpMode ? 1000000 : 10,
        'verify_ip_limit_per_minute' => $otpMode ? 1000000 : 20,
        'read_ip_limit_per_minute' => $readLimit, 'read_session_limit_per_minute' => $readLimit,
        'otp_pepper' => 'TEST-only-synthetic-load-pepper-0123456789',
        'telegram_url' => null,
    ];
    // limit-read: a small per-SESSION read budget and a huge per-peer one, with the direct peer trusted
    // as a reverse proxy — so a harness can rotate peers and still be limited, which is the point:
    // a stolen session must not multiply its budget by changing address.
    $sessionLimitMode = ($argv[3] ?? '') === 'limit-read';
    $sessionLimit = 10;
    if ($sessionLimitMode) {
        $config['customer_auth']['read_ip_limit_per_minute'] = $readLimit > 0 ? $readLimit : 1000;
        $config['customer_auth']['read_session_limit_per_minute'] = $sessionLimit;
        $config['trusted_proxies'] = ['127.0.0.1'];
    }
    $store = '11111111-1111-4111-8111-111111111111';
    $extraStores = [];
    if ($parallelMode) {
        for ($i = 0; $i < $parallelStores; $i++) {
            $extraStores[] = \Kandoo\Cloud\Support\RandomToken::uuidV4();
        }
    }
    $invoice = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $phone = '+989120000001';
    $token = OtpSecrets::sessionToken();

    $db = new Database($config);
    $gateway = new MariaDbGateway($db);
    $gateway->seedStore(['store_id' => $store, 'active_writer_device_id' => $store, 'active_writer_epoch' => 1,
        'accepted_through_seq' => 0, 'entry_count' => 0, 'head_entry_hash' => null, 'projection_version' => 0]);
    $gateway->seedProjection([
        'public_token' => 'TESTLOADCUSTOMERTOKEN1234567',
        'public_token_hash' => hash('sha256', 'TESTLOADCUSTOMERTOKEN1234567'),
        'digital_invoice_id' => $invoice, 'invoice_id' => $invoice, 'store_id' => $store,
        'store_name' => 'TEST Load Store', 'display_number' => 3, 'lifecycle_status' => 'ISSUED',
        'issued_at' => '2026-01-02 03:04:05', 'issued_payload' => '{}',
        'issued_content_sha256' => str_repeat('d', 64), 'payable_rials' => 99000,
        'line_items' => '[]', 'customer_phone' => $phone,
    ]);
    if ($parallelMode) {
        foreach ($extraStores as $extraStore) {
            $gateway->seedStore(['store_id' => $extraStore, 'active_writer_device_id' => $extraStore,
                'active_writer_epoch' => 1, 'accepted_through_seq' => 0, 'entry_count' => 0,
                'head_entry_hash' => null, 'projection_version' => 0]);
        }
    }
    $pdo = $db->pdo();
    if ($parallelMode) {
        // Every chain in this run must start from an empty log for its own store.
        foreach (array_merge([$store], $extraStores) as $chainStore) {
            $pdo->prepare('DELETE FROM cloud_batches WHERE store_id = ?')->execute([$chainStore]);
            $pdo->prepare('DELETE FROM cloud_entries WHERE store_id = ?')->execute([$chainStore]);
        }
    }
    if ($ingestMode) {
        // The ingest harness reuses this ONE fixed store id. The CI job's database is shared with
        // the other synthetic steps, so leftover cloud_entries rows from any earlier run would
        // collide on (store_id, operation_seq) the moment seedStore resets the watermark to 0.
        $pdo->prepare('DELETE FROM cloud_batches WHERE store_id = ?')->execute([$store]);
        $pdo->prepare('DELETE FROM cloud_entries WHERE store_id = ?')->execute([$store]);
    }
    $pdo->exec('DELETE FROM customer_read_rate_buckets');
    if ($limitMode) {
        // A bucket left over from an earlier step in the same minute would deny requests this run
        // expects to be allowed.
        $pdo->exec('DELETE FROM public_rate_buckets');
    }
    $insert = $pdo->prepare('INSERT INTO cloud_customer_sessions (token_hash,phone,expires_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE phone=VALUES(phone), expires_at=VALUES(expires_at)');
    $insert->execute([OtpSecrets::sessionHash($token), $phone, time() + 1800]);

    if ($otpMode) {
        // One delivered announcement makes the phone eligible for a code; the dry-run adapter
        // records the request instead of sending it, so no real SMS can leave this machine.
        $config['faraz_sms'] = ['enabled' => true, 'dry_run' => true, 'api_key' => 'TEST-LOAD-KEY',
            'line_number' => 'TEST-LOAD-LINE', 'announcement_pattern' => 'TEST-LOAD-ANNOUNCEMENT',
            'otp_pattern' => 'TEST-LOAD-OTP'];
        $pdo->prepare('DELETE FROM cloud_otp_challenges')->execute();
        $pdo->prepare('DELETE FROM cloud_sms_announcements WHERE phone = ?')->execute([$phone]);
        $pdo->prepare('INSERT INTO cloud_sms_announcements (announcement_id,store_id,invoice_id,phone,delivered_at) VALUES (?,?,?,?,?)')
            ->execute([\Kandoo\Cloud\Support\RandomToken::uuidV4(), $store, $invoice, $phone, time()]);
        $pdo->exec('DELETE FROM cloud_customer_phones');
    }

    $code = "<?php\n// GENERATED by tools/dev/load-customer-seed.php — FAKE synthetic load config, never committed.\nreturn ".var_export($config, true).";\n";
    if (file_put_contents($argv[1], $code, LOCK_EX) === false) { throw new RuntimeException('Cannot write temporary config'); }
    @chmod($argv[1], 0600);
    echo json_encode(['config' => $argv[1], 'token' => $token, 'store' => $store, 'invoice' => $invoice,
        'phone' => $phone, 'otp' => $otpMode, 'ingest' => $ingestMode, 'admin' => $adminMode,
        'parallel_stores' => $extraStores, 'admin_password' => $adminPassword,
        // The customer session bearer and the invoice's public token are different secrets; harnesses
        // that fetch /i/{token} need the second one.
        'public_token' => 'TESTLOADCUSTOMERTOKEN1234567',
        'public_limit' => $limitMode ? $publicLimit : null,
        'session_limit' => $sessionLimitMode ? $sessionLimit : null],
        JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Customer load seed refused: isolated local demo/TEST database required.'.PHP_EOL);
    exit(1);
}
