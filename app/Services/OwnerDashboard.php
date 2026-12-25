<?php

declare(strict_types=1);

namespace Platform\Services;

use PDO;

/**
 * The owner dashboard's accounts and linked shops (owner, 2026-12-24: "a person can link their multiple shops and view
 * individually the shops performance"). The reports themselves are DashboardReport's.
 *
 *  - ACCOUNTS are the dashboard's own (not a till user, not a nexapos.cc shop account): an email address, checked with
 *    an emailed 6-digit code before the account is made, and a password (password_hash). A forgotten password is reset
 *    with an emailed code, which also signs every other browser out.
 *  - SESSIONS: a signed-in browser holds a 256-bit token; only its sha256 is kept. A session lasts SESSION_DAYS from
 *    when it was last used.
 *  - LINKING: the shop's primary device makes an invite code (Settings > Sync & Invites > Invite a device, the same code a
 *    till joins with);
 *    entering it here adds a 'dashboard' member to the shop. That member has no key anyone holds (Auth refuses the
 *    channel anyway), so it can never push, pull, sell or change anything; it shows in the shop's device list as
 *    "Owner dashboard", where revoking it ends the link. Only a shop whose license, as the license server knows it, is a
 *    PAID one ('active' - not the free trial) can be linked or shown (owner's choice).
 *  - LIMITS: wrong passwords (by address and by email, and an account locks for a while after LOCK_AFTER in a row),
 *    codes sent, wrong codes and wrong invite codes are all counted in dashboard_attempts.
 *  - KNOWN ADDRESSES (security review 2026-12-25): the limits by email and the account lock would otherwise let anyone
 *    who knows an owner's email keep them out (ten wrong passwords an hour, four reset codes an hour). A network
 *    address the account signed in from in the last KNOWN_DAYS is held only to the limits by address, so the owner can
 *    still sign in and reset from their usual connection while guesses from anywhere else stay slowed down.
 */
final class OwnerDashboard
{
    public const SESSION_DAYS = 30;
    public const CODE_MINUTES = 15;
    public const CODE_TRIES = 5;
    public const MIN_PASSWORD = 8;
    public const MAX_PASSWORD = 200;
    public const LOCK_AFTER = 8;
    public const LOCK_MINUTES = 15;
    public const MAX_LINKS = 50;
    public const KNOWN_DAYS = 30;
    /** The owner dashboard code a shop's primary device makes: the invite code's letters, but no time limit, once. */
    private const LINK_CODE_ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    private const NO_CODE = 'That code is not right, or it has already been used. On the shop\'s main device open Settings > Sync & Invites > Owner dashboard code and make a code: it never expires and works once.';

    /** kind => [per address, per email, minutes] */
    private const LIMITS = [
        'signin' => [30, 10, 60],
        'code_send' => [10, 4, 60],
        'code_wrong' => [30, 15, 60],
        'link' => [10, 10, 60],
    ];

    public function __construct(private PDO $pdo, private array $config, private ?SupportMailer $mailer = null)
    {
    }

    // ---- accounts ---------------------------------------------------------------------------------------------------

    /** Sends the code that checks the address of a new account; the name and password wait with it. */
    public function startSignUp(string $email, string $name, string $password, string $ip): void
    {
        $email = self::email($email);
        $name = self::name($name);
        self::checkPassword($password);
        if ($this->account($email) !== null) {
            // The same answer as a new address (no telling which emails have an account): the owner of the address is
            // told by email instead.
            $this->sendAlreadyHaveAccount($email, $ip);
            return;
        }
        $this->sendCode($email, 'signup', $ip, $name, password_hash($password, PASSWORD_DEFAULT));
    }

    /** @return array{token:string,account:array<string,mixed>} */
    public function finishSignUp(string $email, string $code, string $ip): array
    {
        $email = self::email($email);
        $row = $this->useCode($email, 'signup', $code, $ip);
        if ($this->account($email) !== null) {
            throw new DashboardRefusal('There is already a dashboard account with this email. Sign in.', 409, 'exists');
        }
        try {
            $this->pdo->prepare('INSERT INTO dashboard_accounts (email, name, password_hash, created_at, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())')
                ->execute([$email, (string) $row['pending_name'], (string) $row['pending_password_hash']]);
        } catch (\PDOException $e) {
            if ($this->account($email) !== null) {
                throw new DashboardRefusal('There is already a dashboard account with this email. Sign in.', 409, 'exists');
            }
            throw $e;
        }
        $account = $this->account($email);
        $this->note('signin_ok', $ip, $email);
        return ['token' => $this->newSession((int) $account['id']), 'account' => self::publicAccount($account)];
    }

    /** @return array{token:string,account:array<string,mixed>} */
    public function signIn(string $email, string $password, string $ip): array
    {
        $email = self::email($email);
        $known = $this->knownAddress($ip, $email);
        if ($this->tooMany('signin', $ip, $email, $known)) {
            throw new DashboardRefusal('Too many tries. Wait a while and try again, or reset your password.', 429, 'rate_limited');
        }
        $account = $this->account($email);
        // Locked: the same words as the limit above, so a lock does not tell that the email has an account.
        if (!$known && $account !== null && $account['locked_until'] !== null && strtotime($account['locked_until'] . ' UTC') > time()) {
            throw new DashboardRefusal('Too many tries. Wait a while and try again, or reset your password.', 429, 'rate_limited');
        }
        // An unknown email takes as long as a wrong password, so the answer's timing does not tell which emails have accounts.
        static $dummy = null;
        $hash = $account['password_hash'] ?? ($dummy ??= password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT));
        if (!password_verify($password, (string) $hash) || $account === null) {
            $this->note('signin', $ip, $email);
            if ($account !== null) {
                $this->pdo->prepare('UPDATE dashboard_accounts SET failed_sign_ins = failed_sign_ins + 1,
                        locked_until = CASE WHEN failed_sign_ins + 1 >= ? THEN DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? MINUTE) ELSE locked_until END
                    WHERE id = ?')->execute([self::LOCK_AFTER, self::LOCK_MINUTES, $account['id']]);
            }
            throw new DashboardRefusal('The email or password is wrong.', 401, 'wrong_password');
        }
        $this->pdo->prepare('UPDATE dashboard_accounts SET failed_sign_ins = 0, locked_until = NULL WHERE id = ?')->execute([$account['id']]);
        $this->note('signin_ok', $ip, $email);
        if (password_needs_rehash((string) $account['password_hash'], PASSWORD_DEFAULT)) {
            $this->pdo->prepare('UPDATE dashboard_accounts SET password_hash = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), $account['id']]);
        }
        return ['token' => $this->newSession((int) $account['id']), 'account' => self::publicAccount($account)];
    }

    /** Sends a reset code when there is an account; says the same either way (it does not tell which emails have one). */
    public function startReset(string $email, string $ip): void
    {
        $email = self::email($email);
        if ($this->account($email) === null) {
            // Counted like a real send, so asking about many addresses is limited the same way.
            if ($this->tooMany('code_send', $ip, $email)) {
                throw new DashboardRefusal('Too many codes asked for. Wait a while and try again.', 429, 'rate_limited');
            }
            $this->note('code_send', $ip, $email);
            return;
        }
        $this->sendCode($email, 'reset', $ip);
    }

    /** @return array{token:string,account:array<string,mixed>} */
    public function finishReset(string $email, string $code, string $password, string $ip): array
    {
        $email = self::email($email);
        self::checkPassword($password);
        $this->useCode($email, 'reset', $code, $ip);
        $account = $this->account($email);
        if ($account === null) {
            throw new DashboardRefusal('There is no dashboard account with this email.', 404, 'not_found');
        }
        $this->pdo->prepare('UPDATE dashboard_accounts SET password_hash = ?, failed_sign_ins = 0, locked_until = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $account['id']]);
        // A new password signs every other browser out.
        $this->pdo->prepare('DELETE FROM dashboard_sessions WHERE account_id = ?')->execute([$account['id']]);
        $this->note('signin_ok', $ip, $email);
        return ['token' => $this->newSession((int) $account['id']), 'account' => self::publicAccount($account)];
    }

    // ---- sessions ---------------------------------------------------------------------------------------------------

    /** The signed-in account for a session token, or null (unknown or ended). Using it keeps it going. */
    public function session(string $token): ?array
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $token)) {
            return null;
        }
        $find = $this->pdo->prepare('SELECT s.id AS session_id, a.* FROM dashboard_sessions s JOIN dashboard_accounts a ON a.id = s.account_id
            WHERE s.token_hash = ? AND s.expires_at > UTC_TIMESTAMP()');
        $find->execute([hash('sha256', $token)]);
        $account = $find->fetch(PDO::FETCH_ASSOC);
        if (!$account) {
            return null;
        }
        $this->pdo->prepare('UPDATE dashboard_sessions SET last_used_at = UTC_TIMESTAMP(), expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY) WHERE id = ?')
            ->execute([self::SESSION_DAYS, $account['session_id']]);
        return $account;
    }

    public function signOut(string $token): void
    {
        $this->pdo->prepare('DELETE FROM dashboard_sessions WHERE token_hash = ?')->execute([hash('sha256', $token)]);
    }

    // ---- linked shops -----------------------------------------------------------------------------------------------

    /**
     * The account's linked shops: name, license, and whether the shop still has the link (revoked in the app: not).
     *
     * @return list<array<string,mixed>>
     */
    public function links(int $accountId): array
    {
        $rows = $this->pdo->prepare('SELECT l.id, l.shop_id, l.created_at, c.status AS member_status, c.shop_id AS member_shop_id,
                s.business_name, s.license_verified_state, s.license_verified_until, s.license_verified_at
            FROM dashboard_links l
            JOIN clients c ON c.id = l.client_id
            JOIN shops s ON s.id = l.shop_id
            WHERE l.account_id = ?
            ORDER BY l.created_at, l.id');
        $rows->execute([$accountId]);
        $out = [];
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $removed = $row['member_status'] === 'disabled' || (int) $row['member_shop_id'] !== (int) $row['shop_id'];
            $out[] = [
                'link_id' => (int) $row['id'],
                'shop_id' => (int) $row['shop_id'],
                'name' => $this->shopName((int) $row['shop_id'], $row['business_name']),
                'linked_at' => (string) $row['created_at'],
                // revoked in the app's Devices in This Shop: the link no longer works
                'removed' => $removed,
                'license' => (string) ($row['license_verified_state'] ?? 'unknown'),
                'license_until' => $row['license_verified_until'],
                'paid' => $row['license_verified_state'] === 'active',
            ];
        }
        return $out;
    }

    /**
     * Links the shop whose code this is: its owner dashboard code (made on the shop's primary device; no time limit,
     * works once) or, as before, an invite code (15 minutes, once). The code is used up only when the link is made: a
     * shop that is already linked or has no paid license keeps its code.
     *
     * @return array<string,mixed> the new link, as links() gives it
     */
    public function link(array $account, string $code, string $ip): array
    {
        $code = strtoupper(preg_replace('/[\s-]+/', '', $code) ?? '');
        $email = (string) $account['email'];
        if ($this->tooMany('link', $ip, $email)) {
            throw new DashboardRefusal('Too many wrong codes. Wait a while and try again.', 429, 'rate_limited');
        }
        if (!preg_match('/^[23456789A-HJ-NP-Z]{8}$/', $code)) {
            $this->note('link', $ip, $email);
            throw new DashboardRefusal('That code is not right. It has 8 letters and numbers: on the shop\'s main device open Settings > Sync & Invites > Owner dashboard code and make one.', 422, 'bad_code');
        }
        $linkCodeId = 0;
        $peek = $this->pdo->prepare('SELECT id, shop_id FROM dashboard_link_codes WHERE code_hash = ? AND used_at IS NULL');
        $peek->execute([self::linkCodeHash($code)]);
        $found = $peek->fetch(PDO::FETCH_ASSOC);
        if (is_array($found)) {
            $linkCodeId = (int) $found['id'];
            $shopId = (int) $found['shop_id'];
        } else {
            $peek = $this->pdo->prepare('SELECT shop_id FROM shop_invites WHERE code = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()');
            $peek->execute([$code]);
            $shopId = (int) $peek->fetchColumn();
        }
        if ($shopId <= 0) {
            $this->note('link', $ip, $email);
            throw new DashboardRefusal(self::NO_CODE, 422, 'bad_code');
        }
        foreach ($this->links((int) $account['id']) as $existing) {
            if ($existing['shop_id'] === $shopId && !$existing['removed']) {
                throw new DashboardRefusal('This shop is already on your dashboard.', 409, 'already_linked');
            }
        }
        if (count(array_filter($this->links((int) $account['id']), static fn (array $l): bool => !$l['removed'])) >= self::MAX_LINKS) {
            throw new DashboardRefusal('A dashboard can show at most ' . self::MAX_LINKS . ' shops.', 409, 'too_many_shops');
        }
        // Paid licenses only: ask the license server now (a shop that has just bought one must not have to wait).
        if ((string) ($this->config['license_api_url'] ?? '') !== '') {
            try {
                (new LicenseCheck($this->pdo, $this->config))->refresh([$shopId], 5);
            } catch (\Throwable $e) {
                error_log('[nexapos_platform] Dashboard license check failed: ' . $e->getMessage());
            }
        }
        $state = $this->pdo->prepare('SELECT license_verified_state FROM shops WHERE id = ?');
        $state->execute([$shopId]);
        if ($state->fetchColumn() !== 'active') {
            throw new DashboardRefusal('The dashboard is for shops with a paid NexaPOS license. This shop has none (a free trial does not count): buy or renew a license in the app\'s My License, then try again (' . ($linkCodeId > 0 ? 'the same code still works' : 'the same code works for 15 minutes') . ').', 402, 'license_required');
        }

        $this->pdo->beginTransaction();
        try {
            if ($linkCodeId > 0) {
                $claim = $this->pdo->prepare('UPDATE dashboard_link_codes SET used_at = UTC_TIMESTAMP(), used_by_account_id = ? WHERE id = ? AND shop_id = ? AND used_at IS NULL');
                $claim->execute([$account['id'], $linkCodeId, $shopId]);
            } else {
                $claim = $this->pdo->prepare('UPDATE shop_invites SET used_at = UTC_TIMESTAMP() WHERE code = ? AND shop_id = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()');
                $claim->execute([$code, $shopId]);
            }
            if ($claim->rowCount() !== 1) {
                $this->pdo->rollBack();
                throw new DashboardRefusal(self::NO_CODE, 422, 'bad_code');
            }
            // An old link to this shop whose member was revoked in the app makes way for the new one.
            $this->pdo->prepare('DELETE FROM dashboard_links WHERE account_id = ? AND shop_id = ?')->execute([$account['id'], $shopId]);
            $this->pdo->prepare("INSERT INTO clients (device_id, device_label, api_key_hash, registration_secret_hash, shop_id, is_owner, channel, status)
                    VALUES (?, ?, ?, NULL, ?, 0, 'dashboard', 'active')")
                ->execute([
                    'dashboard-' . bin2hex(random_bytes(16)),
                    'Owner dashboard (' . self::maskedEmail($email) . ')',
                    // A key nobody is given: the member can never be used as a till (Auth refuses the channel anyway).
                    hash('sha256', bin2hex(random_bytes(32))),
                    $shopId,
                ]);
            $clientId = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare('INSERT INTO dashboard_links (account_id, shop_id, client_id, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP())')
                ->execute([$account['id'], $shopId, $clientId]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        foreach ($this->links((int) $account['id']) as $made) {
            if ($made['shop_id'] === $shopId) {
                return $made;
            }
        }
        throw new \RuntimeException('The new dashboard link was not found.');
    }

    // ---- the shop's owner dashboard code ---------------------------------------------------------------------------

    /**
     * Makes the shop's owner dashboard code (asked by the shop's primary device): it never expires and links one
     * dashboard, once. A shop has at most one unused code: making a new one cancels the one before. Only a hash of it is
     * kept, so it is shown once, when it is made.
     *
     * @return array{code:string,made_at:string}
     */
    public function makeLinkCode(int $shopId, int $clientId): array
    {
        $this->pdo->beginTransaction();
        try {
            // One at a time per shop, so two taps never leave two unused codes.
            $this->pdo->prepare('SELECT id FROM shops WHERE id = ? FOR UPDATE')->execute([$shopId]);
            $this->pdo->prepare('DELETE FROM dashboard_link_codes WHERE shop_id = ? AND used_at IS NULL')->execute([$shopId]);
            $code = '';
            for ($try = 0; $try < 5 && $code === ''; $try++) {
                $candidate = '';
                for ($i = 0; $i < 8; $i++) {
                    $candidate .= self::LINK_CODE_ALPHABET[random_int(0, strlen(self::LINK_CODE_ALPHABET) - 1)];
                }
                $taken = $this->pdo->prepare('SELECT (SELECT COUNT(*) FROM dashboard_link_codes WHERE code_hash = ?) + (SELECT COUNT(*) FROM shop_invites WHERE code = ?)');
                $taken->execute([self::linkCodeHash($candidate), $candidate]);
                if ((int) $taken->fetchColumn() === 0) {
                    $code = $candidate;
                }
            }
            if ($code === '') {
                throw new \RuntimeException('Could not make a unique owner dashboard code.');
            }
            $this->pdo->prepare('INSERT INTO dashboard_link_codes (shop_id, code_hash, made_by_client_id, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP())')
                ->execute([$shopId, self::linkCodeHash($code), $clientId]);
            $madeAt = (string) $this->pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return ['code' => $code, 'made_at' => $madeAt];
    }

    /**
     * Whether the shop has an unused owner dashboard code (not the code itself: only its hash is kept), and when the
     * last one was used.
     *
     * @return array{waiting:bool,made_at:?string,last_used_at:?string}
     */
    public function linkCodeStatus(int $shopId): array
    {
        $waiting = $this->pdo->prepare('SELECT MAX(created_at) FROM dashboard_link_codes WHERE shop_id = ? AND used_at IS NULL');
        $waiting->execute([$shopId]);
        $madeAt = $waiting->fetchColumn();
        $used = $this->pdo->prepare('SELECT MAX(used_at) FROM dashboard_link_codes WHERE shop_id = ? AND used_at IS NOT NULL');
        $used->execute([$shopId]);
        $usedAt = $used->fetchColumn();
        return [
            'waiting' => $madeAt !== null && $madeAt !== false,
            'made_at' => ($madeAt === null || $madeAt === false) ? null : (string) $madeAt,
            'last_used_at' => ($usedAt === null || $usedAt === false) ? null : (string) $usedAt,
        ];
    }

    private static function linkCodeHash(string $code): string
    {
        return hash('sha256', 'dashboard-link|' . $code);
    }

    /** Takes a shop off the dashboard; its 'dashboard' member leaves the shop's device list too. */
    public function unlink(int $accountId, int $linkId): void
    {
        $find = $this->pdo->prepare('SELECT client_id, shop_id FROM dashboard_links WHERE id = ? AND account_id = ?');
        $find->execute([$linkId, $accountId]);
        $link = $find->fetch(PDO::FETCH_ASSOC);
        if (!$link) {
            throw new DashboardRefusal('That shop is not on your dashboard.', 404, 'not_found');
        }
        $this->pdo->prepare("UPDATE clients SET status = 'disabled' WHERE id = ? AND shop_id = ? AND channel = 'dashboard'")
            ->execute([$link['client_id'], $link['shop_id']]);
        $this->pdo->prepare('DELETE FROM dashboard_links WHERE id = ? AND account_id = ?')->execute([$linkId, $accountId]);
    }

    /**
     * The shop behind one of the account's links, for a report: refused when the link was revoked in the app or the
     * shop's license is not a paid one. Marks the dashboard member as seen (the app's device list shows when).
     *
     * @return array{shop_id:int,name:string}
     */
    public function shopFor(int $accountId, int $linkId): array
    {
        $find = $this->pdo->prepare('SELECT l.shop_id, l.client_id, c.status, c.shop_id AS member_shop_id, s.business_name,
                s.license_verified_state, s.license_verified_at
            FROM dashboard_links l JOIN clients c ON c.id = l.client_id JOIN shops s ON s.id = l.shop_id
            WHERE l.id = ? AND l.account_id = ?');
        $find->execute([$linkId, $accountId]);
        $row = $find->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new DashboardRefusal('That shop is not on your dashboard.', 404, 'not_found');
        }
        if ($row['status'] === 'disabled' || (int) $row['member_shop_id'] !== (int) $row['shop_id']) {
            throw new DashboardRefusal('This shop removed the dashboard from its devices. Link it again with a new code from the shop\'s primary device.', 403, 'removed');
        }
        $shopId = (int) $row['shop_id'];
        $state = $row['license_verified_state'];
        // A license bought or renewed since the last check shows within a few hours; an old answer is asked again.
        $checkedAt = is_string($row['license_verified_at']) ? strtotime($row['license_verified_at'] . ' UTC') : false;
        $maxAge = max(1, (int) ($this->config['license_check_max_age_hours'] ?? 6)) * 3600;
        if (($checkedAt === false || time() - $checkedAt >= $maxAge || $state !== 'active') && (string) ($this->config['license_api_url'] ?? '') !== '') {
            if ($state !== 'active' && $checkedAt !== false && time() - $checkedAt < 300) {
                // asked a moment ago: no need to ask again so soon
            } else {
                try {
                    (new LicenseCheck($this->pdo, $this->config))->refresh([$shopId], 5);
                    $again = $this->pdo->prepare('SELECT license_verified_state FROM shops WHERE id = ?');
                    $again->execute([$shopId]);
                    $state = $again->fetchColumn();
                } catch (\Throwable $e) {
                    error_log('[nexapos_platform] Dashboard license check failed: ' . $e->getMessage());
                }
            }
        }
        if ($state !== 'active') {
            throw new DashboardRefusal('The dashboard shows shops with a paid NexaPOS license. This shop\'s license is not active: renew it in the app\'s My License.', 402, 'license_required');
        }
        try {
            $this->pdo->prepare('UPDATE clients SET last_seen_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$row['client_id']]);
        } catch (\Throwable $e) {
            error_log('[nexapos_platform] Could not mark the dashboard as seen: ' . $e->getMessage());
        }
        return ['shop_id' => $shopId, 'name' => $this->shopName($shopId, $row['business_name'])];
    }

    // ---- helpers ----------------------------------------------------------------------------------------------------

    /** A device is online while it checked in this recently (the apps sync every 2 minutes; the admin dashboard uses 5). */
    public const ONLINE_SECONDS = 300;

    /**
     * Is the shop online: its tills and phones (not removed, not the owner dashboard) with when each last talked to the
     * server. The shop is online while any of them checked in within ONLINE_SECONDS. Seconds are counted by the database
     * clock (last_seen_at is written as UTC_TIMESTAMP()), so no time zone can get in the way.
     *
     * @return array{online:bool,onlineCount:int,deviceCount:int,lastSeenSecondsAgo:?int,devices:list<array<string,mixed>>}
     */
    public function presence(int $shopId): array
    {
        $stmt = $this->pdo->prepare("SELECT device_label, is_owner, channel,
                TIMESTAMPDIFF(SECOND, last_seen_at, UTC_TIMESTAMP()) AS ago
            FROM clients
            WHERE shop_id = ? AND status <> 'disabled' AND channel <> 'dashboard'
            ORDER BY is_owner DESC, id");
        $stmt->execute([$shopId]);
        $devices = [];
        $online = 0;
        $newest = null;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ago = $row['ago'] === null ? null : max(0, (int) $row['ago']);
            $isOnline = $ago !== null && $ago <= self::ONLINE_SECONDS;
            $online += $isOnline ? 1 : 0;
            if ($ago !== null && ($newest === null || $ago < $newest)) {
                $newest = $ago;
            }
            $devices[] = [
                'label' => (string) ($row['device_label'] ?? '') !== '' ? (string) $row['device_label'] : 'Device',
                'primary' => (bool) $row['is_owner'],
                'kind' => (string) $row['channel'],
                'online' => $isOnline,
                'lastSeenSecondsAgo' => $ago,
            ];
        }
        return ['online' => $online > 0, 'onlineCount' => $online, 'deviceCount' => count($devices), 'lastSeenSecondsAgo' => $newest, 'devices' => $devices];
    }

    /**
     * Everyone who can see this shop on the dashboard (owner: "if I link a shop and another person links the same shop
     * we can see each other"): each account with a working link - not removed in the app - by name and a part of the
     * email ("j•••@gmail.com", as the app's device list shows it), the viewer first, then in the order they linked.
     *
     * @return list<array{name:string,email:string,you:bool,linkedAt:string}>
     */
    public function viewers(int $shopId, int $viewerAccountId): array
    {
        $stmt = $this->pdo->prepare("SELECT a.id, a.name, a.email, l.created_at
            FROM dashboard_links l
            JOIN clients c ON c.id = l.client_id
            JOIN dashboard_accounts a ON a.id = l.account_id
            WHERE l.shop_id = ? AND c.status <> 'disabled' AND c.shop_id = l.shop_id
            ORDER BY (a.id = ?) DESC, l.created_at, l.id");
        $stmt->execute([$shopId, $viewerAccountId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = [
                'name' => (string) $row['name'],
                'email' => self::maskedEmail((string) $row['email']),
                'you' => (int) $row['id'] === $viewerAccountId,
                'linkedAt' => (string) $row['created_at'],
            ];
        }
        return $out;
    }

    public static function publicAccount(array $account): array
    {
        return ['email' => (string) $account['email'], 'name' => (string) $account['name']];
    }

    /** "j•••@gmail.com": enough for the owner to recognise in the app's device list, not the whole address. */
    public static function maskedEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        return mb_substr($local, 0, 1) . "\u{2022}\u{2022}\u{2022}@" . $domain;
    }

    private static function email(string $email): string
    {
        $email = strtolower(trim($email));
        if ($email === '' || strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new DashboardRefusal('Enter a valid email address.', 422, 'bad_email');
        }
        return $email;
    }

    private static function name(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 120) {
            throw new DashboardRefusal('Enter your name (at most 120 letters).', 422, 'bad_name');
        }
        return $name;
    }

    private static function checkPassword(string $password): void
    {
        if (mb_strlen($password) < self::MIN_PASSWORD || mb_strlen($password) > self::MAX_PASSWORD) {
            throw new DashboardRefusal('Choose a password of at least ' . self::MIN_PASSWORD . ' characters.', 422, 'bad_password');
        }
    }

    private function account(string $email): ?array
    {
        $find = $this->pdo->prepare('SELECT * FROM dashboard_accounts WHERE email = ?');
        $find->execute([$email]);
        $account = $find->fetch(PDO::FETCH_ASSOC);
        return $account ?: null;
    }

    private function newSession(int $accountId): string
    {
        $token = bin2hex(random_bytes(32));
        $this->pdo->prepare('INSERT INTO dashboard_sessions (account_id, token_hash, created_at, last_used_at, expires_at)
                VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY))')
            ->execute([$accountId, hash('sha256', $token), self::SESSION_DAYS]);
        return $token;
    }

    /** Sign-up with an address that already has an account: tells its owner by email (limited like a code). */
    private function sendAlreadyHaveAccount(string $email, string $ip): void
    {
        if ($this->tooMany('code_send', $ip, $email, $this->knownAddress($ip, $email))) {
            throw new DashboardRefusal('Too many codes asked for. Wait a while and try again.', 429, 'rate_limited');
        }
        $this->note('code_send', $ip, $email);
        $body = "Someone asked to make a NexaPOS dashboard account with this email, but you already have one.\n\n"
            . "Sign in at https://nexapos.cc/dashboard/ - if you forgot your password, choose \"Forgot password?\" there.\n\n"
            . "If it was not you, you can ignore this email: nothing was changed.\n\nNexaPOS\n";
        $mailer = $this->mailer ?? SupportMailer::fromConfig($this->config);
        if (!$mailer->send($email, 'You already have a NexaPOS dashboard account', $body)) {
            throw new DashboardRefusal('The email with your code could not be sent. Try again in a few minutes.', 503, 'mail_failed');
        }
    }

    private function sendCode(string $email, string $purpose, string $ip, ?string $pendingName = null, ?string $pendingPasswordHash = null): void
    {
        if ($this->tooMany('code_send', $ip, $email, $this->knownAddress($ip, $email))) {
            throw new DashboardRefusal('Too many codes asked for. Wait a while and try again.', 429, 'rate_limited');
        }
        $this->note('code_send', $ip, $email);
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        // Only the newest code of each kind works.
        $this->pdo->prepare('UPDATE dashboard_codes SET used_at = UTC_TIMESTAMP() WHERE email = ? AND purpose = ? AND used_at IS NULL')
            ->execute([$email, $purpose]);
        $this->pdo->prepare('INSERT INTO dashboard_codes (email, purpose, code_hash, pending_name, pending_password_hash, created_at, expires_at)
                VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? MINUTE))')
            ->execute([$email, $purpose, self::codeHash($email, $code), $pendingName, $pendingPasswordHash, self::CODE_MINUTES]);
        $id = (int) $this->pdo->lastInsertId();
        $subject = $purpose === 'signup' ? 'Your NexaPOS dashboard code: ' . $code : 'Reset your NexaPOS dashboard password: ' . $code;
        $body = ($purpose === 'signup'
                ? "Your code to finish making your NexaPOS dashboard account is:\n\n    $code\n\n"
                : "Your code to choose a new password for your NexaPOS dashboard is:\n\n    $code\n\n")
            . 'It works for ' . self::CODE_MINUTES . " minutes. If you did not ask for it, you can ignore this email.\n\nNexaPOS\nhttps://nexapos.cc/dashboard/\n";
        $mailer = $this->mailer ?? SupportMailer::fromConfig($this->config);
        if (!$mailer->send($email, $subject, $body)) {
            $this->pdo->prepare('DELETE FROM dashboard_codes WHERE id = ?')->execute([$id]);
            throw new DashboardRefusal('The email with your code could not be sent. Try again in a few minutes.', 503, 'mail_failed');
        }
    }

    /** The newest unused code of this kind, if [$code] is it; a wrong code counts as a try. */
    private function useCode(string $email, string $purpose, string $code, string $ip): array
    {
        if ($this->tooMany('code_wrong', $ip, $email, $this->knownAddress($ip, $email))) {
            throw new DashboardRefusal('Too many wrong codes. Wait a while and ask for a new code.', 429, 'rate_limited');
        }
        $find = $this->pdo->prepare('SELECT * FROM dashboard_codes WHERE email = ? AND purpose = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()
            ORDER BY id DESC LIMIT 1');
        $find->execute([$email, $purpose]);
        $row = $find->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new DashboardRefusal('The code has expired. Ask for a new one.', 422, 'code_expired');
        }
        if ((int) $row['attempts'] >= self::CODE_TRIES) {
            throw new DashboardRefusal('That code was tried too many times. Ask for a new one.', 422, 'code_expired');
        }
        $code = preg_replace('/\D+/', '', $code) ?? '';
        if (strlen($code) !== 6 || !hash_equals((string) $row['code_hash'], self::codeHash($email, $code))) {
            $this->pdo->prepare('UPDATE dashboard_codes SET attempts = attempts + 1 WHERE id = ?')->execute([$row['id']]);
            $this->note('code_wrong', $ip, $email);
            throw new DashboardRefusal('That code is not right. Check the newest email from NexaPOS.', 422, 'wrong_code');
        }
        $used = $this->pdo->prepare('UPDATE dashboard_codes SET used_at = UTC_TIMESTAMP() WHERE id = ? AND used_at IS NULL');
        $used->execute([$row['id']]);
        if ($used->rowCount() !== 1) {
            throw new DashboardRefusal('The code has just been used. Ask for a new one.', 422, 'code_expired');
        }
        return $row;
    }

    private static function codeHash(string $email, string $code): string
    {
        return hash('sha256', $email . '|' . $code);
    }

    /** $byAddressOnly: a known address (knownAddress) is held only to the limit by address, not the one by email. */
    private function tooMany(string $kind, string $ip, string $email, bool $byAddressOnly = false): bool
    {
        [$perIp, $perEmail, $minutes] = self::LIMITS[$kind];
        $byIp = $this->pdo->prepare('SELECT COUNT(*) FROM dashboard_attempts WHERE kind = ? AND ip_address = ? AND attempted_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? MINUTE)');
        $byIp->execute([$kind, $ip, $minutes]);
        if ((int) $byIp->fetchColumn() >= $perIp) {
            return true;
        }
        if ($byAddressOnly) {
            return false;
        }
        $byEmail = $this->pdo->prepare('SELECT COUNT(*) FROM dashboard_attempts WHERE kind = ? AND email = ? AND attempted_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? MINUTE)');
        $byEmail->execute([$kind, $email, $minutes]);
        return (int) $byEmail->fetchColumn() >= $perEmail;
    }

    /** Did this account sign in from this network address in the last KNOWN_DAYS (see KNOWN ADDRESSES above)? */
    private function knownAddress(string $ip, string $email): bool
    {
        if ($ip === '') {
            return false;
        }
        $find = $this->pdo->prepare("SELECT 1 FROM dashboard_attempts WHERE kind = 'signin_ok' AND ip_address = ? AND email = ?
            AND attempted_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY) LIMIT 1");
        $find->execute([$ip, $email, self::KNOWN_DAYS]);
        return $find->fetchColumn() !== false;
    }

    private function note(string $kind, string $ip, string $email): void
    {
        $this->pdo->prepare('INSERT INTO dashboard_attempts (kind, ip_address, email, attempted_at) VALUES (?, ?, ?, UTC_TIMESTAMP())')
            ->execute([$kind, $ip, $email]);
    }

    /** The shop's name as its tills show it (business settings), else the settlement name, else its number. */
    private function shopName(int $shopId, $settlementName): string
    {
        $find = $this->pdo->prepare("SELECT payload FROM sync_changes WHERE shop_id = ? AND table_name = 'business_settings' ORDER BY id DESC LIMIT 1");
        $find->execute([$shopId]);
        $payload = json_decode((string) ($find->fetchColumn() ?: ''), true);
        $name = is_array($payload) ? trim((string) ($payload['businessName'] ?? '')) : '';
        if ($name === '') {
            $name = trim((string) ($settlementName ?? ''));
        }
        return $name !== '' ? $name : 'Shop ' . $shopId;
    }
}
