<?php

declare(strict_types=1);

/**
 * Canary for the ingest write path (PHP-B / P-34).
 *
 * The kernel deliberately swallows throwables into the opaque INTERNAL_ERROR envelope (§7.3/U11) and
 * logs nothing (§6.6), so a failing accepted batch cannot be diagnosed from the wire. This script
 * builds ONE batch chained onto the store's current watermark and calls the SAME IngestService the
 * kernel builds, with the same config and headers.
 *
 * stdout, one JSON object (machine-readable for the load driver):
 *   {"ok":true,"status":200,"ack":{…}}            the write path accepted it
 *   {"ok":false,"error":"Class: message at file:line"}   it threw — the reason, instead of an envelope
 * stderr: the same in one human line.
 *
 * CLI only, synthetic values, no writes beyond what the request itself would do. Never expose it as
 * an HTTP endpoint.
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
    $current = $gateway->findStore($store);
    $startSeq = $current === null ? 0 : (int) $current['accepted_through_seq'];
    $startPrev = $current === null || $current['head_entry_hash'] === null ? '' : (string) $current['head_entry_hash'];
    $batch = IngestBatchFactory::build($store, $writer, $device, 1, 1, $startSeq, $startPrev)[0];
    $request = new Request('POST', '/v1/stores/' . $store . '/operation-batches', [
        'content-type' => 'application/json',
        'idempotency-key' => $batch['batch_id'],
        'x-kandoo-device-id' => $device,
        'x-kandoo-device-secret' => $secret,
    ], [], $batch['body']);
    $service = new IngestService($config, $gateway, new SystemClock());
    $response = $service->handle($store, $request);
    $ack = json_decode($response->body(), true);
    $payload = ['ok' => $response->status() === 200, 'status' => $response->status(), 'ack' => $ack];
    if ($response->status() !== 200) {
        $payload['body'] = substr($response->body(), 0, 300);
    }
} catch (Throwable $e) {
    $reason = $e::class . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
    if ($e->getPrevious() !== null) {
        $reason .= ' <- ' . $e->getPrevious()::class . ': ' . $e->getPrevious()->getMessage();
    }
    $payload = ['ok' => false, 'error' => substr($reason, 0, 700)];
}
echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL;
if ($payload['ok'] !== true) {
    fwrite(STDERR, 'diag: ' . ($payload['error'] ?? ('HTTP ' . $payload['status'] . ' ' . ($payload['body'] ?? ''))) . PHP_EOL);
    exit(1);
}
