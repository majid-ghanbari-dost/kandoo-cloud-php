<?php

declare(strict_types=1);

namespace Kandoo\Cloud\Tests\Unit;

use Kandoo\Cloud\Customer\CustomerAuth;
use Kandoo\Cloud\Customer\InvoiceBadges;
use Kandoo\Cloud\Customer\OtpSecrets;
use Kandoo\Cloud\Demo\DemoSms;
use Kandoo\Cloud\Http\Request;
use Kandoo\Cloud\Kernel;
use Kandoo\Cloud\Sms\AnnouncementService;
use Kandoo\Cloud\Store\MariaDbGateway;
use Kandoo\Cloud\Support\FixedClock;
use Kandoo\Cloud\Tests\Support\DbTestCase;

/**
 * PRODUCT-LOGIC §3 — "cancel and return are new events, never deletion or edit of the original".
 *
 * The contract keeps the public snapshot of a REVOKED or SUPERSEDED invoice and publishes its explicit
 * lifecycle status. That makes two things true of the PHP surface, and both were wrong until here:
 *
 *  - a cancelled sale is a *state*, not money: a recorded balance on a revoked invoice must not be
 *    shown as «مانده بدهی», and a cancellation is not a "new invoice from <store>";
 *  - a cancelled sale must not produce a new "your invoice is ready" message. The announcement path
 *    used to create a delivery request for it and, in the demo, strand the request as `uncertain`
 *    because no ISSUED row could supply the link.
 *
 * This test seeds the three states directly: how a revocation *arrives* is a contract question
 * (`docs/questions/Q-LIFECYCLE-ARRIVAL.md`), not something this lane may invent.
 */
final class CustomerLifecycleSurfaceDatabaseTest extends DbTestCase
{
    private const ALPHA = '11111111-1111-4111-8111-111111111111';
    private const BETA = '22222222-2222-4222-8222-222222222222';
    private const ISSUED = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    private const REVOKED = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    private const SUPERSEDED = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
    private const PHONE = '+989120000001';
    private const SESSION = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'; // 43 chars

    private const RESET = ['cloud_customer_invoice_views', 'cloud_customer_sessions', 'cloud_sms_announcements',
        'cloud_sms_delivery_requests', 'cloud_sms_cost_log', 'cloud_otp_challenges', 'cloud_customer_devices',
        'cloud_customer_device_numbers', 'cloud_otp_idempotency_locks', 'cloud_demo_sms_outbox',
        'customer_read_rate_buckets', 'customer_issue_rate_buckets', 'customer_verify_rate_buckets'];

    protected function tearDown(): void
    {
        if (static::$database !== null) {
            foreach (self::RESET as $table) { static::$database->pdo()->exec('DELETE FROM '.$table); }
        }
        parent::tearDown();
    }

    public function testCancelledAndReplacedInvoicesAreStatesNotMoney(): void
    {
        [$gateway, $kernel, $dir] = $this->seed();
        try {
            $list = json_decode($kernel->handle(new Request('GET', '/v1/customer/invoices',
                ['authorization'=>'Bearer '.self::SESSION], ['include'=>'badges']))->body(), true, 512, JSON_THROW_ON_ERROR);
            $byId = [];
            foreach ($list['stores'] as $store) { foreach ($store['invoices'] as $invoice) { $byId[$invoice['invoice_id']] = $invoice; } }
            $this->assertSame([InvoiceBadges::PAID, InvoiceBadges::NEW], $byId[self::ISSUED]['badges']);
            $this->assertSame('ISSUED', $byId[self::ISSUED]['lifecycle_status']);
            // A recorded balance of 5000 on a revoked invoice is history, not a debt to show.
            $this->assertSame([InvoiceBadges::REVOKED], $byId[self::REVOKED]['badges']);
            $this->assertSame('REVOKED', $byId[self::REVOKED]['lifecycle_status']);
            $this->assertSame([InvoiceBadges::SUPERSEDED], $byId[self::SUPERSEDED]['badges']);
            $this->assertSame('SUPERSEDED', $byId[self::SUPERSEDED]['lifecycle_status']);
            // Only the live invoice counts as new, so the banner never advertises a cancellation.
            $this->assertSame(['TEST Alpha'], $list['new_from_stores']);
            $this->assertSame(1, $list['stores'][0]['new_invoice_count']);
            $this->assertSame(0, $list['stores'][1]['new_invoice_count']);

            // The page says the same in words, and never shows a debt for the cancelled sale.
            $page = $kernel->handle(new Request('GET', '/account/invoices', ['cookie'=>'kandoo_session='.self::SESSION]));
            $this->assertSame(200, $page->status());
            $this->assertStringContainsString('باطل شده', $page->body());
            $this->assertStringContainsString('جایگزین شده', $page->body());
            $this->assertStringContainsString('پرداخت‌شده', $page->body());
            $this->assertStringNotContainsString('مانده بدهی', $page->body());
            $this->assertStringNotContainsString('فاکتور جدید از <b>TEST Beta</b>', $page->body());
        } finally { $this->cleanup($dir); }
    }

    public function testACancelledSaleIsNeverAnnounced(): void
    {
        [$gateway, $kernel, $dir] = $this->seed();
        try {
            $demo = ['env'=>'demo', 'faraz_sms'=>['enabled'=>false], 'base_url'=>'http://192.168.1.5:8080'];
            $sms = new DemoSms($demo, $this->db(), new FixedClock(1767323045), $dir);
            $service = new AnnouncementService($this->db(), $sms, new FixedClock(1767323045));
            foreach ([self::REVOKED => 'ffffffff-ffff-4fff-8fff-ffffffffffff', self::SUPERSEDED => 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee'] as $invoice => $request) {
                $this->assertSame('INVALID', $service->send($request, self::ALPHA, $invoice), $invoice);
            }
            $this->assertSame(0, (int) $this->db()->pdo()->query('SELECT COUNT(*) FROM cloud_sms_delivery_requests')->fetchColumn(),
                'a refused announcement must not leave a request row');
            $this->assertSame(0, (int) $this->db()->pdo()->query('SELECT COUNT(*) FROM cloud_sms_cost_log')->fetchColumn(),
                'a refused announcement must not reserve money');
            $this->assertSame(0, (int) $this->db()->pdo()->query('SELECT COUNT(*) FROM cloud_sms_announcements')->fetchColumn());
            $this->assertSame(0, $this->outboxLines($dir), 'a refused announcement must not write to the demo outbox');

            // Control: the live invoice of the same number is still announced exactly as before.
            $this->assertSame('ACCEPTED', $service->send('dddddddd-dddd-4ddd-8ddd-dddddddddddd', self::ALPHA, self::ISSUED));
            $this->assertSame(1, (int) $this->db()->pdo()->query('SELECT COUNT(*) FROM cloud_sms_delivery_requests')->fetchColumn());
            $this->assertSame(1, $this->outboxLines($dir));
        } finally { $this->cleanup($dir); }
    }

    public function testStateBadgesArePureAndReplaceTheMoneyBadge(): void
    {
        $this->assertSame(['revoked'], InvoiceBadges::forRow(['lifecycle_status'=>'REVOKED', 'remaining_balance'=>5000, 'first_viewed_at'=>1]));
        $this->assertSame(['superseded'], InvoiceBadges::forRow(['lifecycle_status'=>'SUPERSEDED', 'remaining_balance'=>null]));
        $this->assertSame(['paid', 'new'], InvoiceBadges::forRow(['lifecycle_status'=>'ISSUED', 'remaining_balance'=>0, 'first_viewed_at'=>null]));
        // The banner names live stores only: a cancellation is not something to act on.
        $this->assertSame(['Beta'], InvoiceBadges::newStores([
            ['store_name'=>'Alpha', 'first_viewed_at'=>null, 'lifecycle_status'=>'REVOKED'],
            ['store_name'=>'Beta', 'first_viewed_at'=>null, 'lifecycle_status'=>'ISSUED'],
        ]));
    }

    /** @return array{0: MariaDbGateway, 1: Kernel, 2: string} */
    private function seed(): array
    {
        $db = $this->db(); $pdo = $db->pdo();
        foreach (self::RESET as $table) { $pdo->exec('DELETE FROM '.$table); }
        $gateway = new MariaDbGateway($db); $gateway->reset();
        foreach ([self::ALPHA, self::BETA] as $store) {
            $gateway->seedStore(['store_id'=>$store, 'active_writer_device_id'=>$store, 'active_writer_epoch'=>1,
                'accepted_through_seq'=>0, 'entry_count'=>0, 'head_entry_hash'=>null, 'projection_version'=>0]);
        }
        $seed = static function (string $invoice, string $store, string $name, int $display, string $issuedAt, string $status, ?int $balance) use ($gateway): void {
            $gateway->seedProjection(['public_token'=>'TESTLIFECYCLE'.$invoice, 'public_token_hash'=>hash('sha256', 'TESTLIFECYCLE'.$invoice),
                'digital_invoice_id'=>$invoice, 'invoice_id'=>$invoice, 'store_id'=>$store, 'store_name'=>$name,
                'display_number'=>$display, 'lifecycle_status'=>$status, 'issued_at'=>$issuedAt, 'issued_payload'=>'{}',
                'issued_content_sha256'=>str_repeat('a', 64), 'payable_rials'=>25000, 'line_items'=>'[]',
                'customer_phone'=>self::PHONE, 'remaining_balance'=>$balance]);
        };
        $seed(self::ISSUED, self::ALPHA, 'TEST Alpha', 31, '2026-01-05 10:00:00', 'ISSUED', 0);
        $seed(self::REVOKED, self::BETA, 'TEST Beta', 32, '2026-01-04 10:00:00', 'REVOKED', 5000);
        $seed(self::SUPERSEDED, self::ALPHA, 'TEST Alpha', 33, '2026-01-03 10:00:00', 'SUPERSEDED', null);

        $settings = ['enabled'=>true, 'code_length'=>6, 'code_ttl_seconds'=>300, 'max_attempts'=>3, 'codes_per_announcement'=>2,
            'issue_window_seconds'=>900, 'max_issues_per_window'=>3, 'session_ttl_seconds'=>3600,
            'otp_pepper'=>'TEST-only-synthetic-otp-pepper-0123456789', 'telegram_url'=>null];
        $clock = new FixedClock(1767323045);
        $pdo->prepare('INSERT INTO cloud_customer_sessions (token_hash, phone, expires_at) VALUES (?,?,?)')
            ->execute([OtpSecrets::sessionHash(self::SESSION), self::PHONE, 1767323045 + 3600]);
        $config = self::$config; $config['customer_auth'] = $settings;
        $dir = sys_get_temp_dir().'/kandoo-lifecycle-'.bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        return [$gateway, new Kernel($config, $gateway, $clock, new CustomerAuth($settings, $db, $clock)), $dir];
    }

    /** Lines in the demo outbox; a missing file means "nothing was written", not an error. */
    private function outboxLines(string $dir): int
    {
        $file = $dir.'/sms.log';
        if (!is_file($file)) { return 0; }
        return count(file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
    }

    private function cleanup(string $dir): void
    {
        foreach (['sms.log', 'config.php'] as $file) { if (is_file($dir.'/'.$file)) { unlink($dir.'/'.$file); } }
        if (is_dir($dir)) { rmdir($dir); }
    }
}
