<?php

declare(strict_types=1);

namespace Platform\Services;

use PDO;

/**
 * Sign in on a new device with the shop's email and authenticator code (owner, 2026-12-30): "instead of having to go to
 * the main device and changing the transfer ... a login using email and authenticator code on a new device will
 * transfer the data and you'll be asked if you want to change the primary device to that current one".
 *
 *  - TURNING IT ON happens once, on the shop's primary device: it sends an email address and the authenticator key its
 *    administrator already uses (so the owner keeps one authenticator entry), with a code made from that key. The key
 *    is kept encrypted (AES-256-GCM, DarajaVault's format, its own key file config/shop_signin.key, made on first use
 *    and never sent anywhere). Losing that file only means turning sign-in on again.
 *  - SIGNING IN is done by a newly registered device (it holds its own api key already): the email and a current code
 *    move it into the shop, exactly as an invite code does (the same "a device with peers cannot move" rule), and give
 *    a native device a one-time grant, valid 24 hours, to become the shop's primary device. A code is used once.
 *  - TAKING OVER with that grant makes the device the primary device and takes the former primary device(s) out of the
 *    shop (status 'disabled', as a revoke does): the owner chose "removed automatically". The removed device finds out
 *    on its next call (403) and goes back to the payments page.
 *  - LIMITS: only wrong tries are counted - 5 an hour per device, 10 an hour per address, 5 an hour and 20 a day per
 *    email. The answer is the same whether the email is set up or not.
 */
final class ShopSignin
{
    public const GRANT_HOURS = 24;

    private ?DarajaVault $vault = null;

    public function __construct(private PDO $pdo, private ?string $keyFile = null)
    {
    }

    public static function email(string $email): string
    {
        return strtolower(trim($email));
    }

    public static function emailOk(string $email): bool
    {
        return strlen($email) <= 190 && preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $email) === 1;
    }

    /** A key the apps make: 16 base32 characters (32 before 2.1.6). */
    public static function secretOk(string $secret): bool
    {
        return preg_match('/^(?:[A-Z2-7]{16}|[A-Z2-7]{32})$/', $secret) === 1;
    }

    /** {enabled, email, updated_at} for the shop's primary device. */
    public function status(int $shopId): array
    {
        $stmt = $this->pdo->prepare('SELECT email, updated_at FROM shop_signins WHERE shop_id = ?');
        $stmt->execute([$shopId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row
            ? ['enabled' => true, 'email' => (string) $row['email'], 'updated_at' => (string) $row['updated_at']]
            : ['enabled' => false, 'email' => null, 'updated_at' => null];
    }

    /** @throws ShopSigninRefusal */
    public function turnOn(int $shopId, int $clientId, string $email, string $secret, string $code): array
    {
        $email = self::email($email);
        $secret = strtoupper(str_replace(' ', '', trim($secret)));
        if (!self::emailOk($email)) {
            throw new ShopSigninRefusal('Enter a valid email address.', 422);
        }
        if (!self::secretOk($secret)) {
            throw new ShopSigninRefusal('Set up an authenticator on this device first.', 422);
        }
        $step = self::matchingStep($secret, trim($code), 0);
        if ($step === null) {
            throw new ShopSigninRefusal('The authenticator code did not match. Check the time on this device and try again.', 422);
        }
        $this->pdo->prepare('INSERT INTO shop_signins (shop_id, email, secret_sealed, last_step, set_by_client_id, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())
                ON DUPLICATE KEY UPDATE email = VALUES(email), secret_sealed = VALUES(secret_sealed), last_step = VALUES(last_step),
                    set_by_client_id = VALUES(set_by_client_id), updated_at = UTC_TIMESTAMP()')
            ->execute([$shopId, $email, $this->vault()->seal(['secret' => $secret]), $step, $clientId]);
        return $this->status($shopId);
    }

    public function turnOff(int $shopId): void
    {
        $this->pdo->prepare('DELETE FROM shop_signins WHERE shop_id = ?')->execute([$shopId]);
        // A grant not used yet goes too: it came from a sign-in the owner no longer wants.
        $this->pdo->prepare('DELETE FROM shop_signin_grants WHERE shop_id = ? AND used_at IS NULL')->execute([$shopId]);
    }

    /**
     * Which shop [$email] + [$code] opens (and the code's step, for [spend]); null for a wrong pair (the try is counted).
     * Nothing is locked: [spend] is what makes a code work once, atomically.
     *
     * @throws ShopSigninRefusal 429 when the limits are reached
     */
    public function findShop(string $email, string $code, string $ip, int $clientId): ?array
    {
        $email = self::email($email);
        $code = trim($code);
        if ($this->tooMany($email, $ip, $clientId)) {
            throw new ShopSigninRefusal('Too many tries. Wait an hour and try again, or use an invite code from the main device.', 429);
        }
        $found = null;
        if (self::emailOk($email) && preg_match('/^\d{6}$/', $code) === 1) {
            $rows = $this->pdo->prepare('SELECT shop_id, secret_sealed, last_step FROM shop_signins WHERE email = ? ORDER BY shop_id');
            $rows->execute([$email]);
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $secret = $this->vault()->open((string) $row['secret_sealed'])['secret'] ?? null;
                if ($secret === null || !self::secretOk($secret)) {
                    continue;
                }
                $step = self::matchingStep($secret, $code, (int) $row['last_step']);
                if ($step !== null) {
                    $found = ['shop_id' => (int) $row['shop_id'], 'step' => $step];
                    break;
                }
            }
        }
        if ($found === null) {
            $this->pdo->prepare('INSERT INTO shop_signin_attempts (email, ip_address, client_id, attempted_at) VALUES (?, ?, ?, UTC_TIMESTAMP())')
                ->execute([substr($email, 0, 190), substr($ip, 0, 45), $clientId]);
        }
        return $found;
    }

    /** The code is spent: the same code cannot sign in a second device. */
    public function spend(int $shopId, int $step): bool
    {
        $stmt = $this->pdo->prepare('UPDATE shop_signins SET last_step = ? WHERE shop_id = ? AND last_step < ?');
        $stmt->execute([$step, $shopId, $step]);
        return $stmt->rowCount() === 1;
    }

    /** A one-time grant to become the primary device; returns the token (only its hash is kept). */
    public function grant(int $shopId, int $clientId): string
    {
        $token = bin2hex(random_bytes(32));
        $this->pdo->prepare('DELETE FROM shop_signin_grants WHERE client_id = ? AND used_at IS NULL')->execute([$clientId]);
        $this->pdo->prepare('INSERT INTO shop_signin_grants (shop_id, client_id, token_hash, created_at, expires_at)
                VALUES (?, ?, ?, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? HOUR))')
            ->execute([$shopId, $clientId, hash('sha256', $token), self::GRANT_HOURS]);
        return $token;
    }

    /**
     * Makes [$client] the shop's primary device with its grant and takes the former primary device(s) out of the shop.
     * Returns the labels of the devices taken out.
     *
     * @throws ShopSigninRefusal
     */
    public function takePrimary(array $client, string $token): array
    {
        $token = trim($token);
        if (preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            throw new ShopSigninRefusal('This sign-in can no longer make this device the main device. Sign in again.', 422);
        }
        if ($client['channel'] !== 'native') {
            throw new ShopSigninRefusal('Only an installed app (Windows or Android) can be the main device.', 422);
        }
        $shopId = (int) $client['shop_id'];
        $clientId = (int) $client['id'];
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM shops WHERE id = ? FOR UPDATE')->execute([$shopId]);
            $grant = $this->pdo->prepare('SELECT id FROM shop_signin_grants
                WHERE token_hash = ? AND client_id = ? AND shop_id = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP() FOR UPDATE');
            $grant->execute([hash('sha256', $token), $clientId, $shopId]);
            $grantId = (int) $grant->fetchColumn();
            if ($grantId <= 0) {
                $this->pdo->rollBack();
                throw new ShopSigninRefusal('This sign-in can no longer make this device the main device. Sign in again.', 422);
            }
            $me = $this->pdo->prepare('SELECT is_owner, status FROM clients WHERE id = ? AND shop_id = ? FOR UPDATE');
            $me->execute([$clientId, $shopId]);
            $mine = $me->fetch(PDO::FETCH_ASSOC);
            if (!$mine || $mine['status'] === 'disabled') {
                $this->pdo->rollBack();
                throw new ShopSigninRefusal('This device is no longer in the shop.', 409);
            }
            $old = $this->pdo->prepare('SELECT id, device_label FROM clients WHERE shop_id = ? AND is_owner = 1 AND id <> ? FOR UPDATE');
            $old->execute([$shopId, $clientId]);
            $removed = $old->fetchAll(PDO::FETCH_ASSOC);
            // The former primary device(s) leave the shop - the owner's choice ("removed automatically").
            $this->pdo->prepare("UPDATE clients SET is_owner = 0, status = 'disabled' WHERE shop_id = ? AND is_owner = 1 AND id <> ?")
                ->execute([$shopId, $clientId]);
            $this->pdo->prepare('UPDATE clients SET is_owner = 1 WHERE id = ? AND shop_id = ?')->execute([$clientId, $shopId]);
            $this->pdo->prepare('UPDATE shop_signin_grants SET used_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$grantId]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return array_map(static fn (array $row): string => (string) $row['device_label'], $removed);
    }

    /** The shop's primary device as the signed-in device is told about it: {label, last_seen_at}, or null. */
    public function primaryOf(int $shopId, int $exceptClientId): ?array
    {
        $stmt = $this->pdo->prepare("SELECT device_label, last_seen_at FROM clients
            WHERE shop_id = ? AND is_owner = 1 AND status <> 'disabled' AND id <> ? ORDER BY id LIMIT 1");
        $stmt->execute([$shopId, $exceptClientId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? ['label' => (string) $row['device_label'], 'last_seen_at' => $row['last_seen_at']] : null;
    }

    private function tooMany(string $email, string $ip, int $clientId): bool
    {
        $count = function (string $where, array $args): int {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM shop_signin_attempts WHERE ' . $where);
            $stmt->execute($args);
            return (int) $stmt->fetchColumn();
        };
        $hour = 'attempted_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)';
        return $count("client_id = ? AND $hour", [$clientId]) >= 5
            || ($ip !== '' && $count("ip_address = ? AND $hour", [$ip]) >= 10)
            || $count("email = ? AND $hour", [$email]) >= 5
            || $count('email = ? AND attempted_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)', [$email]) >= 20;
    }

    private function vault(): DarajaVault
    {
        return $this->vault ??= DarajaVault::fromConfig([], $this->keyFile ?? __DIR__ . '/../../config/shop_signin.key');
    }

    /** The 30-second step [$code] belongs to (now, or one either side), if it is after [$after]; null otherwise. */
    public static function matchingStep(string $secret, string $code, int $after, ?int $now = null): ?int
    {
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return null;
        }
        $key = self::base32($secret);
        if ($key === null) {
            return null;
        }
        $step = intdiv($now ?? time(), 30);
        foreach ([$step, $step - 1, $step + 1] as $candidate) {
            if ($candidate > $after && hash_equals(self::code($key, $candidate), $code)) {
                return $candidate;
            }
        }
        return null;
    }

    public static function code(string $key, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), $key, true);
        $offset = ord($hash[19]) & 0x0f;
        $value = ((ord($hash[$offset]) & 0x7f) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);
        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public static function base32(string $secret): ?string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split(strtoupper($secret)) as $char) {
            $index = strpos($alphabet, $char);
            if ($index === false) {
                return null;
            }
            $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }
}
