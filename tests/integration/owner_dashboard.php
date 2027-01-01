<?php

declare(strict_types=1);

// The owner dashboard end to end over HTTP (OwnerDashboard, DashboardReport, the dash_* actions): an account made with an
// emailed code, signing in and the limits on it, a forgotten password, linking shops with the invite code from the
// shop's primary device (paid licenses only, the code kept when refused), the member it adds (in the shop's device list,
// never usable as a till, never asked about at the license server), the reports, revoking it in the app, unlinking.
// Needs the platform server with the fake SMTP server (codes are read from TEST_SMTP_CAPTURE) and the fake license
// server (FAKE_LICENSE_STATE), like support_chat.php.
//
//   TEST_PLATFORM_URL=http://127.0.0.1:8081/index.php TEST_SMTP_CAPTURE=/tmp/smtp.jsonl php tests/integration/owner_dashboard.php

$baseUrl = getenv('TEST_PLATFORM_URL') ?: 'http://127.0.0.1:8081/index.php';
$capture = getenv('TEST_SMTP_CAPTURE') ?: '/tmp/smtp.jsonl';
$stateFile = (string) getenv('FAKE_LICENSE_STATE');

$failures = 0;
function check(bool $ok, string $what): void
{
    global $failures;
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $what . "\n";
    if (!$ok) {
        $failures++;
    }
}

function call(string $baseUrl, string $action, string $method = 'GET', ?array $body = null, array $headers = [], array $query = []): array
{
    $ch = curl_init($baseUrl . '?' . http_build_query(['action' => $action] + $query));
    $all = array_merge(['Accept: application/json'], $headers);
    if ($body !== null) {
        $all[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $all, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
    $raw = curl_exec($ch);
    if ($raw === false) {
        throw new RuntimeException(curl_error($ch));
    }
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => json_decode((string) $raw, true), 'raw' => (string) $raw];
}

/** The newest 6-digit code mailed to [$to]. */
function codeFor(string $capture, string $to): string
{
    $code = '';
    foreach (is_file($capture) ? file($capture, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
        $event = json_decode($line, true);
        if (!is_array($event) || ($event['type'] ?? '') !== 'mail' || ($event['to'][0] ?? '') !== $to) {
            continue;
        }
        [, $body] = explode("\r\n\r\n", $event['data'], 2);
        if (preg_match('/\b(\d{6})\b/', (string) base64_decode(str_replace("\r\n", '', $body)), $m)) {
            $code = $m[1];
        }
    }
    return $code;
}

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Platform\\')) {
        require __DIR__ . '/../../app/' . str_replace('\\', '/', substr($class, 9)) . '.php';
    }
});
$pdo = Platform\Core\Database::connection();
check($stateFile !== '', 'FAKE_LICENSE_STATE names the fake license server\'s state file');
$licenses = static function (array $devices) use ($stateFile): void {
    file_put_contents($stateFile, json_encode(['devices' => $devices, 'fail' => false, 'calls' => 0]));
};
$active = ['state' => 'active', 'valid_until' => null, 'never_expires' => true, 'licenses' => 1];
$expired = ['state' => 'expired', 'valid_until' => '2025-01-01 00:00:00', 'never_expires' => false, 'licenses' => 1];

// A rerun starts clean.
$pdo->exec("DELETE FROM dashboard_accounts WHERE email LIKE '%@dash.test'");
$pdo->exec("DELETE FROM dashboard_codes WHERE email LIKE '%@dash.test'");
$pdo->exec("DELETE FROM dashboard_attempts WHERE email LIKE '%@dash.test' OR ip_address IN ('127.0.0.1', '::1')");
$pdo->exec('DELETE FROM dashboard_links');

$suffix = bin2hex(random_bytes(3));
$register = static function (string $deviceId) use ($baseUrl): string {
    $r = call($baseUrl, 'register_device', 'POST', ['device_id' => $deviceId, 'device_label' => $deviceId, 'registration_secret' => 'secret-' . $deviceId]);
    if ($r['status'] !== 201) {
        throw new RuntimeException("Could not register $deviceId: " . $r['raw']);
    }
    return $r['body']['api_key'];
};
$as = static fn (string $key, string $action, string $method = 'GET', ?array $body = null): array =>
    call($baseUrl, $action, $method, $body, ['Authorization: Bearer ' . $key]);
$dash = static fn (string $token, string $action, string $method = 'GET', ?array $body = null, array $query = []): array =>
    call($baseUrl, $action, $method, $body, ['Authorization: Bearer ' . $token], $query);
$shopOf = static function (string $deviceId) use ($pdo): int {
    $stmt = $pdo->prepare('SELECT shop_id FROM clients WHERE device_id = ?');
    $stmt->execute([$deviceId]);
    return (int) $stmt->fetchColumn();
};

// ---- the shops --------------------------------------------------------------------------------------------------------
// A: paid license, with sales. B: license ended (not a trial: it can make invite codes, but cannot be linked).
$aMain = "dash-a-$suffix";
$bMain = "dash-b-$suffix";
$licenses([$aMain => $active, $bMain => $expired]);
$aKey = $register($aMain);
$bKey = $register($bMain);
$shopA = $shopOf($aMain);
$shopB = $shopOf($bMain);

// The shop's synced records, as the tills would have pushed them (the reports read sync_changes).
$rev = 0;
$put = static function (int $shopId, string $device, string $table, array $row) use ($pdo, &$rev): void {
    $rev++;
    $row += ['updatedAt' => '2026-12-24T08:00:00.000000Z', 'deletedAt' => null];
    $pdo->prepare('INSERT INTO sync_changes (shop_id, table_name, row_id, device_id, local_rev, updated_at, payload) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$shopId, $table, $row['id'], $device, $rev, $row['updatedAt'], json_encode($row)]);
};
$today = gmdate('Y-m-d');
$tomorrow = gmdate('Y-m-d', time() + 86400);
$yesterday = gmdate('Y-m-d', time() - 86400);
$at = static fn (string $day, string $time): string => $day . 'T' . $time . '.000000Z';
$put($shopA, $aMain, 'business_settings', ['id' => "bs-$suffix", 'businessName' => 'Mama Mboga Kisii']);
$put($shopA, $aMain, 'users', ['id' => "u1-$suffix", 'name' => 'Amina']);
$put($shopA, $aMain, 'users', ['id' => "u2-$suffix", 'name' => 'Brian']);
$put($shopA, $aMain, 'products', ['id' => "p1-$suffix", 'name' => 'Soda', 'reorderLevel' => 5, 'costPriceCents' => 600, 'retailPriceCents' => 1000, 'status' => 'active']);
$put($shopA, $aMain, 'products', ['id' => "p2-$suffix", 'name' => 'Bread', 'reorderLevel' => 2, 'costPriceCents' => 4000, 'retailPriceCents' => 5000, 'status' => 'active']);
$put($shopA, $aMain, 'stock_movements', ['id' => "m1-$suffix", 'productId' => "p1-$suffix", 'quantity' => 4]);
$put($shopA, $aMain, 'stock_movements', ['id' => "m2-$suffix", 'productId' => "p2-$suffix", 'quantity' => 20]);
$sale = static fn (string $id, string $createdAt, string $user, int $total, array $extra = []): array => array_merge(['id' => $id, 'createdAt' => $createdAt,
    'saleNumber' => 'S-' . $id, 'userId' => $user, 'saleType' => 'retail', 'paymentMethod' => 'cash', 'subtotalCents' => $total, 'discountCents' => 0,
    'totalCents' => $total, 'cashReceivedCents' => null, 'status' => 'paid'], $extra);
$line = static fn (string $id, string $saleId, string $productId, string $name, int $qty, int $unit, int $cost): array => ['id' => $id, 'saleId' => $saleId,
    'productId' => $productId, 'itemName' => $name, 'quantity' => $qty, 'unitPriceCents' => $unit, 'costPriceCents' => $cost, 'lineTotalCents' => $qty * $unit,
    'createdAt' => '2026-12-24T08:00:00.000000Z'];
// today: Amina 2 sodas + 1 bread (cash, 7000), Brian 3 sodas by M-Pesa (3000); yesterday: Amina 1 bread (5000)
$put($shopA, $aMain, 'sales', $sale("s1-$suffix", $at($today, '00:30:00'), "u1-$suffix", 7000));
$put($shopA, $aMain, 'sale_items', $line("i1-$suffix", "s1-$suffix", "p1-$suffix", 'Soda', 2, 1000, 600));
$put($shopA, $aMain, 'sale_items', $line("i2-$suffix", "s1-$suffix", "p2-$suffix", 'Bread', 1, 5000, 4000));
$put($shopA, $aMain, 'sales', $sale("s2-$suffix", $at($today, '00:40:00'), "u2-$suffix", 3000, ['paymentMethod' => 'mpesa']));
$put($shopA, $aMain, 'sale_items', $line("i3-$suffix", "s2-$suffix", "p1-$suffix", 'Soda', 3, 1000, 600));
$put($shopA, $aMain, 'sales', $sale("s3-$suffix", $at($yesterday, '12:00:00'), "u1-$suffix", 5000));
$put($shopA, $aMain, 'sale_items', $line("i4-$suffix", "s3-$suffix", "p2-$suffix", 'Bread', 1, 5000, 4000));
$put($shopA, $aMain, 'business_settings', ['id' => "bs-$suffix", 'businessName' => 'Mama Mboga Kisii', 'address' => 'Market St', 'phone' => '0700111222', 'receiptFooter' => 'Karibu tena', 'paperWidthMm' => 80, 'receiptPaymentType' => 'buy_goods', 'receiptPaymentNumber' => '123456', 'updatedAt' => '2026-12-24T09:00:00.000000Z']);
$put($shopA, $aMain, 'payment_records', ['id' => "pr2-$suffix", 'saleId' => "s2-$suffix", 'method' => 'mpesa', 'amountCents' => 3000, 'referenceNote' => 'QAB12CD34E', 'status' => 'paid', 'createdAt' => $at($today, '00:40:00')]);
$put($shopA, $aMain, 'expenses', ['id' => "e1-$suffix", 'title' => 'Rent', 'amountCents' => 1500, 'expenseDate' => $today, 'createdAt' => $at($today, '00:10:00')]);

// ---- an account -------------------------------------------------------------------------------------------------------
$email = "owner-$suffix@dash.test";
$password = 'correct horse 1';
check(call($baseUrl, 'dash_me')['status'] === 401, 'without a session: 401');
check(call($baseUrl, 'dash_sign_up', 'POST', ['email' => 'not-an-email', 'name' => 'Jane', 'password' => $password])['body']['reason'] === 'bad_email', 'a bad email is refused');
check(call($baseUrl, 'dash_sign_up', 'POST', ['email' => $email, 'name' => 'Jane', 'password' => 'short'])['body']['reason'] === 'bad_password', 'a short password is refused');
$start = call($baseUrl, 'dash_sign_up', 'POST', ['email' => strtoupper($email), 'name' => ' Jane   Owner ', 'password' => $password]);
check($start['status'] === 200 && $start['body']['success'] === true, 'sign-up sends a code');
$code = codeFor($capture, $email);
check(preg_match('/^\d{6}$/', $code) === 1, 'the code was emailed (to the lower-cased address)');
check((int) $pdo->query("SELECT COUNT(*) FROM dashboard_accounts WHERE email = " . $pdo->quote($email))->fetchColumn() === 0, 'no account before the code is entered');
$wrongCode = $code === '000000' ? '111111' : '000000';
check(call($baseUrl, 'dash_sign_up_finish', 'POST', ['email' => $email, 'code' => $wrongCode])['body']['reason'] === 'wrong_code', 'a wrong code is refused');
$made = call($baseUrl, 'dash_sign_up_finish', 'POST', ['email' => $email, 'code' => $code]);
check($made['status'] === 201 && preg_match('/^[0-9a-f]{64}$/', (string) ($made['body']['token'] ?? '')) === 1, 'the right code makes the account and signs in');
check(($made['body']['account']['name'] ?? '') === 'Jane Owner', 'the name is tidied');
$reuse = call($baseUrl, 'dash_sign_up_finish', 'POST', ['email' => $email, 'code' => $code]);
check($reuse['status'] === 422 && $reuse['body']['reason'] === 'code_expired'
    && (int) $pdo->query('SELECT COUNT(*) FROM dashboard_accounts WHERE email = ' . $pdo->quote($email))->fetchColumn() === 1, 'a code works once: no second account');
// Signing up again: the same answer as a new address (no telling which emails have an account); the email says so.
$again = call($baseUrl, 'dash_sign_up', 'POST', ['email' => $email, 'name' => 'X', 'password' => $password]);
check($again['status'] === 200 && $again['body']['success'] === true && $again['body']['message'] === $start['body']['message'], 'signing up again: the same answer as a new address');
$lastMail = '';
foreach (file($capture, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $mailLine) {
    $mailEvent = json_decode($mailLine, true);
    if (is_array($mailEvent) && ($mailEvent['type'] ?? '') === 'mail' && ($mailEvent['to'][0] ?? '') === $email) {
        [, $mailBody] = explode("\r\n\r\n", $mailEvent['data'], 2);
        $lastMail = (string) base64_decode(str_replace("\r\n", '', $mailBody));
    }
}
check(str_contains($lastMail, 'you already have one') && preg_match('/\b\d{6}\b/', $lastMail) !== 1, 'signing up again: the owner is told by email, with no code');
check((int) $pdo->query("SELECT COUNT(*) FROM dashboard_codes WHERE email = " . $pdo->quote($email) . " AND purpose = 'signup' AND used_at IS NULL")->fetchColumn() === 0, 'signing up again: no sign-up code is made');
check((int) $pdo->query("SELECT COUNT(*) FROM dashboard_attempts WHERE kind = 'signin_ok' AND email = " . $pdo->quote($email))->fetchColumn() === 1, 'making the account remembers the address it was made from');
$token = $made['body']['token'];
$me = $dash($token, 'dash_me');
check($me['status'] === 200 && $me['body']['shops'] === [] && $me['body']['account']['email'] === $email, 'dash_me: the account, no shops yet');
check((string) $pdo->query("SELECT password_hash FROM dashboard_accounts WHERE email = " . $pdo->quote($email))->fetchColumn() !== $password, 'the password is not stored as it is');

// signing in
check(call($baseUrl, 'dash_sign_in', 'POST', ['email' => $email, 'password' => 'wrong password'])['status'] === 401, 'a wrong password: 401');
check(call($baseUrl, 'dash_sign_in', 'POST', ['email' => "nobody-$suffix@dash.test", 'password' => $password])['status'] === 401, 'an unknown email: the same 401');
$signedIn = call($baseUrl, 'dash_sign_in', 'POST', ['email' => $email, 'password' => $password]);
check($signedIn['status'] === 200 && $signedIn['body']['token'] !== $token, 'the right password signs in with a new session');
$token2 = $signedIn['body']['token'];

// ---- linking ----------------------------------------------------------------------------------------------------------
check($dash($token, 'dash_link', 'POST', ['code' => 'ABC'])['body']['reason'] === 'bad_code', 'a malformed code is refused');
check($dash($token, 'dash_link', 'POST', ['code' => 'ZZZZ2222'])['body']['reason'] === 'bad_code', 'an unknown code is refused');
// B has no paid license: refused, and its code is kept.
$bCode = $as($bKey, 'generate_invite', 'POST', [])['body']['code'] ?? '';
check($bCode !== '', 'shop B (license ended, not a trial) can make an invite code');
$bLink = $dash($token, 'dash_link', 'POST', ['code' => $bCode]);
check($bLink['status'] === 402 && $bLink['body']['reason'] === 'license_required', 'a shop without a paid license cannot be linked');
check($pdo->query('SELECT used_at FROM shop_invites WHERE code = ' . $pdo->quote($bCode))->fetchColumn() === null, 'the refused code is not used up');
// A: linked (the code typed with a space and in small letters).
$aCode = $as($aKey, 'generate_invite', 'POST', [])['body']['code'];
$aLink = $dash($token, 'dash_link', 'POST', ['code' => strtolower(substr($aCode, 0, 4) . ' ' . substr($aCode, 4))]);
check($aLink['status'] === 201 && ($aLink['body']['shop']['name'] ?? '') === 'Mama Mboga Kisii' && $aLink['body']['shop']['paid'] === true, 'shop A is linked, named as its tills name it');
$linkId = (int) $aLink['body']['shop']['link_id'];
check($pdo->query('SELECT used_at FROM shop_invites WHERE code = ' . $pdo->quote($aCode))->fetchColumn() !== null, 'the code is used up');
check($dash($token, 'dash_link', 'POST', ['code' => $aCode])['body']['reason'] === 'bad_code', 'a used code cannot link again');
$aCode2 = $as($aKey, 'generate_invite', 'POST', [])['body']['code'];
check($dash($token, 'dash_link', 'POST', ['code' => $aCode2])['body']['reason'] === 'already_linked', 'the same shop twice: already linked');
check($pdo->query('SELECT used_at FROM shop_invites WHERE code = ' . $pdo->quote($aCode2))->fetchColumn() === null, 'that code is kept');

// The member it added: in the shop's device list, never a till, never asked about at the license server.
$devices = $as($aKey, 'list_devices')['body']['devices'] ?? [];
$member = array_values(array_filter($devices, static fn (array $d): bool => $d['channel'] === 'dashboard'));
check(count($member) === 1 && str_starts_with($member[0]['device_label'], 'Owner dashboard (o') && (int) $member[0]['is_owner'] === 0, 'the shop\'s device list shows "Owner dashboard (o•••@dash.test)"');
$memberId = (int) ($member[0]['id'] ?? 0);
$pdo->prepare('UPDATE clients SET api_key_hash = ? WHERE id = ?')->execute([hash('sha256', 'known-dashboard-key'), $memberId]);
check($as('known-dashboard-key', 'pull_changes')['status'] === 401, 'the member can never be used as a till, even with its key');
check($as('known-dashboard-key', 'push_changes', 'POST', ['changes' => []])['status'] === 401, 'nor push');
(new Platform\Services\LicenseCheck($pdo, require __DIR__ . '/../../config/platform.php'))->refresh([$shopA], 5);
$detail = (string) $pdo->query("SELECT license_verified_detail FROM shops WHERE id = $shopA")->fetchColumn();
check(!str_contains($detail, 'dashboard-') && $pdo->query("SELECT license_verified_state FROM shops WHERE id = $shopA")->fetchColumn() === 'active', 'the license check skips the member and the shop stays licensed');

// ---- the reports ------------------------------------------------------------------------------------------------------
$edges = ['bounds' => $at($yesterday, '00:00:00') . ',' . $at($today, '00:00:00') . ',' . $at($tomorrow, '00:00:00'), 'dates' => "$yesterday,$today,$tomorrow"];
$edges['bounds'] = str_replace('.000000Z', '.000Z', $edges['bounds']);
$overview = $dash($token, 'dash_overview', 'GET', null, $edges);
$oa = $overview['body']['shops'][0] ?? [];
check($overview['status'] === 200 && ($oa['status'] ?? '') === 'ok' && count($oa['periods'] ?? []) === 2, 'overview: shop A with yesterday and today');
check(($oa['periods'][0]['salesTotalCents'] ?? null) === 5000 && ($oa['periods'][1]['salesTotalCents'] ?? null) === 10000, 'overview: sales yesterday 50.00, today 100.00');
check(($oa['periods'][1]['transactionCount'] ?? null) === 2 && ($oa['periods'][1]['expensesTotalCents'] ?? null) === 1500, 'overview: 2 sales and 15.00 expenses today');
check(($oa['periods'][1]['grossProfitCents'] ?? null) === 10000 - 5 * 600 - 4000 && ($oa['periods'][1]['netProfitCents'] ?? null) === 3000 - 1500, 'overview: profit today');

$report = $dash($token, 'dash_shop', 'GET', null, $edges + ['link_id' => $linkId]);
$summary = $report['body']['summary'] ?? [];
check($report['status'] === 200 && ($summary['salesTotalCents'] ?? null) === 15000 && ($summary['transactionCount'] ?? null) === 3, 'shop report: 150.00 from 3 sales over both days');
check(($summary['cashReceivedCents'] ?? null) === 12000 && ($summary['mpesaCents'] ?? null) === 3000, 'shop report: cash and M-Pesa');
check(count($report['body']['series'] ?? []) === 2 && count($summary['sales'] ?? []) === 3, 'shop report: the chart has both days, the list has the 3 sales');
check(array_column($report['body']['products']['list'] ?? [], 'name') === ['Bread', 'Soda'] && ($report['body']['products']['list'][1]['units'] ?? null) === 5, 'top products: bread (100.00) then soda (5 sold)');
check(array_column($report['body']['cashiers'] ?? [], 'name') === ['Amina', 'Brian'] && ($report['body']['cashiers'][0]['salesCents'] ?? null) === 12000, 'cashiers: Amina 120.00, then Brian');
$stock = $dash($token, 'dash_stock', 'GET', null, ['link_id' => $linkId]);
check($stock['status'] === 200 && ($stock['body']['stock']['lowCount'] ?? null) === 1 && ($stock['body']['stock']['products'][0]['name'] ?? '') === 'Soda', 'stock: soda is low (4 <= 5), listed first');
check(($stock['body']['stock']['stockValueCents'] ?? null) === 4 * 600 + 20 * 4000, 'stock: value at cost');
check($dash($token, 'dash_shop', 'GET', null, $edges + ['link_id' => 999999])['status'] === 404, 'a link that is not yours: 404');
check($dash($token, 'dash_shop', 'GET', null, ['link_id' => $linkId, 'bounds' => 'x', 'dates' => 'y'])['status'] === 422, 'bad periods: 422');
// a receipt: the shop's details, the items as rung up, how it was paid
$receipt = $dash($token, 'dash_receipt', 'GET', null, ['link_id' => $linkId, 'sale_id' => "s1-$suffix"]);
$rc = $receipt['body']['receipt'] ?? [];
check($receipt['status'] === 200 && ($rc['saleNumber'] ?? '') === "S-s1-$suffix" && ($rc['cashierName'] ?? '') === 'Amina' && ($rc['totalCents'] ?? null) === 7000, 'receipt: the sale, its cashier and total');
check(array_column($rc['lines'] ?? [], 'name') === ['Soda', 'Bread'] && ($rc['lines'][0]['quantity'] ?? null) === 2 && ($rc['lines'][0]['unitPriceCents'] ?? null) === 1000 && ($rc['lines'][1]['lineTotalCents'] ?? null) === 5000, 'receipt: the items as rung up');
check(($report['body']['business']['businessName'] ?? '') === 'Mama Mboga Kisii' && ($report['body']['business']['chemistFeatures'] ?? null) === false, 'the shop report carries the receipt details (for the period report receipt)');
check(($receipt['body']['business']['businessName'] ?? '') === 'Mama Mboga Kisii' && ($receipt['body']['business']['receiptFooter'] ?? '') === 'Karibu tena' && ($receipt['body']['business']['paperWidthMm'] ?? null) === 80 && ($receipt['body']['business']['receiptPaymentNumber'] ?? '') === '123456', 'receipt: the shop\'s receipt details');
$receipt2 = $dash($token, 'dash_receipt', 'GET', null, ['link_id' => $linkId, 'sale_id' => "s2-$suffix"]);
check(($receipt2['body']['receipt']['payments'][0]['reference'] ?? '') === 'QAB12CD34E' && ($receipt2['body']['receipt']['paymentMethod'] ?? '') === 'mpesa', 'receipt: the M-Pesa code');
check(array_key_exists('mpesaReference', $receipt2['body']['receipt'] ?? []) && $receipt2['body']['receipt']['mpesaReference'] === null, 'receipt: like the apps, a plain "mpesa" sale prints no code');
// a refund of one soda from sale 1, three days back (outside the report's days): stored negative, as the apps keep it
$put($shopA, $aMain, 'sales', $sale("r1-$suffix", gmdate('Y-m-d', strtotime('-3 days')) . 'T10:00:00.000000Z', "u1-$suffix", -1000,
    ['saleType' => 'refund', 'refundOfSaleId' => "s1-$suffix", 'refundReason' => 'Expired', 'subtotalCents' => -1000]));
$put($shopA, $aMain, 'sale_items', array_merge($line("ri1-$suffix", "r1-$suffix", "p1-$suffix", 'Soda', -1, 1000, 600), ['refundOfItemId' => "i1-$suffix"]));
$refundReceipt = $dash($token, 'dash_receipt', 'GET', null, ['link_id' => $linkId, 'sale_id' => "r1-$suffix"])['body']['receipt'] ?? [];
check(($refundReceipt['isRefund'] ?? null) === true && ($refundReceipt['totalCents'] ?? null) === -1000 && ($refundReceipt['lines'][0]['quantity'] ?? null) === -1, 'refund receipt: as stored, negative');
check(($refundReceipt['refundOfSaleNumber'] ?? '') === "S-s1-$suffix" && ($refundReceipt['reason'] ?? '') === 'Expired', 'refund receipt: what it refunds and why');
check(($dash($token, 'dash_receipt', 'GET', null, ['link_id' => $linkId, 'sale_id' => "s1-$suffix"])['body']['receipt']['refundedCents'] ?? null) === 1000, 'the sale\'s receipt says 10.00 has been refunded');
check($dash($token, 'dash_receipt', 'GET', null, ['link_id' => $linkId, 'sale_id' => 'nope'])['status'] === 404, 'receipt: an unknown sale is 404');
check($dash($token, 'dash_receipt', 'GET', null, ['link_id' => $linkId, 'sale_id' => "e1-$suffix"])['status'] === 404, 'receipt: an expense id is not a sale');
// online or offline: the shop's devices, not the dashboard itself
$presence = $report['body']['presence'] ?? [];
check(($presence['online'] ?? null) === true && ($presence['deviceCount'] ?? null) === 1 && ($presence['devices'][0]['primary'] ?? null) === true, 'presence: the main device checked in just now, so the shop is online (the dashboard is not counted)');
check(($oa['presence']['online'] ?? null) === true, 'presence: the overview says online too');
$pdo->exec("UPDATE clients SET last_seen_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE) WHERE device_id = " . $pdo->quote($aMain));
$quiet = $dash($token, 'dash_shop', 'GET', null, $edges + ['link_id' => $linkId])['body']['presence'] ?? [];
check(($quiet['online'] ?? null) === false && ($quiet['lastSeenSecondsAgo'] ?? 0) >= 595 && ($quiet['lastSeenSecondsAgo'] ?? 0) < 700, 'presence: nothing for 10 minutes: offline, last seen 10 minutes ago');
$seen = $pdo->query("SELECT last_seen_at FROM clients WHERE id = $memberId")->fetchColumn();
check($seen !== null, 'the app\'s device list shows when the dashboard last looked');

// Another account cannot see shop A.
$pdo->prepare('INSERT INTO dashboard_accounts (email, name, password_hash, created_at, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())')
    ->execute(["other-$suffix@dash.test", 'Other', password_hash('other password', PASSWORD_DEFAULT)]);
$other = call($baseUrl, 'dash_sign_in', 'POST', ['email' => "other-$suffix@dash.test", 'password' => 'other password'])['body']['token'];
check($dash($other, 'dash_shop', 'GET', null, $edges + ['link_id' => $linkId])['status'] === 404 && $dash($other, 'dash_stock', 'GET', null, ['link_id' => $linkId])['status'] === 404, 'another account cannot read the shop');
check($dash($other, 'dash_unlink', 'POST', ['link_id' => $linkId])['status'] === 404, 'nor unlink it');
check($dash($other, 'dash_receipt', 'GET', null, ['link_id' => $linkId, 'sale_id' => "s1-$suffix"])['status'] === 404, 'nor read its receipts');
check(count($report['body']['viewers'] ?? []) === 1 && ($report['body']['viewers'][0]['you'] ?? null) === true && ($report['body']['viewers'][0]['email'] ?? '') === "o\u{2022}\u{2022}\u{2022}@dash.test", 'viewers: only me so far, my email partly hidden');
// a second person links the same shop with their own code: each sees the other
$otherLink = $dash($other, 'dash_link', 'POST', ['code' => $as($aKey, 'generate_invite', 'POST', [])['body']['code']]);
check($otherLink['status'] === 201, 'a second person links the same shop');
$mine = $dash($token, 'dash_shop', 'GET', null, $edges + ['link_id' => $linkId])['body']['viewers'] ?? [];
$theirs = $dash($other, 'dash_shop', 'GET', null, $edges + ['link_id' => (int) ($otherLink['body']['shop']['link_id'] ?? 0)])['body']['viewers'] ?? [];
check(array_column($mine, 'name') === ['Jane Owner', 'Other'] && $mine[0]['you'] === true && $mine[1]['you'] === false, 'viewers: I see myself first, then the other person');
check(array_column($theirs, 'name') === ['Other', 'Jane Owner'] && $theirs[0]['you'] === true, 'viewers: they see themselves first, then me');
check(count($dash($token, 'dash_overview', 'GET', null, $edges)['body']['shops'][0]['viewers'] ?? []) === 2, 'viewers: the overview shows both too');
check(!str_contains(json_encode($mine), "other-$suffix@"), 'viewers: the other person\'s whole email is never sent');
$dash($other, 'dash_unlink', 'POST', ['link_id' => (int) ($otherLink['body']['shop']['link_id'] ?? 0)]);
check(count($dash($token, 'dash_shop', 'GET', null, $edges + ['link_id' => $linkId])['body']['viewers'] ?? []) === 1, 'viewers: once they unlink, only me again');

// ---- the license ends ---------------------------------------------------------------------------------------------------
$licenses([$aMain => $expired, $bMain => $expired]);
$pdo->exec("UPDATE shops SET license_verified_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 HOUR) WHERE id = $shopA");
$lapsed = $dash($token, 'dash_shop', 'GET', null, $edges + ['link_id' => $linkId]);
check($lapsed['status'] === 402 && $lapsed['body']['reason'] === 'license_required', 'once the license ends the shop is not shown');
$overview = $dash($token, 'dash_overview', 'GET', null, $edges);
check(($overview['body']['shops'][0]['status'] ?? '') === 'license_required' && !isset($overview['body']['shops'][0]['periods']), 'the overview says why instead of failing');
$licenses([$aMain => $active, $bMain => $expired]);
$pdo->exec("UPDATE shops SET license_verified_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE) WHERE id = $shopA");
check($dash($token, 'dash_shop', 'GET', null, $edges + ['link_id' => $linkId])['status'] === 200, 'renewed: shown again');

// ---- revoked in the app, linked again, unlinked ---------------------------------------------------------------------------
check($as($aKey, 'revoke_device', 'POST', ['client_id' => $memberId])['status'] === 200, 'the primary device revokes the dashboard in Devices in This Shop');
$revoked = $dash($token, 'dash_shop', 'GET', null, $edges + ['link_id' => $linkId]);
check($revoked['status'] === 403 && $revoked['body']['reason'] === 'removed', 'the dashboard can no longer read the shop');
check(($dash($token, 'dash_me')['body']['shops'][0]['removed'] ?? false) === true, 'dash_me shows the link as removed');
$again = $dash($token, 'dash_link', 'POST', ['code' => $aCode2]);
check($again['status'] === 201 && count($again['body']['shops']) === 1 && $again['body']['shops'][0]['removed'] === false, 'linking again with a new code replaces the removed link');
$linkId = (int) $again['body']['shop']['link_id'];
$newMember = (int) $pdo->query("SELECT client_id FROM dashboard_links WHERE id = $linkId")->fetchColumn();
check($dash($token, 'dash_unlink', 'POST', ['link_id' => $linkId])['status'] === 200, 'unlink');
check($pdo->query("SELECT status FROM clients WHERE id = $newMember")->fetchColumn() === 'disabled', 'unlinking takes the member out of the shop\'s devices');
check($dash($token, 'dash_me')['body']['shops'] === [], 'no shops left');

// ---- the owner dashboard code: made once on the primary device, never expires, links once (2026-12-25) -------------------
$unusedCodes = static fn (int $shop): int => (int) $pdo->query("SELECT COUNT(*) FROM dashboard_link_codes WHERE shop_id = $shop AND used_at IS NULL")->fetchColumn();
$pdo->exec("DELETE FROM dashboard_link_codes WHERE shop_id IN ($shopA, $shopB)");
$status0 = $as($aKey, 'dashboard_link_code');
check($status0['status'] === 200 && $status0['body']['waiting'] === false && $status0['body']['last_used_at'] === null, 'dashboard code: none yet');
$dc1 = (string) ($as($aKey, 'dashboard_link_code', 'POST', [])['body']['code'] ?? '');
check(preg_match('/^[23456789A-HJ-NP-Z]{8}$/', $dc1) === 1, 'dashboard code: the primary device makes one (8 letters and numbers)');
check($unusedCodes($shopA) === 1 && (int) $pdo->query('SELECT COUNT(*) FROM dashboard_link_codes WHERE code_hash = ' . $pdo->quote($dc1))->fetchColumn() === 0, 'dashboard code: only its hash is kept');
$status1 = $as($aKey, 'dashboard_link_code')['body'];
check($status1['waiting'] === true && is_string($status1['made_at']) && !isset($status1['code']), 'dashboard code: the app is told one is waiting, never the code again');
$dc2 = (string) $as($aKey, 'dashboard_link_code', 'POST', [])['body']['code'];
check($dc2 !== $dc1 && $unusedCodes($shopA) === 1, 'dashboard code: a new one cancels the unused one');
check($dash($token, 'dash_link', 'POST', ['code' => $dc1])['body']['reason'] === 'bad_code', 'dashboard code: the cancelled one does not link');
// No time limit: a code made 400 days ago still works.
$pdo->exec("UPDATE dashboard_link_codes SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 400 DAY) WHERE shop_id = $shopA AND used_at IS NULL");
// No paid license: refused, and the code is kept.
$bdc = (string) $as($bKey, 'dashboard_link_code', 'POST', [])['body']['code'];
$bRefused = $dash($token, 'dash_link', 'POST', ['code' => $bdc]);
check($bRefused['status'] === 402 && str_contains((string) $bRefused['body']['message'], 'the same code still works') && $unusedCodes($shopB) === 1, 'dashboard code: a shop without a paid license is refused and keeps its code');
$viaCode = $dash($token, 'dash_link', 'POST', ['code' => strtolower(substr($dc2, 0, 4) . '-' . substr($dc2, 4))]);
check($viaCode['status'] === 201 && ($viaCode['body']['shop']['name'] ?? '') === 'Mama Mboga Kisii', 'dashboard code: a code made 400 days ago links the shop');
$accountId = (int) $pdo->query('SELECT id FROM dashboard_accounts WHERE email = ' . $pdo->quote($email))->fetchColumn();
check($unusedCodes($shopA) === 0 && (int) $pdo->query("SELECT used_by_account_id FROM dashboard_link_codes WHERE shop_id = $shopA AND used_at IS NOT NULL")->fetchColumn() === $accountId, 'dashboard code: used up, by this account');
$status2 = $as($aKey, 'dashboard_link_code')['body'];
check($status2['waiting'] === false && is_string($status2['last_used_at']), 'dashboard code: the app sees it was used');
$reusedOther = $dash($other, 'dash_link', 'POST', ['code' => $dc2]);
check($reusedOther['status'] === 422 && $reusedOther['body']['reason'] === 'bad_code', 'dashboard code: once used it never links again, not even for another account');
check($dash($token, 'dash_link', 'POST', ['code' => $dc2])['body']['reason'] === 'bad_code', 'dashboard code: nor for the same account');
// Only the primary device makes one; a dashboard member never can.
$joiner = "dash-a-join-$suffix";
$joinKey = $register($joiner);
$joined = $as($joinKey, 'join_shop', 'POST', ['invite_code' => $as($aKey, 'generate_invite', 'POST', [])['body']['code']]);
check($joined['status'] === 200 && $shopOf($joiner) === $shopA, 'a second till joins shop A');
$notMain = $as($joinKey, 'dashboard_link_code', 'POST', []);
check($notMain['status'] === 403 && $unusedCodes($shopA) === 0, 'dashboard code: a joined till cannot make one');
check($as($joinKey, 'dashboard_link_code')['status'] === 403, 'dashboard code: nor ask about it');
check(call($baseUrl, 'dashboard_link_code', 'POST', [])['status'] === 401, 'dashboard code: no device key, no code');
$dash($token, 'dash_unlink', 'POST', ['link_id' => (int) $viaCode['body']['shop']['link_id']]);
$as($aKey, 'revoke_device', 'POST', ['client_id' => (int) $pdo->query('SELECT id FROM clients WHERE device_id = ' . $pdo->quote($joiner))->fetchColumn()]);
check($dash($token, 'dash_me')['body']['shops'] === [], 'no shops left again');

// ---- a till phone added on the main device emails the owner (security check 2026-12-30) --------------------------------
/** The mails the fake SMTP server got after the first [$from] lines: to, subject and body, decoded. */
$mailsSince = static function (int $from) use ($capture): array {
    $out = [];
    foreach (array_slice(is_file($capture) ? file($capture, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [], $from) as $line) {
        $event = json_decode($line, true);
        if (!is_array($event) || ($event['type'] ?? '') !== 'mail') {
            continue;
        }
        [$head, $body] = explode("\r\n\r\n", $event['data'], 2) + [1 => ''];
        $subject = preg_match('/^Subject: (.*)$/m', $head, $m) ? trim($m[1]) : ''; // plain ASCII subjects are sent as they are
        $out[] = ['to' => $event['to'][0] ?? '', 'subject' => $subject, 'body' => (string) base64_decode(str_replace("\r\n", '', $body))];
    }
    return $out;
};
$captured = static fn (): int => is_file($capture) ? count(file($capture, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : 0;
$adminId = '20000000-0000-4000-8000-' . bin2hex(random_bytes(6));
$put($shopA, $aMain, 'users', ['id' => $adminId, 'name' => 'Amina', 'username' => 'amina', 'status' => 'active',
    'roleId' => Platform\Services\PaymentInbox::ADMIN_ROLE_ID, 'passwordHash' => password_hash('Till-Admin-1', PASSWORD_BCRYPT),
    'updatedAt' => '2026-12-31T08:00:00.000000Z']);
// Who hears about it: the owner dashboard account linked to the shop and the shop's sign-in email - not an account whose
// link was removed in the app.
$pdo->exec("DELETE FROM dashboard_links WHERE shop_id = $shopA");
$ownerLink = $dash($token, 'dash_link', 'POST', ['code' => $as($aKey, 'generate_invite', 'POST', [])['body']['code']]);
$otherTillLink = $dash($other, 'dash_link', 'POST', ['code' => $as($aKey, 'generate_invite', 'POST', [])['body']['code']]);
check($ownerLink['status'] === 201 && $otherTillLink['status'] === 201, 'till phone email: two dashboard accounts linked to shop A');
$otherMember = (int) $pdo->query('SELECT client_id FROM dashboard_links WHERE id = ' . (int) $otherTillLink['body']['shop']['link_id'])->fetchColumn();
check($as($aKey, 'revoke_device', 'POST', ['client_id' => $otherMember])['status'] === 200, "till phone email: the other account's link is removed in the app");
$pdo->prepare('REPLACE INTO shop_signins (shop_id, email, secret_sealed, created_at, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())')
    ->execute([$shopA, "signin-$suffix@dash.test", 'not-used-here']);
$mark = $captured();
$phone = $as($aKey, 'payment_inbox_add_source', 'POST', ['label' => "Shop\nphone", 'user_id' => $adminId, 'password' => 'Till-Admin-1']);
check($phone['status'] === 201 && ($phone['body']['owner_emailed'] ?? null) === 2, 'till phone email: added on the main device, 2 emails sent: ' . $phone['raw']);
$sent = $mailsSince($mark);
$to = array_column($sent, 'to');
sort($to);
check($to === ["owner-$suffix@dash.test", "signin-$suffix@dash.test"], 'till phone email: to the linked account and the sign-in email, not the removed one (' . implode(', ', $to) . ')');
$mail = $sent[0] ?? ['subject' => '', 'body' => ''];
check($mail['subject'] === 'A till phone was added to Mama Mboga Kisii', 'till phone email: the subject names the shop as its tills do (' . $mail['subject'] . ')');
check(str_contains($mail['body'], 'Phone: Shop phone') && str_contains($mail['body'], "Set up by: amina on dash-a-$suffix")
    && str_contains($mail['body'], '(Kenya time)') && str_contains($mail['body'], 'Settings > M-Pesa Till Phone and remove "Shop phone"'),
    'till phone email: says which phone, who, on which device, when, and how to remove it: ' . $mail['body']);
check(!str_contains(json_encode($sent), (string) ($phone['body']['key'] ?? 'no key')), "till phone email: never contains the phone's key");
// the same address twice (any capitals) gets one email
$pdo->prepare('UPDATE shop_signins SET email = ? WHERE shop_id = ?')->execute([strtoupper("owner-$suffix@dash.test"), $shopA]);
$mark = $captured();
$phone2 = $as($aKey, 'payment_inbox_add_source', 'POST', ['label' => 'Second phone', 'user_id' => $adminId, 'password' => 'Till-Admin-1']);
check($phone2['status'] === 201 && ($phone2['body']['owner_emailed'] ?? null) === 1 && array_column($mailsSince($mark), 'to') === ["owner-$suffix@dash.test"],
    'till phone email: one address on record twice gets one email: ' . $phone2['raw']);
// removing one sends nothing; a joined till can neither add nor remove
$joinedTill = "dash-a-till-$suffix";
$joinedTillKey = $register($joinedTill);
check($as($joinedTillKey, 'join_shop', 'POST', ['invite_code' => $as($aKey, 'generate_invite', 'POST', [])['body']['code']])['status'] === 200, 'till phone email: a till joins shop A');
$mark = $captured();
$refused = $as($joinedTillKey, 'payment_inbox_add_source', 'POST', ['label' => 'Cashier phone', 'user_id' => $adminId, 'password' => 'Till-Admin-1']);
check($refused['status'] === 403 && $refused['body']['reason'] === 'not_main_device', 'till phone email: a joined till is refused: ' . $refused['raw']);
check($as($joinedTillKey, 'payment_inbox_remove_source', 'POST', ['phone_id' => $phone['body']['phone']['id'], 'user_id' => $adminId, 'password' => 'Till-Admin-1'])['status'] === 403,
    'till phone email: a joined till cannot remove one either');
check($as($aKey, 'payment_inbox_remove_source', 'POST', ['phone_id' => $phone['body']['phone']['id'], 'user_id' => $adminId, 'password' => 'Till-Admin-1'])['status'] === 200,
    'till phone email: the main device removes one');
check($mailsSince($mark) === [], 'till phone email: nothing is sent for a refused phone or a removed one');
// added from the NexaPOS shop admin page (the licence server, with the admin secret): the owner hears about that too
$mark = $captured();
$viaAdmin = call($baseUrl, 'store_inbox_add_phone', 'POST', ['shop_id' => $shopA, 'label' => 'Admin page phone'],
    ['X-Admin-Secret: ' . (getenv('PLATFORM_ADMIN_SECRET') ?: 'integration-admin')]);
$adminMails = $mailsSince($mark);
check($viaAdmin['status'] === 201 && ($viaAdmin['body']['owner_emailed'] ?? null) === 1 && count($adminMails) === 1
    && str_contains($adminMails[0]['body'], "Set up by: NexaPOS shop admin\n"), 'till phone email: a phone added from the shop admin page is emailed too: ' . $viaAdmin['raw']);
// no address on record: the phone is still added
$pdo->exec("DELETE FROM shop_signins WHERE shop_id = $shopA");
$pdo->exec("DELETE FROM dashboard_links WHERE shop_id = $shopA");
$phone3 = $as($aKey, 'payment_inbox_add_source', 'POST', ['label' => 'Third phone', 'user_id' => $adminId, 'password' => 'Till-Admin-1']);
check($phone3['status'] === 201 && ($phone3['body']['owner_emailed'] ?? null) === 0, 'till phone email: with no address on record the phone is still added: ' . $phone3['raw']);
$pdo->exec("DELETE FROM payment_inbox_sources WHERE shop_id = $shopA");

// ---- sessions, a forgotten password, the limits -------------------------------------------------------------------------
check($dash($token2, 'dash_sign_out', 'POST', [])['status'] === 200 && $dash($token2, 'dash_me')['status'] === 401, 'signing out ends that session');
check($dash($token, 'dash_me')['status'] === 200, 'the other session goes on');
$reset = call($baseUrl, 'dash_reset', 'POST', ['email' => $email]);
check($reset['status'] === 200, 'a reset code is sent');
check(call($baseUrl, 'dash_reset', 'POST', ['email' => "nobody-$suffix@dash.test"])['body']['message'] === $reset['body']['message'], 'an unknown email gets the same answer');
$resetCode = codeFor($capture, $email);
check(preg_match('/^\d{6}$/', $resetCode) === 1, 'the reset code was emailed');
check(call($baseUrl, 'dash_reset_finish', 'POST', ['email' => $email, 'code' => $resetCode, 'password' => 'x'])['body']['reason'] === 'bad_password', 'a short new password is refused');
$newPassword = 'a brand new password';
$done = call($baseUrl, 'dash_reset_finish', 'POST', ['email' => $email, 'code' => $resetCode, 'password' => $newPassword]);
check($done['status'] === 200 && isset($done['body']['token']), 'the new password is set and signs in');
check($dash($token, 'dash_me')['status'] === 401, 'a new password signs every other browser out');
check(call($baseUrl, 'dash_sign_in', 'POST', ['email' => $email, 'password' => $password])['status'] === 401, 'the old password no longer works');
check(call($baseUrl, 'dash_sign_in', 'POST', ['email' => $email, 'password' => $newPassword])['status'] === 200, 'the new one does');

// Too many wrong passwords lock the account for a while, even with the right one.
$victim = "locked-$suffix@dash.test";
$pdo->prepare('INSERT INTO dashboard_accounts (email, name, password_hash, created_at, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())')
    ->execute([$victim, 'Locked', password_hash('the real password', PASSWORD_DEFAULT)]);
$pdo->exec("DELETE FROM dashboard_attempts WHERE kind = 'signin'");
for ($i = 0; $i < 8; $i++) {
    call($baseUrl, 'dash_sign_in', 'POST', ['email' => $victim, 'password' => "guess $i"]);
}
$locked = call($baseUrl, 'dash_sign_in', 'POST', ['email' => $victim, 'password' => 'the real password']);
check($locked['status'] === 429 && $locked['body']['reason'] === 'rate_limited', 'after 8 wrong passwords the account is locked for a while (the same words as any limit)');
$unknownMany = call($baseUrl, 'dash_sign_in', 'POST', ['email' => "nobody-else-$suffix@dash.test", 'password' => 'x']);
check($unknownMany['body']['reason'] !== 'locked', 'a lock never answers with words of its own');
// The owner's usual address (where the account signed in before) still gets in: a stranger who knows the email
// cannot keep the owner out by guessing wrong (security review 2026-12-25).
$pdo->prepare("INSERT INTO dashboard_attempts (kind, ip_address, email, attempted_at) VALUES ('signin_ok', '127.0.0.1', ?, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 3 DAY))")->execute([$victim]);
for ($i = 0; $i < 4; $i++) {
    call($baseUrl, 'dash_sign_in', 'POST', ['email' => $victim, 'password' => "more guesses $i"]);
}
$owner = call($baseUrl, 'dash_sign_in', 'POST', ['email' => $victim, 'password' => 'the real password']);
check($owner['status'] === 200 && isset($owner['body']['token']), 'from an address it signed in from before, the right password works even while the account is locked');
$wrongKnown = call($baseUrl, 'dash_sign_in', 'POST', ['email' => $victim, 'password' => 'still wrong']);
check($wrongKnown['status'] === 401, 'a wrong password from a known address is still refused');
$pdo->exec("UPDATE dashboard_attempts SET attempted_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 31 DAY) WHERE kind = 'signin_ok' AND email = " . $pdo->quote($victim));
$pdo->prepare('UPDATE dashboard_accounts SET locked_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE) WHERE email = ?')->execute([$victim]);
check(call($baseUrl, 'dash_sign_in', 'POST', ['email' => $victim, 'password' => 'the real password'])['status'] === 429, 'an address last used more than 30 days ago is not known any more: the lock holds');
check(call($baseUrl, 'dash_link', 'GET')['status'] === 401, 'unknown session on another action: 401');
check(call($baseUrl, 'dash_nonsense', 'GET', null, ['Authorization: Bearer ' . $done['body']['token']])['status'] === 404, 'an unknown dashboard action: 404');
check(call($baseUrl, 'dash_sign_in', 'GET')['status'] === 405, 'the wrong method: 405');

// The clean-up keeps a known address for 30 days but the failed tries only for 7.
$pdo->prepare("INSERT INTO dashboard_attempts (kind, ip_address, email, attempted_at) VALUES
    ('signin_ok', '10.9.9.1', ?, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 DAY)),
    ('signin', '10.9.9.2', ?, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 DAY)),
    ('signin_ok', '10.9.9.3', ?, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 40 DAY))")->execute(["keep-$suffix@dash.test", "keep-$suffix@dash.test", "keep-$suffix@dash.test"]);
$maint = call($baseUrl, 'run_maintenance', 'POST', [], ['X-Admin-Secret: ' . (getenv('PLATFORM_ADMIN_SECRET') ?: 'integration-admin')]);
$left = $pdo->query("SELECT ip_address FROM dashboard_attempts WHERE email = " . $pdo->quote("keep-$suffix@dash.test") . " ORDER BY ip_address")->fetchAll(PDO::FETCH_COLUMN);
check($maint['status'] === 200 && $left === ['10.9.9.1'], 'clean-up: a 10-day-old known address stays, a 10-day-old wrong try and a 40-day-old address go (left: ' . implode(',', $left) . ')');

echo $failures === 0 ? "OK\n" : "FAILED: $failures\n";
exit($failures === 0 ? 0 : 1);
