<?php

declare(strict_types=1);

namespace Kandoo\Cloud\Tests\Unit;

use Kandoo\Cloud\Json\Canonical;
use Kandoo\Cloud\Json\Parser;
use PHPUnit\Framework\TestCase;

/**
 * Guard for the load harness's batch builder (PHP-B / P-34).
 *
 * `tools/dev/IngestBatchFactory.php` exists so the write-path benchmark submits batches the service
 * will actually accept: the hashes must come from the same parse+canonicalize path, and the chain
 * must be contiguous. If either drifts, the harness still "runs" — every batch is simply rejected
 * and the number it reports is a number about rejections. These tests make that failure loud and
 * local instead of a red CI step with an opaque annotation.
 *
 * Synthetic values only; no database, no network.
 */
final class IngestBatchFactoryTest extends TestCase
{
    private const STORE = '11111111-1111-4111-8111-111111111111';
    private const WRITER = '11111111-1111-4111-8111-111111111111';
    private const DEVICE = '33333333-3333-4333-8333-333333333333';
    private const ZERO_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    /** @return list<array{batch_id:string,body:string}> */
    private function build(int $perBatch, int $batches, int $startSeq = 0, string $startPrevious = ''): array
    {
        require_once dirname(__DIR__, 2) . '/tools/dev/IngestBatchFactory.php';
        return \IngestBatchFactory::build(self::STORE, self::WRITER, self::DEVICE, $perBatch, $batches,
            $startSeq, $startPrevious);
    }

    /** @return array<string,mixed> */
    private function decode(string $body): array
    {
        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testEveryHashIsTheOneTheServiceWouldRecompute(): void
    {
        foreach ($this->build(2, 3) as $batch) {
            foreach ($this->decode($batch['body'])['entries'] as $entry) {
                $dto = Canonical::entryDto(Parser::parse((string) json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
                $this->assertSame(Canonical::requestHash($dto), $entry['request_hash']);
                $this->assertSame(Canonical::entryHash($dto), $entry['entry_hash']);
            }
        }
    }

    public function testTheChainIsContiguousAcrossAndInsideBatches(): void
    {
        $previous = self::ZERO_HASH;
        $expectedSeq = 1;
        foreach ($this->build(2, 3) as $batch) {
            $decoded = $this->decode($batch['body']);
            $this->assertSame(self::STORE, $decoded['store_id']);
            $this->assertSame(self::WRITER, $decoded['writer_device_id']);
            $this->assertSame(1, $decoded['writer_epoch']);
            foreach ($decoded['entries'] as $entry) {
                $this->assertSame($expectedSeq, $entry['operation_seq']);
                $this->assertSame($previous, $entry['previous_entry_hash']);
                $previous = $entry['entry_hash'];
                $expectedSeq++;
            }
        }
        $this->assertSame(7, $expectedSeq);
    }

    public function testAStartWatermarkIsHonoured(): void
    {
        $startPrevious = str_repeat('a', 64);
        $batches = $this->build(1, 1, 41, $startPrevious);
        $entry = $this->decode($batches[0]['body'])['entries'][0];
        $this->assertSame(42, $entry['operation_seq']);
        $this->assertSame($startPrevious, $entry['previous_entry_hash']);
    }

    public function testBatchIdsAreDistinctAndUsableAsIdempotencyKeys(): void
    {
        $batches = $this->build(1, 5);
        $ids = array_map(static fn (array $batch): string => $batch['batch_id'], $batches);
        $this->assertCount(5, array_unique($ids));
        foreach ($batches as $batch) {
            $this->assertSame($batch['batch_id'], $this->decode($batch['body'])['batch_id']);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-8[0-9a-f]{3}-[0-9a-f]{12}$/D', $batch['batch_id']);
        }
    }

    /**
     * The guard must be able to fail: a payload changed after hashing has to stop matching, or the
     * first two tests would pass no matter what the factory did.
     */
    public function testTamperingWithAPayloadBreaksTheHash(): void
    {
        $entry = $this->decode($this->build(1, 1)[0]['body'])['entries'][0];
        $tampered = $entry;
        $tampered['payload'] = ['store_name' => 'Synthetic Load Store', 'note' => 'changed after hashing'];
        $dto = Canonical::entryDto(Parser::parse((string) json_encode($tampered, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
        $this->assertNotSame($entry['request_hash'], Canonical::requestHash($dto));
    }
}
