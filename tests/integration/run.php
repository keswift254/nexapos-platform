<?php

declare(strict_types=1);

spl_autoload_register(function (string $class): void {
    $prefix = 'Platform\\';
    if (str_starts_with($class, $prefix)) {
        require __DIR__ . '/../../app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

use Platform\Core\Database;
use Platform\Services\MaintenanceService;
use Platform\Services\PaymentReconciler;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function request(string $baseUrl, string $action, string $method = 'GET', ?array $body = null, array $headers = []): array
{
    $ch = curl_init($baseUrl . '?action=' . rawurlencode($action));
    $allHeaders = array_merge(['Accept: application/json'], $headers);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $allHeaders,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
    ]);
    if ($body !== null) {
        $allHeaders[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_HTTPHEADER, $allHeaders);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    }
    $raw = curl_exec($ch);
    if ($raw === false) {
        throw new RuntimeException(curl_error($ch));
    }
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => json_decode($raw, true), 'raw' => $raw];
}

function concurrentRequests(string $baseUrl, array $specs): array
{
    $multi = curl_multi_init();
    $handles = [];
    foreach ($specs as $spec) {
        $ch = curl_init($baseUrl . '?action=' . rawurlencode($spec['action']));
        $headers = array_merge(['Accept: application/json', 'Content-Type: application/json'], $spec['headers'] ?? []);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($spec['body'], JSON_THROW_ON_ERROR),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
        ]);
        curl_multi_add_handle($multi, $ch);
        $handles[] = $ch;
    }
    do {
        $status = curl_multi_exec($multi, $running);
        if ($running > 0) {
            curl_multi_select($multi, 1.0);
        }
    } while ($running > 0 && $status === CURLM_OK);

    $responses = [];
    foreach ($handles as $ch) {
        $responses[] = [
            'status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'body' => json_decode((string) curl_multi_getcontent($ch), true),
        ];
        curl_multi_remove_handle($multi, $ch);
        curl_close($ch);
    }
    curl_multi_close($multi);
    return $responses;
}

function register(string $baseUrl, string $deviceId, ?string $channel = null): array
{
    $body = [
        'device_id' => $deviceId,
        'device_label' => $deviceId,
        'registration_secret' => 'secret-' . $deviceId,
    ];
    if ($channel !== null) {
        $body['channel'] = $channel;
    }
    return request($baseUrl, 'register_device', 'POST', $body);
}

$baseUrl = getenv('TEST_PLATFORM_URL') ?: 'http://127.0.0.1:8080/index.php';
$adminSecret = getenv('PLATFORM_ADMIN_SECRET') ?: 'integration-admin';
$paystackSecret = getenv('PLATFORM_PAYSTACK_SECRET_KEY') ?: 'integration-paystack-secret';

$race = concurrentRequests($baseUrl, [
    ['action' => 'register_device', 'body' => ['device_id' => 'registration-race', 'device_label' => 'A', 'registration_secret' => 'race-secret']],
    ['action' => 'register_device', 'body' => ['device_id' => 'registration-race', 'device_label' => 'B', 'registration_secret' => 'race-secret']],
]);
$statuses = array_column($race, 'status');
sort($statuses);
check($statuses === [201, 201], 'Proof-of-possession retries should both succeed without creating duplicate clients: ' . json_encode($statuses));
$pdo = Database::connection();
check((int) $pdo->query("SELECT COUNT(*) FROM clients WHERE device_id = 'registration-race'")->fetchColumn() === 1, 'Concurrent registration created duplicate clients.');
check((int) $pdo->query('SELECT COUNT(*) FROM shops')->fetchColumn() === 1, 'Concurrent registration left an orphan shop.');
$wrongSecret = request($baseUrl, 'register_device', 'POST', [
    'device_id' => 'registration-race',
    'registration_secret' => 'wrong-secret',
]);
check($wrongSecret['status'] === 409, 'Registration recovery accepted the wrong device secret.');
$pdo->exec("UPDATE clients SET status = 'disabled' WHERE device_id = 'registration-race'");
$disabledRecovery = request($baseUrl, 'register_device', 'POST', [
    'device_id' => 'registration-race',
    'registration_secret' => 'race-secret',
]);
check($disabledRecovery['status'] === 409, 'Registration recovery reactivated a disabled device.');

// Anyone may register, and the vendor's dashboard shows the id and name: an id that is not a plain identifier is
// refused before anything is stored, and a name is kept to one line of at most 160 characters.
$shopsBefore = (int) $pdo->query('SELECT COUNT(*) FROM shops')->fetchColumn();
foreach (["x');alert(1);//", '"><img src=x onerror=alert(1)>', 'has space', str_repeat('a', 65), '-leading-dash', "tab\tid"] as $badId) {
    $refused = request($baseUrl, 'register_device', 'POST', ['device_id' => $badId, 'device_label' => 'x', 'registration_secret' => 'bad-id-secret']);
    check($refused['status'] === 422, 'A device id that is not a plain identifier was accepted: ' . json_encode($badId) . ' -> ' . $refused['status']);
}
check((int) $pdo->query('SELECT COUNT(*) FROM shops')->fetchColumn() === $shopsBefore, 'A refused registration still created a shop.');
foreach (['0f8fad5b-d9cb-469f-a165-70867728950e', 'lite-0123456789ab'] as $realId) {
    $accepted = request($baseUrl, 'register_device', 'POST', ['device_id' => $realId, 'device_label' => "Mary's\r\nphone\x07 " . str_repeat('é', 200), 'registration_secret' => 'real-id-secret']);
    check($accepted['status'] === 201, 'A real app device id was refused: ' . $realId . ' -> ' . $accepted['status']);
    $label = $pdo->prepare('SELECT device_label FROM clients WHERE device_id = ?');
    $label->execute([$realId]);
    $stored = (string) $label->fetchColumn();
    check(!preg_match('/[\x00-\x1F\x7F]/', $stored) && mb_strlen($stored) === 160 && str_starts_with($stored, "Mary's phone"), 'The device name was not cleaned: ' . json_encode($stored));
}

$owner = register($baseUrl, 'owner-device');
$joinA = register($baseUrl, 'join-device-a');
$joinB = register($baseUrl, 'join-device-b');
check($owner['status'] === 201 && $joinA['status'] === 201 && $joinB['status'] === 201, 'Could not register join fixtures.');
$ownerKey = $owner['body']['api_key'];
$invite = request($baseUrl, 'generate_invite', 'POST', [], ['Authorization: Bearer ' . $ownerKey]);
check($invite['status'] === 200, 'Could not create invite.');
$selfJoin = request($baseUrl, 'join_shop', 'POST', ['invite_code' => $invite['body']['code']], ['Authorization: Bearer ' . $ownerKey]);
check($selfJoin['status'] === 422, 'A device must not join its own shop.');
$joinRace = concurrentRequests($baseUrl, [
    ['action' => 'join_shop', 'body' => ['invite_code' => $invite['body']['code']], 'headers' => ['Authorization: Bearer ' . $joinA['body']['api_key']]],
    ['action' => 'join_shop', 'body' => ['invite_code' => $invite['body']['code']], 'headers' => ['Authorization: Bearer ' . $joinB['body']['api_key']]],
]);
$joinStatuses = array_column($joinRace, 'status');
sort($joinStatuses);
check($joinStatuses === [200, 422], 'Exactly one concurrent invite claim must succeed.');
$joinedKey = $joinRace[0]['status'] === 200 ? $joinA['body']['api_key'] : $joinB['body']['api_key'];
$joinedDeviceId = $joinRace[0]['status'] === 200 ? 'join-device-a' : 'join-device-b';
$ownerClientId = (int) $pdo->query("SELECT id FROM clients WHERE device_id = 'owner-device'")->fetchColumn();
$joinedClientId = (int) $pdo->query("SELECT id FROM clients WHERE device_id = '" . $joinedDeviceId . "'")->fetchColumn();
$joinedStatusBefore = $pdo->query("SELECT status FROM clients WHERE id = $joinedClientId")->fetchColumn();
$handover = request($baseUrl, 'transfer_primary_device', 'POST', ['client_id' => $joinedClientId], ['Authorization: Bearer ' . $ownerKey]);
check($handover['status'] === 200, 'The primary could not hand the shop to an active joined device: ' . $handover['raw']);
check(request($baseUrl, 'list_devices', 'GET', null, ['Authorization: Bearer ' . $ownerKey])['status'] === 403,
    'The former primary still had device-management access.');
check(request($baseUrl, 'list_devices', 'GET', null, ['Authorization: Bearer ' . $joinedKey])['status'] === 200,
    'The new primary could not manage devices.');
check(request($baseUrl, 'revoke_device', 'POST', ['client_id' => $joinedClientId], ['Authorization: Bearer ' . $ownerKey])['status'] === 403,
    'The former primary could revoke the new primary.');
check(request($baseUrl, 'transfer_primary_device', 'POST', ['client_id' => $ownerClientId], ['Authorization: Bearer ' . $ownerKey])['status'] === 403,
    'The former primary could hand over the shop again.');
check(request($baseUrl, 'transfer_primary_device', 'POST', ['client_id' => $ownerClientId], ['Authorization: Bearer ' . $joinedKey])['status'] === 200,
    'The new primary could not hand the shop back.');
check((int) $pdo->query("SELECT COUNT(*) FROM clients WHERE shop_id = (SELECT shop_id FROM clients WHERE id = $ownerClientId) AND is_owner = 1")->fetchColumn() === 1,
    'Handover left the shop with more or fewer than one primary device.');
$blockedUser = [
    'id' => 'blocked-user', 'createdByDeviceId' => $joinedDeviceId,
    'localRev' => 90001, 'updatedAt' => gmdate('Y-m-d\TH:i:s') . 'Z',
];
$blockedUserPush = request($baseUrl, 'push_changes', 'POST', ['changes' => [[
    'table_name' => 'users', 'row_id' => $blockedUser['id'],
    'local_rev' => $blockedUser['localRev'], 'updated_at' => $blockedUser['updatedAt'],
    'payload' => $blockedUser,
]]], ['Authorization: Bearer ' . $joinedKey]);
check($blockedUserPush['status'] === 422, 'A joined device changed users without primary permission.');
$primaryUser = ['id' => 'primary-user', 'createdByDeviceId' => 'owner-device', 'localRev' => 90001, 'updatedAt' => gmdate('Y-m-d\TH:i:s') . 'Z'];
check(request($baseUrl, 'push_changes', 'POST', ['changes' => [[
    'table_name' => 'users', 'row_id' => $primaryUser['id'], 'local_rev' => 90001, 'updated_at' => $primaryUser['updatedAt'], 'payload' => $primaryUser,
]]], ['Authorization: Bearer ' . $ownerKey])['status'] === 200, 'The primary device could not change users.');
// (security check 2026-12-30) The shop's settings (the M-Pesa number printed on receipts, the price factors, the name) only
// from the main device - also when a joined device passes a change on in the main device's name.
$settingsRow = static fn (string $device, int $rev): array => [
    'id' => 'settings', 'createdByDeviceId' => $device, 'localRev' => $rev, 'updatedAt' => gmdate('Y-m-d\TH:i:s') . 'Z',
    'businessName' => 'Test shop', 'receiptPaymentType' => 'till', 'receiptPaymentNumber' => ($device === 'owner-device' ? '123456' : '999999'),
];
$settingsPush = static fn (string $key, array $row): array => request($baseUrl, 'push_changes', 'POST', ['changes' => [[
    'table_name' => 'business_settings', 'row_id' => 'settings', 'local_rev' => $row['localRev'], 'updated_at' => $row['updatedAt'],
    'payload' => $row, 'source_device_id' => $row['createdByDeviceId'],
]]], ['Authorization: Bearer ' . $key]);
$joinedSettings = $settingsPush($joinedKey, $settingsRow($joinedDeviceId, 90002));
check($joinedSettings['status'] === 422 && ($joinedSettings['body']['message'] ?? '') === "Could not record changes: Only the main device may change the shop's settings.",
    "A joined device changed the shop's settings: " . $joinedSettings['raw']);
$relayedSettings = $settingsPush($joinedKey, array_merge($settingsRow('owner-device', 90003), ['receiptPaymentNumber' => '999999']));
check($relayedSettings['status'] === 422 && ($relayedSettings['body']['message'] ?? '') === "Could not record changes: Only the main device may change the shop's settings.",
    "A joined device changed the shop's settings in the main device's name: " . $relayedSettings['raw']);
check($settingsPush($ownerKey, $settingsRow('owner-device', 90004))['status'] === 200, "The main device could not change the shop's settings.");
check((int) $pdo->query("SELECT COUNT(*) FROM sync_changes WHERE table_name = 'business_settings' AND payload LIKE '%999999%'")->fetchColumn() === 0
    && (int) $pdo->query("SELECT COUNT(*) FROM sync_changes WHERE table_name = 'business_settings' AND device_id = 'owner-device' AND local_rev = 90004")->fetchColumn() === 1,
    "The shop's settings were not exactly the main device's.");
// A paid sale's money, lines and payments stay as recorded; the same record sent again (renumbered) still goes up.
$paidRevision = 90100;
$joinedPush = static function (string $table, array $payload) use ($baseUrl, $joinedKey, $joinedDeviceId, &$paidRevision): array {
    $payload['createdByDeviceId'] = $joinedDeviceId;
    $payload['localRev'] = ++$paidRevision;
    $payload['updatedAt'] ??= gmdate('Y-m-d\TH:i:s') . 'Z';
    return request($baseUrl, 'push_changes', 'POST', ['changes' => [[
        'table_name' => $table, 'row_id' => $payload['id'], 'local_rev' => $payload['localRev'],
        'updated_at' => $payload['updatedAt'], 'payload' => $payload,
    ]]], ['Authorization: Bearer ' . $joinedKey]);
};
$paidStamp = gmdate('Y-m-d\TH:i:s') . 'Z';
$paidSale = ['id' => 'paid-sale-1', 'updatedAt' => $paidStamp, 'deletedAt' => null, 'saleNumber' => 'S-1', 'userId' => 'u1', 'saleType' => 'retail',
    'paymentMethod' => 'paystack', 'subtotalCents' => 5000, 'discountCents' => 0, 'totalCents' => 5000, 'cashReceivedCents' => null,
    'status' => 'paid', 'refundOfSaleId' => null];
$paidLine = ['id' => 'paid-line-1', 'updatedAt' => $paidStamp, 'deletedAt' => null, 'saleId' => 'paid-sale-1', 'productId' => 'p1', 'itemName' => 'Widget',
    'quantity' => 2, 'unitPriceCents' => 2500, 'costPriceCents' => 1000, 'lineTotalCents' => 5000];
$paidPayment = ['id' => 'paid-pay-1', 'updatedAt' => $paidStamp, 'deletedAt' => null, 'saleId' => 'paid-sale-1', 'method' => 'paystack',
    'amountCents' => 5000, 'referenceNote' => null, 'status' => 'initiated'];
check($joinedPush('sales', $paidSale)['status'] === 200 && $joinedPush('sale_items', $paidLine)['status'] === 200
    && $joinedPush('payment_records', $paidPayment)['status'] === 200, 'A joined device could not record a paid sale.');
check($joinedPush('sales', $paidSale)['status'] === 200, 'A paid sale sent again unchanged (renumbered) was refused.');
check($joinedPush('sale_items', $paidLine)['status'] === 200, 'A paid sale line sent again unchanged (renumbered) was refused.');
check($joinedPush('sale_items', array_merge($paidLine, ['itemName' => 'Widget (renamed)']))['status'] === 200, 'A paid sale line was refused for a change that is not money.');
check($joinedPush('payment_records', array_merge($paidPayment, ['status' => 'paid', 'referenceNote' => 'daraja-receipt:ABC123']))['status'] === 200,
    'An online payment could not finish after its sale was paid.');
foreach ([
    ['sales', array_merge($paidSale, ['totalCents' => 1])],
    ['sales', array_merge($paidSale, ['deletedAt' => $paidStamp])],
    ['sales', array_merge($paidSale, ['status' => 'cancelled'])],
    ['sale_items', array_merge($paidLine, ['quantity' => 1])],
    ['sale_items', array_merge($paidLine, ['deletedAt' => $paidStamp])],
    ['payment_records', array_merge($paidPayment, ['status' => 'paid', 'amountCents' => 1])],
    ['payment_records', array_merge($paidPayment, ['status' => 'failed'])],
    ['payment_records', array_merge($paidPayment, ['status' => 'paid', 'deletedAt' => $paidStamp])],
] as [$table, $changed]) {
    check($joinedPush($table, $changed)['status'] === 422, "A paid sale's $table record was changed: " . json_encode($changed));
}
// A sale recorded by an app that did not send a field yet may have it filled in by a newer app.
$oldAppSale = array_diff_key(array_merge($paidSale, ['id' => 'paid-sale-old-app']), ['saleType' => true, 'refundOfSaleId' => true]);
check($joinedPush('sales', $oldAppSale)['status'] === 200
    && $joinedPush('sales', array_merge($oldAppSale, ['saleType' => 'retail', 'refundOfSaleId' => null]))['status'] === 200,
    'A paid sale from an older app could not be sent again by a newer one.');
$devicesBefore = request($baseUrl, 'list_devices', 'GET', null, ['Authorization: Bearer ' . $ownerKey]);
check($devicesBefore['status'] === 200 && count($devicesBefore['body']['devices'] ?? []) === 2,
    'The owner must see the primary device and joined peer.');
check(request($baseUrl, 'revoke_device', 'POST', ['client_id' => $ownerClientId], ['Authorization: Bearer ' . $ownerKey])['status'] === 422,
    'The primary device revoked itself.');
// The SQL guard must protect any owner-marked target, not just the caller's id.
$pdo->prepare('UPDATE clients SET is_owner = 1 WHERE id = ?')->execute([$joinedClientId]);
$ownerTarget = request($baseUrl, 'revoke_device', 'POST', ['client_id' => $joinedClientId], ['Authorization: Bearer ' . $ownerKey]);
check($ownerTarget['status'] === 422 && $pdo->query("SELECT status FROM clients WHERE id = $joinedClientId")->fetchColumn() === $joinedStatusBefore,
    'A second owner-marked device was revoked: ' . $ownerTarget['raw']);
$pdo->prepare('UPDATE clients SET is_owner = 0 WHERE id = ?')->execute([$joinedClientId]);
check(request($baseUrl, 'revoke_device', 'POST', ['client_id' => $joinedClientId], ['Authorization: Bearer ' . $ownerKey])['status'] === 200,
    'Could not revoke a joined device.');
$devicesAfter = request($baseUrl, 'list_devices', 'GET', null, ['Authorization: Bearer ' . $ownerKey]);
check($devicesAfter['status'] === 200 && count($devicesAfter['body']['devices'] ?? []) === 1
    && (int) $devicesAfter['body']['devices'][0]['id'] === $ownerClientId,
    'A revoked device remained in the owner device list.');
check($pdo->query("SELECT status FROM clients WHERE id = $joinedClientId")->fetchColumn() === 'disabled',
    'Hiding a revoked device deleted or re-enabled its audit record.');
$pdo->prepare('UPDATE clients SET status = ? WHERE id = ?')->execute([$joinedStatusBefore, $joinedClientId]);
$peerInvite = request($baseUrl, 'generate_invite', 'POST', [], ['Authorization: Bearer ' . $joinedKey]);
check($peerInvite['status'] === 403, 'A joined device must not invite other devices.');
$membership = request($baseUrl, 'client_status', 'GET', null, ['Authorization: Bearer ' . $joinedKey]);
check($membership['status'] === 200 && (int) ($membership['body']['shop_id'] ?? 0) > 0,
    'Client status must identify the shop for interrupted-change recovery.');
$ownerLan = request($baseUrl, 'lan_sync_credentials', 'GET', null, ['Authorization: Bearer ' . $ownerKey]);
$joinedLan = request($baseUrl, 'lan_sync_credentials', 'GET', null, ['Authorization: Bearer ' . $joinedKey]);
check($ownerLan['status'] === 200 && $joinedLan['status'] === 200
    && base64_decode((string) $ownerLan['body']['secret'], true) !== false
    && strlen((string) base64_decode((string) $ownerLan['body']['secret'], true)) === 32
    && $ownerLan['body']['secret'] === $joinedLan['body']['secret'],
    'Native peers in one shop must receive the same 256-bit LAN key.');
// A removed device must not keep the shop's LAN key: removing it retires the key, the shop's devices get a new one,
// and the removed device gets none.
$lanSecret = static fn (string $key): ?string => request($baseUrl, 'lan_sync_credentials', 'GET', null, ['Authorization: Bearer ' . $key])['body']['secret'] ?? null;
check(request($baseUrl, 'revoke_device', 'POST', ['client_id' => $joinedClientId], ['Authorization: Bearer ' . $ownerKey])['status'] === 200,
    'Could not revoke the joined device for the LAN key check.');
$rotatedLan = $lanSecret($ownerKey);
check($rotatedLan !== null && strlen((string) base64_decode($rotatedLan, true)) === 32 && $rotatedLan !== $ownerLan['body']['secret'],
    'Removing a device did not give the shop a new LAN key.');
check($lanSecret($ownerKey) === $rotatedLan, 'The new LAN key changed again without another removal.');
check(request($baseUrl, 'lan_sync_credentials', 'GET', null, ['Authorization: Bearer ' . $joinedKey])['status'] === 403,
    'A removed device was still given LAN credentials.');
$pdo->prepare('UPDATE clients SET status = ? WHERE id = ?')->execute([$joinedStatusBefore, $joinedClientId]);
check($lanSecret($joinedKey) === $rotatedLan, 'A device back in the shop did not get the shop\'s current LAN key.');
$ownerLan['body']['secret'] = $rotatedLan;

// The shop's license, as its main device reports it and joined devices follow it.
$viewOf = static fn (string $key): array => request($baseUrl, 'client_status', 'GET', null, ['Authorization: Bearer ' . $key])['body'];
$report = static fn (string $key, array $body): array => request($baseUrl, 'report_shop_license', 'POST', $body, ['Authorization: Bearer ' . $key]);
$before = $viewOf($joinedKey);
check(array_key_exists('license', $before) && $before['license'] === null, 'A shop that never reported has no license view: ' . json_encode($before));
check(strtotime((string) ($before['server_time'] ?? '')) !== false && abs(strtotime($before['server_time']) - time()) < 10,
    "client_status must carry the server's clock so a joined device can count the license against it.");
check($report($joinedKey, ['state' => 'active'])['status'] === 403, 'A joined device reported the shop license.');
check($report($ownerKey, ['state' => 'bogus'])['status'] === 422, 'An unknown license state was accepted.');
check($report($ownerKey, ['state' => 'active', 'valid_until' => 'not a date'])['status'] === 422, 'A garbage end date was accepted.');
$licenseNow = (int) floor(microtime(true) * 1000);
$until = gmdate('Y-m-d\TH:i:s\Z', time() + 5 * 86400);
check($report($ownerKey, ['state' => 'active', 'valid_until' => $until, 'checked_at' => $licenseNow])['status'] === 200, 'The main device could not report its license.');
$seen = $viewOf($joinedKey)['license'] ?? null;
check($seen !== null && $seen['state'] === 'active' && $seen['valid_until'] === $until
    && $seen['never_expires'] === false && $seen['checked_at'] === $licenseNow,
    'A joined device did not see the main device\'s license: ' . json_encode($seen));
check(($viewOf($ownerKey)['license']['state'] ?? '') === 'active', 'The main device did not see its own reported license.');
check($report($ownerKey, ['state' => 'active', 'valid_until' => null, 'checked_at' => $licenseNow + 10])['status'] === 200, 'A never-expiring license could not be reported.');
$seen = $viewOf($joinedKey)['license'];
check($seen['never_expires'] === true && $seen['valid_until'] === null, 'A license with no end date must read as never expiring: ' . json_encode($seen));
// An older report (a delayed one) must not undo a newer one.
check($report($ownerKey, ['state' => 'expired', 'checked_at' => $licenseNow - 5000])['status'] === 200, 'A stale report should be accepted and ignored, not refused.');
check($viewOf($joinedKey)['license']['state'] === 'active', 'A stale report overwrote a newer one.');
// The newest report wins, in either direction.
check($report($ownerKey, ['state' => 'expired', 'valid_until' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600), 'checked_at' => $licenseNow + 20])['status'] === 200, 'Could not report an expired license.');
$seen = $viewOf($joinedKey)['license'];
check($seen['state'] === 'expired' && $seen['never_expires'] === false && $seen['checked_at'] === $licenseNow + 20, 'The newer report did not win: ' . json_encode($seen));
// A report dated in the future (a wrong clock) is counted as "now", so it cannot outrank honest ones.
// The preceding fixture stamped its report 20 ms ahead. Let the test server's
// clock reach that stamp before testing a future report, or a fast CI runner
// correctly ignores the clamped report as stale.
while ((int) floor(microtime(true) * 1000) <= $licenseNow + 20) {
    usleep(1000);
}
$farAhead = $licenseNow + 3 * 86400 * 1000;
check($report($ownerKey, ['state' => 'active', 'valid_until' => $until, 'checked_at' => $farAhead])['status'] === 200, 'A future-dated report was refused.');
$seen = $viewOf($joinedKey)['license'];
check($seen['checked_at'] < $licenseNow + 3600 * 1000, 'A report from the future kept its future stamp: ' . json_encode($seen));
$browserReporter = register($baseUrl, 'license-browser-owner', 'browser');
check($report($browserReporter['body']['api_key'], ['state' => 'active'])['status'] === 403, 'A browser client reported a shop license.');
// A license REVOKED on the license server marks the shop revoked; un-revoking clears the mark.
$revokeOwner = register($baseUrl, 'license-revoke-owner', 'native');
$revokeKey = $revokeOwner['body']['api_key'];
check($report($revokeKey, ['state' => 'active', 'valid_until' => $until])['status'] === 200, 'Could not report for the revoke fixture.');
check($lanSecret($revokeKey) !== null, 'The revoke fixture got no LAN key.');
$asAdmin = static fn (string $action, array $body): array => request($baseUrl, $action, 'POST', $body, ['X-Admin-Secret: ' . $adminSecret]);
check($asAdmin('admin_revoke_device_by_device_id', ['device_id' => 'license-revoke-owner'])['status'] === 200, 'Could not revoke the fixture device.');
$revokedShop = (int) $pdo->query("SELECT shop_id FROM clients WHERE device_id = 'license-revoke-owner'")->fetchColumn();
check($pdo->query("SELECT lan_sync_secret FROM shops WHERE id = $revokedShop")->fetchColumn() === null,
    'A device revoked from the dashboard left its shop\'s LAN key in place.');
$row = $pdo->query("SELECT license_state, license_valid_until FROM shops WHERE id = $revokedShop")->fetch();
check($row['license_state'] === 'revoked' && $row['license_valid_until'] === null, 'A license revoke did not mark the shop revoked.');
check($asAdmin('admin_restore_device_by_device_id', ['device_id' => 'license-revoke-owner'])['status'] === 200, 'Could not restore the fixture device.');
check($pdo->query("SELECT license_state FROM shops WHERE id = $revokedShop")->fetchColumn() === null, 'Un-revoking left the shop marked revoked.');
$otherShopState = $pdo->query("SELECT license_state FROM shops WHERE id = " . (int) $pdo->query("SELECT shop_id FROM clients WHERE device_id = 'owner-device'")->fetchColumn())->fetchColumn();
check($otherShopState === 'active', 'Another shop\'s license view was disturbed by the revoke: ' . var_export($otherShopState, true));

$relayStamp = gmdate('Y-m-d\TH:i:s') . '.654321Z';
$relayChange = [
    'source_device_id' => $joinedDeviceId,
    'table_name' => 'categories',
    'row_id' => 'lan-relay-row',
    'local_rev' => 77,
    'updated_at' => $relayStamp,
    'payload' => [
        'id' => 'lan-relay-row',
        'localRev' => 77,
        'updatedAt' => $relayStamp,
        'createdByDeviceId' => $joinedDeviceId,
    ],
];
$relayPush = request($baseUrl, 'push_changes', 'POST', ['changes' => [$relayChange]], ['Authorization: Bearer ' . $ownerKey]);
check($relayPush['status'] === 200, 'An active same-shop native peer could not relay a LAN change: ' . $relayPush['raw']);
$relayRetry = request($baseUrl, 'push_changes', 'POST', ['changes' => [$relayChange]], ['Authorization: Bearer ' . $ownerKey]);
check($relayRetry['status'] === 200
    && (int) $pdo->query("SELECT COUNT(*) FROM sync_changes WHERE device_id = '$joinedDeviceId' AND local_rev = 77")->fetchColumn() === 1,
    'Relayed source/local revision was not deduplicated.');
$conflictingRelay = $relayChange;
$conflictingRelay['row_id'] = 'lan-relay-conflict';
$conflictingRelay['payload']['id'] = 'lan-relay-conflict';
check(request($baseUrl, 'push_changes', 'POST', ['changes' => [$conflictingRelay]], ['Authorization: Bearer ' . $ownerKey])['status'] === 422,
    'A conflicting replay of the same source revision was accepted.');
// A product revision re-sent after a lost acknowledgement may carry a different
// stockQty / imagePath: the device recomputes stock without bumping local_rev,
// and no receiver applies either field. That must be accepted as already
// recorded - refusing it stalled a shop's whole upload queue in production -
// while a real difference (price) or another table's field must still be refused.
$productStamp = gmdate('Y-m-d\TH:i:s') . '.111111Z';
$productChange = static fn (array $extra = [], int $rev = 91): array => [
    'table_name' => 'products', 'row_id' => 'stock-resend-product', 'local_rev' => $rev, 'updated_at' => $productStamp,
    'payload' => array_merge([
        'id' => 'stock-resend-product', 'localRev' => $rev, 'updatedAt' => $productStamp,
        'createdByDeviceId' => 'owner-device', 'name' => 'Sugar', 'priceMinor' => 15000,
        'stockQty' => 10, 'imagePath' => null,
    ], $extra),
];
$ownerAuth = ['Authorization: Bearer ' . $ownerKey];
check(request($baseUrl, 'push_changes', 'POST', ['changes' => [$productChange()]], $ownerAuth)['status'] === 200,
    'Could not record the product fixture.');
$stockOnly = request($baseUrl, 'push_changes', 'POST', ['changes' => [$productChange(['stockQty' => 7, 'imagePath' => 'C:\\pics\\a.png'])]], $ownerAuth);
check($stockOnly['status'] === 200, 'A re-sent product revision differing only in stockQty/imagePath was refused: ' . $stockOnly['raw']);
check((int) $pdo->query("SELECT COUNT(*) FROM sync_changes WHERE device_id = 'owner-device' AND local_rev = 91")->fetchColumn() === 1,
    'The stock-only resend created a second copy of the revision.');
check(json_decode((string) $pdo->query("SELECT payload FROM sync_changes WHERE device_id = 'owner-device' AND local_rev = 91")->fetchColumn(), true)['stockQty'] === 10,
    'The stock-only resend overwrote the stored revision.');
// a sale moved the product's updatedAt too (the app's stock update, or the database trigger behind its stock recount):
// still the same revision
$later = gmdate('Y-m-d\TH:i:s', time() + 60) . '.222222Z';
$drifted = $productChange(['stockQty' => 6, 'updatedAt' => $later]);
$drifted['updated_at'] = $later;
$driftedResend = request($baseUrl, 'push_changes', 'POST', ['changes' => [$drifted]], $ownerAuth);
check($driftedResend['status'] === 200, 'A re-sent product revision whose updatedAt moved with its stock was refused: ' . $driftedResend['raw']);
check((string) $pdo->query("SELECT updated_at FROM sync_changes WHERE device_id = 'owner-device' AND local_rev = 91")->fetchColumn() === $productStamp,
    'The drifted resend overwrote the stored revision time.');
$priceChange = request($baseUrl, 'push_changes', 'POST', ['changes' => [$productChange(['priceMinor' => 99999])]], $ownerAuth);
check($priceChange['status'] === 422 && str_contains((string) ($priceChange['body']['message'] ?? ''), 'already recorded with different content'),
    'A re-sent product revision with a different price was accepted: ' . $priceChange['raw']);
// a clash says what the device needs to number its unsent changes past it
$ownerMax = (int) $pdo->query("SELECT MAX(local_rev) FROM sync_changes WHERE device_id = 'owner-device'")->fetchColumn();
check(($priceChange['body']['reason'] ?? null) === 'revision_clash' && ($priceChange['body']['source_device_id'] ?? null) === 'owner-device'
    && ($priceChange['body']['local_rev'] ?? null) === 91 && ($priceChange['body']['max_local_rev'] ?? null) === $ownerMax && $ownerMax >= 91,
    'A revision clash did not report the highest revision held for the device: ' . $priceChange['raw']);
$extraField = request($baseUrl, 'push_changes', 'POST', ['changes' => [$productChange(['barcode' => 'X1'])]], $ownerAuth);
check($extraField['status'] === 422, 'A re-sent product revision with an extra field was accepted.');
$otherTableStock = $productChange(['stockQty' => 3], 92);
$otherTableStock['table_name'] = 'categories';
$otherTableStock['row_id'] = $otherTableStock['payload']['id'] = 'stock-resend-category';
check(request($baseUrl, 'push_changes', 'POST', ['changes' => [$otherTableStock]], $ownerAuth)['status'] === 200, 'Could not record the category fixture.');
$otherTableStock['payload']['stockQty'] = 4;
check(request($baseUrl, 'push_changes', 'POST', ['changes' => [$otherTableStock]], $ownerAuth)['status'] === 422,
    'The device-local allowance leaked to a table other than products.');
$otherTableTime = $otherTableStock;
$otherTableTime['payload']['stockQty'] = 3;
$otherTableTime['updated_at'] = $otherTableTime['payload']['updatedAt'] = $later;
$otherTime = request($baseUrl, 'push_changes', 'POST', ['changes' => [$otherTableTime]], $ownerAuth);
check($otherTime['status'] === 422 && ($otherTime['body']['reason'] ?? null) === 'revision_clash',
    'A category resend with another updatedAt was accepted (only products may move it): ' . $otherTime['raw']);
// a clash on an OLDER revision reports the highest the device has (here 92, the category), not the clashing one
$olderClash = request($baseUrl, 'push_changes', 'POST', ['changes' => [$productChange(['priceMinor' => 88888])]], $ownerAuth);
$ownerMaxNow = (int) $pdo->query("SELECT MAX(local_rev) FROM sync_changes WHERE device_id = 'owner-device'")->fetchColumn();
check($ownerMaxNow > 91 && ($olderClash['body']['local_rev'] ?? null) === 91 && ($olderClash['body']['max_local_rev'] ?? null) === $ownerMaxNow,
    'A clash on an older revision did not report the highest revision of the device: ' . $olderClash['raw']);

$inactiveRelay = $relayChange;
$inactiveRelay['local_rev'] = 78;
$inactiveRelay['payload']['localRev'] = 78;
$pdo->prepare("UPDATE clients SET status = 'disabled' WHERE device_id = ?")->execute([$joinedDeviceId]);
check(request($baseUrl, 'push_changes', 'POST', ['changes' => [$inactiveRelay]], ['Authorization: Bearer ' . $ownerKey])['status'] === 422,
    'A relay attributed to a disabled source device was accepted.');
$pdo->prepare("UPDATE clients SET status = 'active' WHERE device_id = ?")->execute([$joinedDeviceId]);

$otherNative = register($baseUrl, 'other-shop-native', 'native');
$crossShopRelay = $relayChange;
$crossShopRelay['source_device_id'] = 'other-shop-native';
$crossShopRelay['local_rev'] = 1;
$crossShopRelay['payload']['createdByDeviceId'] = 'other-shop-native';
$crossShopRelay['payload']['localRev'] = 1;
check(request($baseUrl, 'push_changes', 'POST', ['changes' => [$crossShopRelay]], ['Authorization: Bearer ' . $ownerKey])['status'] === 422,
    'A relay attributed to a device from another shop was accepted.');
$lanBeforeLeave = $lanSecret($ownerKey);
$joinedLeave = request($baseUrl, 'leave_shop', 'POST', [], ['Authorization: Bearer ' . $joinedKey]);
check($joinedLeave['status'] === 200, 'A non-owner device must be able to leave a shared shop safely.');
$leftMembership = request($baseUrl, 'client_status', 'GET', null, ['Authorization: Bearer ' . $joinedKey]);
check($leftMembership['status'] === 200 && ($leftMembership['body']['is_owner'] ?? false) === true,
    'A departed device must own its new empty shop.');
$lanAfterLeave = $lanSecret($ownerKey);
check($lanBeforeLeave !== null && $lanAfterLeave !== null && $lanAfterLeave !== $lanBeforeLeave,
    'A device that left the shop still shares its LAN key: the shop did not get a new one.');
check($lanSecret($joinedKey) !== $lanAfterLeave, 'The departed device was given the old shop\'s new LAN key.');

$oversized = array_fill(0, 1001, []);
$tooLarge = request($baseUrl, 'push_changes', 'POST', ['changes' => $oversized], ['Authorization: Bearer ' . $ownerKey]);
check($tooLarge['status'] === 413, 'Legacy sync hard ceiling was not enforced.');

// A wrong-year device clock (or a forged stamp) must not be able to poison
// last-write-wins for the whole shop.
$nextRevision = 0;
$change = static function (string $rowId, string $stamp) use (&$nextRevision): array {
    $revision = ++$nextRevision;
    return [
        'table_name' => 'categories', 'row_id' => $rowId, 'local_rev' => $revision, 'updated_at' => $stamp,
        'payload' => [
            'id' => $rowId,
            'localRev' => $revision,
            'updatedAt' => $stamp,
            'createdByDeviceId' => 'owner-device',
        ],
    ];
};
$farFuture = gmdate('Y-m-d\TH:i:s', time() + 5 * 365 * 86400) . '.000000Z';
$futurePush = request($baseUrl, 'push_changes', 'POST', ['changes' => [$change('clock-future', $farFuture)]], ['Authorization: Bearer ' . $ownerKey]);
check($futurePush['status'] === 422 && str_contains((string) ($futurePush['body']['message'] ?? ''), 'future'),
    'A change dated years ahead was accepted: ' . $futurePush['raw']);
$garbagePush = request($baseUrl, 'push_changes', 'POST', ['changes' => [$change('clock-garbage', 'zzzz')]], ['Authorization: Bearer ' . $ownerKey]);
check($garbagePush['status'] === 422, 'A non-timestamp updated_at was accepted (it sorts after every real date).');
$nowPush = request($baseUrl, 'push_changes', 'POST', ['changes' => [$change('clock-ok', gmdate('Y-m-d\TH:i:s') . '.123456Z')]], ['Authorization: Bearer ' . $ownerKey]);
check($nowPush['status'] === 200, 'A correctly-stamped change was rejected: ' . $nowPush['raw']);
$slightlyAhead = gmdate('Y-m-d\TH:i:s', time() + 3 * 3600) . '.000000Z';
$driftPush = request($baseUrl, 'push_changes', 'POST', ['changes' => [$change('clock-drift', $slightlyAhead)]], ['Authorization: Bearer ' . $ownerKey]);
check($driftPush['status'] === 200, 'Ordinary clock drift (3 hours ahead) must still sync: ' . $driftPush['raw']);

// Planned maintenance (moving the database): while config/maintenance.flag exists every request
// - writes included - answers 503 before the database is touched, so nothing can be recorded
// into a database that is being copied; removing the file restores service immediately.
$maintenanceFlag = __DIR__ . '/../../config/maintenance.flag';
try {
    file_put_contents($maintenanceFlag, 'test');
    $heldPush = request($baseUrl, 'push_changes', 'POST', ['changes' => [$change('maintenance-row', gmdate('Y-m-d\TH:i:s') . '.222222Z')]], ['Authorization: Bearer ' . $ownerKey]);
    check($heldPush['status'] === 503, 'A write during maintenance was not refused with 503: ' . $heldPush['raw']);
    check(request($baseUrl, 'health')['status'] === 503, 'The health check answered during maintenance.');
    check((int) $pdo->query("SELECT COUNT(*) FROM sync_changes WHERE row_id = 'maintenance-row'")->fetchColumn() === 0,
        'A change was recorded while the service was in maintenance.');
} finally {
    @unlink($maintenanceFlag);
}
$resumedPush = request($baseUrl, 'push_changes', 'POST', ['changes' => [$change('maintenance-row', gmdate('Y-m-d\TH:i:s') . '.222222Z')]], ['Authorization: Bearer ' . $ownerKey]);
check($resumedPush['status'] === 200, 'Service did not resume after maintenance ended: ' . $resumedPush['raw']);

$ownerId = (int) $pdo->query("SELECT id FROM clients WHERE device_id = 'owner-device'")->fetchColumn();
$insertTransaction = $pdo->prepare("INSERT INTO transactions
    (client_id, reference, amount_minor, currency, subaccount_code)
    VALUES (?, 'webhook-reference', 1000, 'KES', 'SUB_TEST')");
$insertTransaction->execute([$ownerId]);
$event = ['event' => 'charge.success', 'data' => ['id' => 9000001, 'reference' => 'webhook-reference']];
$rawEvent = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$signature = hash_hmac('sha512', $rawEvent, $paystackSecret);
$webhook = request($baseUrl, 'paystack_webhook', 'POST', $event, ['X-Paystack-Signature: ' . $signature]);
check($webhook['status'] === 200 && $webhook['body']['outcome'] === 'success', 'Signed webhook was not reconciled.');
$duplicate = request($baseUrl, 'paystack_webhook', 'POST', $event, ['X-Paystack-Signature: ' . $signature]);
check($duplicate['status'] === 200 && $duplicate['body']['outcome'] === 'duplicate', 'Webhook idempotency failed.');
check($pdo->query("SELECT status FROM transactions WHERE reference = 'webhook-reference'")->fetchColumn() === 'verified_success', 'Webhook did not update the transaction.');
check(request($baseUrl, 'paystack_webhook', 'POST', $event, ['X-Paystack-Signature: bad'])['status'] === 401, 'Invalid webhook signature was accepted.');

$pdo->prepare("INSERT INTO sync_changes (shop_id, table_name, row_id, device_id, local_rev, updated_at, payload, received_at)
    VALUES ((SELECT shop_id FROM clients WHERE id = ?), 'categories', 'compact-row', 'owner-device', ?, ?, ?, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 DAY))")
    ->execute([$ownerId, 1001, '2026-01-01T00:00:00Z', '{"id":"compact-row"}']);
$pdo->prepare("INSERT INTO sync_changes (shop_id, table_name, row_id, device_id, local_rev, updated_at, payload, received_at)
    VALUES ((SELECT shop_id FROM clients WHERE id = ?), 'categories', 'compact-row', 'owner-device', ?, ?, ?, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 DAY))")
    ->execute([$ownerId, 1002, '2026-01-02T00:00:00Z', '{"id":"compact-row"}']);
$pdo->prepare("INSERT INTO join_attempts (client_id, ip_address, attempted_at) VALUES (?, '127.0.0.2', DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 DAY))")
    ->execute([$ownerId]);
$pdo->exec("INSERT INTO registration_attempts (ip_address, attempted_at) VALUES ('198.51.100.20', DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 DAY))");
$maintenance = new MaintenanceService($pdo, [
    'sync_history_retention_days' => 7,
    'join_attempt_retention_days' => 7,
    'invite_retention_days' => 7,
    'maintenance_batch_size' => 100,
    'maintenance_max_batches' => 5,
]);
$deleted = $maintenance->run();
check($deleted['sync_changes'] === 1, 'Sync compaction did not delete exactly one superseded revision.');
check((int) $pdo->query("SELECT COUNT(*) FROM sync_changes WHERE row_id = 'compact-row'")->fetchColumn() === 1, 'Sync compaction removed the latest row.');
check($deleted['join_attempts'] >= 1, 'Old join attempts were not pruned.');
check($deleted['registration_attempts'] >= 1
    && (int) $pdo->query("SELECT COUNT(*) FROM registration_attempts WHERE ip_address = '198.51.100.20'")->fetchColumn() === 0,
    'Old registration attempts were not pruned.');

// Browser-POS channel gate: a browser-registered device must never
// reach settlement/payout data, even as its own shop's owner (a
// brand-new device with no invite code always owns the shop it
// registers) - see clients.channel's own schema comment for why
// is_owner alone isn't the boundary here.
$browserOwner = register($baseUrl, 'browser-owner-device', 'browser');
check($browserOwner['status'] === 201, 'Could not register the browser-channel fixture.');
$browserKey = $browserOwner['body']['api_key'];
$browserLan = request($baseUrl, 'lan_sync_credentials', 'GET', null, ['Authorization: Bearer ' . $browserKey]);
check($browserLan['status'] === 403 && !array_key_exists('secret', $browserLan['body']),
    'A browser client was given LAN sync credentials.');
$browserStatus = request($baseUrl, 'client_status', 'GET', null, ['Authorization: Bearer ' . $browserKey]);
check($browserStatus['status'] === 200 && ($browserStatus['body']['is_owner'] ?? false) === true,
    'A freshly registered device must own its own new shop, regardless of channel.');
check(
    // Deliberately not `?? 'sentinel'`: that operator treats an EXISTING
    // key whose value is a real null the same as a missing key, so it
    // can't tell "redacted to null" apart from "field absent entirely" -
    // exactly the distinction this assertion needs to make.
    array_key_exists('business_name', $browserStatus['body']) && $browserStatus['body']['business_name'] === null
        && $browserStatus['body']['bank_code'] === null
        && $browserStatus['body']['account_number'] === null
        && $browserStatus['body']['account_name'] === null
        && $browserStatus['body']['subaccount_code'] === null
        && $browserStatus['body']['is_verified'] === false,
    'client_status must redact every settlement field for a browser-channel client, even its own owner: ' . $browserStatus['raw']
);
$browserBanks = request($baseUrl, 'list_banks', 'GET', null, ['Authorization: Bearer ' . $browserKey]);
check($browserBanks['status'] === 403, 'list_banks must refuse a browser-channel client.');
$browserSettle = request($baseUrl, 'save_settlement_details', 'POST', [
    'business_name' => 'Should Not Save',
    'settlement_type' => 'mpesa',
    'bank_code' => 'MPESA',
    'account_number' => '0700000000',
], ['Authorization: Bearer ' . $browserKey]);
check($browserSettle['status'] === 403, 'save_settlement_details must refuse a browser-channel client even as owner.');
$nativeOwner = register($baseUrl, 'native-owner-device', 'native');
check($nativeOwner['status'] === 201 && $nativeOwner['body']['api_key'] !== $browserKey, 'Could not register the native-channel control fixture.');
// Set fake settlement data directly (not through save_settlement_details,
// which would need a real outbound Paystack call this suite has no
// sandbox key for) purely to give client_status something real to
// either redact or not - the point of this control case is proving
// native ISN'T also accidentally redacted, not exercising Paystack.
$pdo->prepare("UPDATE shops SET business_name = 'Control Shop', subaccount_code = 'SUB_CONTROL', is_verified = 1
    WHERE id = (SELECT shop_id FROM clients WHERE device_id = 'native-owner-device')")->execute();
$nativeStatus = request($baseUrl, 'client_status', 'GET', null, ['Authorization: Bearer ' . $nativeOwner['body']['api_key']]);
check($nativeStatus['status'] === 200 && ($nativeStatus['body']['business_name'] ?? null) === 'Control Shop',
    'client_status must NOT redact settlement fields for a native-channel client (control case).');

// Where the customer's browser goes after paying. initialize_transaction relays the request to
// Paystack and the fake echoes the payload it received, so callback_url is exactly what
// Paystack would have been told. A client only picks between fixed destinations.
$initializeAs = static fn (array $extra): array => request($baseUrl, 'initialize_transaction', 'POST', array_merge([
    'email' => 'buyer@example.com', 'amount' => 5000, 'currency' => 'KES', 'reference' => 'RETURN-' . bin2hex(random_bytes(4)),
], $extra), ['Authorization: Bearer ' . $nativeOwner['body']['api_key']]);
$plainInit = $initializeAs([]);
check($plainInit['status'] === 200 && !isset($plainInit['body']['data']['callback_url']),
    'A client that asked for no return was given a callback: ' . $plainInit['raw']);
$nativeInit = $initializeAs(['return_to_app' => true]);
check(($nativeInit['body']['data']['callback_url'] ?? '') === 'https://keswift254.github.io/nexapos-site/checkout-return.html',
    'The native app return changed: ' . $nativeInit['raw']);
$webInit = $initializeAs(['return_to' => 'web']);
check(($webInit['body']['data']['callback_url'] ?? '') === 'https://nexapos.cc/payment-return.html',
    'The web POS was not sent back to its own return page: ' . $webInit['raw']);
check(($webInit['body']['data']['transaction_charge'] ?? -1) === 0 && ($webInit['body']['data']['subaccount'] ?? '') === 'SUB_CONTROL',
    'The web return changed the settlement split: ' . $webInit['raw']);
// The email Paystack is given is never the one the app sent (the shop's shared default): Paystack
// blocks a business that uses one address for every payment.
check(($plainInit['body']['data']['email'] ?? '') !== 'buyer@example.com'
    && str_ends_with((string) ($plainInit['body']['data']['email'] ?? ''), '@nexapos.cc'),
    'The shop\'s shared email still reached Paystack: ' . $plainInit['raw']);
check(($plainInit['body']['data']['email'] ?? '') !== ($nativeInit['body']['data']['email'] ?? ''),
    'Two payments were given the same email.');
// Short and readable: s<shop>-<running number>, and the number counts up with each payment.
$parseNumber = static fn (array $response): ?int => preg_match('/^s\d+-(\d{4,})@nexapos\.cc$/', (string) ($response['body']['data']['email'] ?? ''), $m) === 1 ? (int) $m[1] : null;
check($parseNumber($plainInit) !== null && $parseNumber($nativeInit) === $parseNumber($plainInit) + 1 && $parseNumber($webInit) === $parseNumber($nativeInit) + 1,
    'The per-payment email is not s<shop>-<running number>, counting up: ' . json_encode([$plainInit['body']['data']['email'] ?? null, $nativeInit['body']['data']['email'] ?? null, $webInit['body']['data']['email'] ?? null]));
// Never the customer's phone number (owner, 2026-12-05): every payment has its own number, the same customer's too.
$phoneInit = $initializeAs(['customer_phone' => '0712 345 678']);
$phoneInitAgain = $initializeAs(['customer_phone' => '+254712345678']);
check($parseNumber($phoneInit) === $parseNumber($webInit) + 1 && $parseNumber($phoneInitAgain) === $parseNumber($phoneInit) + 1
    && !str_contains((string) ($phoneInit['body']['data']['email'] ?? ''), '712345678')
    && !str_contains((string) ($phoneInitAgain['body']['data']['email'] ?? ''), '712345678'),
    'A customer phone number reached the address, or two payments shared one: ' . json_encode([$phoneInit['body']['data']['email'] ?? null, $phoneInitAgain['body']['data']['email'] ?? null]));
$spoofInit = $initializeAs(['return_to' => 'https://evil.example/steal', 'callback_url' => 'https://evil.example/steal']);
check($spoofInit['status'] === 200 && !isset($spoofInit['body']['data']['callback_url']),
    'A client-supplied return address reached Paystack: ' . $spoofInit['raw']);
// The M-Pesa prompt: the same per-payment address, from the same count - never the phone the prompt goes to.
$promptAs = static fn (string $phone): array => request($baseUrl, 'charge_mobile_money', 'POST', [
    'amount' => 5000, 'currency' => 'KES', 'reference' => 'PROMPT-' . bin2hex(random_bytes(4)), 'phone' => $phone,
], ['Authorization: Bearer ' . $nativeOwner['body']['api_key']]);
$prompt = $promptAs('0712 345 678');
$promptAgain = $promptAs('0712 345 678');
check($prompt['status'] === 200 && $promptAgain['status'] === 200
    && $parseNumber($prompt) === $parseNumber($spoofInit) + 1 && $parseNumber($promptAgain) === $parseNumber($prompt) + 1
    && !str_contains((string) ($prompt['body']['data']['email'] ?? ''), '712345678'),
    'The M-Pesa prompt was not given its own s<shop>-<number> address: ' . json_encode([$prompt['raw'], $promptAgain['raw']]));
// A shop numbered for the first time carries on after its payments so far (the old running count), so an address used
// before is not handed out again.
$controlShop = (int) $pdo->query("SELECT shop_id FROM clients WHERE device_id = 'native-owner-device'")->fetchColumn();
$pdo->prepare('DELETE FROM shop_payment_numbers WHERE shop_id = ?')->execute([$controlShop]);
$paidSoFar = $pdo->prepare('SELECT COUNT(*) FROM transactions t JOIN clients c ON c.id = t.client_id WHERE c.shop_id = ?');
$paidSoFar->execute([$controlShop]);
$paidSoFar = (int) $paidSoFar->fetchColumn();
$firstNumbered = $initializeAs([]);
check($paidSoFar >= 8 && $parseNumber($firstNumbered) === $paidSoFar + 1,
    "A shop's first numbered payment did not follow its $paidSoFar earlier ones: " . $firstNumbered['raw']);
check(($firstNumbered['body']['data']['email'] ?? '') === sprintf('s%d-%04d@nexapos.cc', $controlShop, $paidSoFar + 1),
    'The address is not s<shop>-<number> for this shop: ' . $firstNumbered['raw']);
// Many payments at once from two tills of the shop: no number twice.
$numbers = [];
$handles = [];
$multi = curl_multi_init();
for ($i = 0; $i < 8; $i++) {
    $handle = curl_init($baseUrl . '?action=initialize_transaction');
    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $nativeOwner['body']['api_key']],
        CURLOPT_POSTFIELDS => json_encode(['email' => 'buyer@example.com', 'amount' => 5000, 'currency' => 'KES', 'reference' => 'PARALLEL-' . $i . '-' . bin2hex(random_bytes(4))]),
    ]);
    curl_multi_add_handle($multi, $handle);
    $handles[] = $handle;
}
do {
    $status = curl_multi_exec($multi, $running);
    if ($running) {
        curl_multi_select($multi);
    }
} while ($running && $status === CURLM_OK);
foreach ($handles as $handle) {
    $numbers[] = $parseNumber(['body' => json_decode((string) curl_multi_getcontent($handle), true) ?: []]);
    curl_multi_remove_handle($multi, $handle);
}
curl_multi_close($multi);
check(!in_array(null, $numbers, true) && count(array_unique($numbers)) === 8,
    'Payments started at the same moment shared a number: ' . json_encode($numbers));

// Support tickets: a real round trip, not just "the route exists" (the
// separate verify-production-1.0.57.yml workflow only checks for a 401/403
// on an unauthenticated support_list - it never opened a ticket for real).
$supportOwner = register($baseUrl, 'support-owner-device');
check($supportOwner['status'] === 201, 'Could not register the support fixture device.');
$supportKey = $supportOwner['body']['api_key'];
$pdo->prepare("UPDATE shops SET business_name = 'Support Fixture Shop' WHERE id = (SELECT shop_id FROM clients WHERE device_id = 'support-owner-device')")->execute();
$emptyList = request($baseUrl, 'support_list', 'GET', null, ['Authorization: Bearer ' . $supportKey]);
check($emptyList['status'] === 200 && $emptyList['body']['tickets'] === [], 'A shop with no tickets must list none.');
check(request($baseUrl, 'support_open', 'POST', ['subject' => 'Hi', 'message' => 'short subject'], ['Authorization: Bearer ' . $supportKey])['status'] === 422,
    'A subject under 3 characters was accepted.');
check(request($baseUrl, 'support_open', 'POST', ['subject' => str_repeat('x', 161), 'message' => 'm'], ['Authorization: Bearer ' . $supportKey])['status'] === 422,
    'A subject over 160 characters was accepted.');
check(request($baseUrl, 'support_open', 'POST', ['subject' => 'Payment question', 'message' => ''], ['Authorization: Bearer ' . $supportKey])['status'] === 422,
    'An empty message was accepted.');
check(request($baseUrl, 'support_open', 'POST', ['subject' => 'Payment question', 'message' => 'Help', 'email' => "bad\nrecipient@example.com"], ['Authorization: Bearer ' . $supportKey])['status'] === 422,
    'A malformed contact email was accepted.');
$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a1XkAAAAASUVORK5CYII=';
$opened = request($baseUrl, 'support_open', 'POST', ['subject' => 'Payment question', 'message' => 'My till will not sync.', 'email' => 'owner@example.com', 'attachments' => [['data' => $png]]], ['Authorization: Bearer ' . $supportKey]);
check($opened['status'] === 201 && ($opened['body']['ticket_id'] ?? 0) > 0, 'Could not open a support ticket: ' . $opened['raw']);
$ticketId = $opened['body']['ticket_id'];
$list = request($baseUrl, 'support_list', 'GET', null, ['Authorization: Bearer ' . $supportKey]);
check($list['status'] === 200 && count($list['body']['tickets']) === 1 && $list['body']['tickets'][0]['id'] === $ticketId
    && $list['body']['tickets'][0]['status'] === 'open'
    && $list['body']['tickets'][0]['customer_email'] === 'owner@example.com',
    'The opened ticket did not retain its contact email: ' . $list['raw']);
$supportThread = static function (string $key, int $ticketId) use ($baseUrl): array {
    $ch = curl_init($baseUrl . '?action=support_thread&ticket_id=' . $ticketId);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $key],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
    ]);
    $raw = curl_exec($ch);
    if ($raw === false) {
        throw new RuntimeException(curl_error($ch));
    }
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => json_decode($raw, true), 'raw' => $raw];
};
$thread = $supportThread($supportKey, $ticketId);
check($thread['status'] === 200 && $thread['body']['ticket']['id'] === $ticketId
    && count($thread['body']['messages']) === 1 && $thread['body']['messages'][0]['sender'] === 'customer'
    && $thread['body']['messages'][0]['body'] === 'My till will not sync.', 'The ticket thread was not readable after opening: ' . $thread['raw']);
check(count($thread['body']['messages'][0]['attachments'] ?? []) === 1,
    'Customer thread lost the photo attached to a new ticket.');
check(request($baseUrl, 'support_reply', 'POST', ['ticket_id' => $ticketId, 'message' => ''], ['Authorization: Bearer ' . $supportKey])['status'] === 422,
    'An empty reply was accepted.');
$reply = request($baseUrl, 'support_reply', 'POST', ['ticket_id' => $ticketId, 'message' => 'Still broken after a reinstall.'], ['Authorization: Bearer ' . $supportKey]);
check($reply['status'] === 200, 'Could not reply to a support ticket: ' . $reply['raw']);
$threadAfterReply = $supportThread($supportKey, $ticketId);
check(count($threadAfterReply['body']['messages']) === 2 && $threadAfterReply['body']['messages'][1]['body'] === 'Still broken after a reinstall.',
    'The reply did not land in the thread.');
$otherShop = register($baseUrl, 'support-other-shop-device');
check($supportThread($otherShop['body']['api_key'], $ticketId)['status'] === 404,
    'A device from a different shop could read another shop\'s support ticket.');
check(request($baseUrl, 'support_reply', 'POST', ['ticket_id' => $ticketId, 'message' => 'Should not land'], ['Authorization: Bearer ' . $otherShop['body']['api_key']])['status'] === 404,
    'A device from a different shop could reply to another shop\'s support ticket.');
check(request($baseUrl, 'support_close', 'POST', ['ticket_id' => $ticketId], ['Authorization: Bearer ' . $otherShop['body']['api_key']])['status'] === 404,
    'A device from a different shop could close another shop\'s support ticket.');
check(request($baseUrl, 'support_close', 'POST', ['ticket_id' => $ticketId], [])['status'] === 401,
    'support_close was reachable with no API key.');
check(request($baseUrl, 'support_list', 'GET', null, [])['status'] === 401, 'support_list was reachable with no API key.');
check(request($baseUrl, 'support_open', 'POST', ['subject' => 'x', 'message' => 'y'], [])['status'] === 401, 'support_open was reachable with no API key.');

// The vendor's side of support: see and answer every shop's tickets,
// not just one shop's own (support_list/support_thread/support_reply
// above are shop-scoped and never reach these).
$adminSupportThread = static function (int $ticketId) use ($baseUrl, $adminSecret): array {
    $ch = curl_init($baseUrl . '?action=admin_support_thread&ticket_id=' . $ticketId);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'X-Admin-Secret: ' . $adminSecret],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
    ]);
    $raw = curl_exec($ch);
    if ($raw === false) {
        throw new RuntimeException(curl_error($ch));
    }
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => json_decode($raw, true), 'raw' => $raw];
};

check(request($baseUrl, 'admin_list_support_tickets', 'GET', null, [])['status'] === 401,
    'admin_list_support_tickets was reachable with no admin secret.');
$noSecretThread = curl_init($baseUrl . '?action=admin_support_thread&ticket_id=' . $ticketId);
curl_setopt_array($noSecretThread, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
curl_exec($noSecretThread);
check((int) curl_getinfo($noSecretThread, CURLINFO_HTTP_CODE) === 401, 'admin_support_thread was reachable with no admin secret.');
curl_close($noSecretThread);
check(request($baseUrl, 'admin_support_reply', 'POST', ['ticket_id' => $ticketId, 'message' => 'x'], [])['status'] === 401,
    'admin_support_reply was reachable with no admin secret.');

$adminList = request($baseUrl, 'admin_list_support_tickets', 'GET', null, ['X-Admin-Secret: ' . $adminSecret]);
check($adminList['status'] === 200, 'Could not list support tickets as admin: ' . $adminList['raw']);
$listed = null;
foreach ($adminList['body']['tickets'] as $row) {
    if ((int) $row['id'] === $ticketId) { $listed = $row; break; }
}
check($listed !== null, 'The earlier ticket did not appear in the admin list.');
check($listed['business_name'] === 'Support Fixture Shop' && $listed['status'] === 'open' && (int) $listed['message_count'] === 2
    && (int) $listed['attachment_count'] === 1,
    'Admin list row is wrong: ' . json_encode($listed));

$adminThread = $adminSupportThread($ticketId);
check($adminThread['status'] === 200 && (int) $adminThread['body']['ticket']['id'] === $ticketId
    && count($adminThread['body']['messages']) === 2, 'Admin could not read the full thread: ' . $adminThread['raw']);
check(count($adminThread['body']['messages'][0]['attachments'] ?? []) === 1
    && $adminThread['body']['messages'][0]['attachments'][0]['id'] === $thread['body']['messages'][0]['attachments'][0]['id'],
    'Admin thread lost the photo attached to a new ticket.');

check($asAdmin('admin_support_reply', ['ticket_id' => $ticketId, 'message' => ''])['status'] === 422,
    'An empty admin reply was accepted.');
$adminReply = $asAdmin('admin_support_reply', ['ticket_id' => $ticketId, 'message' => 'Please try reinstalling the app.']);
check($adminReply['status'] === 200, 'Could not reply as admin: ' . $adminReply['raw']);
$afterAdminReply = $adminSupportThread($ticketId);
check(count($afterAdminReply['body']['messages']) === 3
    && $afterAdminReply['body']['messages'][2]['sender'] === 'support'
    && $afterAdminReply['body']['messages'][2]['body'] === 'Please try reinstalling the app.',
    'The admin reply did not land in the thread.');
check($afterAdminReply['body']['ticket']['status'] === 'pending',
    'An admin reply must mark the ticket pending (waiting on the customer), not leave it open.');
check($afterAdminReply['body']['ticket']['customer_email'] === 'owner@example.com',
    'Admin thread lost the customer contact email.');

$shopClosed = request($baseUrl, 'support_close', 'POST', ['ticket_id' => $ticketId], ['Authorization: Bearer ' . $supportKey]);
check($shopClosed['status'] === 200 && $supportThread($supportKey, $ticketId)['body']['ticket']['status'] === 'closed',
    'The shop could not close its ticket.');

// Replying to a closed ticket reopens it and puts it back on the vendor's plate.
$customerReplyAgain = request($baseUrl, 'support_reply', 'POST', ['ticket_id' => $ticketId, 'message' => 'Still not working.'], ['Authorization: Bearer ' . $supportKey]);
check($customerReplyAgain['status'] === 200, 'Could not reply as the customer again: ' . $customerReplyAgain['raw']);
check($adminSupportThread($ticketId)['body']['ticket']['status'] === 'open',
    'A customer reply must put the ticket back to open (waiting on the vendor).');

check($asAdmin('admin_close_support_ticket', ['ticket_id' => 999999999])['status'] === 404,
    'Closing a non-existent ticket did not 404.');
$closed = $asAdmin('admin_close_support_ticket', ['ticket_id' => $ticketId]);
check($closed['status'] === 200, 'Could not close the ticket: ' . $closed['raw']);
check($adminSupportThread($ticketId)['body']['ticket']['status'] === 'closed', 'The ticket was not actually closed.');

check($adminSupportThread(999999999)['status'] === 404, 'admin_support_thread did not 404 for a non-existent ticket.');

// ---- The old-iPad "lite" till: a joined device whose every push is vetted by the sync guard ---------------
// The records come from the real app's own tests (tests/fixtures/sync_guard), re-stamped as this lite device.
$guardFixture = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/sync_guard/sale_scenarios.json'), true, 512, JSON_THROW_ON_ERROR);
$liteOwner = register($baseUrl, 'lite-shop-native-owner', 'native');
$liteTill = register($baseUrl, 'lite-till-device', 'lite');
check($liteOwner['status'] === 201 && $liteTill['status'] === 201, 'Could not register the lite till fixtures: ' . $liteOwner['raw'] . $liteTill['raw']);
$liteOwnerAuth = ['Authorization: Bearer ' . $liteOwner['body']['api_key']];
$liteAuth = ['Authorization: Bearer ' . $liteTill['body']['api_key']];
$liteInvite = request($baseUrl, 'generate_invite', 'POST', [], $liteOwnerAuth);
check($liteInvite['status'] === 200, 'Could not invite the lite till.');
check(request($baseUrl, 'join_shop', 'POST', ['invite_code' => $liteInvite['body']['code']], $liteAuth)['status'] === 200, 'The lite till could not join the shop.');
check($pdo->query("SELECT channel FROM clients WHERE device_id = 'lite-till-device'")->fetchColumn() === 'lite', 'The till was not stamped as a lite device.');

// Like a real shop: the main (native) device holds the products and the cashier.
$nativeRevision = 0;
$contextChanges = [];
foreach ($guardFixture['scenarios'] as $scenario) {
    foreach (['users', 'products'] as $table) {
        foreach ($scenario['context'][$table] as $row) {
            $row['createdByDeviceId'] = 'lite-shop-native-owner';
            $row['localRev'] = ++$nativeRevision;
            $contextChanges[] = ['table_name' => $table, 'row_id' => $row['id'], 'local_rev' => $row['localRev'], 'updated_at' => $row['updatedAt'], 'payload' => $row];
        }
    }
}
$shopSetup = request($baseUrl, 'push_changes', 'POST', ['changes' => $contextChanges], $liteOwnerAuth);
check($shopSetup['status'] === 200, 'Could not give the shop its products and cashiers: ' . $shopSetup['raw']);

$liteRevision = 0;
$asLite = static function (array $changes) use (&$liteRevision): array {
    $out = [];
    foreach ($changes as $change) {
        $payload = $change['payload'];
        $payload['createdByDeviceId'] = 'lite-till-device';
        $payload['localRev'] = ++$liteRevision;
        $out[] = ['table_name' => $change['table_name'], 'row_id' => $payload['id'], 'local_rev' => $liteRevision, 'updated_at' => $payload['updatedAt'], 'payload' => $payload];
    }
    return $out;
};
$litePush = static fn (array $changes): array => request($baseUrl, 'push_changes', 'POST', ['changes' => $changes], $liteAuth);
$liteStored = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM sync_changes WHERE device_id = 'lite-till-device'")->fetchColumn();

$cashScenario = null;
foreach ($guardFixture['scenarios'] as $scenario) {
    if ($scenario['name'] === 'cash_sale_two_lines') {
        $cashScenario = $scenario;
    }
}
$cashChanges = $cashScenario['stages'][0]['changes'];

// A tampered sale (the total does not add up) is refused, and NOTHING of it is stored.
$tampered = $cashChanges;
$tampered[0]['payload']['totalCents'] += 1;
$before = $liteStored();
$refused = $litePush($asLite($tampered));
check($refused['status'] === 422 && str_contains((string) ($refused['body']['message'] ?? ''), 'do not add up'), 'A tampered sale was not refused: ' . $refused['raw']);
check($liteStored() === $before, 'Part of a refused sale was stored.');
// A till may not write products (or anything but sales).
$productWrite = $litePush($asLite([['table_name' => 'products', 'payload' => $guardFixture['scenarios'][0]['context']['products'][0]]]));
check($productWrite['status'] === 422 && str_contains((string) ($productWrite['body']['message'] ?? ''), "may not write to 'products'"), 'A lite till wrote a product: ' . $productWrite['raw']);
check($liteStored() === $before, 'A refused product write was stored.');

// The real sale is accepted; sending the very same push again (a lost reply) is harmless.
$goodBatch = $asLite($cashChanges);
check($litePush($goodBatch)['status'] === 200, 'A real cash sale was refused: ' . $litePush($goodBatch)['raw']);
check($liteStored() === $before + count($goodBatch), 'The cash sale was not stored in full.');
check($litePush($goodBatch)['status'] === 200 && $liteStored() === $before + count($goodBatch), 'Re-sending a recorded sale was not harmless.');
// The same revision with different content is still refused (the normal duplicate rule).
$altered = $goodBatch;
$altered[0]['payload']['customerName'] = 'Someone else';
check($litePush($altered)['status'] === 422, 'A recorded revision was accepted with different content.');

// Every kind of sale the app can make is accepted, including an online payment moving on to paid / cancelled.
foreach ($guardFixture['scenarios'] as $scenario) {
    if ($scenario['name'] === 'cash_sale_two_lines') {
        continue;
    }
    foreach ($scenario['stages'] as $stage) {
        $push = $litePush($asLite($stage['changes']));
        check($push['status'] === 200, "Lite sale '{$scenario['name']}' stage {$stage['stage']} was refused: " . $push['raw']);
    }
}
// An existing sale cannot be rewritten afterwards (a paid online sale cannot be pushed back to pending).
$paidScenario = null;
foreach ($guardFixture['scenarios'] as $scenario) {
    if ($scenario['name'] === 'paystack_pending_then_paid') {
        $paidScenario = $scenario;
    }
}
$rewrite = $paidScenario['stages'][1]['changes'];
$rewrite[0]['payload']['status'] = 'pending';
check($litePush($asLite($rewrite))['status'] === 422, 'A paid sale was sent back to pending.');

// A lite device gets the browser restrictions: no settlement or payout data, no LAN keys.
check(request($baseUrl, 'list_banks', 'GET', null, $liteAuth)['status'] === 403, 'A lite till could list banks.');
check(request($baseUrl, 'report_shop_license', 'POST', ['state' => 'active'], $liteAuth)['status'] === 403, 'A lite till reported the shop license.');
// The restrictions must hold even for a lite device that OWNS its shop (one that registers without an
// invite does) - there, the channel is the only thing standing in the way.
$liteStandalone = register($baseUrl, 'lite-standalone-owner', 'lite');
check($liteStandalone['status'] === 201, 'Could not register a standalone lite till.');
$liteStandaloneAuth = ['Authorization: Bearer ' . $liteStandalone['body']['api_key']];
$pdo->prepare("UPDATE shops SET business_name = 'Lite Control', subaccount_code = 'SUB_LITE', is_verified = 1 WHERE id = (SELECT shop_id FROM clients WHERE device_id = 'lite-standalone-owner')")->execute();
check(request($baseUrl, 'list_banks', 'GET', null, $liteStandaloneAuth)['status'] === 403, 'A lite till that owns its shop could list banks.');
check(request($baseUrl, 'save_settlement_details', 'POST', ['business_name' => 'x', 'settlement_type' => 'mpesa', 'bank_code' => 'MPESA', 'account_number' => '0700000000'], $liteStandaloneAuth)['status'] === 403, 'A lite till that owns its shop could change payout details.');
check(request($baseUrl, 'report_shop_license', 'POST', ['state' => 'active'], $liteStandaloneAuth)['status'] === 403, 'A lite till that owns its shop reported the license.');
$ownerStatus = request($baseUrl, 'client_status', 'GET', null, $liteStandaloneAuth);
check($ownerStatus['status'] === 200 && $ownerStatus['body']['business_name'] === null && $ownerStatus['body']['subaccount_code'] === null, 'A lite till that owns its shop was shown payout details: ' . $ownerStatus['raw']);
check(request($baseUrl, 'lan_sync_credentials', 'GET', null, $liteAuth)['status'] === 403, 'A lite till was given LAN credentials.');
check(request($baseUrl, 'save_settlement_details', 'POST', ['business_name' => 'x', 'settlement_type' => 'mpesa', 'bank_code' => 'MPESA', 'account_number' => '0700000000'], $liteAuth)['status'] === 403, 'A lite till could change payout details.');
$liteStatus = request($baseUrl, 'client_status', 'GET', null, $liteAuth);
check($liteStatus['status'] === 200 && array_key_exists('subaccount_code', $liteStatus['body']) && $liteStatus['body']['subaccount_code'] === null, 'A lite till was shown payout details: ' . $liteStatus['raw']);

// The full app (native) is NOT held to the guard: it can still write anything, as before.
$nativeStamp = gmdate('Y-m-d\TH:i:s') . '.500000Z';
$nativeRow = ['id' => 'native-still-free', 'localRev' => ++$nativeRevision, 'updatedAt' => $nativeStamp, 'createdByDeviceId' => 'lite-shop-native-owner', 'name' => 'Anything'];
check(request($baseUrl, 'push_changes', 'POST', ['changes' => [['table_name' => 'categories', 'row_id' => 'native-still-free', 'local_rev' => $nativeRevision, 'updated_at' => $nativeStamp, 'payload' => $nativeRow]]], $liteOwnerAuth)['status'] === 200, 'The sync guard got in the way of a normal device.');
// ---- lite_catalog: the current shop, by the app's own merge rules ------------------------------------------
$byName = static function (string $scenarioName, string $productName) use ($guardFixture): array {
    foreach ($guardFixture['scenarios'] as $scenario) {
        if ($scenario['name'] === $scenarioName) {
            foreach ($scenario['context']['products'] as $product) {
                if ($product['name'] === $productName) {
                    return $product;
                }
            }
        }
    }
    throw new RuntimeException("No $productName in $scenarioName.");
};
$nativePush = static function (string $table, array $payload) use ($baseUrl, $liteOwnerAuth, &$nativeRevision): array {
    $payload['createdByDeviceId'] = 'lite-shop-native-owner';
    $payload['localRev'] = ++$nativeRevision;
    return request($baseUrl, 'push_changes', 'POST', ['changes' => [['table_name' => $table, 'row_id' => $payload['id'], 'local_rev' => $payload['localRev'], 'updated_at' => $payload['updatedAt'], 'payload' => $payload]]], $liteOwnerAuth);
};
$widget = $byName('cash_sale_two_lines', 'Widget');
$gadget = $byName('cash_sale_two_lines', 'Gadget');
$cancelledWidget = $byName('paystack_pending_then_cancelled', 'Widget');
$deletedWidget = $byName('wholesale_sale', 'Widget');

check(request($baseUrl, 'lite_catalog', 'GET', null, $liteOwnerAuth)['status'] === 403, 'A normal device was given the lite catalog.');
check(request($baseUrl, 'lite_catalog', 'GET', null, [])['status'] === 401, 'The lite catalog was readable with no key.');

$purchase = ['id' => '00000000-0000-4000-8000-0000000000c1', 'createdAt' => $widget['createdAt'], 'updatedAt' => $widget['updatedAt'], 'deletedAt' => null, 'syncState' => 'local_only', 'productId' => $widget['id'], 'userId' => null, 'movementType' => 'purchase', 'quantity' => 50, 'note' => null];
check($nativePush('stock_movements', $purchase)['status'] === 200, 'Could not record the purchase.');
// Newest wins, whatever order the versions arrive in: a newer name first, then an OLDER one arriving later.
$newer = array_merge($gadget, ['name' => 'Gadget Renamed', 'updatedAt' => gmdate('Y-m-d\TH:i:s') . '.100000Z']);
$older = array_merge($gadget, ['name' => 'Gadget Ancient', 'updatedAt' => '2026-01-01T00:00:00.000000Z']);
check($nativePush('products', $newer)['status'] === 200 && $nativePush('products', $older)['status'] === 200, 'Could not rename the product.');
// A deleted product is not listed.
$deleted = array_merge($deletedWidget, ['deletedAt' => gmdate('Y-m-d\TH:i:s') . '.200000Z', 'updatedAt' => gmdate('Y-m-d\TH:i:s') . '.200000Z']);
check($nativePush('products', $deleted)['status'] === 200, 'Could not delete the product.');

$catalog = request($baseUrl, 'lite_catalog', 'GET', null, $liteAuth);
check($catalog['status'] === 200 && ($catalog['body']['success'] ?? false) === true, 'The lite catalog was not served: ' . $catalog['raw']);
$productsById = [];
foreach ($catalog['body']['products'] as $listed) {
    $productsById[$listed['id']] = $listed;
}
check(($productsById[$widget['id']]['stockQty'] ?? null) === 48, 'Stock is not the sum of the movements (50 bought - 2 sold): ' . json_encode($productsById[$widget['id']] ?? null));
check(($productsById[$cancelledWidget['id']]['stockQty'] ?? null) === 0, 'A cancelled sale did not put its stock back (-2 + 2).');
check(($productsById[$gadget['id']]['stockQty'] ?? null) === -1, 'Stock with only a sale recorded should be -1.');
check(($productsById[$gadget['id']]['name'] ?? '') === 'Gadget Renamed', 'The newest version did not win: ' . json_encode($productsById[$gadget['id']] ?? null));
check(!isset($productsById[$deletedWidget['id']]), 'A deleted product was listed.');
check(($productsById[$widget['id']]['retailPriceCents'] ?? null) === $widget['retailPriceCents'] && ($productsById[$widget['id']]['costPriceCents'] ?? null) === $widget['costPriceCents'], 'A product price was not carried over.');
$cashierListed = false;
foreach ($catalog['body']['users'] as $listedUser) {
    $cashierListed = $cashierListed || ($listedUser['id'] === $cashScenario['context']['cashierId'] && $listedUser['passwordHash'] !== '');
}
check($cashierListed, 'The cashier was not listed with a password hash to check a login against.');
check((int) $catalog['body']['cursor'] === (int) $pdo->query('SELECT MAX(id) FROM sync_changes WHERE shop_id = (SELECT shop_id FROM clients WHERE device_id = \'lite-till-device\')')->fetchColumn(), 'The catalog cursor is not the newest sync id.');
check(array_key_exists('license', $catalog['body']) && array_key_exists('server_time', $catalog['body']), 'The licence view and server time are missing.');
// ---- Chemist features (app 1.0.100): the shop server keeps the new fields from being lost to older tills ---------------
// (the rules themselves: tests/verify_chemist_fields.php; here, that push_changes / lite_catalog really use them)
$chemistStamp = static fn (int $seconds = 0): string => gmdate('Y-m-d\TH:i:s', time() + $seconds) . '.' . sprintf('%06d', random_int(0, 999999)) . 'Z';
$chemistPacks = '[{"name":"Strip","units":10,"retailPriceCents":18000,"wholesalePriceCents":0}]';
$storedPayload = static function (string $deviceId, int $rev) use ($pdo): ?array {
    $select = $pdo->prepare('SELECT payload FROM sync_changes WHERE device_id = ? AND local_rev = ?');
    $select->execute([$deviceId, $rev]);
    $json = $select->fetchColumn();
    return is_string($json) ? json_decode($json, true) : null;
};
// An up-to-date till marks the Gadget prescription-only and gives it packs.
$marked = array_merge($newer, ['updatedAt' => $chemistStamp(1), 'prescriptionOnly' => true, 'packs' => $chemistPacks]);
check($nativePush('products', $marked)['status'] === 200, 'Could not mark the product prescription-only.');
// A till on an older version changes its price, sending the product without the fields it does not know.
$olderTillEdit = array_merge($newer, ['updatedAt' => $chemistStamp(2), 'retailPriceCents' => 777]);
unset($olderTillEdit['prescriptionOnly'], $olderTillEdit['packs']);
check($nativePush('products', $olderTillEdit)['status'] === 200, 'Could not record the older till\'s price change.');
$olderTillRev = $nativeRevision;
$kept = $storedPayload('lite-shop-native-owner', $olderTillRev);
check(($kept['retailPriceCents'] ?? null) === 777 && ($kept['prescriptionOnly'] ?? null) === true && ($kept['packs'] ?? null) === $chemistPacks,
    'A price change from an older till wiped the product\'s Chemist fields: ' . json_encode($kept));
$pulled = request($baseUrl, 'pull_changes', 'GET', null, $liteOwnerAuth);
$pulledGadget = null;
foreach ($pulled['body']['changes'] ?? [] as $change) {
    if ((int) $change['local_rev'] === $olderTillRev && $change['device_id'] === 'lite-shop-native-owner') {
        $pulledGadget = $change['payload'];
    }
}
check(($pulledGadget['packs'] ?? null) === $chemistPacks, 'Other tills do not pull the carried-forward fields: ' . json_encode($pulledGadget));
// The older till re-sends that revision (its reply was lost): the same revision, not a clash.
$olderResend = ['table_name' => 'products', 'row_id' => $olderTillEdit['id'], 'local_rev' => $olderTillRev, 'updated_at' => $olderTillEdit['updatedAt'],
    'payload' => array_merge($olderTillEdit, ['createdByDeviceId' => 'lite-shop-native-owner', 'localRev' => $olderTillRev])];
$resent = request($baseUrl, 'push_changes', 'POST', ['changes' => [$olderResend]], $liteOwnerAuth);
check($resent['status'] === 200, 'An older till re-sending its own revision clashed with the carried-forward copy: ' . $resent['raw']);
// A till that updated re-sends a revision stored before the update (of a product that never had the fields), now with
// them empty: not a clash either. (The app leaves out a field it does not know; this is the server's own allowance.)
$beforeUpdate = array_merge($widget, ['updatedAt' => $chemistStamp(-5)]);
check($nativePush('products', $beforeUpdate)['status'] === 200, 'Could not record the revision from before the update.');
check(!array_key_exists('packs', $storedPayload('lite-shop-native-owner', $nativeRevision) ?? []), 'Fields were made up for a product that never had them.');
$afterUpdate = array_merge($beforeUpdate, ['createdByDeviceId' => 'lite-shop-native-owner', 'localRev' => $nativeRevision, 'prescriptionOnly' => null, 'packs' => null]);
$afterUpdateResend = request($baseUrl, 'push_changes', 'POST', ['changes' => [['table_name' => 'products', 'row_id' => $afterUpdate['id'], 'local_rev' => $nativeRevision,
    'updated_at' => $afterUpdate['updatedAt'], 'payload' => $afterUpdate]]], $liteOwnerAuth);
check($afterUpdateResend['status'] === 200, 'A revision re-sent after the update (new fields empty) clashed: ' . $afterUpdateResend['raw']);
// A LAN relay rebuilds another till's revision from its own copy, which may know the fields: still the same revision,
// and the copy stored first is kept.
$afterUpdate['prescriptionOnly'] = true;
$relayed = request($baseUrl, 'push_changes', 'POST', ['changes' => [['table_name' => 'products', 'row_id' => $afterUpdate['id'], 'local_rev' => $nativeRevision,
    'updated_at' => $afterUpdate['updatedAt'], 'payload' => $afterUpdate]]], $liteOwnerAuth);
check($relayed['status'] === 200, 'A re-sent revision differing only in the Chemist fields clashed: ' . $relayed['raw']);
check(!array_key_exists('prescriptionOnly', $storedPayload('lite-shop-native-owner', $nativeRevision) ?? []), 'A re-sent revision replaced the stored copy.');
$afterUpdate['name'] = 'Not the same revision';
$realChange = request($baseUrl, 'push_changes', 'POST', ['changes' => [['table_name' => 'products', 'row_id' => $afterUpdate['id'], 'local_rev' => $nativeRevision,
    'updated_at' => $afterUpdate['updatedAt'], 'payload' => $afterUpdate]]], $liteOwnerAuth);
check($realChange['status'] === 422 && ($realChange['body']['reason'] ?? null) === 'revision_clash', 'A re-sent revision with another name was not a clash: ' . $realChange['raw']);

// The lite till: with the switch off a prescription-only mark changes nothing; with it on the product is not offered.
$liteListed = static function () use ($baseUrl, $liteAuth): array {
    $ids = [];
    foreach (request($baseUrl, 'lite_catalog', 'GET', null, $liteAuth)['body']['products'] ?? [] as $listed) {
        $ids[$listed['id']] = $listed;
    }
    return $ids;
};
check(isset($liteListed()[$gadget['id']]), 'With Chemist features off, a product marked prescription-only was hidden from the lite till.');
$chemistSettings = ['id' => '00000000-0000-4000-8000-00000000c4e1', 'createdAt' => $chemistStamp(), 'updatedAt' => $chemistStamp(3), 'deletedAt' => null,
    'syncState' => 'local_only', 'businessName' => 'Lite Shop', 'address' => null, 'phone' => null, 'receiptFooter' => null, 'currency' => 'KES',
    'paperWidthMm' => 58, 'chemistFeatures' => true, 'expiryWarningDays' => 90,
    // app 2.1.5's receipt details: the lite till is given them for its receipt ('' = taken away = none)
    'poBox' => ' 40200 Kisii ', 'email' => 'shop@example.com', 'receiptPaymentType' => 'buy_goods', 'receiptPaymentNumber' => '9230903',
    'receiptPaymentAccount' => ''];
check($nativePush('business_settings', $chemistSettings)['status'] === 200, 'Could not turn Chemist features on.');
$liteBusiness = request($baseUrl, 'lite_catalog', 'GET', null, $liteAuth)['body']['business'] ?? [];
check(($liteBusiness['poBox'] ?? null) === '40200 Kisii' && ($liteBusiness['email'] ?? null) === 'shop@example.com'
    && ($liteBusiness['receiptPaymentType'] ?? null) === 'buy_goods' && ($liteBusiness['receiptPaymentNumber'] ?? null) === '9230903'
    && array_key_exists('receiptPaymentAccount', $liteBusiness) && $liteBusiness['receiptPaymentAccount'] === null,
    'The lite till was not given the receipt details: ' . json_encode($liteBusiness));
$listedOn = $liteListed();
check(!isset($listedOn[$gadget['id']]) && isset($listedOn[$widget['id']]),
    'With Chemist features on, the lite till was offered a prescription-only medicine (or lost another product).');
// ... and a lite sale of one is refused, all of it (the cash sale of a Widget and a Gadget, as new records).
$freshSale = static function (array $changes): array {
    $json = json_encode($changes);
    foreach ($changes as $change) {
        $h = bin2hex(random_bytes(16));
        $json = str_replace($change['payload']['id'], substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3) . '-8' . substr($h, 17, 3) . '-' . substr($h, 20, 12), $json);
        if ($change['table_name'] === 'sales') {
            $json = str_replace($change['payload']['saleNumber'], 'CHEM-' . substr($h, 0, 10), $json);
        }
    }
    return json_decode($json, true);
};
$beforeChemistSale = $liteStored();
$prescriptionSale = $litePush($asLite($freshSale($cashChanges)));
check($prescriptionSale['status'] === 422 && str_contains((string) ($prescriptionSale['body']['message'] ?? ''), 'prescription-only medicine'),
    'A lite sale of a prescription-only medicine was accepted: ' . $prescriptionSale['raw']);
check($liteStored() === $beforeChemistSale, 'Part of a refused prescription sale was stored.');
// An older till saving the business details keeps the switch on.
$olderSettings = array_merge($chemistSettings, ['updatedAt' => $chemistStamp(4), 'businessName' => 'Lite Shop Renamed']);
unset($olderSettings['chemistFeatures'], $olderSettings['expiryWarningDays']);
check($nativePush('business_settings', $olderSettings)['status'] === 200, 'Could not record the older till\'s business details.');
check(($storedPayload('lite-shop-native-owner', $nativeRevision)['chemistFeatures'] ?? null) === true, 'Saving the business details on an older till switched Chemist features off.');
check(!isset($liteListed()[$gadget['id']]), 'The lite till was offered the medicine after an older till saved the business details.');
// What a till that ran an older version meanwhile asks for once it updates: what the shop knows of the new fields.
$chemistKnown = static function (string $table, array $auth, int $after = 0) use ($baseUrl): array {
    $ch = curl_init($baseUrl . '?' . http_build_query(['action' => 'chemist_fields', 'table' => $table, 'after' => $after]));
    curl_setopt_array($ch, [CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $auth), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => json_decode((string) $raw, true), 'raw' => $raw];
};
$packLine = ['id' => '00000000-0000-4000-8000-00000000c4e2', 'createdAt' => $chemistStamp(), 'updatedAt' => $chemistStamp(), 'deletedAt' => null, 'syncState' => 'local_only',
    'saleId' => '00000000-0000-4000-8000-00000000c4e3', 'productId' => $gadget['id'], 'itemName' => 'Gadget', 'quantity' => 2, 'unitPriceCents' => 18000,
    'costPriceCents' => 0, 'lineTotalCents' => 36000, 'packName' => 'Strip', 'packUnits' => 10];
check($nativePush('sale_items', $packLine)['status'] === 200, 'Could not record a pack line.');
$knownProducts = $chemistKnown('products', $liteOwnerAuth);
$knownGadget = null;
foreach ($knownProducts['body']['records'] ?? [] as $record) {
    if ($record['id'] === $gadget['id']) {
        $knownGadget = $record;
    }
}
check($knownProducts['status'] === 200 && ($knownGadget['prescriptionOnly'] ?? null) === true && ($knownGadget['packs'] ?? null) === $chemistPacks,
    'The shop did not tell an updated till the product\'s Chemist fields: ' . $knownProducts['raw']);
check(count($knownProducts['body']['records']) === 1, 'Products without Chemist fields were listed: ' . $knownProducts['raw']);
$knownSettings = $chemistKnown('business_settings', $liteOwnerAuth)['body']['records'] ?? [];
check(count($knownSettings) === 1 && $knownSettings[0]['id'] === $chemistSettings['id'] && $knownSettings[0]['chemistFeatures'] === true && $knownSettings[0]['expiryWarningDays'] === 90,
    'The shop did not tell an updated till the switch: ' . json_encode($knownSettings));
$knownLines = $chemistKnown('sale_items', $liteOwnerAuth);
check($knownLines['status'] === 200 && $knownLines['body']['records'] === [['id' => $packLine['id'], 'packName' => 'Strip', 'packUnits' => 10]] && $knownLines['body']['next'] === null,
    'The shop did not tell an updated till its pack lines (and only those): ' . $knownLines['raw']);
check($chemistKnown('stock_movements', $liteOwnerAuth)['body']['records'] === [], 'Stock without a batch was listed.');
check($chemistKnown('users', $liteOwnerAuth)['status'] === 422, 'A table without Chemist fields was asked about.');
// 2.1.16, Shop sections: nothing is listed until the shop has switched them on (no till can have missed a section before).
$sectionCategory = ['id' => '00000000-0000-4000-8000-00000000c5e1', 'createdAt' => $chemistStamp(), 'updatedAt' => $chemistStamp(), 'deletedAt' => null,
    'syncState' => 'local_only', 'name' => 'Antibiotics', 'isActive' => true, 'section' => 'pharmacy'];
check($nativePush('categories', $sectionCategory)['status'] === 200, 'Could not record a category with a section.');
$sectionsBefore = $chemistKnown('categories', $liteOwnerAuth);
check($sectionsBefore['status'] === 200 && $sectionsBefore['body']['records'] === [], 'Sections were listed before the shop switched them on: ' . $sectionsBefore['raw']);
// Newer than the older till's save above (same second, the last microsecond), older than the switch-off further down.
$sectionsStamp = substr($olderSettings['updatedAt'], 0, 20) . '999999Z';
check($nativePush('business_settings', array_merge($chemistSettings, ['updatedAt' => $sectionsStamp, 'categorySections' => true]))['status'] === 200,
    'Could not switch Shop sections on.');
$sectionsKnown = $chemistKnown('categories', $liteOwnerAuth);
check($sectionsKnown['status'] === 200 && $sectionsKnown['body']['records'] === [['id' => $sectionCategory['id'], 'section' => 'pharmacy']],
    'The shop did not tell an updated till the category\'s section: ' . $sectionsKnown['raw']);
// An older till renaming the category keeps it in Pharmacy.
$renamedCategory = array_merge($sectionCategory, ['updatedAt' => $chemistStamp(5), 'name' => 'Antibiotics & antifungals']);
unset($renamedCategory['section']);
check($nativePush('categories', $renamedCategory)['status'] === 200, 'Could not rename the category on an older till.');
check(($storedPayload('lite-shop-native-owner', $nativeRevision)['section'] ?? null) === 'pharmacy', 'Renaming a category on an older till took it out of its section.');
$settingsKnown = $chemistKnown('business_settings', $liteOwnerAuth)['body']['records'] ?? [];
check(($settingsKnown[0]['categorySections'] ?? null) === true, 'The shop did not tell an updated till the Shop sections switch: ' . json_encode($settingsKnown));
check($chemistKnown('expenses', $liteOwnerAuth)['body']['records'] === [], 'Expenses without a section were listed.');
check($chemistKnown('products', $liteAuth)['status'] === 403, 'A lite till was given the Chemist fields.');
check($chemistKnown('products', [])['status'] === 401, 'The Chemist fields were readable with no key.');
// Expiry dates for the lite till: with Chemist features on, a medicine carries the batch that sells next (the rule itself:
// tests/verify_lite_expiry.php). The Widget has no dated stock yet, then a dated delivery arrives.
$expiryListed = $liteListed();
check(array_key_exists('expiry', $expiryListed[$widget['id']] ?? []) && $expiryListed[$widget['id']]['expiry'] === null && $expiryListed[$widget['id']]['batches'] === [], 'A product with no dated stock was given an expiry.');
$datedDelivery = ['id' => '00000000-0000-4000-8000-0000000000e1', 'createdAt' => $chemistStamp(4), 'updatedAt' => $chemistStamp(4), 'deletedAt' => null,
    'syncState' => 'local_only', 'productId' => $widget['id'], 'userId' => null, 'movementType' => 'purchase', 'quantity' => 5, 'note' => null,
    'batchNumber' => 'W1', 'expiryDate' => '2027-05-31'];
check($nativePush('stock_movements', $datedDelivery)['status'] === 200, 'Could not record the dated delivery.');
check(($liteListed()[$widget['id']]['expiry'] ?? null) === ['expiryDate' => '2027-05-31', 'batchNumber' => 'W1', 'otherBatches' => 0],
    'The lite till was not given the batch that sells next: ' . json_encode($liteListed()[$widget['id']] ?? null));
check(($liteListed()[$widget['id']]['batches'] ?? null) === [['batchNumber' => 'W1', 'expiryDate' => '2027-05-31', 'received' => 5]],
    'The lite till was not given the batches on the shelf: ' . json_encode($liteListed()[$widget['id']] ?? null));
check($chemistKnown('products', $ownerAuth)['body']['records'] === [], 'Another shop was told this shop\'s Chemist fields.');
// Switched off again: the same sale goes through (and the rest of this run sees the shop as before).
check($nativePush('business_settings', array_merge($chemistSettings, ['updatedAt' => $chemistStamp(5), 'chemistFeatures' => false]))['status'] === 200,
    'Could not turn Chemist features off.');
check(isset($liteListed()[$gadget['id']]), 'With Chemist features off again, the product stayed hidden.');
$allowedSale = $litePush($asLite($freshSale($cashChanges)));
check($allowedSale['status'] === 200, 'With Chemist features off, the lite sale was refused: ' . $allowedSale['raw']);
check($nativePush('products', array_merge($marked, ['updatedAt' => $chemistStamp(6), 'retailPriceCents' => $newer['retailPriceCents'], 'prescriptionOnly' => false, 'packs' => null]))['status'] === 200,
    'Could not put the product back.');
// ---- lite_report: the shop's Reports for the lite till ----------------------------------------------------------
check(request($baseUrl, 'lite_report', 'GET', null, $liteOwnerAuth)['status'] === 403, 'A normal device was given the lite report.');
check(request($baseUrl, 'lite_report', 'GET', null, [])['status'] === 401, 'The lite report was readable with no key.');
// request() puts the whole action in one encoded parameter, so a report with a period needs its own small caller.
$reportRequest = static function (array $query, array $headers) use ($baseUrl): array {
    $ch = curl_init($baseUrl . '?' . http_build_query(array_merge(['action' => 'lite_report'], $query)));
    curl_setopt_array($ch, [CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => json_decode((string) $raw, true), 'raw' => $raw];
};
$goodRange = ['from_utc' => '2000-01-01T00:00:00.000Z', 'to_utc' => '2100-01-01T00:00:00.000Z', 'from_date' => '2026-01-01', 'to_date' => '2026-01-31'];
foreach ([[], array_merge($goodRange, ['from_utc' => 'yesterday']), array_merge($goodRange, ['to_date' => '31/01/2026']), array_merge($goodRange, ['to_utc' => '1999-01-01T00:00:00.000Z']),
          array_merge($goodRange, ['to_date' => '2026-01-01']), array_merge($goodRange, ['to_date' => '2028-01-01'])] as $badQuery) {
    check($reportRequest($badQuery, $liteAuth)['status'] === 422, 'A bad report period was accepted: ' . json_encode($badQuery));
}
$report = $reportRequest($goodRange, $liteAuth);
check($report['status'] === 200 && ($report['body']['success'] ?? false) === true, 'The lite report was not served: ' . $report['raw']);
$figures = $report['body']['report'] ?? [];
foreach (['salesTotalCents', 'transactionCount', 'cashReceivedCents', 'mpesaCents', 'expensesTotalCents', 'grossProfitCents', 'netProfitCents', 'grandTotalCents', 'sales', 'expenses'] as $key) {
    check(array_key_exists($key, $figures), "The lite report has no $key.");
}
// The sales the lite till pushed above are paid sales of THIS shop: they are in the report, and only paid ones.
$paidInDb = (int) $pdo->query("SELECT COUNT(DISTINCT row_id) FROM sync_changes WHERE shop_id = (SELECT shop_id FROM clients WHERE device_id = 'lite-till-device') AND table_name = 'sales'")->fetchColumn();
check($figures['transactionCount'] >= 1 && $figures['transactionCount'] <= $paidInDb, 'The report counts ' . $figures['transactionCount'] . ' sales of ' . $paidInDb . ' recorded.');
check($figures['salesTotalCents'] > 0, 'The report has no sales money.');
check($figures['cashReceivedCents'] + $figures['mpesaCents'] <= $figures['salesTotalCents'], 'Cash plus M-Pesa is more than the sales total.');
foreach ($figures['sales'] as $listed) {
    check($listed['status'] === 'paid', 'A sale that is not paid was listed.');
}
check($figures['grandTotalCents'] === $figures['salesTotalCents'] - $figures['expensesTotalCents'], 'Grand total is not sales minus expenses.');
// Another shop sees none of it.
$strangerReport = $reportRequest($goodRange, $liteStandaloneAuth);
check($strangerReport['status'] === 200 && $strangerReport['body']['report']['transactionCount'] === 0 && $strangerReport['body']['report']['salesTotalCents'] === 0, 'Another shop was shown this shop\'s sales: ' . $strangerReport['raw']);
// ---- lite_dashboard: the same figures, day by day -------------------------------------------------------------------
check(request($baseUrl, 'lite_dashboard', 'GET', null, $liteOwnerAuth)['status'] === 403, 'A normal device was given the lite dashboard.');
check(request($baseUrl, 'lite_dashboard', 'GET', null, [])['status'] === 401, 'The lite dashboard was readable with no key.');
$dashboardRequest = static function (array $query, array $headers) use ($baseUrl): array {
    $ch = curl_init($baseUrl . '?' . http_build_query(array_merge(['action' => 'lite_dashboard'], $query)));
    curl_setopt_array($ch, [CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => json_decode((string) $raw, true), 'raw' => $raw];
};
$goodDays = ['bounds' => '2000-01-01T00:00:00.000Z,2050-01-01T00:00:00.000Z,2100-01-01T00:00:00.000Z', 'dates' => '2026-01-01,2026-01-02,2026-01-03'];
foreach ([[], ['bounds' => $goodDays['bounds']], ['dates' => $goodDays['dates']], array_merge($goodDays, ['dates' => '2026-01-01,2026-01-02']),
          array_merge($goodDays, ['bounds' => '2050-01-01T00:00:00.000Z,2000-01-01T00:00:00.000Z,2100-01-01T00:00:00.000Z']),
          array_merge($goodDays, ['dates' => '2026-01-03,2026-01-02,2026-01-01']), array_merge($goodDays, ['bounds' => 'x,y,z']),
          array_merge($goodDays, ['dates' => '2026-01-01,2026-01-02,2028-01-03']), ['bounds' => '2000-01-01T00:00:00.000Z', 'dates' => '2026-01-01']] as $badDays) {
    check($dashboardRequest($badDays, $liteAuth)['status'] === 422, 'A bad dashboard period was accepted: ' . json_encode($badDays));
}
$dash = $dashboardRequest($goodDays, $liteAuth);
check($dash['status'] === 200 && ($dash['body']['success'] ?? false) === true && count($dash['body']['days'] ?? []) === 2, 'The lite dashboard was not served: ' . $dash['raw']);
check(($dash['body']['days'][0]['salesTotalCents'] ?? -1) + ($dash['body']['days'][1]['salesTotalCents'] ?? -1) === $figures['salesTotalCents'], 'The dashboard days do not add up to the report.');
$strangerDash = $dashboardRequest($goodDays, $liteStandaloneAuth);
check($strangerDash['status'] === 200 && $strangerDash['body']['days'][0]['salesTotalCents'] === 0, 'Another shop was shown this shop\'s dashboard.');
// ---- expenses: a lite till may add and delete them, and the shop's reports follow ----------------------------------
$expenseFixture = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/sync_guard/expense_scenarios.json'), true, 512, JSON_THROW_ON_ERROR);
$expenseScenario = static function (string $name) use ($expenseFixture): array {
    foreach ($expenseFixture['scenarios'] as $scenario) {
        if ($scenario['name'] === $name) {
            return $scenario;
        }
    }
    throw new RuntimeException("No expense scenario $name.");
};
$cashierOfShop = $cashScenario['context']['cashierId'];
$expensePeriod = ['from_utc' => '2026-11-04T00:00:00.000Z', 'to_utc' => '2026-11-07T00:00:00.000Z', 'from_date' => '2026-11-05', 'to_date' => '2026-11-06'];
$expensesInReport = static function () use ($reportRequest, $expensePeriod, $liteAuth): array {
    $answer = $reportRequest($expensePeriod, $liteAuth);
    check($answer['status'] === 200, 'The report for the expense period was not served: ' . $answer['raw']);
    return $answer['body']['report'];
};
$before = $expensesInReport();

// a new expense the real app would have written (entered by a cashier of this shop)
$added = $expenseScenario('expense_with_user_and_note')['stages'][0]['changes'];
$added[0]['payload']['userId'] = $cashierOfShop;
$beforeStored = $liteStored();
$badAmount = $added;
$badAmount[0]['payload']['amountCents'] = 0;
check($litePush($asLite($badAmount))['status'] === 422, 'An expense of zero was accepted.');
check($liteStored() === $beforeStored, 'A refused expense left something stored.');
$unknownUser = $added;
$unknownUser[0]['payload']['userId'] = '00000000-0000-4000-8000-0000000000aa';
check($litePush($asLite($unknownUser))['status'] === 422, 'An expense by a stranger was accepted.');
$addedAsPushed = $asLite($added);
$pushed = $litePush($addedAsPushed);
check($pushed['status'] === 200, 'A good expense was refused: ' . $pushed['raw']);
$after = $expensesInReport();
check($after['expensesTotalCents'] === $before['expensesTotalCents'] + 250050, 'The new expense is not in the report total: ' . $before['expensesTotalCents'] . ' -> ' . $after['expensesTotalCents']);
$titles = array_column($after['expenses'], 'title');
check(in_array('Transport', $titles, true), 'The new expense is not listed in the report.');
$listed = null;
foreach ($after['expenses'] as $candidate) {
    if ($candidate['title'] === 'Transport') {
        $listed = $candidate;
    }
}
check($listed !== null && $listed['amountCents'] === 250050 && $listed['note'] === 'Delivery to Kisumu' && $listed['expenseDate'] === '2026-11-05', 'The listed expense is not what was entered: ' . json_encode($listed));
check($listed['enteredByName'] !== 'System Admin' && $listed['enteredByName'] !== '', 'The expense was not shown as entered by the cashier.');

// sending the very same change again (a reply was lost, so the till tries again) is accepted and stores nothing twice
$storedNow = $liteStored();
check($litePush($addedAsPushed)['status'] === 200, 'A resent expense was refused.');
check($liteStored() === $storedNow, 'A resent expense was stored twice.');
// but writing the same expense again as a NEW change (it exists now) is refused: an existing expense can only be deleted
check($litePush($asLite($added))['status'] === 422, 'An existing expense was written a second time.');
check($liteStored() === $storedNow, 'A refused rewrite left something stored.');

// deleting an expense the till made, with the app's own deletion record
$toDelete = $expenseScenario('expense_created_then_deleted');
$created = $toDelete['stages'][0]['changes'];
$deleted = $toDelete['stages'][1]['changes'];
// the scenario's first stage holds only the expense that is deleted afterwards
$deletedId = $deleted[0]['payload']['id'];
$createdOne = array_values(array_filter($created, static fn (array $c): bool => $c['payload']['id'] === $deletedId));
$createdOne[0]['payload']['userId'] = $cashierOfShop;
$deleted[0]['payload']['userId'] = $cashierOfShop;
$wrongEntry = $litePush($asLite($createdOne));
check($wrongEntry['status'] === 200, 'The expense to delete was refused: ' . $wrongEntry['raw']);
$mid = $expensesInReport();
check(in_array('Wrong entry', array_column($mid['expenses'], 'title'), true), 'The expense to delete is not in the report yet.');
$deletion = $litePush($asLite($deleted));
check($deletion['status'] === 200, 'The deletion was refused: ' . $deletion['raw']);
$gone = $expensesInReport();
check(!in_array('Wrong entry', array_column($gone['expenses'], 'title'), true), 'A deleted expense is still in the report.');
check($gone['expensesTotalCents'] === $mid['expensesTotalCents'] - 7500, 'The deleted expense is still in the total.');
// a deleted expense cannot be brought back, and deleting it twice is refused
$again = $asLite($deleted);
check($litePush($again)['status'] === 422, 'An expense was deleted twice.');

// an expense ANOTHER device (the shop's main device) made can be seen, but a till cannot delete it
$mainStamp = '2026-11-13T09:00:00.000000Z';
$mainExpenseId = '00000000-0000-4000-8000-0000000000e1';
$mainPayload = ['id' => $mainExpenseId, 'createdAt' => $mainStamp, 'updatedAt' => $mainStamp, 'deletedAt' => null, 'syncState' => 'local_only', 'userId' => $cashierOfShop, 'expenseDate' => '2026-11-05', 'title' => 'Made on the main PC', 'amountCents' => 4000, 'note' => null];
check($nativePush('expenses', $mainPayload)['status'] === 200, 'The main device could not record an expense.');
$mainStored = $pdo->query("SELECT payload FROM sync_changes WHERE row_id = '$mainExpenseId' ORDER BY id DESC LIMIT 1")->fetchColumn();
$mainRow = json_decode((string) $mainStored, true);
$beforeMain = $expensesInReport();
check(in_array('Made on the main PC', array_column($beforeMain['expenses'], 'title'), true), 'The main device\'s expense is not in the report.');
$mainDelete = $mainRow;
$mainDelete['deletedAt'] = '2026-11-13T10:00:00.000000Z';
$mainDelete['updatedAt'] = '2026-11-13T10:00:00.000000Z';
$mainDelete['localRev'] = ++$liteRevision;
$mainPush = $litePush([['table_name' => 'expenses', 'row_id' => $mainExpenseId, 'local_rev' => $mainDelete['localRev'], 'updated_at' => $mainDelete['updatedAt'], 'payload' => $mainDelete]]);
check($mainPush['status'] === 422, 'A till deleted an expense another device made: ' . $mainPush['raw']);
check(in_array('Made on the main PC', array_column($expensesInReport()['expenses'], 'title'), true), 'A refused deletion removed the main device\'s expense from the report.');
// ... and editing someone else's expense (not a deletion) is refused too
$mainEdit = $mainRow;
$mainEdit['title'] = 'Edited by the till';
$mainEdit['updatedAt'] = '2026-11-13T11:00:00.000000Z';
$mainEdit['localRev'] = ++$liteRevision;
$secondId = '00000000-0000-4000-8000-0000000000e2';
$secondPayload = array_merge($mainPayload, ['id' => $secondId, 'title' => 'Second main PC expense']);
check($nativePush('expenses', $secondPayload)['status'] === 200, 'The main device could not record a second expense.');
$secondRow = json_decode((string) $pdo->query("SELECT payload FROM sync_changes WHERE row_id = '$secondId' ORDER BY id DESC LIMIT 1")->fetchColumn(), true);
$secondRow['title'] = 'Edited by the till';
$secondRow['updatedAt'] = '2026-11-13T11:00:00.000000Z';
$secondRow['localRev'] = ++$liteRevision;
check($litePush([['table_name' => 'expenses', 'row_id' => $secondId, 'local_rev' => $secondRow['localRev'], 'updated_at' => $secondRow['updatedAt'], 'payload' => $secondRow]])['status'] === 422, 'A till edited another device\'s expense.');
check(in_array('Second main PC expense', array_column($expensesInReport()['expenses'], 'title'), true), 'A refused edit changed the expense.');

// the whole record of each expense, only when asked for (the till needs it to delete the ones it entered)
check(!array_key_exists('record', $expensesInReport()['expenses'][0]), 'A plain report carried whole expense records.');
$withRecords = $reportRequest($expensePeriod + ['records' => '1'], $liteAuth);
check($withRecords['status'] === 200, 'The report with records was not served: ' . $withRecords['raw']);
$recordsOf = [];
foreach ($withRecords['body']['report']['expenses'] as $candidate) {
    $recordsOf[$candidate['title']] = $candidate['record'] ?? null;
}
check(is_array($recordsOf['Second main PC expense'] ?? null) && ($recordsOf['Second main PC expense']['createdByDeviceId'] ?? '') !== '' && ($recordsOf['Second main PC expense']['createdByDeviceId'] ?? '') !== 'lite-till-device', 'The main device\'s expense does not name the device that entered it: ' . json_encode($recordsOf['Second main PC expense'] ?? null));
check(is_array($recordsOf['Transport'] ?? null) && ($recordsOf['Transport']['createdByDeviceId'] ?? '') === 'lite-till-device', 'The till\'s own expense does not name the till as its device: ' . json_encode($recordsOf['Transport'] ?? null));

// ---- refunds: the real app's refund records, pushed by a normal device, show up in the lite reports ----------------
$refundFixture = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/sync_guard/refund_scenarios.json'), true, 512, JSON_THROW_ON_ERROR);
$manualItem = null;
foreach ($refundFixture['scenarios'] as $candidate) {
    if ($candidate['name'] === 'refund_manual_item') {
        $manualItem = $candidate;
    }
}
check($manualItem !== null, 'The refund fixture has no refund_manual_item scenario.');
foreach ($manualItem['stages'] as $stage) {
    foreach ($stage['changes'] as $change) {
        // A normal device pushes whatever the app wrote: a refund is just another sale row, so it must be accepted as it is.
        $pushedRefund = $nativePush($change['table_name'], $change['payload']);
        check($pushedRefund['status'] === 200, 'The app\'s own ' . $change['table_name'] . ' record of a refund scenario was refused: ' . $pushedRefund['raw']);
    }
}
$refundDay = $reportRequest(['from_utc' => '2026-11-16T00:00:00.000Z', 'to_utc' => '2026-11-17T00:00:00.000Z', 'from_date' => '2026-11-16', 'to_date' => '2026-11-17'], $liteAuth);
check($refundDay['status'] === 200, 'The report for the refund day was not served: ' . $refundDay['raw']);
$refundReport = $refundDay['body']['report'];
check($refundReport['salesTotalCents'] === 15000 && $refundReport['transactionCount'] === 1, 'The sale of the refund scenario is not in the report as a sale: ' . json_encode([$refundReport['salesTotalCents'], $refundReport['transactionCount']]));
check($refundReport['refundsTotalCents'] === 5000 && $refundReport['refundCount'] === 1, 'The refund is not counted in Refunds: ' . json_encode([$refundReport['refundsTotalCents'], $refundReport['refundCount']]));
check($refundReport['grandTotalCents'] === 15000 - 5000 - $refundReport['expensesTotalCents'], 'Grand total is not paid sales minus refunds minus expenses.');
check(count($refundReport['sales']) === 1 && $refundReport['sales'][0]['refundedCents'] === 5000, 'The refunded sale does not say how much of it has gone back.');
check(($refundReport['refunds'][0]['reason'] ?? '') === 'Not delivered' && ($refundReport['refunds'][0]['itemNames'] ?? '') === 'Delivery x1' && $refundReport['refunds'][0]['totalCents'] === 5000, 'The refund is not listed as the app wrote it: ' . json_encode($refundReport['refunds'][0] ?? null));
check($refundReport['refunds'][0]['originalSaleNumber'] === $refundReport['sales'][0]['saleNumber'], 'The refund does not name the sale it gives back.');
$refundDash = $dashboardRequest(['bounds' => '2026-11-16T00:00:00.000Z,2026-11-17T00:00:00.000Z', 'dates' => '2026-11-16,2026-11-17'], $liteAuth);
check(($refundDash['body']['days'][0]['salesTotalCents'] ?? null) === 10000 && ($refundDash['body']['days'][0]['refundsCents'] ?? null) === 5000, 'The dashboard is not net of the refund: ' . $refundDash['raw']);
$strangerRefunds = $reportRequest(['from_utc' => '2026-11-16T00:00:00.000Z', 'to_utc' => '2026-11-17T00:00:00.000Z', 'from_date' => '2026-11-16', 'to_date' => '2026-11-17'], $liteStandaloneAuth);
check(($strangerRefunds['body']['report']['refundsTotalCents'] ?? -1) === 0, 'Another shop was shown this shop\'s refund.');

// ---- refunds made BY a lite till: only exactly what the app would write, against the sale as the shop holds it -----------
$partScenario = null;
foreach ($refundFixture['scenarios'] as $candidate) {
    if ($candidate['name'] === 'refund_partial_mpesa_sale_in_two_parts') {
        $partScenario = $candidate;
    }
}
check($partScenario !== null, 'The refund fixture has no refund_partial_mpesa_sale_in_two_parts scenario.');
foreach (['users', 'products'] as $contextTable) {
    foreach ($partScenario['context'][$contextTable] as $row) {
        check($nativePush($contextTable, $row)['status'] === 200, "The main device could not record a $contextTable record of the refund scenario.");
    }
}
foreach ($partScenario['stages'][0]['changes'] as $change) {
    check($nativePush($change['table_name'], $change['payload'])['status'] === 200, 'The main device could not record the sale to refund.');
}
$soldId = null;
foreach ($partScenario['stages'][0]['changes'] as $change) {
    if ($change['table_name'] === 'sales') {
        $soldId = $change['payload']['id'];
    }
}
$saleView = static function (string $saleId, array $headers) use ($baseUrl): array {
    $ch = curl_init($baseUrl . '?' . http_build_query(['action' => 'lite_sale', 'id' => $saleId]));
    curl_setopt_array($ch, [CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => json_decode((string) $raw, true), 'raw' => $raw];
};
check($saleView($soldId, [])['status'] === 401, 'lite_sale was readable with no key.');
check($saleView($soldId, $liteOwnerAuth)['status'] === 403, 'A normal device was given the lite sale view.');
check($saleView('not-an-id', $liteAuth)['status'] === 422, 'A bad sale id was accepted.');
check($saleView('00000000-0000-4000-8000-0000000000ff', $liteAuth)['status'] === 404, 'A sale the shop does not have was served.');
check($saleView($soldId, $liteStandaloneAuth)['status'] === 404, 'Another shop was shown this shop\'s sale.');
$before = $saleView($soldId, $liteAuth);
check($before['status'] === 200 && $before['body']['sale']['id'] === $soldId && count($before['body']['items']) === 1 && $before['body']['refundCount'] === 0, 'The sale to refund was not served as it is: ' . $before['raw']);
check($before['body']['lines'][0]['quantity'] === 3 && $before['body']['lines'][0]['remaining'] === 3, 'The whole sale should be refundable: ' . json_encode($before['body']['lines']));

$firstRefund = $partScenario['stages'][1]['changes'];
// a cashier cannot refund, whatever the records look like
$cashierRefund = $firstRefund;
foreach ($cashierRefund as $k => $c) {
    if ($c['table_name'] === 'sales') {
        $cashierRefund[$k]['payload']['userId'] = $partScenario['context']['cashierId'];
    }
    if ($c['table_name'] === 'stock_movements') {
        $cashierRefund[$k]['payload']['userId'] = $partScenario['context']['cashierId'];
    }
}
$storedBefore = $liteStored();
$refusedCashier = $litePush($asLite($cashierRefund));
check($refusedCashier['status'] === 422 && str_contains((string) ($refusedCashier['body']['message'] ?? ''), 'administrator or a manager'), 'A cashier\'s refund was not refused for that reason: ' . $refusedCashier['raw']);
// a refund that gives back more discount than its share is refused, and nothing of it is stored
$greedy = $firstRefund;
foreach ($greedy as $k => $c) {
    if ($c['table_name'] === 'sale_items') {
        $greedy[$k]['payload']['quantity'] = -4;
        $greedy[$k]['payload']['lineTotalCents'] = -40000;
    }
}
$refusedGreedy = $litePush($asLite($greedy));
check($refusedGreedy['status'] === 422 && str_contains((string) ($refusedGreedy['body']['message'] ?? ''), 'can still be refunded'), 'A refund of more than was sold was not refused: ' . $refusedGreedy['raw']);
check($liteStored() === $storedBefore, 'Part of a refused refund was stored.');
// the real refund is accepted ...
$goodRefund = $litePush($asLite($firstRefund));
check($goodRefund['status'] === 200, 'The app\'s own refund was refused: ' . $goodRefund['raw']);
$afterOne = $saleView($soldId, $liteAuth);
check($afterOne['body']['refundCount'] === 1 && $afterOne['body']['lines'][0]['refunded'] === 1 && $afterOne['body']['lines'][0]['remaining'] === 2, 'The sale does not show the refund: ' . json_encode($afterOne['body']['lines'] ?? null));
check($afterOne['body']['refunded']['totalCents'] === 10000, 'The sale does not say how much has gone back: ' . json_encode($afterOne['body']['refunded'] ?? null));
// ... and so is the second, which is built on the first
$secondRefund = $litePush($asLite($partScenario['stages'][2]['changes']));
check($secondRefund['status'] === 200, 'The app\'s own second refund (after the first) was refused: ' . $secondRefund['raw']);
$afterTwo = $saleView($soldId, $liteAuth);
check($afterTwo['body']['lines'][0]['remaining'] === 0 && $afterTwo['body']['refundCount'] === 2, 'The sale is not refunded in full: ' . json_encode($afterTwo['body']['lines'] ?? null));
// nothing more can be refunded
$again = $firstRefund;
$againIds = [];
foreach ($again as $k => $c) {
    $newId = sprintf('%08x-0000-4000-8000-%012x', random_int(1, PHP_INT_MAX >> 40), random_int(1, PHP_INT_MAX >> 20));
    $againIds[$c['payload']['id']] = $newId;
}
foreach ($again as $k => $c) {
    $again[$k]['payload']['id'] = $againIds[$c['payload']['id']];
    if (isset($c['payload']['saleId']) && isset($againIds[$c['payload']['saleId']])) {
        $again[$k]['payload']['saleId'] = $againIds[$c['payload']['saleId']];
    }
    if ($c['table_name'] === 'sales') {
        $again[$k]['payload']['saleNumber'] = 'AGAIN-0001';
    }
    if ($c['table_name'] === 'stock_movements') {
        $again[$k]['payload']['note'] = 'Refund AGAIN-0001';
    }
}
$refusedAgain = $litePush($asLite($again));
check($refusedAgain['status'] === 422 && str_contains((string) ($refusedAgain['body']['message'] ?? ''), 'can still be refunded'), 'A refund of a sale that is already refunded in full was not refused: ' . $refusedAgain['raw']);
// the shop's reports follow the refunds the till made
$partDay = $reportRequest(['from_utc' => '2026-11-16T00:00:00.000Z', 'to_utc' => '2026-11-17T00:00:00.000Z', 'from_date' => '2026-11-16', 'to_date' => '2026-11-17'], $liteAuth);
check(($partDay['body']['report']['refundsTotalCents'] ?? 0) === 5000 + 30000, 'The reports do not count the refunds the till made: ' . json_encode($partDay['body']['report']['refundsTotalCents'] ?? null));

echo "Lite till tests passed: real sales accepted, tampered sales refused and not stored, restrictions applied, reports and dashboard served, expenses added and deleted, refunds reported and made.\n";
echo "Platform integration tests passed.\n";

// Photos are private, validated, and attached to the same message transaction.
$photoReply = request($baseUrl, 'support_reply', 'POST', ['ticket_id' => $ticketId, 'message' => '', 'attachments' => [['data' => $png]]], ['Authorization: Bearer ' . $supportKey]);
check($photoReply['status'] === 200, 'Photo-only reply failed: ' . $photoReply['raw']);
$photoThread = $supportThread($supportKey, $ticketId)['body'];
$lastMessage = end($photoThread['messages']);
check(count($lastMessage['attachments']) === 1, 'Photo metadata missing.');
$photoId = $lastMessage['attachments'][0]['id'];
$readPhoto = static function (array $headers, string $action = 'support_attachment') use ($baseUrl, $photoId): array {
    $ch = curl_init($baseUrl . '?action=' . $action . '&id=' . $photoId);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers]);
    $bytes = curl_exec($ch); $status = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ['status' => $status, 'bytes' => $bytes];
};
check($readPhoto([])['status'] === 401, 'Anonymous photo access was allowed.');
check($readPhoto(['Authorization: Bearer ' . $otherShop['body']['api_key']])['status'] === 404, 'Cross-shop photo access was allowed.');
check($readPhoto(['Authorization: Bearer ' . $supportKey])['bytes'] === base64_decode($png), 'Photo bytes changed.');
check($readPhoto(['X-Admin-Secret: ' . $adminSecret], 'admin_support_attachment')['status'] === 200, 'Admin cannot read photo.');
foreach ([['data' => base64_encode('<svg onload="alert(1)"></svg>')], ['data' => 'bad base64!']] as $badPhoto) {
    check(request($baseUrl, 'support_reply', 'POST', ['ticket_id' => $ticketId, 'message' => 'Unsafe', 'attachments' => [$badPhoto]], ['Authorization: Bearer ' . $supportKey])['status'] === 422, 'Invalid image accepted.');
}
check(request($baseUrl, 'support_reply', 'POST', ['ticket_id' => $ticketId, 'message' => 'Too many', 'attachments' => array_fill(0, 5, ['data' => $png])], ['Authorization: Bearer ' . $supportKey])['status'] === 422, 'Too many photos accepted.');
echo "Support photo access and validation tests passed.\n";

// register_device needs no account and each new device creates a shop: new devices are limited per network address
// and in all, per hour. A device getting its own registration back is never counted or refused.
$perIpLimit = max(1, (int) (getenv('PLATFORM_REGISTRATIONS_PER_IP_PER_HOUR') ?: 30));
$overallLimit = max(1, (int) (getenv('PLATFORM_REGISTRATIONS_PER_HOUR') ?: 600));
$recentFrom = static fn (?string $ip): int => (int) ($ip === null
    ? $pdo->query('SELECT COUNT(*) FROM registration_attempts WHERE attempted_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)')->fetchColumn()
    : $pdo->query('SELECT COUNT(*) FROM registration_attempts WHERE ip_address = ' . $pdo->quote($ip) . ' AND attempted_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)')->fetchColumn());
$fillAttempts = static function (string $ip, int $rows) use ($pdo): void {
    for ($done = 0; $done < $rows; $done += 500) {
        $values = implode(',', array_fill(0, min(500, $rows - $done), '(' . $pdo->quote($ip) . ', UTC_TIMESTAMP())'));
        $pdo->exec("INSERT INTO registration_attempts (ip_address, attempted_at) VALUES $values");
    }
};
$localIp = '127.0.0.1';
$countedBefore = $recentFrom($localIp);
check(register($baseUrl, 'limit-check-first')['status'] === 201, 'A new device could not register under the limit.');
check($recentFrom($localIp) === $countedBefore + 1, 'A new registration was not counted.');
check(request($baseUrl, 'register_device', 'POST', ['device_id' => 'limit-check-first', 'registration_secret' => 'secret-limit-check-first'])['status'] === 201
    && $recentFrom($localIp) === $countedBefore + 1, 'A device getting its own registration back was counted as new.');
$lastRealAttempt = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM registration_attempts')->fetchColumn();
$fillAttempts($localIp, max(0, $perIpLimit - $recentFrom($localIp)));
$overIp = register($baseUrl, 'limit-check-over-ip');
check($overIp['status'] === 429, 'New devices from one address were not limited: ' . $overIp['status']);
check((int) $pdo->query("SELECT COUNT(*) FROM clients WHERE device_id = 'limit-check-over-ip'")->fetchColumn() === 0, 'A refused registration still created a device.');
check(request($baseUrl, 'register_device', 'POST', ['device_id' => 'limit-check-first', 'registration_secret' => 'secret-limit-check-first'])['status'] === 201,
    'A device getting its own registration back was refused by the new-device limit.');
$pdo->exec("DELETE FROM registration_attempts WHERE id > $lastRealAttempt");
$fillAttempts('203.0.113.9', max(0, $overallLimit - $recentFrom(null)));
check(register($baseUrl, 'limit-check-over-all')['status'] === 429, 'New devices were not limited in all.');
$pdo->exec("DELETE FROM registration_attempts WHERE id > $lastRealAttempt");
check(register($baseUrl, 'limit-check-after')['status'] === 201, 'Registration did not work again below the limits.');
echo "Registration limit tests passed.\n";

// (security check 2026-12-30) The health answer names no database host.
$health = request($baseUrl, 'health');
check($health['status'] === 200 && ($health['body']['success'] ?? false) === true && !array_key_exists('db_host', (array) $health['body']),
    'The health check still names the database host: ' . $health['raw']);

// (security check 2026-12-30) Wrong admin secrets: after 10 from one address in 15 minutes that address is refused, even
// with the right secret; a request without a secret is not counted. Cleared again afterwards for the tests that follow.
$pdo->exec('DELETE FROM admin_auth_failures');
$adminCall = static fn (string $secret): array => request($baseUrl, 'list_all_devices', 'GET', null, $secret === '' ? [] : ['X-Admin-Secret: ' . $secret]);
check($adminCall($adminSecret)['status'] === 200, 'The admin secret did not work before any wrong one.');
for ($i = 0; $i < 3; $i++) {
    check($adminCall('')['status'] === 401, 'An admin action answered without the secret.');
}
check((int) $pdo->query('SELECT COUNT(*) FROM admin_auth_failures')->fetchColumn() === 0, 'A request without an admin secret was counted as a wrong one.');
for ($i = 0; $i < 9; $i++) {
    check($adminCall('wrong-secret-' . $i)['status'] === 401, 'A wrong admin secret was not refused.');
}
check($adminCall($adminSecret)['status'] === 200, 'The admin secret was refused after only 9 wrong ones.');
check($adminCall('wrong-secret-9')['status'] === 401, 'The 10th wrong admin secret was not refused.');
$lockedOut = $adminCall($adminSecret);
check($lockedOut['status'] === 429 && str_contains($lockedOut['raw'], 'Too many wrong admin secrets'),
    'An address that sent 10 wrong admin secrets was not refused: ' . $lockedOut['raw']);
check($adminCall('wrong-secret-10')['status'] === 429 && (int) $pdo->query('SELECT COUNT(*) FROM admin_auth_failures')->fetchColumn() === 10,
    'A locked-out address kept being counted or answered.');
$pdo->exec("UPDATE admin_auth_failures SET failed_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 16 MINUTE)");
check($adminCall($adminSecret)['status'] === 200, 'The admin secret did not work again once the 15 minutes had passed.');
$pdo->exec('DELETE FROM admin_auth_failures');
echo "Admin secret limit tests passed.\n";

// "Manual Till/Paybill": the shop's payment inbox.
require __DIR__ . '/payment_inbox.php';

// The shop's license as the license server knows it, and what is refused without one.
require __DIR__ . '/license_check.php';
