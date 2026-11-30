<?php

declare(strict_types=1);

namespace Kandoo\Cloud\Tests\Unit;

use PDO;
use Kandoo\Cloud\Database;
use Kandoo\Cloud\Store\MariaDbGateway;
use Kandoo\Cloud\Tests\Support\DbTestCase;

/**
 * Every rate-limit table must be pruned by cron, and pruning must stop exactly at the window edge.
 *
 * The table list is discovered from the schema (`*_rate_buckets`) instead of being copied from
 * `pruneRateBuckets()`: a seventh bucket family added by a later migration is then either pruned by
 * the existing loop or this test goes red. Surplus left-over rows keep the key alive forever, which
 * is a slow leak on shared hosting where nobody watches the table size.
 */
final class RateBucketPruneTest extends DbTestCase
{
    public function testPruneEmptiesEveryBucketFamilyAndKeepsTheCurrentWindow(): void
    {
        $db = $this->db();
        /** @var PDO $pdo */
        $pdo = $db->pdo();
        $gateway = new MariaDbGateway($db);

        $tables = $this->bucketTables($pdo);
        $this->assertGreaterThanOrEqual(6, count($tables),
            'expected at least the six known bucket families, saw: '.implode(', ', $tables));

        $current = 3000000000 - (3000000000 % 60);
        $old = $current - 120;
        foreach ($tables as $table) {
            $pdo->exec('DELETE FROM '.$table);
            $insert = $pdo->prepare("INSERT INTO $table (bucket_key, window_start, hits) VALUES (?,?,?)");
            $insert->execute(['TESTold'.$table, $old, 5]);
            $insert->execute(['TESTnow'.$table, $current, 5]);
        }

        $gateway->pruneRateBuckets($current);

        foreach ($tables as $table) {
            $stale = (int) $pdo->query("SELECT COUNT(*) FROM $table WHERE window_start < $current")->fetchColumn();
            $this->assertSame(0, $stale, $table.' kept a row from a closed window — not pruned by pruneRateBuckets()');
            $kept = (int) $pdo->query("SELECT COUNT(*) FROM $table WHERE window_start = $current")->fetchColumn();
            $this->assertSame(1, $kept, $table.' lost its current-window row — the limiter would reset mid-window');
        }
    }

    /** @return list<string> */
    private function bucketTables(PDO $pdo): array
    {
        $tables = [];
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $name) {
            $name = (string) $name;
            if (str_ends_with($name, '_rate_buckets')) {
                $tables[] = $name;
            }
        }
        sort($tables);
        return $tables;
    }
}
