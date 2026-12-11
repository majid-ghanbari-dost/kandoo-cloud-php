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
 * PRODUCT-LOGIC §2 + §5 — customer-link pairing through the OTP step.
 *
 * The link a customer already holds (the demo SMS carries one; in production the pattern is fixed,
 * so the customer arrives with whatever link they were given) must not die at the login page:
 *
 *  - without a session the answer is the same for a valid, unknown or malformed link, so opening a
 *    link never says whether it exists; only a shape-valid token is remembered, in an HttpOnly,
 *    SameSite=Strict cookie with a 15-minute life;
 *  - with a session the link opens *its own* invoice when it belongs to that number, and answers the
 *    usual uniform 404 otherwise — the token is never echoed in a redirect target;
 *  - after a correct code the remembered link lands on its own invoice, and is a no-op for any other
 *    number (it can never hand one customer another customer's invoice).
 *
 * Fixtures are synthetic; every token here is a test constant.
 */
final class CustomerLinkPairingDatabaseTest extends DbTestCase
{
    private const STORE = '11111111-1111-4111-8111-111111111111';
    private const OWN = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    private const FOREIGN = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
    private const OWN_TOKEN = 'TESTLINKTOKENOWN1234567A';      // 25 chars, base64url alphabet
    private const FOREIGN_TOKEN = 'TESTLINKTOKENFOREIGN123A';  // 25 chars
    private const UNKNOWN_TOKEN = 'TESTLINKTOKENNOBODY1234A';  // 25 chars, never stored
    private const PHONE = '+989120000001';
    private const OTHER_PHONE = '+989120000002';
    private const SESSION = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'; // 43 chars

    /**
     * Tables this test owns. The rate buckets matter: a bucket left behind by another test carries
     * its own window start, and this test runs on a fixed synthetic clock, so a stale row whose window
     * is *ahead* of ours would answer 429 to the very first request (the row is neither in our window
     * nor older). Clearing them before and after keeps the suite order-independent.
     */
    private const RESET = ['cloud_customer_invoice_views', 'cloud_customer_sessions', 'cloud_sms_announcements',
        'cloud_otp_challenges', 'cloud_customer_devices', 'cloud_customer_device_numbers', 'cloud_otp_idempotency_locks',
        'customer_read_rate_buckets', 'customer_issue_rate_buckets', 'customer_verify_rate_buckets'];

    protected function tearDown(): void
    {
        if (static::$database !== null) {
            foreach (self::RESET as $table) { static::$database->pdo()->exec('DELETE FROM '.$table); }
        }
        parent::tearDown();
    }

    public function testLinkPairingSurvivesTheOtpStep(): void
    {
        $db = $this->db(); $pdo = $db->pdo();
        foreach (self::RESET as $table) { $pdo->exec('DELETE FROM '.$table); }
        $gateway = new MariaDbGateway($db); $gateway->reset();
        $gateway->seedStore(['store_id'=>self::STORE, 'active_writer_device_id'=>self::STORE, 'active_writer_epoch'=>1, 'accepted_through_seq'=>0, 'entry_count'=>0, 'head_entry_hash'=>null, 'projection_version'=>0]);
        $seed = static function (string $invoice, string $token, string $phone, int $display) use ($gateway): void {
            $gateway->seedProjection(['public_token'=>$token, 'public_token_hash'=>hash('sha256', $token),
                'digital_invoice_id'=>$invoice, 'invoice_id'=>$invoice, 'store_id'=>self::STORE, 'store_name'=>'TEST Link Store',
                'display_number'=>$display, 'lifecycle_status'=>'ISSUED', 'issued_at'=>'2026-01-02 03:04:05',
                'issued_payload'=>'{}', 'issued_content_sha256'=>str_repeat('a', 64), 'payable_rials'=>25000,
                'line_items'=>'[]', 'customer_phone'=>$phone]);
        };
        $seed(self::OWN, self::OWN_TOKEN, self::PHONE, 21);
        $seed(self::FOREIGN, self::FOREIGN_TOKEN, self::OTHER_PHONE, 22);

        $settings = ['enabled'=>true, 'code_length'=>6, 'code_ttl_seconds'=>300, 'max_attempts'=>3, 'codes_per_announcement'=>2,
            'issue_window_seconds'=>900, 'max_issues_per_window'=>5, 'session_ttl_seconds'=>3600,
            'otp_pepper'=>'TEST-only-synthetic-otp-pepper-0123456789', 'telegram_url'=>null];
        $clock = new FixedClock(1767323045);
        $sms = new class implements OtpTransport {
            public array $codes = [];
            public function sendCode(string $phone, string $code): bool { $this->codes[] = $code; return true; }
        };
        $auth = new CustomerAuth($settings, $db, $clock, $sms);
        $config = self::$config; $config['customer_auth'] = $settings;
        $config['env'] = 'testing';
        $kernel = new Kernel($config, $gateway, $clock, $auth);
        $pdo->prepare('INSERT INTO cloud_sms_announcements (announcement_id,store_id,invoice_id,phone,delivered_at) VALUES (?,?,?,?,?)')
            ->execute(['bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', self::STORE, self::OWN, self::PHONE, 1767323040]);
        $sessionCookie = 'kandoo_session='.self::SESSION;
        $pdo->prepare('INSERT INTO cloud_customer_sessions (token_hash, phone, expires_at) VALUES (?,?,?)')
            ->execute([OtpSecrets::sessionHash(self::SESSION), self::PHONE, 1767323045 + 3600]);

        // 1) No session: one identical answer for a valid, unknown or malformed link.
        $anon = $kernel->handle(new Request('GET', '/account/link/'.self::OWN_TOKEN));
        $this->assertSame(303, $anon->status());
        $this->assertSame('/account/login', $anon->header('Location'));
        $this->assertSame('no-store', $anon->header('Cache-Control'));
        $pending = (string) $anon->header('Set-Cookie');
        $this->assertStringContainsString('kandoo_pending_link='.self::OWN_TOKEN, $pending);
        $this->assertStringContainsString('Max-Age=900', $pending);
        $this->assertStringContainsString('HttpOnly', $pending);
        $this->assertStringContainsString('SameSite=Strict', $pending);
        $this->assertStringContainsString('Secure;', $pending);
        $this->assertStringContainsString('Path=/account', $pending);
        $this->assertSame('no-referrer', $anon->header('Referrer-Policy'));
        // An unknown but well-shaped token gets the same answer (and may still be remembered —
        // remembering costs nothing and says nothing); a malformed one is not remembered at all.
        $unknown = $kernel->handle(new Request('GET', '/account/link/'.self::UNKNOWN_TOKEN));
        $this->assertSame(303, $unknown->status());
        $this->assertSame('/account/login', $unknown->header('Location'));
        foreach (['abc', 'not-a-token!!'] as $probe) {
            $other = $kernel->handle(new Request('GET', '/account/link/'.rawurlencode($probe)));
            $this->assertSame(303, $other->status(), $probe);
            $this->assertSame('/account/login', $other->header('Location'), $probe);
            $this->assertNull($other->header('Set-Cookie'), 'only a shape-valid token is remembered: '.$probe);
        }

        // 2) With a live session the link opens its own invoice; a foreign or malformed one is the
        //    usual uniform 404. The token never appears in a redirect target.
        $own = $kernel->handle(new Request('GET', '/account/link/'.self::OWN_TOKEN, ['cookie'=>$sessionCookie]));
        $this->assertSame(303, $own->status());
        $this->assertSame('/account/invoices/'.self::STORE.'/'.self::OWN, $own->header('Location'));
        $this->assertStringNotContainsString(self::OWN_TOKEN, (string) $own->header('Location'));
        $this->assertSame('no-store', $own->header('Cache-Control'));
        foreach ([self::FOREIGN_TOKEN, self::UNKNOWN_TOKEN, 'abc'] as $probe) {
            $foreign = $kernel->handle(new Request('GET', '/account/link/'.rawurlencode($probe), ['cookie'=>$sessionCookie]));
            $this->assertSame(404, $foreign->status(), $probe);
            $this->assertNull($foreign->header('Location'), $probe);
            $this->assertSame('no-store', $foreign->header('Cache-Control'), $probe);
        }
        $this->assertSame(405, $kernel->handle(new Request('POST', '/account/link/'.self::OWN_TOKEN))->status());

        // 3) The real path: link remembered, code entered, landing on the linked invoice.
        $landing = $this->login($kernel, $sms, 'kandoo_pending_link='.self::OWN_TOKEN);
        $this->assertSame(303, $landing->status());
        $this->assertSame('/account/invoices/'.self::STORE.'/'.self::OWN, $landing->header('Location'));
        $this->assertStringContainsString('kandoo_session=', (string) $landing->header('Set-Cookie'));

        // 4) The same remembered link is a no-op for a number the invoice does not belong to.
        $fallback = $this->login($kernel, $sms, 'kandoo_pending_link='.self::FOREIGN_TOKEN);
        $this->assertSame(303, $fallback->status());
        $this->assertSame('/account/invoices', $fallback->header('Location'));

        // 5) A login without any remembered link behaves exactly as before.
        $plain = $this->login($kernel, $sms, '');
        $this->assertSame('/account/invoices', $plain->header('Location'));
    }

    /** Runs the HTML login form end to end and returns the verify response. */
    private function login(Kernel $kernel, object $sms, string $extraCookie): \Kandoo\Cloud\Http\Response
    {
        // The two-code budget of one announcement and the per-phone issue window are pinned by their
        // own tests; this one needs several logins, so both counters are reset before each of them.
        $pdo = $this->db()->pdo();
        $pdo->exec('UPDATE cloud_sms_announcements SET code_issues = 0');
        $pdo->exec('DELETE FROM cloud_otp_challenges');

        $login = $kernel->handle(new Request('GET', '/account/login'));
        preg_match('/name="csrf" value="([^"]+)"/', $login->body(), $csrf);
        preg_match('/name="key" value="([^"]+)"/', $login->body(), $key);
        $cookie = 'kandoo_csrf='.$csrf[1].($extraCookie === '' ? '' : '; '.$extraCookie);
        $issue = $kernel->handle(new Request('POST', '/account/login', ['cookie'=>$cookie], [], http_build_query(['csrf'=>$csrf[1], 'key'=>$key[1], 'phone'=>self::PHONE])));
        $this->assertSame(200, $issue->status(), 'issue: '.$issue->body());
        preg_match('/name="challenge" value="([^"]+)"/', $issue->body(), $challenge);
        $this->assertNotEmpty($challenge[1] ?? '', 'challenge id');
        $codes = $sms->codes;
        $code = (string) end($codes);
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/D', $code);
        return $kernel->handle(new Request('POST', '/account/verify', ['cookie'=>$cookie], [], http_build_query(['csrf'=>$csrf[1], 'challenge'=>$challenge[1], 'code'=>$code])));
    }
}
