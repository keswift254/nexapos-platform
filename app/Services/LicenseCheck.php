<?php

declare(strict_types=1);

namespace Platform\Services;

use PDO;

/**
 * The shop's license as the LICENSE SERVER knows it, not as a shop's own device says (security review 2026-11-26,
 * finding 6; the owner chose to enforce it, 2026-12-04).
 *
 * CHECK: refresh() asks the license server (its license_status action, behind the admin secret) about every device of
 * a shop and keeps the shop's best one: a shop is licensed when ANY of its active devices holds an active license -
 * normally the main device, but a license moved to another device of the shop counts too. What every device holds,
 * removed devices included, is kept in license_verified_detail so the vendor can see where a license really sits
 * (a license left on an old, removed device is exactly what to fix before anything is enforced).
 *
 * ENFORCE: off unless the vendor switches it on (platform_settings: license_enforcement off | payments | full).
 *  - payments: payment set-up and payment requests through NexaPOS's Paystack/IntaSend are refused (402).
 *  - full: also, the shop's devices stop RECEIVING each other's changes (503, which every app version and the Lite till
 *    treat as "try again later"). Uploads are always accepted: nothing a till records is ever lost or refused, and
 *    sharing resumes by itself once the license is put right.
 * Never blocked: a shop not checked yet, one whose last good check is older than STALE_HOURS (the license server was
 * unreachable - never punish a shop for that), and one inside the grace period (license_grace_days, counted from
 * when a check first found the problem).
 *
 * FREE TRIAL (owner, 2026-12-04): a device's free trial is 'trial' while it runs - a good state, never a license
 * problem - but the shop is one device and cash only meanwhile, whatever the enforcement setting (onTrial()).
 */
final class LicenseCheck
{
    public const MODES = ['off', 'payments', 'full'];
    public const DEFAULT_GRACE_DAYS = 14;
    public const MAX_GRACE_DAYS = 90;
    /** A check older than this is not trusted to block anything. */
    public const STALE_HOURS = 72;
    /** How long a payment trusts a shop's "no license" answer before asking whether it has started a free trial. */
    public const TRIAL_RECHECK_SECONDS = 600;
    /** The good states: a license, or a free trial that is still running. */
    public const GOOD_STATES = ['active', 'trial'];
    private const BATCH = 400;

    public function __construct(private PDO $pdo, private array $config)
    {
    }

    // --------------------------------------------------------------------------------------------------------------
    // Settings

    /** @return array{mode:string,grace_days:int} */
    public static function settings(PDO $pdo): array
    {
        $rows = $pdo->query("SELECT name, value FROM platform_settings WHERE name IN ('license_enforcement', 'license_grace_days')")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        $mode = (string) ($rows['license_enforcement'] ?? 'off');
        $grace = isset($rows['license_grace_days']) ? (int) $rows['license_grace_days'] : self::DEFAULT_GRACE_DAYS;
        return [
            'mode' => in_array($mode, self::MODES, true) ? $mode : 'off',
            'grace_days' => max(0, min(self::MAX_GRACE_DAYS, $grace)),
        ];
    }

    public static function saveSettings(PDO $pdo, string $mode, int $graceDays): void
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new \InvalidArgumentException('mode must be off, payments or full.');
        }
        if ($graceDays < 0 || $graceDays > self::MAX_GRACE_DAYS) {
            throw new \InvalidArgumentException('grace_days must be 0 to ' . self::MAX_GRACE_DAYS . '.');
        }
        $save = $pdo->prepare('INSERT INTO platform_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
        $save->execute(['license_enforcement', $mode]);
        $save->execute(['license_grace_days', (string) $graceDays]);
    }

    // --------------------------------------------------------------------------------------------------------------
    // Checking

    /**
     * Asks the license server about the shops' devices and records each shop's verified license. [$shopIds]: only
     * these shops (null: every shop that has a device). A failure to reach the license server is recorded on the shops
     * (license_check_error) and leaves what they had: it never changes a shop's state.
     *
     * @return array{shops:int,checked:int,failed:int,error:?string}
     */
    public function refresh(?array $shopIds = null, ?int $timeoutSeconds = null): array
    {
        // An owner dashboard link is not a device and never holds a license: the license server is not asked about it.
        $where = " WHERE channel <> 'dashboard'" . ($shopIds === null ? '' : ' AND shop_id IN (' . (implode(',', array_map('intval', $shopIds)) ?: '0') . ')');
        $clients = $this->pdo->query('SELECT shop_id, device_id, device_label, status, is_owner FROM clients' . $where . ' ORDER BY shop_id, id')
            ->fetchAll(PDO::FETCH_ASSOC);
        $byShop = [];
        foreach ($clients as $client) {
            $byShop[(int) $client['shop_id']][] = $client;
        }
        $result = ['shops' => count($byShop), 'checked' => 0, 'failed' => 0, 'error' => null];
        foreach (array_chunk(array_keys($byShop), self::BATCH, true) as $chunk) {
            $deviceIds = [];
            foreach ($chunk as $shopId) {
                foreach ($byShop[$shopId] as $client) {
                    $deviceIds[] = (string) $client['device_id'];
                }
            }
            try {
                $statuses = [];
                foreach (array_chunk(array_values(array_unique($deviceIds)), 500) as $ids) {
                    $statuses += $this->fetch($ids, $timeoutSeconds);
                }
            } catch (\Throwable $e) {
                $message = mb_substr($e->getMessage(), 0, 250);
                $mark = $this->pdo->prepare('UPDATE shops SET license_check_error = ? WHERE id = ?');
                foreach ($chunk as $shopId) {
                    $mark->execute([$message, $shopId]);
                }
                $result['failed'] += count($chunk);
                $result['error'] = $message;
                continue;
            }
            foreach ($chunk as $shopId) {
                $this->record($shopId, $byShop[$shopId], $statuses);
                $result['checked']++;
            }
        }
        return $result;
    }

    /** Asks the license server: device id => {state, valid_until, never_expires, licenses}. */
    private function fetch(array $deviceIds, ?int $timeoutSeconds): array
    {
        $url = (string) ($this->config['license_api_url'] ?? '');
        $secret = (string) (($this->config['license_api_secret'] ?? '') ?: ($this->config['admin_secret'] ?? ''));
        if ($url === '' || $secret === '') {
            throw new \RuntimeException('The license server is not configured.');
        }
        $ch = curl_init($url . (str_contains($url, '?') ? '&' : '?') . 'action=license_status');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['device_ids' => array_values($deviceIds)], JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'X-Admin-Secret: ' . $secret],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeoutSeconds ?? (int) ($this->config['license_check_timeout'] ?? 15),
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new \RuntimeException('The license server could not be reached: ' . $error);
        }
        $body = json_decode((string) $raw, true);
        if ($status !== 200 || !is_array($body) || ($body['success'] ?? false) !== true || !is_array($body['devices'] ?? null)) {
            throw new \RuntimeException('The license server answered ' . $status . ': ' . mb_substr((string) ($body['message'] ?? $raw), 0, 120));
        }
        foreach ($deviceIds as $id) {
            if (!is_array($body['devices'][$id] ?? null)) {
                throw new \RuntimeException('The license server did not answer for every device.');
            }
        }
        return $body['devices'];
    }

    /**
     * The email each device's current bought license was paid with (the license server's license_paid_email, behind
     * the same secret): device id => {email, proven}, only for devices that have one. proven: a code sent to that email
     * was typed in once. For "Sign in on new devices" (ShopSignin::adoptPaidEmail).
     *
     * @param list<string> $deviceIds
     * @return array<string,array{email:string,proven:bool}>
     */
    public function paidEmails(array $deviceIds, int $timeoutSeconds = 5): array
    {
        $url = (string) ($this->config['license_api_url'] ?? '');
        $secret = (string) (($this->config['license_api_secret'] ?? '') ?: ($this->config['admin_secret'] ?? ''));
        if ($url === '' || $secret === '') {
            throw new \RuntimeException('The license server is not configured.');
        }
        $ch = curl_init($url . (str_contains($url, '?') ? '&' : '?') . 'action=license_paid_email');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['device_ids' => array_values(array_slice($deviceIds, 0, 50))], JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'X-Admin-Secret: ' . $secret],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeoutSeconds),
            CURLOPT_TIMEOUT => $timeoutSeconds,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new \RuntimeException('The license server could not be reached: ' . $error);
        }
        $body = json_decode((string) $raw, true);
        if ($status !== 200 || !is_array($body) || ($body['success'] ?? false) !== true || !is_array($body['devices'] ?? null)) {
            throw new \RuntimeException('The license server answered ' . $status . '.');
        }
        $out = [];
        foreach ($body['devices'] as $id => $device) {
            if (is_string($id) && is_array($device) && is_string($device['email'] ?? null)) {
                $out[$id] = ['email' => $device['email'], 'proven' => ($device['proven'] ?? false) === true];
            }
        }
        return $out;
    }

    /** Works out and stores one shop's verified license from what its devices hold. */
    private function record(int $shopId, array $clients, array $statuses): void
    {
        // A running free trial is below a real license and above an ended one (an ended trial is 'none').
        $rank = ['none' => 0, 'revoked' => 1, 'expired' => 2, 'trial' => 3, 'active' => 4];
        $best = ['state' => 'none', 'valid_until' => null, 'never_expires' => false, 'device' => null];
        $detail = [];
        foreach ($clients as $client) {
            $id = (string) $client['device_id'];
            $s = $statuses[$id];
            $state = in_array($s['state'] ?? '', array_keys($rank), true) ? $s['state'] : 'none';
            $until = is_string($s['valid_until'] ?? null) ? $s['valid_until'] : null;
            $never = $state === 'active' && ($s['never_expires'] ?? false) === true;
            $removed = $client['status'] === 'disabled';
            $detail[] = [
                'device_id' => $id, 'label' => (string) $client['device_label'], 'main' => (int) $client['is_owner'] === 1,
                'removed' => $removed, 'state' => $state, 'valid_until' => $until, 'never_expires' => $never,
                'licenses' => (int) ($s['licenses'] ?? 0),
            ];
            // Only a device still in the shop counts: a license left on a removed device is shown, not used.
            if ($removed) {
                continue;
            }
            $better = $rank[$state] > $rank[$best['state']]
                || ($state === $best['state'] && $state !== 'revoked' && !$best['never_expires']
                    && ($never || ($until !== null && ($best['valid_until'] === null || strcmp($until, $best['valid_until']) > 0))));
            if ($best['device'] === null || $better) {
                $best = ['state' => $state, 'valid_until' => $state === 'revoked' ? null : $until, 'never_expires' => $never, 'device' => $id];
            }
        }
        $this->pdo->prepare(
            "UPDATE shops SET license_verified_state = ?, license_verified_until = ?, license_verified_device = ?,
                 license_verified_detail = ?, license_verified_at = UTC_TIMESTAMP(), license_check_error = NULL,
                 license_problem_since = CASE WHEN ? IN ('active', 'trial') THEN NULL ELSE COALESCE(license_problem_since, UTC_TIMESTAMP()) END
             WHERE id = ?"
        )->execute([
            $best['state'], $best['never_expires'] ? null : $best['valid_until'], $best['device'],
            json_encode($detail, JSON_UNESCAPED_SLASHES), $best['state'], $shopId,
        ]);
    }

    // --------------------------------------------------------------------------------------------------------------
    // Enforcing

    /**
     * Why [$what] ('payments' or 'sync') is refused for a shop right now, or null when it is not. [$shop] is a row with
     * the shops.license_verified_* columns (Auth::client joins them in).
     */
    public static function refusal(array $shop, array $settings, string $what, ?int $now = null): ?string
    {
        $now ??= time();
        $mode = $settings['mode'];
        if ($mode === 'off' || ($what === 'sync' && $mode !== 'full')) {
            return null;
        }
        $state = (string) ($shop['license_verified_state'] ?? '');
        if ($state === '' || in_array($state, self::GOOD_STATES, true)) {
            return null;
        }
        $checkedAt = self::utc($shop['license_verified_at'] ?? null);
        if ($checkedAt === null || $now - $checkedAt > self::STALE_HOURS * 3600) {
            return null;
        }
        $since = self::utc($shop['license_problem_since'] ?? null) ?? $checkedAt;
        if ($now < $since + (int) $settings['grace_days'] * 86400) {
            return null;
        }
        return $what === 'payments'
            ? "This shop's NexaPOS license is not active, so payments through NexaPOS are paused. Renew it on the shop's main device, or contact NexaPOS."
            : "This shop's NexaPOS license is not active, so this device's sales are kept safe but not shared with the shop's other devices. Renew the license on the shop's main device and sharing resumes by itself.";
    }

    /** When [$shop] will be blocked under [$settings] (unix time), or null when it will not be (licensed, unchecked, off). */
    public static function blockStarts(array $shop, array $settings): ?int
    {
        $state = (string) ($shop['license_verified_state'] ?? '');
        if ($settings['mode'] === 'off' || $state === '' || in_array($state, self::GOOD_STATES, true)) {
            return null;
        }
        $since = self::utc($shop['license_problem_since'] ?? null) ?? self::utc($shop['license_verified_at'] ?? null);
        return $since === null ? null : $since + (int) $settings['grace_days'] * 86400;
    }

    // --------------------------------------------------------------------------------------------------------------
    // The free trial

    /**
     * Whether [$shop] (a row with shop_id and the shops.license_verified_* columns) is on its free trial right now: its
     * best license is a free trial that is still running. While it is, the shop is ONE device and CASH only - no invite
     * codes (so no second device, LAN included) and no payments through NexaPOS (M-Pesa prompt, card, till). Those are
     * what a trial is, not enforcement of an unpaid license, so they apply whatever license_enforcement says.
     *
     * The license server is asked again first unless its last answer can be trusted: a licensed shop is never asked
     * (a license always beats a trial); a shop on its trial always is (buying lifts the limits at once); any other shop
     * when its last answer is older than [$recheckSeconds] (it may just have started a trial). If the license server
     * cannot be reached, the limits are not applied - the app keeps to them on its own, and nothing is refused on a guess.
     */
    public function onTrial(array $shop, int $recheckSeconds): bool
    {
        $state = $shop['license_verified_state'] ?? null;
        if ($state === 'active') {
            return false;
        }
        $checkedAt = self::utc($shop['license_verified_at'] ?? null);
        if ($state === 'trial' || $checkedAt === null || time() - $checkedAt >= $recheckSeconds) {
            if ((string) ($this->config['license_api_url'] ?? '') === '') {
                return false;
            }
            $result = $this->refresh([(int) $shop['shop_id']], 5);
            if ($result['failed'] !== 0 || $result['checked'] !== 1) {
                return false;
            }
            $read = $this->pdo->prepare('SELECT license_verified_state FROM shops WHERE id = ?');
            $read->execute([(int) $shop['shop_id']]);
            $state = $read->fetchColumn();
        }
        return $state === 'trial';
    }

    private static function utc($value): ?int
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $time = strtotime($value . ' UTC');
        return $time === false ? null : $time;
    }

    // --------------------------------------------------------------------------------------------------------------
    // The vendor's report

    /** Every shop that has a device, with what its devices say and what the license server says. */
    public function report(): array
    {
        $settings = self::settings($this->pdo);
        $rows = $this->pdo->query(
            "SELECT s.id, s.business_name, s.license_state, s.license_valid_until, s.license_checked_at,
                    s.license_verified_state, s.license_verified_until, s.license_verified_device, s.license_verified_detail,
                    s.license_verified_at, s.license_problem_since, s.license_check_error,
                    SUM(c.status <> 'disabled') AS active_devices, COUNT(c.id) AS all_devices, MAX(c.last_seen_at) AS last_seen_at
             FROM shops s JOIN clients c ON c.shop_id = s.id AND c.channel <> 'dashboard'
             GROUP BY s.id ORDER BY s.id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $now = time();
        $shops = [];
        foreach ($rows as $row) {
            $reported = $row['license_state'] === null ? null : (string) $row['license_state'];
            $verified = $row['license_verified_state'] === null ? null : (string) $row['license_verified_state'];
            $starts = self::blockStarts($row, $settings);
            $shops[] = [
                'shop_id' => (int) $row['id'],
                'business_name' => $row['business_name'],
                'active_devices' => (int) $row['active_devices'],
                'all_devices' => (int) $row['all_devices'],
                'last_seen_at' => $row['last_seen_at'],
                'reported_state' => $reported,
                'reported_valid_until' => $row['license_valid_until'],
                'verified_state' => $verified,
                'verified_valid_until' => $row['license_verified_until'],
                'verified_device' => $row['license_verified_device'],
                'verified_at' => $row['license_verified_at'],
                'devices' => json_decode((string) ($row['license_verified_detail'] ?? '[]'), true) ?: [],
                'problem_since' => $row['license_problem_since'],
                'check_error' => $row['license_check_error'],
                // The main device says "active" but the license server does not agree (or the other way round).
                'mismatch' => $reported !== null && $verified !== null && (($reported === 'active') !== ($verified === 'active')),
                'blocked_payments' => self::refusal($row, $settings, 'payments', $now) !== null,
                'blocked_sync' => self::refusal($row, $settings, 'sync', $now) !== null,
                'block_starts_at' => $starts === null ? null : gmdate('Y-m-d H:i:s', $starts),
            ];
        }
        return ['settings' => $settings, 'stale_hours' => self::STALE_HOURS, 'shops' => $shops];
    }
}
