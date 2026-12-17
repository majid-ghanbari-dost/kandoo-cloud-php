<?php

declare(strict_types=1);

namespace Kandoo\Cloud\Tests\Unit;

use Kandoo\Cloud\Customer\CustomerAuth;
use Kandoo\Cloud\Customer\InvoiceBadges;
use Kandoo\Cloud\Customer\OtpSecrets;
use Kandoo\Cloud\Kernel;
use Kandoo\Cloud\Store\MariaDbGateway;
use Kandoo\Cloud\Support\FixedClock;
use Kandoo\Cloud\Tests\Support\DbTestCase;

/**
 * PRODUCT-LOGIC §5, last bullet — after login the customer sees all invoices of the number
 * grouped by store with badges (paid / balance due / new) and a "new invoice from <store>"
 * banner; the JSON list carries the same.
 *
 * What is pinned here:
 *  - a money badge comes only from the balance the Hub *recorded*; no recorded balance means no
 *    money badge (the Cloud never computes amounts);
 *  - "new" is decided by a first-view row that the *detail* route writes, never the list;
 *  - the banner names each store once, however many invoices are unopened;
 *  - opening someone else's invoice is a 404 and records nothing;
 *  - the first view wins, so reopening never rewrites the timestamp.
 *
 * All fixtures are synthetic and live only in the test database.
 */
final class CustomerInvoiceBadgesDatabaseTest extends DbTestCase
{
    private const ALPHA = '11111111-1111-4111-8111-111111111111';
    private const BETA = '22222222-2222-4222-8222-222222222222';
    private const PAID = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    private const OWED = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    private const UNKNOWN = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
    private const FOREIGN = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
    private const PHONE = '+989120000001';
    private const OTHER_PHONE = '+989120000002';

    public function testBadgesGroupingBannerAndFirstView(): void
    {
        $db = $this->db(); $pdo = $db->pdo();
        foreach (['cloud_customer_invoice_views', 'cloud_customer_sessions', 'cloud_customer_devices', 'cloud_customer_device_numbers'] as $table) { $pdo->exec('DELETE FROM '.$table); }
        $gateway = new MariaDbGateway($db); $gateway->reset();
        $gateway->seedStore(['store_id'=>self::ALPHA, 'active_writer_device_id'=>self::ALPHA, 'active_writer_epoch'=>1, 'accepted_through_seq'=>0, 'entry_count'=>0, 'head_entry_hash'=>null, 'projection_version'=>0]);
        $gateway->seedStore(['store_id'=>self::BETA, 'active_writer_device_id'=>self::BETA, 'active_writer_epoch'=>1, 'accepted_through_seq'=>0, 'entry_count'=>0, 'head_entry_hash'=>null, 'projection_version'=>0]);
        $seed = static function (string $invoice, string $store, string $name, int $display, string $issuedAt, int $payable, ?int $balance, string $phone) use ($gateway): void {
            $gateway->seedProjection(['public_token'=>'TESTTOKEN'.$invoice, 'public_token_hash'=>hash('sha256', 'TESTTOKEN'.$invoice),
                'digital_invoice_id'=>$invoice, 'invoice_id'=>$invoice, 'store_id'=>$store, 'store_name'=>$name,
                'display_number'=>$display, 'lifecycle_status'=>'ISSUED', 'issued_at'=>$issuedAt, 'issued_payload'=>'{}',
                'issued_content_sha256'=>str_repeat('a', 64), 'payable_rials'=>$payable, 'line_items'=>'[]',
                'customer_phone'=>$phone, 'remaining_balance'=>$balance]);
        };
        // Newest first in the list: PAID, OWED, UNKNOWN. Only PAID and OWED carry a recorded balance.
        $seed(self::PAID, self::ALPHA, 'TEST Alpha', 11, '2026-01-05 10:00:00', 25000, 0, self::PHONE);
        $seed(self::OWED, self::ALPHA, 'TEST Alpha', 12, '2026-01-04 10:00:00', 90000, 5000, self::PHONE);
        $seed(self::UNKNOWN, self::BETA, 'TEST Beta', 13, '2026-01-03 10:00:00', 7000, null, self::PHONE);
        $seed(self::FOREIGN, self::ALPHA, 'TEST Alpha', 14, '2026-01-02 10:00:00', 1000, 0, self::OTHER_PHONE);

        $settings = ['enabled'=>true, 'code_length'=>6, 'code_ttl_seconds'=>300, 'max_attempts'=>3, 'codes_per_announcement'=>2,
            'issue_window_seconds'=>900, 'max_issues_per_window'=>3, 'session_ttl_seconds'=>3600,
            'otp_pepper'=>'TEST-only-synthetic-otp-pepper-0123456789', 'telegram_url'=>null];
        $clock = new FixedClock(1767323045);
        $auth = new CustomerAuth($settings, $db, $clock);
        // A live remembered session, inserted directly: the OTP login itself is covered elsewhere
        // (CustomerFlowDatabaseTest); this test is about what the list shows afterwards.
        $token = str_repeat('A', 43);
        $pdo->prepare('INSERT INTO cloud_customer_sessions (token_hash, phone, expires_at) VALUES (?,?,?)')
            ->execute([OtpSecrets::sessionHash($token), self::PHONE, 1767323045 + 3600]);
        $config = self::$config; $config['customer_auth'] = $settings;
        $kernel = new Kernel($config, $gateway, $clock, $auth);

        // 0) Without the opt-in the list body is exactly the shape the accepted vectors pin, so an
        //    existing client sees no change; this pins that promise in both directions.
        $plain = json_decode($kernel->handle(new \Kandoo\Cloud\Http\Request('GET', '/v1/customer/invoices', ['authorization'=>'Bearer '.$token]))->body(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['stores'], array_keys($plain));
        $this->assertSame(['store_id', 'store_name', 'invoices'], array_keys($plain['stores'][0]));
        $this->assertSame(['invoice_id', 'display_number'], array_keys($plain['stores'][0]['invoices'][0]));

        // 1) JSON list: grouped by store, badges from the recorded balance only, banner data.
        $list = $kernel->handle(new \Kandoo\Cloud\Http\Request('GET', '/v1/customer/invoices', ['authorization'=>'Bearer '.$token], ['include'=>'badges']));
        $this->assertSame(200, $list->status());
        $body = json_decode($list->body(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(2, $body['stores']);
        $alpha = $body['stores'][0];
        $this->assertSame(self::ALPHA, $alpha['store_id']);
        $this->assertSame(2, $alpha['new_invoice_count']);
        $this->assertSame([self::PAID, self::OWED], array_column($alpha['invoices'], 'invoice_id'));
        $this->assertSame([InvoiceBadges::PAID, InvoiceBadges::NEW], $alpha['invoices'][0]['badges']);
        $this->assertSame([InvoiceBadges::BALANCE_DUE, InvoiceBadges::NEW], $alpha['invoices'][1]['badges']);
        $this->assertSame(self::BETA, $body['stores'][1]['store_id']);
        // No recorded balance, so no money badge is invented for it.
        $this->assertSame([InvoiceBadges::NEW], $body['stores'][1]['invoices'][0]['badges']);
        $this->assertSame(['TEST Alpha', 'TEST Beta'], $body['new_from_stores']);

        // 2) The page shows the same content as words.
        $page = $kernel->handle(new \Kandoo\Cloud\Http\Request('GET', '/account/invoices', ['cookie'=>'kandoo_session='.$token]));
        $this->assertSame(200, $page->status());
        $this->assertStringContainsString('فاکتور جدید از', $page->body());
        $this->assertStringContainsString('پرداخت‌شده', $page->body());
        $this->assertStringContainsString('مانده بدهی', $page->body());
        $this->assertStringContainsString('<h2>TEST Alpha</h2>', $page->body());
        $this->assertStringContainsString('<h2>TEST Beta</h2>', $page->body());

        // 3) Another customer's invoice: 404, and nothing is recorded.
        $foreign = $kernel->handle(new \Kandoo\Cloud\Http\Request('GET', '/v1/customer/invoices/'.self::ALPHA.'/'.self::FOREIGN, ['authorization'=>'Bearer '.$token]));
        $this->assertSame(404, $foreign->status());
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM cloud_customer_invoice_views')->fetchColumn());

        // 4) Opening an invoice clears its "new" badge and keeps the other store's banner.
        $open = $kernel->handle(new \Kandoo\Cloud\Http\Request('GET', '/v1/customer/invoices/'.self::ALPHA.'/'.self::PAID, ['authorization'=>'Bearer '.$token]));
        $this->assertSame(200, $open->status());
        $after = json_decode($kernel->handle(new \Kandoo\Cloud\Http\Request('GET', '/v1/customer/invoices', ['authorization'=>'Bearer '.$token], ['include'=>'badges']))->body(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([InvoiceBadges::PAID], $after['stores'][0]['invoices'][0]['badges']);
        $this->assertSame(1, $after['stores'][0]['new_invoice_count']);
        $this->assertSame(['TEST Alpha', 'TEST Beta'], $after['new_from_stores']);
        $firstView = (int) $pdo->query('SELECT first_viewed_at FROM cloud_customer_invoice_views')->fetchColumn();
        $this->assertSame(1767323045, $firstView);

        // 5) Reopening later keeps the first view (idempotent), and the page no longer says "new".
        $clock->set(1767324000);
        $this->assertSame(200, $kernel->handle(new \Kandoo\Cloud\Http\Request('GET', '/account/invoices/'.self::ALPHA.'/'.self::PAID, ['cookie'=>'kandoo_session='.$token]))->status());
        $this->assertSame(1767323045, (int) $pdo->query('SELECT first_viewed_at FROM cloud_customer_invoice_views')->fetchColumn());
        $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM cloud_customer_invoice_views')->fetchColumn());
    }

    public function testBadgeRulesArePureAndNeedARecordedBalance(): void
    {
        $this->assertSame([InvoiceBadges::PAID], InvoiceBadges::forRow(['remaining_balance'=>0, 'first_viewed_at'=>1]));
        $this->assertSame([InvoiceBadges::PAID], InvoiceBadges::forRow(['remaining_balance'=>-500, 'first_viewed_at'=>1]));
        $this->assertSame([InvoiceBadges::BALANCE_DUE], InvoiceBadges::forRow(['remaining_balance'=>1, 'first_viewed_at'=>1]));
        $this->assertSame([], InvoiceBadges::forRow(['remaining_balance'=>null, 'first_viewed_at'=>1]));
        $this->assertSame([InvoiceBadges::NEW], InvoiceBadges::forRow(['remaining_balance'=>null, 'first_viewed_at'=>null]));
        $this->assertSame(['A', 'B'], InvoiceBadges::newStores([
            ['store_name'=>'A', 'first_viewed_at'=>null],
            ['store_name'=>'A', 'first_viewed_at'=>null],
            ['store_name'=>'B', 'first_viewed_at'=>null],
            ['store_name'=>'C', 'first_viewed_at'=>1750000000],
        ]));
    }
}
