<?php

declare(strict_types=1);

/**
 * Emits a chain of accepted operation batches for the ingest write-path benchmark (PHP-B / P-34).
 * JSON Lines, one object per batch: {"batch_id": "…", "body": "<the exact JSON string>"}.
 * The chain is chained across batches; see tools/dev/IngestBatchFactory.php for why it is PHP.
 *
 * Usage: php tools/dev/ingest-batch-maker.php <store> <writer_device> <device> <entries_per_batch> <batches> [start_seq] [start_prev_hash]
 */

require dirname(__DIR__, 2) . '/src/bootstrap.php';
require __DIR__ . '/IngestBatchFactory.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if ($argc < 6) {
    fwrite(STDERR, "Usage: php tools/dev/ingest-batch-maker.php <store> <writer_device> <device> <entries_per_batch> <batches> [start_seq] [start_prev_hash]\n");
    exit(2);
}
[, $store, $writer, $device, $perBatch, $batches] = $argv;
$seq = (int) ($argv[6] ?? 0);
$previous = (string) ($argv[7] ?? '');
$perBatch = (int) $perBatch;
$batches = (int) $batches;
if ($perBatch < 1 || $perBatch > 50 || $batches < 1 || $batches > 500) {
    fwrite(STDERR, "entries_per_batch must be 1..50 and batches 1..500\n");
    exit(2);
}

foreach (IngestBatchFactory::build($store, $writer, $device, $perBatch, $batches, $seq, $previous) as $batch) {
    echo json_encode($batch, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL;
}
