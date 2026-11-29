<?php

declare(strict_types=1);

/**
 * Why did the ingest write path answer 500? (PHP-B / P-34 diagnostic)
 *
 * The kernel deliberately swallows throwables into the opaque INTERNAL_ERROR envelope (§7.3/U11) and
 * logs nothing (§6.6), so a failing accepted batch cannot be diagnosed from the wire. This script
 * calls the SAME IngestService the kernel builds, with the same config and headers, and prints the
 * exception class, message and origin instead of the envelope.
 *
 * It writes nothing except what the rejected request would have written, uses only synthetic values,
 * and must never be wired into a public endpoint — CLI only.
 *
 * Usage: php tools/dev/ingest-write-diag.php <store> <writer_device> <device> <device_secret>
 */

use Kandoo\Cloud\Config;
use Kandoo\Cloud\Database;
use Kandoo\Cloud\Http\Request;
use Kandoo\Cloud\Service\IngestService;
use Kandoo\Cloud\Store\MariaDbGateway;
use Kandoo\Cloud\Support\SystemClock;

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require __DIR__ . '/IngestBatchFactory.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if ($argc !== 5) {
    fwrite(STDERR, "Usage: php tools/dev/ingest-write-diag.php <store> <writer_device> <device> <device_secret>\n");
    exit(2);
}
[, $store, $writer, $device, $secret] = $argv;

try {
    $config = Config::load()->all();
    $gateway = new MariaDbGateway(new Database($config));
    $batch = IngestBatchFactory::build($store, $writer, $device, 1, 1)[0];
    $request = new Request('POST', '/v1/stores/' . $store . '/operation-batches', [
        'content-type' => 'application/json',
        'idempotency-key' => $batch['batch_id'],
        'x-kandoo-device-id' => $device,
        'x-kandoo-device-secret' => $secret,
    ], [], $batch['body']);
    $service = new IngestService($config, $gateway, new SystemClock());
    $response = $service->handle($store, $request);
    fwrite(STDERR, 'diag: service answered ' . $response->status() . ' ' . substr($response->body(), 0, 300) . PHP_EOL);
} catch (Throwable $e) {
    fwrite(STDERR, 'diag: ' . $e::class . ': ' . $e->getMessage()
        . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . PHP_EOL);
    if ($e->getPrevious() !== null) {
        fwrite(STDERR, 'diag previous: ' . $e->getPrevious()::class . ': ' . $e->getPrevious()->getMessage() . PHP_EOL);
    }
    exit(1);
}
