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
 * Every value is synthetic and clearly labelled; nothing here touches a database, a network or a
 * secret. Used by tools/dev/ingest-batch-maker.php and tools/dev/ingest-write-diag.php.
 */
final class IngestBatchFactory
{
    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * @return list<array{batch_id: string, body: string}>
     */
    public static function build(
        string $store,
        string $writer,
        string $device,
        int $perBatch,
        int $batches,
        int $startSeq = 0,
        string $startPrevious = '',
    ): array {
        $previous = $startPrevious !== '' ? $startPrevious : str_repeat('0', 64);
        $seq = $startSeq;
        $out = [];
        for ($b = 0; $b < $batches; $b++) {
            $entries = [];
            for ($i = 0; $i < $perBatch; $i++) {
                $seq++;
                $entry = [
                    'protocol_version' => '0',
                    'store_id' => $store,
                    'writer_device_id' => $writer,
                    'writer_epoch' => 1,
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
                $dto = Canonical::entryDto(Parser::parse((string) json_encode($entry, self::FLAGS)));
                $entry['request_hash'] = Canonical::requestHash($dto);
                $dto = Canonical::entryDto(Parser::parse((string) json_encode($entry, self::FLAGS)));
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
            $out[] = [
                'batch_id' => $batchId,
                'body' => (string) json_encode([
                    'batch_id' => $batchId,
                    'store_id' => $store,
                    'writer_device_id' => $writer,
                    'writer_epoch' => 1,
                    'entries' => $entries,
                ], self::FLAGS),
            ];
        }
        return $out;
    }
}
