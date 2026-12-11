<?php

declare(strict_types=1);

namespace Kandoo\Cloud\Tests\Unit;

use Kandoo\Cloud\Customer\CustomerAuth;
use Kandoo\Cloud\Customer\OtpTransport;
use Kandoo\Cloud\Http\Request;
use Kandoo\Cloud\Kernel;
use Kandoo\Cloud\Store\MariaDbGateway;
use Kandoo\Cloud\Support\FixedClock;
use Kandoo\Cloud\Tests\Support\DbTestCase;

/**
 * PRODUCT-LOGIC §5 (decision D-C) as executable evidence — the server side of the customer OTP path.
 *
 * One test per sentence of the rule, named after it, because the sentence — not this suite — is what
 * was agreed:
 *   R1 a number may request a code only when an invoice exists for it; otherwise no SMS, generic reply
 *   R2 each delivered invoice-notification SMS grants that number exactly two codes, then support
 *   R3 three wrong entries lock; the Product Owner's admin reset restores the counter
 *   R4 one device may try at most three different numbers per UTC day
 *   R5 separate per-IP budgets for issuing and for verifying, applied before any lookup
 *   R6 a verified device is remembered (the session is that memory) and can be revoked
 *
 * All values here are synthetic; the SMS transport is a spy, never the provider.
 */
final class CustomerOtpSection5Test extends DbTestCase
{
    private const STORE = '11111111-1111-4111-8111-111111111111';
    private const INVOICE = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    private const INVOICE2 = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaab';
    private const ANNOUNCEMENT = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    private const ANNOUNCEMENT2 = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbc';

    private const PHONE = '+989120000101';        // invoice AND a delivered notification
    private const PHONE_NO_SMS = '+989120000102'; // invoice, no notification was ever delivered
    private const PHONE_UNKNOWN = '+989120000103'; // no invoice at all
    private const PHONE_OTHER = '+989120000104';  // no invoice, used to exhaust a device budget

    private const DEVICE = 'DDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDD';
    private const OTHER_DEVICE = 'EEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEE';

    private FixedClock $clock;
    private OtpSpy $sms;
    private MariaDbGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->db();
        $pdo = $db->pdo();
        $this->gateway = new MariaDbGateway($db);
        $this->gateway->reset();
        foreach (['cloud_customer_sessions', 'cloud_otp_challenges', 'cloud_sms_announcements',
            'cloud_customer_phones', 'cloud_otp_idempotency_locks', 'cloud_customer_device_numbers',
            'cloud_customer_devices', 'customer_issue_rate_buckets', 'customer_verify_rate_buckets',
            'customer_read_rate_buckets'] as $table) {
            $pdo->exec('DELETE FROM ' . $table);
        }
        $this->gateway->seedStore(['store_id' => self::STORE, 'active_writer_device_id' => self::STORE,
            'active_writer_epoch' => 1, 'accepted_through_seq' => 0, 'entry_count' => 0,
            'head_entry_hash' => null, 'projection_version' => 0]);
        $this->seedInvoice(self::INVOICE, self::PHONE, 'TESTTOKENP5PHONE123456789012');
        $this->seedInvoice(self::INVOICE2, self::PHONE, 'TESTTOKENP5PHONEB12345678901');
        $this->seedInvoice('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaac', self::PHONE_NO_SMS, 'TESTTOKENP5NOSMS123456789012');
        $this->announce(self::ANNOUNCEMENT, self::INVOICE, self::PHONE);
        $this->clock = new FixedClock(1767323045);
        $this->sms = new OtpSpy();
    }

    /** Leaves no customer state behind: later suites count these tables. */
    protected function tearDown(): void
    {
        $pdo = $this->db()->pdo();
        foreach (['cloud_customer_sessions', 'cloud_otp_challenges', 'cloud_sms_announcements',
            'cloud_customer_phones', 'cloud_otp_idempotency_locks', 'cloud_customer_device_numbers',
            'cloud_customer_devices', 'customer_issue_rate_buckets', 'customer_verify_rate_buckets',
            'customer_read_rate_buckets'] as $table) {
            $pdo->exec('DELETE FROM ' . $table);
        }
        parent::tearDown();
    }

    /** §5 R1 — no invoice: no SMS, and the same answer a number with a spent budget gets. */
    public function testRule1_NoInvoiceMeansNoSmsAndOneGenericAnswer(): void
    {
        $auth = $this->auth();
        $this->assertSame('TELEGRAM', $auth->issue(self::PHONE_UNKNOWN, 'TEST-r1-a', self::DEVICE)['status']);
        $this->assertSame('TELEGRAM', $auth->issue(self::PHONE_NO_SMS, 'TEST-r1-b', self::DEVICE)['status']);
        $this->assertCount(0, $this->sms->codes, 'a number without an eligible invoice must not receive an SMS');
        $this->assertSame(0, $this->rows('cloud_otp_challenges'));

        // A real customer spends both codes, then gets the very same reply.
        $this->assertSame('OTP_SENT', $auth->issue(self::PHONE, 'TEST-r1-c', self::DEVICE)['status']);
        $this->assertSame('OTP_SENT', $auth->issue(self::PHONE, 'TEST-r1-d', self::DEVICE)['status']);
        $this->assertSame('TELEGRAM', $auth->issue(self::PHONE, 'TEST-r1-e', self::DEVICE)['status']);
        $this->assertCount(2, $this->sms->codes);

        // Same over HTTP: the oracle that said "400 = not a customer, 429 = customer" is gone.
        $kernel = $this->kernel();
        $unknown = $kernel->handle($this->apiIssue('TEST-r1-api-unknown', self::PHONE_UNKNOWN));
        $spent = $kernel->handle($this->apiIssue('TEST-r1-api-spent', self::PHONE));
        $malformed = $kernel->handle($this->apiIssue('TEST-r1-api-bad', 'not-a-phone'));
        $this->assertSame(429, $unknown->status());
        $this->assertSame($spent->status(), $unknown->status());
        $this->assertSame($spent->body(), $unknown->body());
        $this->assertSame(400, $malformed->status(), 'malformed input is still a client error');
        $this->assertStringNotContainsString('9900000103', $unknown->body());
    }

    /** §5 R2 — two codes per delivered notification, then support; the reset is the PO's admin action. */
    public function testRule2_EachDeliveredNotificationGrantsTwoCodesThenSupport(): void
    {
        $auth = $this->auth();
        $this->assertSame('OTP_SENT', $auth->issue(self::PHONE, 'TEST-r2-1', self::DEVICE)['status']);
        $this->assertSame('OTP_SENT', $auth->issue(self::PHONE, 'TEST-r2-2', self::DEVICE)['status']);
        $this->assertSame('TELEGRAM', $auth->issue(self::PHONE, 'TEST-r2-3', self::DEVICE)['status']);
        $this->assertCount(2, $this->sms->codes);
        $this->assertSame(2, $this->codeIssues(self::ANNOUNCEMENT));

        // A second notification for the same number is a second grant, not a reset.
        $this->announce(self::ANNOUNCEMENT2, self::INVOICE2, self::PHONE);
        $this->assertSame('OTP_SENT', $auth->issue(self::PHONE, 'TEST-r2-4', self::DEVICE)['status']);
        $this->assertSame('OTP_SENT', $auth->issue(self::PHONE, 'TEST-r2-5', self::DEVICE)['status']);
        $this->assertSame('TELEGRAM', $auth->issue(self::PHONE, 'TEST-r2-6', self::DEVICE)['status']);
        $this->assertCount(4, $this->sms->codes);
        $this->assertSame(2, $this->codeIssues(self::ANNOUNCEMENT));
        $this->assertSame(2, $this->codeIssues(self::ANNOUNCEMENT2));

        // PO reset in admin: budget restored, audit written, delivered history untouched.
        $events = $this->rows('cloud_admin_events');
        $this->assertTrue($auth->resetBudget(self::PHONE));
        $this->assertSame($events + 1, $this->rows('cloud_admin_events'));
        $this->assertSame(0, $this->codeIssues(self::ANNOUNCEMENT));
        $this->assertSame('OTP_SENT', $auth->issue(self::PHONE, 'TEST-r2-7', self::DEVICE)['status']);
        $this->assertCount(5, $this->sms->codes);
    }

    /** §5 R3 — three wrong entries lock the challenge; the correct code cannot rescue it. */
    public function testRule3_ThreeWrongEntriesLockTheChallenge(): void
    {
        $auth = $this->auth();
        $issued = $auth->issue(self::PHONE, 'TEST-r3-1', self::DEVICE);
        $this->assertSame('OTP_SENT', $issued['status']);
        $id = (string) $issued['challenge_id'];
        $right = $this->sms->codes[0];
        $wrong = $right === '000000' ? '111111' : '000000';
        for ($i = 1; $i <= 3; $i++) {
            $this->assertSame('INVALID', $auth->verify($id, $wrong, self::DEVICE)['status'], 'wrong entry ' . $i);
        }
        $this->assertSame('INVALID', $auth->verify($id, $right, self::DEVICE)['status'], 'locked is locked');
        $this->assertSame(3, $this->attempts($id), 'attempts stop at the limit, they do not keep counting');
        $this->assertTrue($auth->challengeLocked($id, self::DEVICE));
        $this->assertFalse($auth->challengeLocked($id, self::OTHER_DEVICE), 'only the bound device learns this');
        $this->assertSame(0, $this->rows('cloud_customer_sessions'));

        // The page sends the customer to support instead of a dead end.
        $locked = $this->kernel()->handle(new Request('POST', '/account/verify',
            ['cookie' => 'kandoo_csrf=' . self::DEVICE, 'content-type' => 'application/x-www-form-urlencoded'],
            [], http_build_query(['csrf' => self::DEVICE, 'challenge' => $id, 'code' => $right])));
        $this->assertSame(429, $locked->status());
        $this->assertStringContainsString('class="locked-state"', $locked->body());

        // The first notification still has its second code, and the lock did not swallow it.
        $second = $auth->issue(self::PHONE, 'TEST-r3-2', self::DEVICE);
        $this->assertSame('OTP_SENT', $second['status']);
        $this->assertSame('OK', $auth->verify((string) $second['challenge_id'], $this->sms->codes[1], self::DEVICE)['status']);
    }

    /** §5 R4 — one device, three different numbers per day; repeats of a claimed number are free. */
    public function testRule4_OneDeviceThreeDifferentNumbersPerDay(): void
    {
        $auth = $this->auth();
        $this->assertSame('OTP_SENT', $auth->issue(self::PHONE, 'TEST-r4-1', self::DEVICE)['status']);
        $this->assertSame('TELEGRAM', $auth->issue(self::PHONE_UNKNOWN, 'TEST-r4-2', self::DEVICE)['status']);
        $this->assertSame('TELEGRAM', $auth->issue(self::PHONE_OTHER, 'TEST-r4-3', self::DEVICE)['status']);
        $this->assertSame(3, $this->rows('cloud_customer_device_numbers'));

        $this->assertSame('RATE_LIMITED', $auth->issue('+989120000105', 'TEST-r4-4', self::DEVICE)['status']);
        // Retrying a number this device already claimed is not a new number.
        $this->assertSame('TELEGRAM', $auth->issue(self::PHONE_UNKNOWN, 'TEST-r4-5', self::DEVICE)['status']);
        $this->assertSame(3, $this->rows('cloud_customer_device_numbers'));

        // Another device has its own budget; a new UTC day restores this one's.
        $this->assertSame('TELEGRAM', $auth->issue(self::PHONE_OTHER, 'TEST-r4-6', self::OTHER_DEVICE)['status']);
        $this->assertSame(4, $this->rows('cloud_customer_device_numbers'), 'the other device has one claim of its own');
        $this->clock->set(1767323045 + 86400);
        $this->assertSame('TELEGRAM', $auth->issue('+989120000105', 'TEST-r4-7', self::DEVICE)['status']);
        $this->assertSame(5, $this->rows('cloud_customer_device_numbers'), 'a new UTC day is a new budget');
    }

    /** §5 R5 — separate per-IP budgets, spent before any invoice or challenge lookup. */
    public function testRule5_PerIpBudgetsForIssueAndVerify(): void
    {
        $kernel = $this->kernel(['issue_ip_limit_per_minute' => 2, 'verify_ip_limit_per_minute' => 3]);
        $first = $kernel->handle($this->apiIssue('TEST-r5-1', self::PHONE_UNKNOWN));
        $second = $kernel->handle($this->apiIssue('TEST-r5-2', self::PHONE_UNKNOWN));
        $this->assertSame('TELEGRAM', json_decode($first->body(), true)['status']);
        $this->assertSame('TELEGRAM', json_decode($second->body(), true)['status']);
        $blocked = $kernel->handle($this->apiIssue('TEST-r5-3', self::PHONE_UNKNOWN));
        $this->assertSame(429, $blocked->status());
        $this->assertSame('RATE_LIMITED', json_decode($blocked->body(), true)['status']);
        $this->assertStringContainsString('60', (string) $blocked->header('Retry-After'));

        // Verify has its own counter: the issue budget being spent does not block verification.
        $issued = $this->auth()->issue(self::PHONE, 'TEST-r5-4', self::DEVICE);
        $this->assertSame('OTP_SENT', $issued['status']);
        $path = '/v1/customer/otp/challenges/' . $issued['challenge_id'] . '/verify';
        for ($i = 1; $i <= 3; $i++) {
            $attempt = $this->apiVerify($path, '000000', self::DEVICE, 'TEST-r5-v' . $i);
            $this->assertSame(400, $kernel->handle($attempt)->status(), 'verify ' . $i . ' is not rate limited yet');
        }
        $this->assertSame(429, $kernel->handle($this->apiVerify($path, '000000', self::DEVICE, 'TEST-r5-v4'))->status());
    }

    /** §5 R6 — the session is the remembered device: no second code, until it expires or is revoked. */
    public function testRule6_VerifiedDeviceIsRememberedAndRevocable(): void
    {
        $auth = $this->auth();
        $issued = $auth->issue(self::PHONE, 'TEST-r6-1', self::DEVICE);
        $this->assertSame('OTP_SENT', $issued['status']);
        $verified = $auth->verify((string) $issued['challenge_id'], $this->sms->codes[0], self::DEVICE);
        $this->assertSame('OK', $verified['status']);
        $token = (string) $verified['token'];
        $kernel = $this->kernel();

        $list = $kernel->handle(new Request('GET', '/account/invoices', ['cookie' => 'kandoo_session=' . $token]));
        $this->assertSame(200, $list->status());
        $resume = $kernel->handle(new Request('GET', '/account/login', ['cookie' => 'kandoo_session=' . $token]));
        $this->assertSame(303, $resume->status(), 'a remembered device is not asked for another code');
        $this->assertSame('/account/invoices', $resume->header('Location'));

        $session = $kernel->handle(new Request('GET', '/v1/customer/session', ['authorization' => 'Bearer ' . $token]));
        $this->assertSame(200, $session->status());
        $payload = json_decode($session->body(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('VALID', $payload['status']);
        $this->assertSame(1767323045 + 3600, $payload['expires_at']);

        $this->clock->set(1767323045 + 3599);
        $alive = $kernel->handle(new Request('GET', '/v1/customer/session', ['authorization' => 'Bearer ' . $token]));
        $this->assertSame('VALID', json_decode($alive->body(), true, 512, JSON_THROW_ON_ERROR)['status']);
        $this->clock->set(1767323045 + 3600);
        $this->assertSame(401, $kernel->handle(new Request('GET', '/v1/customer/session',
            ['authorization' => 'Bearer ' . $token]))->status());
        $this->assertNull($auth->phoneForToken($token));

        // And a live session is revocable by the device that holds it.
        $this->clock->set(1767323045);
        $second = $auth->issue(self::PHONE, 'TEST-r6-2', self::DEVICE);
        $this->assertSame('OTP_SENT', $second['status']);
        $live = (string) $auth->verify((string) $second['challenge_id'], $this->sms->codes[1], self::DEVICE)['token'];
        $this->assertSame(200, $kernel->handle(new Request('DELETE', '/v1/customer/session',
            ['authorization' => 'Bearer ' . $live]))->status());
        $this->assertNull($auth->phoneForToken($live));
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $overrides */
    private function settings(array $overrides = []): array
    {
        return array_merge([
            'enabled' => true, 'code_length' => 6, 'code_ttl_seconds' => 300, 'max_attempts' => 3,
            'codes_per_announcement' => 2, 'issue_window_seconds' => 900, 'max_issues_per_window' => 10,
            'session_ttl_seconds' => 3600, 'device_ttl_seconds' => 2592000, 'device_numbers_per_day' => 3,
            'issue_ip_limit_per_minute' => 10, 'verify_ip_limit_per_minute' => 20,
            'read_ip_limit_per_minute' => 120, 'read_session_limit_per_minute' => 60,
            'otp_pepper' => 'TEST-only-synthetic-otp-pepper-0123456789', 'telegram_url' => null,
        ], $overrides);
    }

    private function auth(): CustomerAuth
    {
        return new CustomerAuth($this->settings(), $this->db(), $this->clock, $this->sms);
    }

    /** @param array<string, mixed> $overrides */
    private function kernel(array $overrides = []): Kernel
    {
        $config = self::$config;
        $config['customer_auth'] = $this->settings($overrides);
        $config['public_legal_copy_required'] = false;
        return new Kernel($config, $this->gateway, $this->clock, $this->auth());
    }

    private function apiIssue(string $key, string $phone): Request
    {
        return new Request('POST', '/v1/customer/otp/challenges', [
            'content-type' => 'application/json', 'idempotency-key' => $key, 'x-kandoo-device' => self::DEVICE,
        ], [], (string) json_encode(['phone' => $phone]));
    }

    private function apiVerify(string $path, string $code, string $device, string $key): Request
    {
        return new Request('POST', $path, [
            'content-type' => 'application/json', 'idempotency-key' => $key, 'x-kandoo-device' => $device,
        ], [], (string) json_encode(['code' => $code]));
    }

    private function seedInvoice(string $invoice, string $phone, string $token): void
    {
        $this->gateway->seedProjection(['public_token' => $token, 'public_token_hash' => hash('sha256', $token),
            'digital_invoice_id' => $invoice, 'invoice_id' => $invoice, 'store_id' => self::STORE,
            'store_name' => 'TEST Store', 'display_number' => 7, 'lifecycle_status' => 'ISSUED',
            'issued_at' => '2026-01-02 03:04:05', 'issued_payload' => '{}',
            'issued_content_sha256' => str_repeat('a', 64), 'payable_rials' => 25000,
            'line_items' => '[]', 'customer_phone' => $phone]);
    }

    private function announce(string $id, string $invoice, string $phone): void
    {
        $this->db()->pdo()->prepare('INSERT INTO cloud_sms_announcements (announcement_id,store_id,invoice_id,phone,delivered_at) VALUES (?,?,?,?,?)')
            ->execute([$id, self::STORE, $invoice, $phone, 1767323045]);
    }

    /** Row count of one table; not named count(): PHPUnit\Framework\TestCase::count() is public. */
    private function rows(string $table): int
    {
        return (int) $this->db()->pdo()->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }

    private function codeIssues(string $announcement): int
    {
        $q = $this->db()->pdo()->prepare('SELECT code_issues FROM cloud_sms_announcements WHERE announcement_id=?');
        $q->execute([$announcement]);
        return (int) $q->fetchColumn();
    }

    private function attempts(string $challenge): int
    {
        $q = $this->db()->pdo()->prepare('SELECT attempts FROM cloud_otp_challenges WHERE challenge_id=?');
        $q->execute([$challenge]);
        return (int) $q->fetchColumn();
    }
}

/** Records what the provider would have been asked to send; never touches the network. */
final class OtpSpy implements OtpTransport
{
    /** @var list<string> */
    public array $codes = [];

    public function sendCode(string $phone, string $code): bool
    {
        $this->codes[] = $code;
        return true;
    }
}
