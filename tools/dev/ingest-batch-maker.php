<?php

declare(strict_types=1);

use Kandoo\Cloud\Json\Canonical;
use Kandoo\Cloud\Json\Parser;

/**
 * Builds a chain of ACCEPTED operation batches for the ingest write-path benchmark (PHP-B / P-34).
 *
 * The hashes must come from the same code the service uses, so they are computed here through
 * Parser → Canonical::entryDto → requestHash/entryHash — a Python re-implementation would be a
 * different hash and every batch would be rejected with a mismatch.
 *
 * Emits JSON Lines, one object per batch: {"batch_id": “…”, "body": "<the exact JSON string>"}.
 * The chain is chained: each entry's previous_entry_hash is the previous entry's entry_hash, both
 * inside a batch and across batches. Nothing here touches a database, a network or a secret; every
 * value is synthetic and clearly labelled.
 *
 * Usage: php tools/dev/ingest-batch-maker.php <store> <writer_device> <device> <entries_per_batch> <batches> [start_seq] [start_prev_hash]
 */

require dirname(__DIR__, 2) . '/src/bootstrap.php';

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
$previous = (string) ($argv[7] ?? str_repeat('0', 64));
$perBatch = (int) $perBatch;
$batches = (int) $batches;
if ($perBatch < 1 || $perBatch > 50 || $batches < 1 || $batches > 500) {
    fwrite(STDERR, "entries_per_batch must be 1..50 and batches 1..500\n");
    exit(2);
}

$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
$epoch = 1;

for ($b = 0; $b < $batches; $b++) {
    $entries = [];
    for ($i = 0; $i < $perBatch; $i++) {
        $seq++;
        $entry = [
            'protocol_version' => '0',
            'store_id' => $store,
            'writer_device_id' => $writer,
            'writer_epoch' => $epoch,
            'operation_seq' => $seq,
            'previous_entry_hash' => $previous,
            'entry_hash' => '',
            'operation_id' => 'synthetic-load-op-' . $seq,
            'device_id' => $device,
            'operation_type' => 'invoice.draft_create',
            'base_version' => null,
            'request_hash' => '',
            'payload' => ['store_name' => 'Synthetic Load Store', 'note' => 'synthetic P-34 write-path load'],
            'outcome' => ['status' => 'SUCCEEDED'],
            'response_snapshot' => ['status' => 200],
            'hub_recorded_at' => '2026-01-02 03:04:05',
        ];
        $dto = Canonical::entryDto(Parser::parse((string) json_encode($entry, $flags)));
        $entry['request_hash'] = Canonical::requestHash($dto);
        $dto = Canonical::entryDto(Parser::parse((string) json_encode($entry, $flags)));
        $entry['entry_hash'] = Canonical::entryHash($dto);
        $previous = $entry['entry_hash'];
        $entries[] = $entry;
    }
    $batchId = sprintf(
        '%08x-%04x-4%03x-8%03x-%012x',
        random_int(0, 0xffffffff),
        random_int(0, 0xffff),
        random_int(0, 0xfff),
        random_int(0, 0xfff),
        random_int(0, 0xffffffffffff)
    );
    $body = (string) json_encode([
        'batch_id' => $batchId,
        'store_id' => $store,
        'writer_device_id' => $writer,
        'writer_epoch' => $epoch,
        'entries' => $entries,
    ], $flags);
    echo json_encode(['batch_id' => $batchId, 'body' => $body], $flags), PHP_EOL;
}
