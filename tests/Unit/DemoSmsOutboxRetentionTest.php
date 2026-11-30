<?php

declare(strict_types=1);

namespace Kandoo\Cloud\Tests\Unit;

use Kandoo\Cloud\Demo\DemoSms;
use Kandoo\Cloud\Support\FixedClock;
use Kandoo\Cloud\Tests\Support\DbTestCase;

/**
 * The demo kit runs on the owner's PC without cron, so the local outbox is pruned on write instead.
 * Every outbox row carries a phone number; keeping them forever is personal data with no purpose.
 */
final class DemoSmsOutboxRetentionTest extends DbTestCase
{
    public function testWritingAMessageDropsOutboxRowsOlderThanThirtyDays(): void
    {
        $db = $this->db();
        $pdo = $db->pdo();
        $pdo->exec('DELETE FROM cloud_demo_sms_outbox');
        $now = 2000000000;
        $old = $now - 40 * 86400;
        $recent = $now - 86400;
        $insert = $pdo->prepare('INSERT INTO cloud_demo_sms_outbox (message_id,phone,kind,body,created_at) VALUES (?,?,?,?,?)');
        $insert->execute(['11111111-1111-4111-8111-111111111111', '+989120000001', 'otp', 'TEST old', $old]);
        $insert->execute(['22222222-2222-4222-8222-222222222222', '+989120000002', 'otp', 'TEST recent', $recent]);

        $dir = sys_get_temp_dir().'/demo-sms-retention-'.bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($dir, 0700));
        try {
            $config = self::$config;
            $config['env'] = 'demo';
            $config['base_url'] = 'http://192.168.1.5:8080';
            $config['faraz_sms'] = ['enabled' => false];
            $adapter = new DemoSms($config, $db, new FixedClock($now), $dir);
            $this->assertTrue($adapter->sendCode('+989120000003', '123456'));

            $rows = $pdo->query('SELECT phone, created_at FROM cloud_demo_sms_outbox ORDER BY created_at')->fetchAll();
            $this->assertCount(2, $rows, 'the 40-day-old row must be gone and the 1-day-old row kept');
            $this->assertSame('+989120000002', $rows[0]['phone']);
            $this->assertSame('+989120000003', $rows[1]['phone']);
            $this->assertSame($now, (int) $rows[1]['created_at']);
        } finally {
            $pdo->exec('DELETE FROM cloud_demo_sms_outbox');
            if (is_file($dir.'/sms.log')) { unlink($dir.'/sms.log'); }
            rmdir($dir);
        }
    }
}
