<?php

declare(strict_types=1);

namespace Kandoo\Cloud\Tests\Unit;

use PDO;
use Kandoo\Cloud\Database;
use Kandoo\Cloud\Tests\Support\DbTestCase;

/**
 * P-15 retention coverage: every table in the live schema must be classified as either pruned or
 * deliberately kept. A new migration that adds a table without a retention decision is exactly how
 * a database grows forever — this test turns that into a red build instead of a surprise in year two.
 *
 * "Pruned" is not taken on trust either: the table name must appear in the pruning code, so the
 * classification cannot drift into a comment that describes software nobody wrote.
 */
final class RetentionCoverageTest extends DbTestCase
{
    /** Deleted by bin/cron.php through src/Retention/Cleanup.php, pruneRateBuckets or DemoSms. */
    private const PRUNED = [
        'cloud_otp_challenges',          // expired challenges, after the retention interval
        'cloud_customer_sessions',       // expired sessions
        'cloud_otp_idempotency_locks',   // key metadata, after the longer retention interval
        'cloud_customer_device_numbers', // device-number history older than the TTL
        'public_rate_buckets',
        'ingest_rate_buckets',
        'customer_issue_rate_buckets',
        'customer_verify_rate_buckets',
        'customer_read_rate_buckets',
        'admin_rate_buckets',
        'cloud_demo_sms_outbox',         // pruned in DemoSms::write (the demo kit has no cron), 30 days
    ];

    /** Kept on purpose, with the reason each one is kept. */
    private const RETAINED = [
        'cloud_stores' => 'replication head state; deleting it orphans the log',
        'cloud_entries' => 'append-only replication log (PM ruling: never pruned)',
        'cloud_batches' => 'replay fingerprints (PM ruling: never pruned)',
        'cloud_replication_devices' => 'writer registrations, needed to fence stale writers',
        'public_invoices' => 'the invoice itself; the customer may open the link for years',
        'cloud_customer_phones' => 'customer identity; minimization is an owner/legal review (RETENTION-P-15)',
        'cloud_customer_devices' => 'customer identity; same review',
        'cloud_sms_announcements' => 'delivery evidence for confirmed announcements (PM ruling)',
        'cloud_sms_delivery_requests' => 'delivery evidence, including uncertain sends (PM ruling)',
        'cloud_sms_cost_log' => 'money: per-send cost records feed the owner billing view',
        'cloud_admin_events' => 'audit trail (PM ruling: never pruned)',
        'cloud_admin_state' => 'single-row kill switch / admin enablement state',
        'cloud_cron_heartbeat' => 'single-row liveness marker for the setup hub',
        'cloud_customer_invoice_views' => 'when the customer first opened each invoice (§5 "new" mark); one small row per opened invoice, removed with the invoice by the cascade — pruning it would resurrect old invoices as new',
    ];

    public function testEveryTableIsClassifiedAsPrunedOrDeliberatelyRetained(): void
    {
        $actual = $this->tableNames();
        $classified = array_merge(self::PRUNED, array_keys(self::RETAINED));
        $unclassified = array_values(array_diff($actual, $classified));
        $stale = array_values(array_diff($classified, $actual));

        $this->assertSame([], $unclassified,
            'A migration added a table with no retention decision. Add it to PRUNED (and prune it) or to '
            .'RETAINED with the reason: '.implode(', ', $unclassified));
        $this->assertSame([], $stale,
            'Retention list names a table the schema does not have: '.implode(', ', $stale));

        // A pruned table must be named by the code that prunes it.
        $sources = '';
        foreach (['src/Retention/Cleanup.php', 'src/Store/MariaDbGateway.php', 'src/Demo/DemoSms.php'] as $file) {
            $sources .= (string) file_get_contents(dirname(__DIR__, 2).'/'.$file);
        }
        foreach (self::PRUNED as $table) {
            $this->assertStringContainsString($table, $sources,
                $table.' is listed as pruned but no pruning code names it');
        }
    }

    /** @return list<string> */
    private function tableNames(): array
    {
        $names = [];
        /** @var PDO $pdo */
        $pdo = (new Database(self::$config))->pdo();
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $name) {
            $name = (string) $name;
            if ($name !== 'schema_migrations') {
                $names[] = $name;
            }
        }
        sort($names);
        return $names;
    }
}
