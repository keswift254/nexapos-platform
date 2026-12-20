<?php

declare(strict_types=1);

// The shop's license as the license server knows it (LicenseCheck), end to end over HTTP with a stand-in license server
// (fake_license_router.php, told what to answer through the FAKE_LICENSE_STATE file). Included by run.php (uses its
// request(), check(), register(), $baseUrl, $pdo and $adminSecret).
//
//  - a shop counts as licensed when ANY of its active devices holds an active license; a license left on a removed
//    device is shown, not counted; the main device's own report is kept apart and a disagreement is flagged;
//  - nothing is ever refused while enforcement is off, before a shop was checked, inside the grace period, or when the
//    last good check is too old (an unreachable license server never punishes a shop);
//  - "payments" refuses payment set-up and payment requests (402); "full" also stops the shop's devices RECEIVING each
//    other's changes (503 + Retry-After) - uploads are always accepted, and client_status is never refused (the apps
//    read a refusal there as "this device was removed");
//  - the free trial (whatever the enforcement setting): one device and cash only - no invite code, no joining, no
//    M-Pesa prompt, card or till payments (409 / 402, reason 'trial'); a running trial is never a license problem;
//    buying lifts the limits at once; an unreachable license server lifts them too; a licensed shop is never asked.

$stateFile = (string) getenv('FAKE_LICENSE_STATE');
check($stateFile !== '', 'FAKE_LICENSE_STATE must name the fake license server\'s state file.');
$licenses = static function (array $devices, bool $fail = false) use ($stateFile): void {
    file_put_contents($stateFile, json_encode(['devices' => $devices, 'fail' => $fail, 'calls' => 0]));
};
$fakeCalls = static fn (): int => (int) (json_decode((string) file_get_contents($stateFile), true)['calls'] ?? 0);
$active = static fn (?string $until = null): array => ['state' => 'active', 'valid_until' => $until, 'never_expires' => $until === null, 'licenses' => 1];
$admin = static fn (string $action, string $method = 'POST', ?array $body = null): array =>
    request($baseUrl, $action, $method, $body, ['X-Admin-Secret: ' . $adminSecret]);
$as = static fn (string $key, string $action, string $method = 'GET', ?array $body = null): array =>
    request($baseUrl, $action, $method, $body, ['Authorization: Bearer ' . $key]);
$shopOf = static function (string $deviceId) use ($pdo): int {
    $stmt = $pdo->prepare('SELECT shop_id FROM clients WHERE device_id = ?');
    $stmt->execute([$deviceId]);
    return (int) $stmt->fetchColumn();
};
$joinTo = static function (string $ownerKey, string $deviceId, ?string $channel = null) use ($baseUrl, $as): string {
    $key = register($baseUrl, $deviceId, $channel)['body']['api_key'];
    $code = $as($ownerKey, 'generate_invite', 'POST', [])['body']['code'];
    check($as($key, 'join_shop', 'POST', ['invite_code' => $code])['status'] === 200, "Could not join $deviceId.");
    return $key;
};
$shopRow = static function (int $shopId) use ($admin): array {
    foreach ($admin('admin_license_report', 'GET')['body']['shops'] as $shop) {
        if ($shop['shop_id'] === $shopId) {
            return $shop;
        }
    }
    throw new RuntimeException("Shop $shopId is not in the license report.");
};
$change = static function (string $deviceId, int $rev): array {
    $stamp = gmdate('Y-m-d\TH:i:s.000000\Z');
    $row = ['id' => sprintf('6c000000-0000-4000-8000-%012d', $rev), 'createdAt' => $stamp, 'updatedAt' => $stamp, 'deletedAt' => null,
        'localRev' => $rev, 'createdByDeviceId' => $deviceId, 'syncState' => 'local_only', 'name' => "Cat $rev", 'status' => 'active'];
    return ['table_name' => 'categories', 'row_id' => $row['id'], 'local_rev' => $rev, 'updated_at' => $stamp, 'payload' => $row];
};

// ---- the shops --------------------------------------------------------------------------------------------------------
// A: the license sits on a JOINED till, not the main device (moved there): still licensed.
$aMain = register($baseUrl, 'lic-a-main')['body']['api_key'];
$aTill = $joinTo($aMain, 'lic-a-till');
// B: no license anywhere; a lite till joined.
$bMain = register($baseUrl, 'lic-b-main')['body']['api_key'];
$bLite = $joinTo($bMain, 'lic-b-lite', 'lite');
// C: the main device's license ended; an active one is left on a REMOVED device of the shop.
$cMain = register($baseUrl, 'lic-c-main')['body']['api_key'];
$joinTo($cMain, 'lic-c-old');
$pdo->exec("UPDATE clients SET status = 'disabled' WHERE device_id = 'lic-c-old'");
// D: revoked.
$dMain = register($baseUrl, 'lic-d-main')['body']['api_key'];
[$shopA, $shopB, $shopC, $shopD] = array_map($shopOf, ['lic-a-main', 'lic-b-main', 'lic-c-main', 'lic-d-main']);
// Making the invite codes above asked the license server about these shops (the free trial's one-device limit, see
// the end of this file): start them unchecked, as the tests below expect.
$pdo->exec("UPDATE shops SET license_verified_state = NULL, license_verified_until = NULL, license_verified_device = NULL,
    license_verified_detail = NULL, license_verified_at = NULL, license_problem_since = NULL, license_check_error = NULL
    WHERE id IN ($shopA, $shopB, $shopC, $shopD)");
$licenses([
    'lic-a-till' => $active('2030-01-01 00:00:00'),
    'lic-c-main' => ['state' => 'expired', 'valid_until' => '2025-01-01 00:00:00', 'never_expires' => false, 'licenses' => 2],
    'lic-c-old' => $active(),
    'lic-d-main' => ['state' => 'revoked', 'valid_until' => null, 'never_expires' => false, 'licenses' => 1],
]);

// ---- settings: off by default, the admin secret guards them, bad values refused ----------------------------------------
$report = $admin('admin_license_report', 'GET');
check($report['status'] === 200 && $report['body']['settings'] === ['mode' => 'off', 'grace_days' => 14], 'License enforcement must start off with 14 days of grace: ' . $report['raw']);
check(request($baseUrl, 'admin_license_report')['status'] === 401, 'The license report was given without the admin secret.');
check(request($baseUrl, 'admin_license_settings', 'POST', ['mode' => 'full', 'grace_days' => 0])['status'] === 401, 'License enforcement was switched without the admin secret.');
check($admin('admin_license_settings', 'POST', ['mode' => 'everything', 'grace_days' => 3])['status'] === 422, 'An unknown enforcement mode was accepted.');
check($admin('admin_license_settings', 'POST', ['mode' => 'full', 'grace_days' => 91])['status'] === 422, 'A grace period over 90 days was accepted.');
check($admin('admin_license_settings', 'POST', ['mode' => 'full', 'grace_days' => '3'])['status'] === 422, 'A grace period that is not a number was accepted.');
check($admin('admin_license_report', 'GET')['body']['settings']['mode'] === 'off', 'A refused settings change still changed something.');

// ---- before any check, nothing is refused even in full mode ------------------------------------------------------------
check($admin('admin_license_settings', 'POST', ['mode' => 'full', 'grace_days' => 0])['status'] === 200, 'Could not switch enforcement on.');
check($as($bMain, 'pull_changes')['status'] === 200, 'A shop that was never checked was refused.');
check($shopRow($shopB)['verified_state'] === null, 'A shop was checked without anyone asking.');
check($admin('admin_license_settings', 'POST', ['mode' => 'off', 'grace_days' => 14])['status'] === 200, 'Could not switch enforcement off.');

// ---- the check -------------------------------------------------------------------------------------------------------
$checked = $admin('admin_license_check');
check($checked['status'] === 200 && $checked['body']['check']['failed'] === 0 && $checked['body']['check']['checked'] === $checked['body']['check']['shops']
    && $checked['body']['check']['shops'] >= 4, 'The license check did not check every shop: ' . json_encode($checked['body']['check'] ?? null));
$a = $shopRow($shopA);
check($a['verified_state'] === 'active' && $a['verified_device'] === 'lic-a-till' && $a['verified_valid_until'] === '2030-01-01 00:00:00',
    'A license held by a joined till did not count for its shop: ' . json_encode($a));
$b = $shopRow($shopB);
check($b['verified_state'] === 'none' && $b['problem_since'] !== null && $b['blocked_sync'] === false, 'A shop with no license was not recorded as such: ' . json_encode($b));
$c = $shopRow($shopC);
$cOld = array_values(array_filter($c['devices'], static fn (array $d): bool => $d['device_id'] === 'lic-c-old'))[0] ?? null;
check($c['verified_state'] === 'expired' && $c['verified_valid_until'] === '2025-01-01 00:00:00' && $c['verified_device'] === 'lic-c-main',
    'An active license on a REMOVED device counted for its shop: ' . json_encode($c));
check($cOld !== null && $cOld['removed'] === true && $cOld['state'] === 'active', 'The report does not show the license left on the removed device: ' . json_encode($c['devices']));
check($shopRow($shopD)['verified_state'] === 'revoked', 'A revoked license was not recorded as revoked.');

// The main device's own word is kept apart, and a disagreement is flagged.
check($as($bMain, 'report_shop_license', 'POST', ['state' => 'active', 'valid_until' => null])['status'] === 200, 'The main device could not report.');
$b = $shopRow($shopB);
check($b['reported_state'] === 'active' && $b['verified_state'] === 'none' && $b['mismatch'] === true,
    'A main device claiming a license the license server does not know about was not flagged: ' . json_encode($b));
check($shopRow($shopA)['mismatch'] === false, 'A shop with no report was flagged.');

// ---- off: nothing refused ----------------------------------------------------------------------------------------------
$pdo->exec("UPDATE shops SET license_problem_since = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY) WHERE id IN ($shopB, $shopC, $shopD)");
check($as($bMain, 'pull_changes')['status'] === 200, 'Enforcement off, yet a shop was refused its changes.');
check($as($bMain, 'initialize_transaction', 'POST', ['amount' => 100, 'reference' => 'lic-b-1', 'email' => 'a@b.co'])['status'] === 422,
    'Enforcement off, yet a payment was refused for the license.');

// ---- payments ----------------------------------------------------------------------------------------------------------
check($admin('admin_license_settings', 'POST', ['mode' => 'payments', 'grace_days' => 14])['status'] === 200, 'Could not switch to payments.');
foreach (['initialize_transaction' => ['amount' => 100, 'reference' => 'lic-b-2', 'email' => 'a@b.co'], 'charge_mobile_money' => ['amount' => 100, 'reference' => 'lic-b-3', 'phone' => '0712345678'],
          'intasend_collect' => ['amount' => 100, 'reference' => 'lic-b-4', 'phone_number' => '254712345678'], 'save_settlement_details' => ['business_name' => 'B', 'settlement_type' => 'bank', 'bank_code' => '01', 'account_number' => '1']] as $payAction => $payBody) {
    $refused = $as($bMain, $payAction, 'POST', $payBody);
    check($refused['status'] === 402 && ($refused['body']['reason'] ?? '') === 'license_required' && str_contains((string) $refused['body']['message'], 'license'),
        "$payAction was not refused (402) for a shop without a license past its grace: " . $refused['raw']);
}
check($as($aMain, 'initialize_transaction', 'POST', ['amount' => 100, 'reference' => 'lic-a-1', 'email' => 'a@b.co'])['status'] === 422,
    'A licensed shop was refused a payment.');
check($as($bMain, 'pull_changes')['status'] === 200, '"payments" refused a shop its changes (only "full" may).');
$pdo->exec("UPDATE shops SET license_problem_since = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 13 DAY) WHERE id = $shopB");
check($as($bMain, 'initialize_transaction', 'POST', ['amount' => 100, 'reference' => 'lic-b-5', 'email' => 'a@b.co'])['status'] === 422,
    'A shop inside its grace period was refused a payment.');
check(str_starts_with((string) $shopRow($shopB)['block_starts_at'], gmdate('Y-m-d', time() + 86400)), 'The report does not say when the grace period ends.');
$pdo->exec("UPDATE shops SET license_problem_since = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY) WHERE id = $shopB");

// ---- full ----------------------------------------------------------------------------------------------------------------
check($admin('admin_license_settings', 'POST', ['mode' => 'full', 'grace_days' => 14])['status'] === 200, 'Could not switch to full.');
foreach (['pull_changes' => [$bMain, 'GET', null], 'start_sync_snapshot' => [$bMain, 'POST', []], 'pull_sync_snapshot' => [$bMain, 'GET', null],
          'lite_catalog' => [$bLite, 'GET', null], 'lite_dashboard' => [$bLite, 'GET', null]] as $syncAction => [$key, $method, $body]) {
    $refused = $as($key, $syncAction, $method, $body);
    check($refused['status'] === 503 && ($refused['body']['reason'] ?? '') === 'license_required',
        "$syncAction was not refused (503) for a shop without a license past its grace: " . $refused['raw']);
}
$upload = $as($bMain, 'push_changes', 'POST', ['changes' => [$change('lic-b-main', 900001)]]);
check($upload['status'] === 200, 'An upload was refused for the license - nothing a till records may ever be refused: ' . $upload['raw']);
$status = $as($bMain, 'client_status');
check($status['status'] === 200 && (int) $status['body']['shop_id'] === $shopB, 'client_status was refused for the license (the apps would think the device was removed).');
foreach ([[$aMain, 'lic-a'], [$aTill, 'lic-a-till']] as [$key, $who]) {
    check($as($key, 'pull_changes')['status'] === 200, "A licensed shop's device ($who) was refused its changes.");
}
foreach ([$shopC, $shopD] as $shop) {
    check($shopRow($shop)['blocked_sync'] === true, "Shop $shop (expired / revoked, past grace) is not shown as refused.");
}

// ---- never punished for an unreachable license server ---------------------------------------------------------------
$pdo->exec("UPDATE shops SET license_verified_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 73 HOUR) WHERE id = $shopB");
check($as($bMain, 'pull_changes')['status'] === 200, 'A shop whose last license check is too old was refused.');
$pdo->exec("UPDATE shops SET license_verified_at = UTC_TIMESTAMP() WHERE id = $shopB");
$licenses([], true);
$failed = $admin('admin_license_check', 'POST', ['shop_id' => $shopB]);
check($failed['status'] === 200 && $failed['body']['check']['failed'] === 1 && $failed['body']['check']['error'] !== null, 'A failed license check was not reported: ' . $failed['raw']);
$b = $shopRow($shopB);
check($b['verified_state'] === 'none' && $b['check_error'] !== null, 'A failed license check changed the shop\'s state or kept no error: ' . json_encode($b));
// Still refused: the last GOOD check, minutes old, says no license (it stops counting after LicenseCheck::STALE_HOURS).
check($as($bMain, 'pull_changes')['status'] === 503, 'A failed check lifted a refusal the last good check made.');
// And a LICENSED shop is never put out by a license server that is down: its active state, end date and device stay.
$aBefore = $shopRow($shopA);
$failedA = $admin('admin_license_check', 'POST', ['shop_id' => $shopA]);
$aAfter = $shopRow($shopA);
check($failedA['body']['check']['failed'] === 1 && $aAfter['check_error'] !== null
    && $aAfter['verified_state'] === 'active' && $aAfter['verified_valid_until'] === $aBefore['verified_valid_until']
    && $aAfter['verified_device'] === $aBefore['verified_device'] && $aAfter['problem_since'] === null && $aAfter['verified_at'] === $aBefore['verified_at'],
    'A failed license check changed a licensed shop: ' . json_encode([$aBefore, $aAfter]));
check($as($aMain, 'pull_changes')['status'] === 200, 'A licensed shop was refused because the license server was down.');

// ---- put right: licensed again, everything back at once ---------------------------------------------------------------
$licenses(['lic-b-main' => $active()]);
$fixed = $admin('admin_license_check', 'POST', ['shop_id' => $shopB]);
$b = $shopRow($shopB);
check($fixed['body']['check']['checked'] === 1 && $b['verified_state'] === 'active' && $b['problem_since'] === null && $b['check_error'] === null && $b['mismatch'] === false,
    'Putting the license right did not clear the shop: ' . json_encode($b));
check($as($bMain, 'pull_changes')['status'] === 200 && $as($bLite, 'lite_catalog')['status'] === 200, 'A shop licensed again was still refused.');

// ---- the checks happen by themselves: on the main device's report and on client_status, when the last one is old -----
$licenses(['lic-b-main' => $active()]);
$as($bMain, 'report_shop_license', 'POST', ['state' => 'active', 'valid_until' => null, 'checked_at' => (int) floor(microtime(true) * 1000)]);
check($fakeCalls() === 0, 'A fresh license check was repeated.');
$pdo->exec("UPDATE shops SET license_verified_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 HOUR) WHERE id = $shopB");
$as($bMain, 'report_shop_license', 'POST', ['state' => 'active', 'valid_until' => null, 'checked_at' => (int) floor(microtime(true) * 1000) + 1]);
check($fakeCalls() === 1, 'The main device\'s report did not check an old license again.');
$pdo->exec("UPDATE shops SET license_verified_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 HOUR) WHERE id = $shopB");
$as($bMain, 'client_status');
check($fakeCalls() === 2, 'client_status did not check an old license again.');
$licenses([], true);
$pdo->exec("UPDATE shops SET license_verified_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 HOUR) WHERE id = $shopB");
check($as($bMain, 'client_status')['status'] === 200, 'client_status failed because the license server did.');

// ---- the free trial: one device and cash only, whatever the enforcement setting -----------------------------------------
check($admin('admin_license_settings', 'POST', ['mode' => 'off', 'grace_days' => 14])['status'] === 200, 'Could not switch enforcement off.');
$trial = static fn (): array => ['state' => 'trial', 'valid_until' => gmdate('Y-m-d H:i:s', time() + 3 * 3600), 'never_expires' => false, 'licenses' => 1];
$pay = static fn (string $ref): array => ['amount' => 100, 'reference' => $ref, 'email' => 'a@b.co'];
$tMain = register($baseUrl, 'lic-t-main')['body']['api_key'];
$shopT = $shopOf('lic-t-main');
// With no license yet the shop may make a code (the license server is asked first) ...
$licenses([]);
$early = $as($tMain, 'generate_invite', 'POST', []);
check($early['status'] === 200 && $fakeCalls() === 1, 'A shop with no license was refused an invite code, or the license server was not asked first: ' . $early['raw']);
// ... but once its trial runs, nobody joins with it, and it makes no more.
$licenses(['lic-t-main' => $trial()]);
$tTill = register($baseUrl, 'lic-t-till')['body']['api_key'];
$join = $as($tTill, 'join_shop', 'POST', ['invite_code' => $early['body']['code']]);
check($join['status'] === 409 && ($join['body']['reason'] ?? '') === 'trial' && str_contains((string) $join['body']['message'], 'free trial')
    && $shopOf('lic-t-till') !== $shopT, 'A device joined a shop on its free trial: ' . $join['raw']);
$invite = $as($tMain, 'generate_invite', 'POST', []);
check($invite['status'] === 409 && ($invite['body']['reason'] ?? '') === 'trial' && str_contains((string) $invite['body']['message'], 'free trial'),
    'A shop on its free trial was given an invite code: ' . $invite['raw']);
$t = $shopRow($shopT);
check($t['verified_state'] === 'trial' && $t['verified_valid_until'] !== null && $t['problem_since'] === null && $t['block_starts_at'] === null
    && $t['blocked_payments'] === false && $t['blocked_sync'] === false, 'A running free trial was recorded as a license problem: ' . json_encode($t));
foreach (['initialize_transaction' => $pay('lic-t-1'), 'charge_mobile_money' => ['amount' => 100, 'reference' => 'lic-t-2', 'phone' => '0712345678'],
          'intasend_collect' => ['amount' => 100, 'reference' => 'lic-t-3', 'phone_number' => '254712345678'],
          'save_settlement_details' => ['business_name' => 'T', 'settlement_type' => 'bank', 'bank_code' => '01', 'account_number' => '1'],
          'payment_inbox_add_source' => ['user_id' => 'u', 'password' => 'p', 'label' => 'Till phone'],
          'payment_inbox_claim' => ['code' => 'ABC123', 'sale_id' => 'sale-1', 'sale_number' => '1']] as $payAction => $payBody) {
    $refused = $as($tMain, $payAction, 'POST', $payBody);
    check($refused['status'] === 402 && ($refused['body']['reason'] ?? '') === 'trial' && str_contains((string) $refused['body']['message'], 'cash only'),
        "$payAction was not refused (402, cash only) during the free trial: " . $refused['raw']);
}
// What a shop on its trial still does - record and upload sales, receive, ask its status - even with enforcement at its strictest.
check($admin('admin_license_settings', 'POST', ['mode' => 'full', 'grace_days' => 0])['status'] === 200, 'Could not switch to full.');
check($as($tMain, 'push_changes', 'POST', ['changes' => [$change('lic-t-main', 910001)]])['status'] === 200, 'A shop on its free trial could not upload.');
check($as($tMain, 'pull_changes')['status'] === 200, 'A shop on its free trial was refused its changes (a trial is not a license problem).');
check($as($tMain, 'client_status')['status'] === 200, 'client_status was refused during the free trial.');
check($admin('admin_license_settings', 'POST', ['mode' => 'off', 'grace_days' => 14])['status'] === 200, 'Could not switch enforcement off.');
// The license server cannot be reached: nothing is refused on a guess (the app keeps to the trial's limits by itself).
$licenses([], true);
$down = $as($tMain, 'initialize_transaction', 'POST', $pay('lic-t-4'));
check($down['status'] === 422 && $fakeCalls() === 1, 'A payment was refused for the free trial while the license server could not be reached: ' . $down['raw']);
check($as($tMain, 'generate_invite', 'POST', [])['status'] === 200, 'An invite code was refused for the free trial while the license server could not be reached.');
// Buying lifts the limits at once (a shop on its trial is asked every time): payments, and the code made before.
$licenses(['lic-t-main' => $active('2030-06-01 00:00:00')]);
$bought = $as($tMain, 'initialize_transaction', 'POST', $pay('lic-t-5'));
check($bought['status'] === 422 && $fakeCalls() === 1, 'A shop that bought a license during its trial was still held to cash only: ' . $bought['raw']);
$joined = $as($tTill, 'join_shop', 'POST', ['invite_code' => $early['body']['code']]);
check($joined['status'] === 200 && $shopOf('lic-t-till') === $shopT && $shopRow($shopT)['verified_state'] === 'active',
    'A shop that bought a license could not add a device: ' . $joined['raw']);
// A licensed shop is never asked about a trial.
$licenses(['lic-a-till' => $active('2030-01-01 00:00:00')]);
check($as($aMain, 'generate_invite', 'POST', [])['status'] === 200 && $as($aMain, 'initialize_transaction', 'POST', $pay('lic-a-2'))['status'] === 422
    && $fakeCalls() === 0, 'A licensed shop was asked about a free trial, or refused.');
// Payments trust a "no license" answer for a few minutes, then ask (the shop may have started a trial); invites always ask.
$uMain = register($baseUrl, 'lic-u-main')['body']['api_key'];
$shopU = $shopOf('lic-u-main');
$licenses([]);
check($admin('admin_license_check', 'POST', ['shop_id' => $shopU])['body']['check']['checked'] === 1 && $shopRow($shopU)['verified_state'] === 'none', 'Could not check shop U.');
$licenses(['lic-u-main' => $trial()]);
check($as($uMain, 'initialize_transaction', 'POST', $pay('lic-u-1'))['status'] === 422 && $fakeCalls() === 0,
    'A payment asked the license server again about a "no license" answer only minutes old.');
$pdo->exec("UPDATE shops SET license_verified_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 11 MINUTE) WHERE id = $shopU");
$late = $as($uMain, 'initialize_transaction', 'POST', $pay('lic-u-2'));
check($late['status'] === 402 && ($late['body']['reason'] ?? '') === 'trial' && $fakeCalls() === 1, 'A shop that started its free trial after its last check was not found out: ' . $late['raw']);
$pdo->exec("UPDATE shops SET license_verified_state = 'none', license_verified_at = UTC_TIMESTAMP() WHERE id = $shopU");
check($as($uMain, 'generate_invite', 'POST', [])['status'] === 409 && $fakeCalls() === 2, 'An invite code did not ask the license server first.');

// Leave enforcement off for whatever runs after this.
check($admin('admin_license_settings', 'POST', ['mode' => 'off', 'grace_days' => 14])['status'] === 200, 'Could not switch enforcement back off.');
$licenses([]);
echo "License check tests passed: the license server's word per shop (any active device, not a removed one), mismatches flagged, nothing refused while off, unchecked, in grace or stale; payments 402, receiving 503, uploads and client_status never refused; the free trial one device and cash only, lifted by buying or an unreachable license server.\n";
