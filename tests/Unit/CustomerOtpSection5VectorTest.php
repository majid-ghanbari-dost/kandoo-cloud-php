<?php

declare(strict_types=1);

namespace Kandoo\Cloud\Tests\Unit;

use Kandoo\Cloud\Customer\CustomerAuth;
use Kandoo\Cloud\Http\Request;
use Kandoo\Cloud\Http\Response;
use Kandoo\Cloud\Kernel;
use Kandoo\Cloud\Store\MariaDbGateway;
use Kandoo\Cloud\Support\FixedClock;
use Kandoo\Cloud\Tests\Support\DbTestCase;

/**
 * Replays `docs/vectors/customer-otp-section5-v1-2-proposed.json` against the real customer surface.
 *
 * The file is the parity artifact between this server and the client lanes: it carries the scenarios,
 * the limits, the abstract steps (issue / verify) and the client obligations, and it does not contain a
 * single random code — the harness captures what the server asked the SMS transport to send. If the
 * server's behaviour and the file ever disagree, this test fails instead of the document quietly aging.
 *
 * Synthetic only: fake store, fake invoices, fake phones, a spy transport, no network, no real SMS.
 */
final class CustomerOtpSection5VectorTest extends DbTestCase
{
    private const VECTOR_FILE = __DIR__ . '/../../docs/vectors/customer-otp-section5-v1-2-proposed.json';

    private MariaDbGateway $gateway;
    private OtpSection5Spy $sms;
    private FixedClock $clock;
    /** @var array<string, string> */
    private array $challenges = [];

    private const RESET_TABLES = ['cloud_customer_sessions', 'cloud_otp_challenges', 'cloud_sms_announcements',
        'cloud_customer_phones', 'cloud_otp_idempotency_locks', 'cloud_customer_device_numbers',
        'cloud_customer_devices', 'customer_issue_rate_buckets', 'customer_verify_rate_buckets',
        'customer_read_rate_buckets'];

    public function testSection5VectorsReplayAgainstTheRealCustomerSurface(): void
    {
        $vectors = json_decode((string) file_get_contents(self::VECTOR_FILE), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('PROPOSED', explode(' ', (string) $vectors['status'])[0]);
        $setup = $vectors['setup'];
        $this->assertNotEmpty($vectors['scenarios']);
        foreach ($vectors['scenarios'] as $scenario) {
            $this->runScenario($setup, $scenario);
        }
    }

    /** @param array<string, mixed> $setup @param array<string, mixed> $scenario */
    private function runScenario(array $setup, array $scenario): void
    {
        $label = (string) $scenario['id'];
        $this->seedScenario($setup);
        $this->challenges = [];
        $bodies = [];
        foreach ($scenario['steps'] as $step) {
            $response = $this->execute($setup, $step);
            $id = (string) $step['id'];
            $expect = $step['expect'];
            $this->assertSame((int) $expect['http'], $response->status(), $label . '.' . $id . ' http');
            $body = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($body, $label . '.' . $id);
            $this->assertSame($expect['body']['status'], $body['status'] ?? null, $label . '.' . $id . ' status');
            $bodies[$id] = $response->status() . ' ' . $response->body();
            if (isset($expect['sms_sent_total'])) {
                $this->assertCount((int) $expect['sms_sent_total'], $this->sms->codes,
                    $label . '.' . $id . ': the server must have asked for exactly this many codes');
            }
            if (isset($expect['same_challenge_as'])) {
                $this->assertSame($this->challenges[(string) $expect['same_challenge_as']] ?? null,
                    $body['challenge_id'] ?? null, $label . '.' . $id . ' challenge');
            }
            if (isset($expect['token_shape'])) {
                $token = (string) ($body['token'] ?? '');
                $this->assertSame(1, preg_match('/' . $expect['token_shape'] . '/D', $token),
                    $label . '.' . $id . ' token shape');
            }
            if (($step['type'] ?? '') === 'issue' && isset($body['challenge_id'])) {
                $this->challenges[$id] = (string) $body['challenge_id'];
            }
        }
        foreach ($scenario['identical_bodies'] ?? [] as $pair) {
            [$first, $second] = $pair;
            $this->assertSame($bodies[$first], $bodies[$second], $label . ': ' . $first . ' and ' . $second . ' must be indistinguishable');
        }
    }

    /** @param array<string, mixed> $setup @param array<string, mixed> $step */
    private function execute(array $setup, array $step): Response
    {
        $device = $this->resolve((string) $step['device'], $setup);
        if ($step['type'] === 'issue') {
            return $this->kernel($setup)->handle(new Request('POST', '/v1/customer/otp/challenges', [
                'content-type' => 'application/json',
                'idempotency-key' => (string) $step['idempotency_key'],
                'x-kandoo-device' => $device,
            ], [], (string) json_encode(['phone' => $this->resolve((string) $step['phone'], $setup)])));
        }
        $challenge = $this->challenges[(string) $step['challenge_from']] ?? '';
        $this->assertNotSame('', $challenge, 'step ' . $step['id'] . ' refers to an issue step that returned no challenge');
        // `code` carries the literal case ('wrong'); `code_from` points at a delivered code ('sms:N').
        $code = (string) ($step['code'] ?? $step['code_from'] ?? '');
        if ($code === 'wrong') {
            $code = $this->wrongCode((int) $setup['limits']['code_length']);
        } elseif (str_starts_with($code, 'sms:')) {
            $index = (int) substr($code, 4) - 1;
            $this->assertArrayHasKey($index, $this->sms->codes, 'no delivered code #' . ($index + 1) . ' to verify with');
            $code = $this->sms->codes[$index];
        }
        return $this->kernel($setup)->handle(new Request('POST',
            '/v1/customer/otp/challenges/' . $challenge . '/verify', [
                'content-type' => 'application/json',
                'idempotency-key' => 'TEST-vec-verify-' . $step['id'],
                'x-kandoo-device' => $device,
            ], [], (string) json_encode(['code' => $code])));
    }

    private function wrongCode(int $length): string
    {
        foreach (['000000', '111111', '222222'] as $candidate) {
            if (!in_array(substr($candidate, 0, $length), $this->sms->codes, true)) {
                return substr($candidate, 0, $length);
            }
        }
        $this->fail('every candidate wrong code was actually delivered');
    }

    /** @param array<string, mixed> $setup */
    private function resolve(string $value, array $setup): string
    {
        return (string) preg_replace_callback('/\{\{([a-z_]+)\}\}/', static function (array $m) use ($setup): string {
            return (string) ($setup[$m[1]] ?? '');
        }, $value);
    }

    /** @param array<string, mixed> $setup */
    private function seedScenario(array $setup): void
    {
        $db = $this->db();
        $pdo = $db->pdo();
        $this->gateway = new MariaDbGateway($db);
        $this->gateway->reset();
        foreach (self::RESET_TABLES as $table) {
            $pdo->exec('DELETE FROM ' . $table);
        }
        $this->gateway->seedStore(['store_id' => (string) $setup['store'],
            'active_writer_device_id' => (string) $setup['store'], 'active_writer_epoch' => 1,
            'accepted_through_seq' => 0, 'entry_count' => 0, 'head_entry_hash' => null, 'projection_version' => 0]);
        $this->seedInvoice((string) $setup['store'], (string) $setup['invoice_a'], (string) $setup['phone_a'],
            'TESTPARITYTOKENA1234567890123', (string) $setup['store_name']);
        $this->seedInvoice((string) $setup['store'], (string) $setup['invoice_b'], (string) $setup['phone_b'],
            'TESTPARITYTOKENB1234567890123', (string) $setup['store_name']);
        $pdo->prepare('INSERT INTO cloud_sms_announcements (announcement_id,store_id,invoice_id,phone,delivered_at) VALUES (?,?,?,?,?)')
            ->execute([(string) $setup['announcement_a'], (string) $setup['store'], (string) $setup['invoice_a'],
                (string) $setup['phone_a'], (int) $setup['clock_unix']]);
        $this->clock = new FixedClock((int) $setup['clock_unix']);
        $this->sms = new OtpSection5Spy();
    }

    /** @param array<string, mixed> $setup */
    private function kernel(array $setup): Kernel
    {
        $settings = array_merge((array) $setup['limits'], [
            'enabled' => true, 'otp_pepper' => 'TEST-only-synthetic-otp-pepper-0123456789',
            'telegram_url' => null, 'device_ttl_seconds' => 2592000,
            'read_ip_limit_per_minute' => 1000, 'read_session_limit_per_minute' => 1000,
        ]);
        $config = self::$config;
        $config['customer_auth'] = $settings;
        $config['public_legal_copy_required'] = false;
        return new Kernel($config, $this->gateway, $this->clock,
            new CustomerAuth($settings, $this->db(), $this->clock, $this->sms));
    }

    private function seedInvoice(string $store, string $invoice, string $phone, string $token, string $storeName): void
    {
        $this->gateway->seedProjection(['public_token' => $token, 'public_token_hash' => hash('sha256', $token),
            'digital_invoice_id' => $invoice, 'invoice_id' => $invoice, 'store_id' => $store,
            'store_name' => $storeName, 'display_number' => 11, 'lifecycle_status' => 'ISSUED',
            'issued_at' => '2026-01-02 03:04:05', 'issued_payload' => '{}',
            'issued_content_sha256' => str_repeat('a', 64), 'payable_rials' => 12000,
            'line_items' => '[]', 'customer_phone' => $phone]);
    }
}

/** Captures the codes the server wanted to send; never touches the network. */
final class OtpSection5Spy implements \Kandoo\Cloud\Customer\OtpTransport
{
    /** @var list<string> */
    public array $codes = [];

    public function sendCode(string $phone, string $code): bool
    {
        $this->codes[] = $code;
        return true;
    }
}
