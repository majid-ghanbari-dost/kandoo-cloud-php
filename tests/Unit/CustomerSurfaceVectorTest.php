<?php

declare(strict_types=1);

namespace Kandoo\Cloud\Tests\Unit;

use Kandoo\Cloud\Customer\CustomerAuth;
use Kandoo\Cloud\Customer\OtpSecrets;
use Kandoo\Cloud\Customer\OtpTransport;
use Kandoo\Cloud\Http\Request;
use Kandoo\Cloud\Kernel;
use Kandoo\Cloud\Store\MariaDbGateway;
use Kandoo\Cloud\Support\FixedClock;
use Kandoo\Cloud\Tests\Support\DbTestCase;

/**
 * Replay of docs/vectors/customer-surface-v1-2-proposed.json against the real customer surface.
 *
 * The file is a proposal for the client lane (C-AND-CUST), not a frozen contract, and this test says
 * so out loud. What it buys the project: the behaviour that already ships for PRODUCT-LOGIC §3 (a
 * declined sale is invisible) and §5 (grouped list, badges, the new-invoice banner, "new" cleared by
 * opening) is written down in a language-neutral file a C# double can replay, so the two lanes cannot
 * disagree silently.
 *
 * Comparison rule (documented in the file): objects are required subsets, arrays must have exactly the
 * same length and order with subsets inside, `absent` lists substrings that must not occur.
 */
final class CustomerSurfaceVectorTest extends DbTestCase
{
    private const RESET = ['cloud_customer_invoice_views', 'cloud_customer_sessions', 'cloud_sms_announcements',
        'cloud_sms_delivery_requests', 'cloud_otp_challenges', 'cloud_customer_devices', 'cloud_customer_device_numbers',
        'cloud_otp_idempotency_locks', 'customer_read_rate_buckets', 'customer_issue_rate_buckets', 'customer_verify_rate_buckets'];

    private const SESSION = 'SSSSSSSSSSSSSSSSSSSSSSSSSSSSSSSSSSSSSSSSSSS'; // 43 chars

    protected function tearDown(): void
    {
        if (static::$database !== null) {
            foreach (self::RESET as $table) { static::$database->pdo()->exec('DELETE FROM '.$table); }
        }
        parent::tearDown();
    }

    public function testTheSurfaceVectorsReplayAgainstTheRealCustomerSurface(): void
    {
        $vectors = json_decode((string) file_get_contents(__DIR__.'/../../docs/vectors/customer-surface-v1-2-proposed.json'),
            true, 512, JSON_THROW_ON_ERROR);
        // Honesty both ways: a proposal for replay, never sold as a frozen contract.
        $status = (string) $vectors['status'];
        $this->assertStringContainsString('PROPOSED', $status);
        $this->assertStringContainsString('not a frozen contract', $status);
        $this->assertGreaterThanOrEqual(6, count($vectors['client_obligations']));
        $setup = $vectors['setup'];

        $db = $this->db(); $pdo = $db->pdo();
        foreach (self::RESET as $table) { $pdo->exec('DELETE FROM '.$table); }
        $gateway = new MariaDbGateway($db); $gateway->reset();
        foreach ([$setup['store_a'], $setup['store_b'], $setup['store_c']] as $store) {
            $gateway->seedStore(['store_id'=>$store, 'active_writer_device_id'=>$store, 'active_writer_epoch'=>1,
                'accepted_through_seq'=>0, 'entry_count'=>0, 'head_entry_hash'=>null, 'projection_version'=>0]);
        }
        $seed = static function (string $invoice, string $store, string $name, int $display, string $issuedAt, string $status, ?int $balance, ?string $phone) use ($gateway): void {
            $gateway->seedProjection(['public_token'=>'SURFACETOKEN'.$invoice, 'public_token_hash'=>hash('sha256', 'SURFACETOKEN'.$invoice),
                'digital_invoice_id'=>$invoice, 'invoice_id'=>$invoice, 'store_id'=>$store, 'store_name'=>$name,
                'display_number'=>$display, 'lifecycle_status'=>$status, 'issued_at'=>$issuedAt, 'issued_payload'=>'{}',
                'issued_content_sha256'=>str_repeat('a', 64), 'payable_rials'=>25000, 'line_items'=>'[]',
                'customer_phone'=>$phone, 'remaining_balance'=>$balance]);
        };
        $phone = (string) $setup['phone'];
        $seed($setup['invoice_paid'], $setup['store_a'], $setup['store_a_name'], 41, '2026-01-05 10:00:00', 'ISSUED', 0, $phone);
        $seed($setup['invoice_owed'], $setup['store_a'], $setup['store_a_name'], 42, '2026-01-04 10:00:00', 'ISSUED', 5000, $phone);
        $seed($setup['invoice_revoked'], $setup['store_b'], $setup['store_b_name'], 43, '2026-01-03 10:00:00', 'REVOKED', 5000, $phone);
        $seed($setup['invoice_gamma'], $setup['store_c'], $setup['store_c_name'], 44, '2026-01-01 10:00:00', 'ISSUED', null, $phone);
        // The declined sale: a real invoice whose customer-number switch was OFF.
        $seed($setup['invoice_declined'], $setup['store_a'], $setup['store_a_name'], 45, '2026-01-02 10:00:00', 'ISSUED', null, null);

        $settings = ['enabled'=>true, 'code_length'=>6, 'code_ttl_seconds'=>300, 'max_attempts'=>3, 'codes_per_announcement'=>2,
            'issue_window_seconds'=>900, 'max_issues_per_window'=>3, 'session_ttl_seconds'=>3600,
            'otp_pepper'=>'TEST-only-synthetic-otp-pepper-0123456789', 'telegram_url'=>null];
        $clock = new FixedClock((int) $setup['clock_unix']);
        $pdo->prepare('INSERT INTO cloud_customer_sessions (token_hash, phone, expires_at) VALUES (?,?,?)')
            ->execute([OtpSecrets::sessionHash(self::SESSION), $phone, (int) $setup['clock_unix'] + 3600]);
        $config = self::$config; $config['customer_auth'] = $settings;
        // A fake transport: a code would be captured here, never sent. The declined number must not even
        // get one, which the assertion at the end of this test pins.
        $transport = new class implements OtpTransport {
            public int $sent = 0;
            public function sendCode(string $phone, string $code): bool { $this->sent++; return true; }
        };
        $kernel = new Kernel($config, $gateway, $clock, new CustomerAuth($settings, $db, $clock, $transport));

        $steps = 0;
        foreach ($vectors['scenarios'] as $scenario) {
            // Each scenario starts from the setup state: the fixtures stay, the only thing a scenario
            // mutates is "when this customer first opened an invoice", so that is what is cleared here.
            $pdo->exec('DELETE FROM cloud_customer_invoice_views');
            foreach ($scenario['steps'] as $step) {
                $label = $scenario['id'].'/'.$step['id'];
                $headers = [];
                foreach (($step['headers'] ?? []) as $name => $value) { $headers[strtolower($name)] = str_replace('{{session}}', self::SESSION, $value); }
                $body = isset($step['body']) ? json_encode($step['body'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : '';
                $response = $kernel->handle(new Request($step['method'], $step['path'], $headers, (array) ($step['query'] ?? []), $body));
                $steps++;
                $this->assertSame((int) $step['expect']['http'], $response->status(), $label.' status: '.$response->body());
                $this->assertSame('no-store', $response->header('Cache-Control'), $label.' Cache-Control');
                foreach (($step['expect']['headers'] ?? []) as $name => $value) {
                    $this->assertSame($value, $response->header($name), $label.' header '.$name);
                }
                if (isset($step['expect']['body'])) {
                    $this->assertSubset($step['expect']['body'], json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR), $label);
                }
                foreach (($step['expect']['absent'] ?? []) as $needle) {
                    $this->assertStringNotContainsString($needle, $response->body(), $label.' must not mention '.$needle);
                }
            }
        }
        $this->assertSame(8, $steps, 'every vector step must have run');
        $this->assertSame(0, $transport->sent, 'no SMS may be sent for a number with no invoice');
    }

    /** Objects: required subsets. Arrays: same length and order, elements compared the same way. */
    private function assertSubset(mixed $expected, mixed $actual, string $label): void
    {
        if (is_array($expected)) {
            $this->assertIsArray($actual, $label);
            if ($expected !== [] && array_keys($expected) === range(0, count($expected) - 1)) {
                $this->assertCount(count($expected), $actual, $label.' length');
                $keys = array_keys($actual);
                foreach ($expected as $index => $one) { $this->assertSubset($one, $actual[$keys[$index]], $label.'.'.$index); }
                return;
            }
            foreach ($expected as $key => $value) {
                $this->assertArrayHasKey((string) $key, $actual, $label.'.'.$key);
                $this->assertSubset($value, $actual[$key], $label.'.'.$key);
            }
            return;
        }
        $this->assertSame($expected, $actual, $label);
    }
}
