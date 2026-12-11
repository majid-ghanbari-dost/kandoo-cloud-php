<?php

declare(strict_types=1);

namespace Kandoo\Cloud\Customer;

use Kandoo\Cloud\Database;
use Kandoo\Cloud\Support\Clock;
use Kandoo\Cloud\Support\RandomToken;
use Kandoo\Cloud\Support\Uuid;

/** Database-backed OTP operations. All state transitions that affect limits lock rows. */
final class CustomerAuth
{
    public function __construct(private array $config, private Database $db, private Clock $clock, private ?OtpTransport $transport = null, private ?\Kandoo\Cloud\Sms\SmsCostRecorder $cost = null) {}

    /** @return array{status:string,challenge_id?:string,expires_at?:int} */
    public function issue(string $phone, string $key, string $device): array
    {
        if (!($this->config['enabled'] ?? false) || $this->transport === null) { return ['status' => 'UNAVAILABLE']; }
        if (preg_match('/^\+[1-9][0-9]{7,14}$/D', $phone) !== 1 || $key === '' || strlen($key) > 128 || !self::validDevice($device)) { return ['status' => 'INVALID']; }
        $pdo = $this->db->pdo();
        $now = $this->clock->nowUnix();
        // Idempotency keys are global but keyed before persistence: no raw key or code stored.
        $keyHash = hash_hmac('sha256', $key, $this->config['otp_pepper']);
        $deviceHash = hash_hmac('sha256', $device, $this->config['otp_pepper']);
        $phoneHash = hash_hmac('sha256', $phone, $this->config['otp_pepper']);
        $day = intdiv($now, 86400) * 86400;
        // The three rows this transaction needs are created in autocommit, BEFORE it starts, and then
        // only locked inside it. Doing `INSERT IGNORE` under an open transaction while other requests
        // do the same takes insert-intention and shared locks that are then upgraded to exclusive by
        // `SELECT ... FOR UPDATE` — a deadlock recipe, and one that was reachable in practice: 20
        // simultaneous retries of one idempotency key produced eight 500s
        // (`SQLSTATE[40001] ... 1213 Deadlock ... CustomerAuth.php:32`). In autocommit each statement
        // commits on its own, so a duplicate is a no-op, not a held lock.
        foreach ([['INSERT IGNORE INTO cloud_customer_devices (device_hash) VALUES (?)', [$deviceHash]],
                  ['INSERT IGNORE INTO cloud_otp_idempotency_locks (idempotency_hash,created_at) VALUES (?,?)', [$keyHash, $now]],
                  ['INSERT IGNORE INTO cloud_customer_phones (phone) VALUES (?)', [$phone]]] as [$sql, $params]) {
            $pdo->prepare($sql)->execute($params);
        }
        $pdo->beginTransaction();
        try {
            // Lock one device row so concurrent distinct-number claims cannot exceed the daily limit.
            $q = $pdo->prepare('SELECT device_hash FROM cloud_customer_devices WHERE device_hash=? FOR UPDATE'); $q->execute([$deviceHash]); $q->fetch();
            $q = $pdo->prepare('SELECT phone_hash FROM cloud_customer_device_numbers WHERE device_hash=? AND day_start=? AND phone_hash=?');
            $q->execute([$deviceHash, $day, $phoneHash]);
            if ($q->fetchColumn() === false) {
                $q = $pdo->prepare('SELECT COUNT(*) FROM cloud_customer_device_numbers WHERE device_hash=? AND day_start=?');
                $q->execute([$deviceHash, $day]);
                if ((int)$q->fetchColumn() >= ($this->config['device_numbers_per_day'] ?? 3)) { $pdo->commit(); return ['status'=>'RATE_LIMITED']; }
                $q = $pdo->prepare('INSERT INTO cloud_customer_device_numbers (device_hash,day_start,phone_hash) VALUES (?,?,?)');
                $q->execute([$deviceHash,$day,$phoneHash]);
            }
            $q = $pdo->prepare('SELECT idempotency_hash FROM cloud_otp_idempotency_locks WHERE idempotency_hash = ? FOR UPDATE'); $q->execute([$keyHash]); $q->fetch();
            $q = $pdo->prepare('SELECT phone FROM cloud_customer_phones WHERE phone = ? FOR UPDATE'); $q->execute([$phone]); $q->fetch();
            $q = $pdo->prepare('SELECT phone, challenge_id, expires_at, delivery_state, device_hash FROM cloud_otp_idempotency_locks WHERE idempotency_hash = ? AND challenge_id IS NOT NULL FOR UPDATE');
            $q->execute([$keyHash]); $prior = $q->fetch();
            if ($prior !== false) {
                $pdo->commit();
                if ($prior['phone'] !== $phone || $prior['device_hash'] !== $deviceHash) { return ['status' => 'CONFLICT']; }
                if ($prior['delivery_state'] !== 'sent') { return ['status' => 'INCOMPLETE']; }
                return ['status' => 'DUPLICATE', 'challenge_id' => $prior['challenge_id'], 'expires_at' => (int) $prior['expires_at']];
            }
            $q = $pdo->prepare('SELECT COUNT(*) FROM cloud_otp_challenges WHERE phone = ? AND created_at > ?');
            $q->execute([$phone, $now - $this->config['issue_window_seconds']]);
            if ((int) $q->fetchColumn() >= $this->config['max_issues_per_window']) { $pdo->commit(); return ['status' => 'RATE_LIMITED']; }
            // §5 rule 1 (and D-C): a number may request a code only when an invoice exists for it,
            // "otherwise no SMS and a generic reply". The reply must therefore be the same one a number
            // whose two codes are spent gets — the support outcome — because answering 400 here and 429
            // there turned this endpoint into an oracle: anyone with a list of phone numbers could ask
            // which of them are Kandoo customers without ever receiving an SMS.
            $q = $pdo->prepare('SELECT 1 FROM public_invoices WHERE customer_phone=? LIMIT 1');
            $q->execute([$phone]);
            if ($q->fetchColumn() === false) { $pdo->commit(); return ['status'=>'TELEGRAM']; }
            // An invoice is not an announcement. Only an actual successful announcement
            // to this phone, still attached to the same invoice phone, grants a budget.
            $q = $pdo->prepare('SELECT a.announcement_id,a.store_id FROM cloud_sms_announcements a JOIN public_invoices i ON i.store_id=a.store_id AND i.invoice_id=a.invoice_id AND i.customer_phone=a.phone WHERE a.phone=? AND a.code_issues < ? ORDER BY a.delivered_at, a.announcement_id LIMIT 1 FOR UPDATE');
            $q->execute([$phone, $this->config['codes_per_announcement']]); $announcementRow = $q->fetch();
            if ($announcementRow === false) { $pdo->commit(); return ['status' => 'TELEGRAM']; }
            $announcement = $announcementRow['announcement_id'];
            $id = self::uuid(); $code = OtpSecrets::generateCode($this->config['code_length']);
            $expires = $now + $this->config['code_ttl_seconds'];
            $q = $pdo->prepare('UPDATE cloud_sms_announcements SET code_issues=code_issues+1 WHERE announcement_id=?'); $q->execute([$announcement]);
            $q = $pdo->prepare('INSERT INTO cloud_otp_challenges (challenge_id, phone, announcement_id, idempotency_hash, code_mac, created_at, expires_at, delivery_state, device_hash) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $q->execute([$id, $phone, $announcement, $keyHash, OtpSecrets::codeMac($this->config['otp_pepper'], $id, $code), $now, $expires, 'pending', $deviceHash]);
            $this->cost?->reserve($pdo, $id, $announcementRow['store_id'], 'otp', $now);
            $q = $pdo->prepare('UPDATE cloud_otp_idempotency_locks SET created_at=?,phone=?,device_hash=?,challenge_id=?,expires_at=?,delivery_state=? WHERE idempotency_hash=?');
            $q->execute([$now,$phone,$deviceHash,$id,$expires,'pending',$keyHash]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }
        try { $sent = $this->transport->sendCode($phone, $code); } catch (\Throwable $e) { $sent = false; }
        // A failed/ambiguous delivery consumes budget; retrying the same key cannot send twice.
        $pdo->beginTransaction();
        try {
            // The key is locked in the same order as issue() before touching the challenge.
            $q = $pdo->prepare('SELECT idempotency_hash FROM cloud_otp_idempotency_locks WHERE idempotency_hash=? FOR UPDATE');
            $q->execute([$keyHash]); $q->fetch();
            $state = $sent ? 'sent' : 'failed';
            $q = $pdo->prepare('UPDATE cloud_otp_challenges SET delivery_state=? WHERE challenge_id=?');
            $q->execute([$state, $id]);
            $q = $pdo->prepare('UPDATE cloud_otp_idempotency_locks SET delivery_state=? WHERE idempotency_hash=? AND challenge_id=?');
            $q->execute([$state, $keyHash, $id]);
            $pdo->commit();
        } catch (\Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $e; }
        return $sent ? ['status' => 'OTP_SENT', 'challenge_id' => $id, 'expires_at' => $expires] : ['status' => 'INCOMPLETE'];
    }

    /** @return array{status:string,token?:string} */
    public function verify(string $id, string $code, string $device): array
    {
        if (!($this->config['enabled'] ?? false)) { return ['status' => 'UNAVAILABLE']; }
        if (!self::validDevice($device) || Uuid::tryNormalize($id) !== $id || preg_match('/^[0-9]+$/D', $code) !== 1 || strlen($code) !== $this->config['code_length']) { return ['status' => 'INVALID']; }
        $pdo = $this->db->pdo(); $now = $this->clock->nowUnix(); $pdo->beginTransaction();
        try {
            $q = $pdo->prepare('SELECT * FROM cloud_otp_challenges WHERE challenge_id=? FOR UPDATE'); $q->execute([$id]); $row = $q->fetch();
            if ($row === false || !is_string($row['device_hash']) || !hash_equals($row['device_hash'], hash_hmac('sha256', $device, $this->config['otp_pepper'])) || $row['delivery_state'] !== 'sent' || (int) $row['consumed'] !== 0 || (int) $row['expires_at'] <= $now || (int) $row['attempts'] >= $this->config['max_attempts']) {
                $pdo->commit(); return ['status' => 'INVALID'];
            }
            $q = $pdo->prepare('UPDATE cloud_otp_challenges SET attempts=attempts+1 WHERE challenge_id=?'); $q->execute([$id]);
            if (!OtpSecrets::verifyCode($this->config['otp_pepper'], $id, $code, $row['code_mac'])) { $pdo->commit(); return ['status' => 'INVALID']; }
            $q = $pdo->prepare('UPDATE cloud_otp_challenges SET consumed=1 WHERE challenge_id=?'); $q->execute([$id]);
            $token = OtpSecrets::sessionToken();
            $q = $pdo->prepare('INSERT INTO cloud_customer_sessions (token_hash,phone,expires_at) VALUES (?,?,?)');
            $q->execute([OtpSecrets::sessionHash($token), $row['phone'], $now + $this->config['session_ttl_seconds']]);
            $pdo->commit(); return ['status' => 'OK', 'token' => $token];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $e;
        }
    }

    /** Only the challenge-bound browser can learn whether its attempts are exhausted. */
    public function challengeLocked(string $id, string $device): bool
    {
        if (!($this->config['enabled'] ?? false) || !self::validDevice($device) || Uuid::tryNormalize($id) !== $id) { return false; }
        $q = $this->db->pdo()->prepare('SELECT device_hash,attempts FROM cloud_otp_challenges WHERE challenge_id=?');
        $q->execute([$id]); $row=$q->fetch();
        return $row !== false && is_string($row['device_hash'])
            && hash_equals($row['device_hash'],hash_hmac('sha256',$device,$this->config['otp_pepper']))
            && (int)$row['attempts'] >= $this->config['max_attempts'];
    }

    public function phoneForToken(string $token): ?string
    {
        if (!($this->config['enabled'] ?? false) || preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) !== 1) { return null; }
        $q = $this->db->pdo()->prepare('SELECT phone FROM cloud_customer_sessions WHERE token_hash=? AND expires_at>?');
        $q->execute([OtpSecrets::sessionHash($token), $this->clock->nowUnix()]); $value = $q->fetchColumn();
        return $value === false ? null : (string) $value;
    }

    /**
     * Expiry of a live remembered session, or null when the token is unknown or expired.
     * Lets a native client validate a stored Bearer on start-up without reading invoice data,
     * and returns nothing about the phone (no new enumeration surface).
     */
    public function sessionExpiry(string $token): ?int
    {
        if (!($this->config['enabled'] ?? false) || preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) !== 1) { return null; }
        $q = $this->db->pdo()->prepare('SELECT expires_at FROM cloud_customer_sessions WHERE token_hash=? AND expires_at>?');
        $q->execute([OtpSecrets::sessionHash($token), $this->clock->nowUnix()]); $value = $q->fetchColumn();
        return $value === false ? null : (int) $value;
    }

    /** Revoke the presented remembered-session token; raw credentials are never stored. */
    public function revokeSession(string $token): void
    {
        if (!($this->config['enabled'] ?? false) || preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) !== 1) { return; }
        $q = $this->db->pdo()->prepare('DELETE FROM cloud_customer_sessions WHERE token_hash=?');
        $q->execute([OtpSecrets::sessionHash($token)]);
    }

    /** Administrator reset, serialized with issuance and audited without exposing the phone. */
    public function resetBudget(string $phone): bool
    {
        if (!($this->config['enabled'] ?? false) || preg_match('/^\+[1-9][0-9]{7,14}$/D', $phone) !== 1) { return false; }
        $pdo = $this->db->pdo();
        // Same rule as issue(): create the row in autocommit, then only lock it inside the transaction.
        $pdo->prepare('INSERT IGNORE INTO cloud_customer_phones (phone) VALUES (?)')->execute([$phone]);
        $pdo->beginTransaction();
        try {
            $q = $pdo->prepare('SELECT phone FROM cloud_customer_phones WHERE phone=? FOR UPDATE'); $q->execute([$phone]); $q->fetch();
            $q = $pdo->prepare('UPDATE cloud_sms_announcements SET code_issues=0 WHERE phone=?'); $q->execute([$phone]);
            $q = $pdo->prepare('INSERT INTO cloud_admin_events (event_type,occurred_at) VALUES (?,?)');
            $q->execute(['otp_reset', gmdate('Y-m-d H:i:s', $this->clock->nowUnix())]);
            $pdo->commit(); return true;
        } catch (\Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $e; }
    }

    /**
     * Every invoice of the number, newest first, each joined with the customer's first view.
     * The extra columns feed the §5 badges (InvoiceBadges): the balance the Hub recorded, and
     * whether this customer has ever opened the invoice. Nothing is computed here.
     */
    public function invoices(string $phone): array
    {
        $q = $this->db->pdo()->prepare("SELECT i.store_id, i.invoice_id, i.store_name, i.display_number, i.lifecycle_status, i.issued_at, i.payable_rials, i.remaining_balance, i.currency_unit, v.first_viewed_at FROM public_invoices i LEFT JOIN cloud_customer_invoice_views v ON v.phone=i.customer_phone AND v.store_id=i.store_id AND v.invoice_id=i.invoice_id WHERE i.customer_phone=? AND i.lifecycle_status IN ('ISSUED','REVOKED','SUPERSEDED') ORDER BY i.issued_at DESC, i.invoice_id");
        $q->execute([$phone]); return $q->fetchAll();
    }

    /**
     * The invoice a capability link points at (PRODUCT-LOGIC §2: the customer opens the link, then
     * verifies by OTP). Same rules as the public page: shape first, lookup through the token-hash
     * UNIQUE index, then a fixed-time comparison of the digest of the stored token, and the frozen
     * lifecycle filter. Anything else behaves exactly like "unknown" — the caller must not be able
     * to tell a wrong token from an invisible one.
     */
    public function invoiceByPublicToken(string $token): ?array
    {
        if (!RandomToken::hasValidShape($token)) { return null; }
        $tokenHash = RandomToken::hash($token);
        $q = $this->db->pdo()->prepare("SELECT * FROM public_invoices WHERE public_token_hash=? AND lifecycle_status IN ('ISSUED','REVOKED','SUPERSEDED')");
        $q->execute([$tokenHash]); $row = $q->fetch();
        if ($row === false || !hash_equals(hash('sha256', (string) $row['public_token']), $tokenHash)) { return null; }
        return $row;
    }

    /**
     * Remember that this customer opened this invoice (§5 "new" mark). Idempotent: the first
     * view wins, so reopening never rewrites the timestamp. Only ever called after the caller
     * has proven the invoice belongs to the number.
     */
    public function markViewed(string $phone, string $store, string $invoice): void
    {
        if ($phone === '' || Uuid::tryNormalize($store) !== $store || Uuid::tryNormalize($invoice) !== $invoice) { return; }
        $q = $this->db->pdo()->prepare('INSERT INTO cloud_customer_invoice_views (phone, store_id, invoice_id, first_viewed_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE first_viewed_at=first_viewed_at');
        $q->execute([$phone, $store, $invoice, $this->clock->nowUnix()]);
    }

    public function invoice(string $phone, string $store, string $invoice): ?array
    {
        if (Uuid::tryNormalize($store) !== $store || Uuid::tryNormalize($invoice) !== $invoice) { return null; }
        $q = $this->db->pdo()->prepare("SELECT * FROM public_invoices WHERE customer_phone=? AND store_id=? AND invoice_id=? AND lifecycle_status IN ('ISSUED','REVOKED','SUPERSEDED')");
        $q->execute([$phone, $store, $invoice]); $row = $q->fetch(); return $row === false ? null : $row;
    }

    private static function validDevice(string $device): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{43}$/D', $device) === 1;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16); $bytes[6] = chr((ord($bytes[6]) & 15) | 64); $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
        $hex = bin2hex($bytes); return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
    }
}
