<?php

declare(strict_types=1);

namespace Platform\Services;

use PDO;

/**
 * Sign in on a new device with the shop's email (owner, 2026-12-30): "instead of having to go to the main device and
 * changing the transfer ... a login using email and authenticator code on a new device will transfer the data and
 * you'll be asked if you want to change the primary device to that current one". ON BY DEFAULT since 2027-01-02 (app
 * 2.1.30), with a code EMAILED to the shop's email and, when the shop has one, its administrator's authenticator code.
 *
 *  - THE SHOP'S EMAIL: a shop that paid starts with the email its license was bought with, when a code once proved the
 *    buyer reads it (adoptPaidEmail, asked of the license server); the others confirm an email from the main device
 *    (an administrator's password, then a code sent to it: startConfirm / confirm). 2.1.28/2.1.29 set the email
 *    without a code (email_proof NULL): it still works, and the app offers to confirm it.
 *  - THE AUTHENTICATOR (optional): the key the administrator already uses on the main device, kept encrypted
 *    (AES-256-GCM, DarajaVault's format, its own key file config/shop_signin.key, made on first use and never sent
 *    anywhere). With it, signing in needs its code as well as the emailed one. Losing the key file only means the
 *    authenticator has to be added again.
 *  - SIGNING IN is done by a newly registered device (it holds its own api key already): it asks for a code to the
 *    email (sendSigninCodes: one code per shop that uses that email, for that device only, 15 minutes, once), then
 *    the code (and the authenticator code) move it into the shop, exactly as an invite code does (the same "a device
 *    with peers cannot move" rule), and give a native device a one-time grant, valid 24 hours, to become the shop's
 *    primary device.
 *  - TAKING OVER with that grant makes the device the primary device and takes the former primary device(s) out of the
 *    shop (status 'disabled', as a revoke does): the owner chose "removed automatically". The removed device finds out
 *    on its next call (403) and goes back to the payments page.
 *  - TURNING IT OFF keeps the row (enabled = 0), so it is never switched on again by itself.
 *  - LIMITS: codes sent - 5 an hour per device, 10 an hour per address, 5 an hour and 15 a day per email, 5 an hour
 *    per shop for confirming; a code takes 5 tries. Wrong tries - 5 an hour per device, 10 an hour per address, 5 an
 *    hour and 20 a day per email. The answer is the same whether the email is set up or not.
 */
final class ShopSignin
{
    public const GRANT_HOURS = 24;
    public const CODE_MINUTES = 15;
    public const CODE_TRIES = 5;
    /** How often the license server is asked for a shop's paid email while the shop has none set. */
    public const PAID_EMAIL_CHECK_HOURS = 6;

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

    /** An email as told to someone else: "jo***@example.com". */
    public static function masked(string $email): string
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return '***';
        }
        return mb_substr($email, 0, min(2, $at)) . '***' . substr($email, $at);
    }

    /** A key the apps make: 16 base32 characters (32 before 2.1.6). */
    public static function secretOk(string $secret): bool
    {
        return preg_match('/^(?:[A-Z2-7]{16}|[A-Z2-7]{32})$/', $secret) === 1;
    }

    /**
     * What the shop's primary device shows: {enabled, email, email_confirmed, authenticator, updated_at, needs_email,
     * suggested_email}. needs_email: no email is set yet (the dashboard asks an administrator for one);
     * suggested_email: the email the shop's license was bought with, when no code has proved it yet.
     */
    public function status(int $shopId): array
    {
        $stmt = $this->pdo->prepare('SELECT email, email_proof, enabled, secret_sealed, updated_at FROM shop_signins WHERE shop_id = ?');
        $stmt->execute([$shopId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return [
                'enabled' => (int) $row['enabled'] === 1,
                'email' => (string) $row['email'],
                'email_confirmed' => $row['email_proof'] !== null,
                'authenticator' => (string) ($row['secret_sealed'] ?? '') !== '',
                'updated_at' => (string) $row['updated_at'],
                'needs_email' => false,
                'suggested_email' => null,
            ];
        }
        $check = $this->pdo->prepare('SELECT paid_email FROM shop_signin_checks WHERE shop_id = ?');
        $check->execute([$shopId]);
        $suggested = $check->fetchColumn();
        return [
            'enabled' => false,
            'email' => null,
            'email_confirmed' => false,
            'authenticator' => false,
            'updated_at' => null,
            'needs_email' => true,
            'suggested_email' => is_string($suggested) && $suggested !== '' ? $suggested : null,
        ];
    }

    /**
     * 2.1.28/2.1.29's way to turn it on: an email and the administrator's authenticator key, with a code from it. The
     * email keeps its proof only when it is the same one.
     *
     * @throws ShopSigninRefusal
     */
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
        $this->pdo->prepare('INSERT INTO shop_signins (shop_id, email, email_proof, email_verified_at, enabled, secret_sealed, last_step, set_by_client_id, created_at, updated_at)
                VALUES (?, ?, NULL, NULL, 1, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())
                ON DUPLICATE KEY UPDATE
                    email_proof = IF(email = VALUES(email), email_proof, NULL),
                    email_verified_at = IF(email = VALUES(email), email_verified_at, NULL),
                    email = VALUES(email), enabled = 1, secret_sealed = VALUES(secret_sealed), last_step = VALUES(last_step),
                    set_by_client_id = VALUES(set_by_client_id), updated_at = UTC_TIMESTAMP()')
            ->execute([$shopId, $email, $this->vault()->seal(['secret' => $secret]), $step, $clientId]);
        return $this->status($shopId);
    }

    /** Switched off, the email is kept (so it is never switched on again by itself); codes and grants not used yet go. */
    public function turnOff(int $shopId): void
    {
        $this->pdo->prepare('UPDATE shop_signins SET enabled = 0, updated_at = UTC_TIMESTAMP() WHERE shop_id = ?')->execute([$shopId]);
        // A grant not used yet goes too: it came from a sign-in the owner no longer wants.
        $this->pdo->prepare('DELETE FROM shop_signin_grants WHERE shop_id = ? AND used_at IS NULL')->execute([$shopId]);
        $this->pdo->prepare("UPDATE shop_signin_codes SET used_at = UTC_TIMESTAMP() WHERE shop_id = ? AND purpose = 'signin' AND used_at IS NULL")
            ->execute([$shopId]);
    }

    /** @throws ShopSigninRefusal when the shop has no email set */
    public function turnBackOn(int $shopId): array
    {
        $stmt = $this->pdo->prepare('UPDATE shop_signins SET enabled = 1, updated_at = UTC_TIMESTAMP() WHERE shop_id = ?');
        $stmt->execute([$shopId]);
        if (!$this->status($shopId)['enabled']) {
            throw new ShopSigninRefusal('Set the shop\'s email first.', 422);
        }
        return $this->status($shopId);
    }

    /**
     * A shop with no email set starts with the one its license was bought with - at most every
     * PAID_EMAIL_CHECK_HOURS, and only when a code once proved it (otherwise it is only suggested). [$lookup] asks the
     * license server: device ids => {email, proven}. Returns the email it switched on with, or null.
     *
     * @param callable(list<string>):array<string,array{email:string,proven:bool}> $lookup
     */
    public function adoptPaidEmail(int $shopId, callable $lookup): ?string
    {
        $exists = $this->pdo->prepare('SELECT 1 FROM shop_signins WHERE shop_id = ?');
        $exists->execute([$shopId]);
        if ($exists->fetchColumn()) {
            return null;
        }
        $due = $this->pdo->prepare('SELECT 1 FROM shop_signin_checks WHERE shop_id = ? AND checked_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL '
            . self::PAID_EMAIL_CHECK_HOURS . ' HOUR)');
        $due->execute([$shopId]);
        if ($due->fetchColumn()) {
            return null;
        }
        // The shop's devices that may hold its license, the primary device first (its purchase is the one that counts).
        $devices = $this->pdo->prepare("SELECT id, device_id, is_owner FROM clients
            WHERE shop_id = ? AND status <> 'disabled' AND channel <> 'dashboard' ORDER BY is_owner DESC, id LIMIT 50");
        $devices->execute([$shopId]);
        $rows = $devices->fetchAll(PDO::FETCH_ASSOC);
        $record = $this->pdo->prepare('INSERT INTO shop_signin_checks (shop_id, checked_at, paid_email) VALUES (?, DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? HOUR), ?)
            ON DUPLICATE KEY UPDATE checked_at = VALUES(checked_at), paid_email = VALUES(paid_email)');
        try {
            $answer = $rows === [] ? [] : $lookup(array_map(static fn (array $row): string => (string) $row['device_id'], $rows));
        } catch (\Throwable) {
            // The license server could not answer: asked again in an hour, not on every screen.
            $record->execute([$shopId, self::PAID_EMAIL_CHECK_HOURS - 1, null]);
            return null;
        }
        $proven = null;
        $suggested = null;
        $mainClientId = null;
        foreach ($rows as $row) {
            $mainClientId ??= (int) $row['is_owner'] === 1 ? (int) $row['id'] : null;
            $found = $answer[(string) $row['device_id']] ?? null;
            $email = is_array($found) ? self::email((string) ($found['email'] ?? '')) : '';
            if ($email === '' || !self::emailOk($email)) {
                continue;
            }
            if (($found['proven'] ?? false) === true) {
                $proven ??= $email;
            } else {
                $suggested ??= $email;
            }
        }
        if ($proven === null) {
            $record->execute([$shopId, 0, $suggested]);
            return null;
        }
        $insert = $this->pdo->prepare("INSERT IGNORE INTO shop_signins (shop_id, email, email_proof, email_verified_at, enabled, secret_sealed, last_step, set_by_client_id, created_at, updated_at)
            VALUES (?, ?, 'paid', UTC_TIMESTAMP(), 1, NULL, 0, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $insert->execute([$shopId, $proven, $mainClientId]);
        $record->execute([$shopId, 0, null]);
        return $insert->rowCount() === 1 ? $proven : null;
    }

    /**
     * An administrator (checked by the caller) asks for a code to confirm [$email] as the shop's email: returns the
     * code to email. The previous codes of this device for confirming go.
     *
     * @throws ShopSigninRefusal
     */
    public function startConfirm(int $shopId, int $clientId, string $email): string
    {
        $email = self::email($email);
        if (!self::emailOk($email)) {
            throw new ShopSigninRefusal('Enter a valid email address.', 422);
        }
        $sent = $this->pdo->prepare("SELECT COUNT(*) FROM shop_signin_codes WHERE shop_id = ? AND purpose = 'confirm'
            AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)");
        $sent->execute([$shopId]);
        if ((int) $sent->fetchColumn() >= 5) {
            throw new ShopSigninRefusal('Too many codes asked for. Wait an hour and try again.', 429);
        }
        $this->pdo->prepare("UPDATE shop_signin_codes SET used_at = UTC_TIMESTAMP() WHERE client_id = ? AND purpose = 'confirm' AND used_at IS NULL")
            ->execute([$clientId]);
        return $this->newCode('confirm', $shopId, $email, $clientId, '');
    }

    /** Forgets a code that could not be emailed (so it does not count against the limits). */
    public function dropCode(string $purpose, int $shopId, string $email, string $code): void
    {
        $this->pdo->prepare('DELETE FROM shop_signin_codes WHERE purpose = ? AND shop_id = ? AND code_hash = ? AND used_at IS NULL')
            ->execute([$purpose, $shopId, self::codeHash($purpose, self::email($email), $code)]);
    }

    /**
     * The emailed code is right: [$email] becomes the shop's email, confirmed, and sign-in is on. With [$secret] (the
     * confirming administrator's authenticator key, checked with a code made from it) the authenticator is set too;
     * without it, an authenticator already set is kept. Returns [status, the former confirmed email when it changed].
     *
     * @return array{0:array,1:?string}
     * @throws ShopSigninRefusal
     */
    public function confirm(int $shopId, int $clientId, string $email, string $code, ?string $secret, string $secretCode): array
    {
        $email = self::email($email);
        $code = trim($code);
        $sealed = null;
        $step = 0;
        if ($secret !== null) {
            $secret = strtoupper(str_replace(' ', '', trim($secret)));
            $step = self::secretOk($secret) ? (self::matchingStep($secret, trim($secretCode), 0) ?? 0) : 0;
            if ($step === 0) {
                throw new ShopSigninRefusal('The authenticator code did not match. Check the time on this device and try again.', 422);
            }
            $sealed = $this->vault()->seal(['secret' => $secret]);
        }
        $find = $this->pdo->prepare("SELECT id, code_hash, attempts FROM shop_signin_codes WHERE purpose = 'confirm' AND shop_id = ? AND client_id = ?
            AND email = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1");
        $find->execute([$shopId, $clientId, $email]);
        $live = $find->fetch(PDO::FETCH_ASSOC);
        if (!$live || (int) $live['attempts'] >= self::CODE_TRIES) {
            throw new ShopSigninRefusal('That code has run out. Ask for a new code.', 422);
        }
        if (preg_match('/^\d{6}$/', $code) !== 1 || !hash_equals((string) $live['code_hash'], self::codeHash('confirm', $email, $code))) {
            $this->pdo->prepare('UPDATE shop_signin_codes SET attempts = attempts + 1 WHERE id = ?')->execute([(int) $live['id']]);
            throw new ShopSigninRefusal('That code is not right. Check the email and try again.', 422);
        }
        $this->pdo->beginTransaction();
        try {
            $use = $this->pdo->prepare('UPDATE shop_signin_codes SET used_at = UTC_TIMESTAMP() WHERE id = ? AND used_at IS NULL');
            $use->execute([(int) $live['id']]);
            if ($use->rowCount() !== 1) {
                $this->pdo->rollBack();
                throw new ShopSigninRefusal('That code has run out. Ask for a new code.', 422);
            }
            $before = $this->pdo->prepare('SELECT email, email_proof FROM shop_signins WHERE shop_id = ? FOR UPDATE');
            $before->execute([$shopId]);
            $old = $before->fetch(PDO::FETCH_ASSOC) ?: null;
            $this->pdo->prepare("INSERT INTO shop_signins (shop_id, email, email_proof, email_verified_at, enabled, secret_sealed, last_step, set_by_client_id, created_at, updated_at)
                    VALUES (?, ?, 'code', UTC_TIMESTAMP(), 1, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())
                    ON DUPLICATE KEY UPDATE email = VALUES(email), email_proof = 'code', email_verified_at = UTC_TIMESTAMP(), enabled = 1,
                        secret_sealed = IF(? = 1, VALUES(secret_sealed), secret_sealed), last_step = IF(? = 1, VALUES(last_step), last_step),
                        set_by_client_id = VALUES(set_by_client_id), updated_at = UTC_TIMESTAMP()")
                ->execute([$shopId, $email, $sealed, $step, $clientId, $sealed !== null ? 1 : 0, $sealed !== null ? 1 : 0]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        $former = ($old !== null && $old['email_proof'] !== null && (string) $old['email'] !== $email) ? (string) $old['email'] : null;
        return [$this->status($shopId), $former];
    }

    /**
     * Sets (with [$secret], checked with a code made from it) or removes (null) the shop's authenticator.
     *
     * @throws ShopSigninRefusal
     */
    public function setAuthenticator(int $shopId, int $clientId, ?string $secret, string $code): array
    {
        if (!$this->status($shopId)['email']) {
            throw new ShopSigninRefusal('Set the shop\'s email first.', 422);
        }
        if ($secret === null) {
            $this->pdo->prepare('UPDATE shop_signins SET secret_sealed = NULL, set_by_client_id = ?, updated_at = UTC_TIMESTAMP() WHERE shop_id = ?')
                ->execute([$clientId, $shopId]);
            return $this->status($shopId);
        }
        $secret = strtoupper(str_replace(' ', '', trim($secret)));
        if (!self::secretOk($secret)) {
            throw new ShopSigninRefusal('Set up an authenticator on this device first.', 422);
        }
        $step = self::matchingStep($secret, trim($code), 0);
        if ($step === null) {
            throw new ShopSigninRefusal('The authenticator code did not match. Check the time on this device and try again.', 422);
        }
        $this->pdo->prepare('UPDATE shop_signins SET secret_sealed = ?, last_step = ?, set_by_client_id = ?, updated_at = UTC_TIMESTAMP() WHERE shop_id = ?')
            ->execute([$this->vault()->seal(['secret' => $secret]), $step, $clientId, $shopId]);
        return $this->status($shopId);
    }

    /**
     * A new device asks for a code to [$email]: one code per shop that signs in with that email (on), for that device
     * only. Returns [[shop_id, code], ...] to email - empty for an email no shop uses (the caller answers the same).
     *
     * @return list<array{shop_id:int,code:string}>
     * @throws ShopSigninRefusal 429 when the limits are reached
     */
    public function signinCodes(string $email, string $ip, int $clientId): array
    {
        $email = self::email($email);
        if (!self::emailOk($email)) {
            throw new ShopSigninRefusal('Enter a valid email address.', 422);
        }
        $count = function (string $where, array $args): int {
            $stmt = $this->pdo->prepare("SELECT COUNT(DISTINCT created_at, client_id) FROM shop_signin_codes WHERE purpose = 'signin' AND " . $where);
            $stmt->execute($args);
            return (int) $stmt->fetchColumn();
        };
        $hour = 'created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)';
        if ($count("client_id = ? AND $hour", [$clientId]) >= 5
            || ($ip !== '' && $count("ip_address = ? AND $hour", [$ip]) >= 10)
            || $count("email = ? AND $hour", [$email]) >= 5
            || $count('email = ? AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)', [$email]) >= 15) {
            throw new ShopSigninRefusal('Too many codes asked for. Wait an hour and try again, or use an invite code from the main device.', 429);
        }
        $shops = $this->pdo->prepare('SELECT shop_id FROM shop_signins WHERE email = ? AND enabled = 1 ORDER BY shop_id LIMIT 5');
        $shops->execute([$email]);
        $ids = array_map('intval', $shops->fetchAll(PDO::FETCH_COLUMN));
        if ($ids === []) {
            // Counted like a real one, so the limits do not tell a used email from an unused one.
            $this->pdo->prepare("INSERT INTO shop_signin_codes (purpose, shop_id, email, client_id, ip_address, code_hash, created_at, expires_at, used_at)
                    VALUES ('signin', 0, ?, ?, ?, '', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
                ->execute([$email, $clientId, substr($ip, 0, 45)]);
            return [];
        }
        // A new code replaces this device's earlier ones.
        $this->pdo->prepare("UPDATE shop_signin_codes SET used_at = UTC_TIMESTAMP() WHERE client_id = ? AND purpose = 'signin' AND used_at IS NULL")
            ->execute([$clientId]);
        $codes = [];
        $taken = [];
        foreach ($ids as $shopId) {
            $code = $this->newCode('signin', $shopId, $email, $clientId, $ip, $taken);
            $taken[$code] = true;
            $codes[] = ['shop_id' => $shopId, 'code' => $code];
        }
        return $codes;
    }

    /**
     * Which shop [$email] + the emailed [$code] (and, when the shop has an authenticator, [$authCode]) opens for
     * [$clientId]: {shop_id, code_id, step}; a wrong pair is counted. Nothing is used up here: [useCode] and [spend]
     * do that, atomically.
     *
     * @throws ShopSigninRefusal 422 (reason authenticator_required) when the shop needs its authenticator code too;
     *     429 when the limits are reached
     */
    public function findByEmailCode(string $email, string $code, string $authCode, string $ip, int $clientId): ?array
    {
        $email = self::email($email);
        $code = trim($code);
        $authCode = trim($authCode);
        if ($this->tooMany($email, $ip, $clientId)) {
            throw new ShopSigninRefusal('Too many tries. Wait an hour and try again, or use an invite code from the main device.', 429);
        }
        $found = null;
        $liveIds = [];
        if (self::emailOk($email) && preg_match('/^\d{6}$/', $code) === 1) {
            $rows = $this->pdo->prepare("SELECT c.id, c.shop_id, c.code_hash, c.attempts, s.secret_sealed, s.last_step
                FROM shop_signin_codes c JOIN shop_signins s ON s.shop_id = c.shop_id AND s.email = c.email AND s.enabled = 1
                WHERE c.purpose = 'signin' AND c.email = ? AND c.client_id = ? AND c.used_at IS NULL AND c.expires_at > UTC_TIMESTAMP()
                ORDER BY c.id");
            $rows->execute([$email, $clientId]);
            $hash = self::codeHash('signin', $email, $code);
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ((int) $row['attempts'] >= self::CODE_TRIES) {
                    continue;
                }
                $liveIds[] = (int) $row['id'];
                if ($found === null && hash_equals((string) $row['code_hash'], $hash)) {
                    $found = $row;
                }
            }
        }
        if ($found !== null && (string) ($found['secret_sealed'] ?? '') !== '') {
            if ($authCode === '') {
                // The emailed code is right and kept for the next try: only now is the shop's authenticator mentioned.
                throw new ShopSigninRefusal('Now enter the code from the shop administrator\'s authenticator app.', 422, 'authenticator_required');
            }
            $secret = $this->vault()->open((string) $found['secret_sealed'])['secret'] ?? null;
            $step = ($secret !== null && self::secretOk($secret)) ? self::matchingStep($secret, $authCode, (int) $found['last_step']) : null;
            if ($step === null) {
                $this->countWrong($email, $ip, $clientId, [(int) $found['id']]);
                throw new ShopSigninRefusal('The authenticator code is wrong. A code works only once: if you have just used it, wait for the next one.', 422, 'authenticator_required');
            }
            return ['shop_id' => (int) $found['shop_id'], 'code_id' => (int) $found['id'], 'step' => $step];
        }
        if ($found !== null) {
            return ['shop_id' => (int) $found['shop_id'], 'code_id' => (int) $found['id'], 'step' => null];
        }
        $this->countWrong($email, $ip, $clientId, $liveIds);
        return null;
    }

    /** The emailed code is used: it cannot sign in again. */
    public function useCode(int $codeId): bool
    {
        $stmt = $this->pdo->prepare('UPDATE shop_signin_codes SET used_at = UTC_TIMESTAMP() WHERE id = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()');
        $stmt->execute([$codeId]);
        return $stmt->rowCount() === 1;
    }

    private function countWrong(string $email, string $ip, int $clientId, array $codeIds): void
    {
        $this->pdo->prepare('INSERT INTO shop_signin_attempts (email, ip_address, client_id, attempted_at) VALUES (?, ?, ?, UTC_TIMESTAMP())')
            ->execute([substr($email, 0, 190), substr($ip, 0, 45), $clientId]);
        if ($codeIds !== []) {
            $this->pdo->prepare('UPDATE shop_signin_codes SET attempts = attempts + 1 WHERE id IN (' . implode(',', array_map('intval', $codeIds)) . ')')->execute();
        }
    }

    /** @param array<string,bool> $avoid codes already given out in this email (each shop gets its own) */
    private function newCode(string $purpose, int $shopId, string $email, int $clientId, string $ip, array $avoid = []): string
    {
        do {
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        } while (isset($avoid[$code]));
        $this->pdo->prepare('INSERT INTO shop_signin_codes (purpose, shop_id, email, client_id, ip_address, code_hash, created_at, expires_at)
                VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? MINUTE))')
            ->execute([$purpose, $shopId, $email, $clientId, substr($ip, 0, 45), self::codeHash($purpose, $email, $code), self::CODE_MINUTES]);
        return $code;
    }

    private static function codeHash(string $purpose, string $email, string $code): string
    {
        return hash('sha256', $purpose . '|' . $email . '|' . $code);
    }

    /** The authenticator code is spent: the same code cannot sign in a second device. */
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
