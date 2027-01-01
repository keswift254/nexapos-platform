<?php

declare(strict_types=1);

// Sign in on a new device with the shop's email, end to end over HTTP (ShopSignin and the shop_signin* actions), as it
// is since 2027-01-02 (app 2.1.30): ON BY DEFAULT with the email a shop's license was bought with, or an email an
// administrator confirms from the main device with a code; a new device signs in with a code emailed to it (and the
// administrator's authenticator code when the shop has one); the one-time grant to become the primary device and the
// former primary device leaving the shop; the limits; turning it off; the free trial; 2.1.28/2.1.29's requests.
// Needs the platform server pointed at the fake license server (FAKE_LICENSE_STATE) and at the fake SMTP server
// (TEST_SMTP_CAPTURE), like license_check.php and support_chat.php.
//
//   php tests/integration/fake_smtp_server.php plain 2525 /tmp/smtp.jsonl both mailer secret &
//   TEST_PLATFORM_URL=http://127.0.0.1:8081/index.php FAKE_LICENSE_STATE=/tmp/licenses.json \
//     TEST_SMTP_CAPTURE=/tmp/smtp.jsonl php tests/integration/shop_signin.php

$baseUrl = getenv('TEST_PLATFORM_URL') ?: 'http://127.0.0.1:8961/index.php';
$stateFile = (string) getenv('FAKE_LICENSE_STATE');
$capture = (string) getenv('TEST_SMTP_CAPTURE');

$failures = 0;
function check(bool $ok, string $what): void
{
    global $failures;
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $what . "\n";
    if (!$ok) {
        $failures++;
    }
}

function call(string $baseUrl, string $action, string $method = 'GET', ?array $body = null, array $headers = []): array
{
    $ch = curl_init($baseUrl . '?action=' . rawurlencode($action));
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

/** Every mail the fake SMTP server has received so far: [to, subject, text]. */
function mails(string $capture): array
{
    $out = [];
    foreach (is_file($capture) ? file($capture, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
        $event = json_decode($line, true);
        if (!is_array($event) || ($event['type'] ?? '') !== 'mail') {
            continue;
        }
        [$head, $body] = explode("\r\n\r\n", $event['data'], 2);
        $subject = '';
        foreach (explode("\r\n", (string) preg_replace('/\r\n[ \t]+/', ' ', $head)) as $headerLine) {
            if (stripos($headerLine, 'Subject: ') === 0) {
                $subject = mb_decode_mimeheader(substr($headerLine, 9));
            }
        }
        $out[] = ['to' => strtolower((string) ($event['to'][0] ?? '')), 'subject' => $subject,
            'text' => (string) base64_decode(str_replace("\r\n", '', $body))];
    }
    return $out;
}

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Platform\\')) {
        require __DIR__ . '/../../app/' . str_replace('\\', '/', substr($class, 9)) . '.php';
    }
});
use Platform\Services\ShopSignin;

$pdo = Platform\Core\Database::connection();
check($stateFile !== '', 'FAKE_LICENSE_STATE names the fake license server\'s state file');
check($capture !== '', 'TEST_SMTP_CAPTURE names the fake SMTP server\'s capture file');
$licenses = static function (array $devices, array $paidEmails = [], bool $fail = false) use ($stateFile): void {
    file_put_contents($stateFile, json_encode(['devices' => $devices, 'paid_emails' => (object) $paidEmails, 'fail' => $fail, 'calls' => 0, 'paid_calls' => 0]));
};
$paidCalls = static fn (): int => (int) (json_decode((string) file_get_contents($stateFile), true)['paid_calls'] ?? 0);
$active = ['state' => 'active', 'valid_until' => null, 'never_expires' => true, 'licenses' => 1];
$trial = ['state' => 'trial', 'valid_until' => gmdate('Y-m-d H:i:s', time() + 3 * 3600), 'never_expires' => false, 'licenses' => 1];

// Mail to one address since [$from] (an index into mails()).
$mailsTo = static fn (string $to, int $from = 0): array =>
    array_values(array_filter(array_slice(mails($capture), $from), static fn (array $m): bool => $m['to'] === strtolower($to)));
$mark = static fn (): int => count(mails($capture));
$lastCode = static function (string $to, int $from = 0) use ($mailsTo): string {
    $all = $mailsTo($to, $from);
    $last = end($all);
    return $last && preg_match('/Code: (\d{6})/', $last['text'], $m) === 1 ? $m[1] : '';
};

// A rerun starts clean.
$pdo->exec('DELETE FROM shop_signin_attempts');
$pdo->exec('DELETE FROM shop_signin_grants');
$pdo->exec('DELETE FROM shop_signin_codes');
$pdo->exec('DELETE FROM payment_inbox_auth_failures');
$pdo->exec("DELETE FROM shop_signins WHERE email LIKE '%@signin.test'");

$suffix = bin2hex(random_bytes(3));
$register = static function (string $deviceId, string $channel = 'native') use ($baseUrl): string {
    $r = call($baseUrl, 'register_device', 'POST', ['device_id' => $deviceId, 'device_label' => "Till $deviceId",
        'registration_secret' => 'secret-' . $deviceId, 'channel' => $channel]);
    if ($r['status'] !== 201) {
        throw new RuntimeException("Could not register $deviceId: " . $r['raw']);
    }
    return $r['body']['api_key'];
};
$as = static fn (string $key, string $action, string $method = 'GET', ?array $body = null): array =>
    call($baseUrl, $action, $method, $body, ['Authorization: Bearer ' . $key]);
$row = static function (string $deviceId) use ($pdo): array {
    $stmt = $pdo->prepare('SELECT id, shop_id, is_owner, status FROM clients WHERE device_id = ?');
    $stmt->execute([$deviceId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
};
$secret = 'JBSWY3DPEHPK3PXP';
$codeAt = static fn (int $offset, string $key = 'JBSWY3DPEHPK3PXP'): string =>
    ShopSignin::code((string) ShopSignin::base32($key), intdiv(time(), 30) + $offset);
$otherCode = static fn (string $code): string => $code === '000000' ? '111111' : '000000';
// Lets the same 90-second window be used again (an authenticator code works once - see ShopSignin::spend).
$rewind = static fn (int $shopId) => $pdo->prepare('UPDATE shop_signins SET last_step = 0 WHERE shop_id = ?')->execute([$shopId]);
// Authenticator codes come from the clock: start a block of checks early in a 30-second step.
$fresh = static function (): void {
    if (time() % 30 > 18) {
        sleep(31 - time() % 30);
    }
};

// The shop's people, as its devices sync them: an administrator (and a second one) and a cashier.
const SIGNIN_ADMIN_ROLE = '00000000-0000-4000-8000-000000000001';
const SIGNIN_CASHIER_ROLE = '00000000-0000-4000-8000-000000000003';
$admin = ['id' => '20000000-0000-4000-8000-0000000000b1', 'password' => 'Owner-Pass1'];
$cashier = ['id' => '20000000-0000-4000-8000-0000000000b2', 'password' => 'Cashier-Pass2'];
$people = static function (string $key, string $deviceId) use ($as, $admin, $cashier): bool {
    $changes = [];
    foreach ([['admin', $admin, SIGNIN_ADMIN_ROLE], ['cashier', $cashier, SIGNIN_CASHIER_ROLE]] as $i => [$name, $person, $role]) {
        $at = '2027-01-02T08:00:00.000000Z';
        $changes[] = ['table_name' => 'users', 'row_id' => $person['id'], 'local_rev' => $i + 1, 'updated_at' => $at, 'payload' => [
            'id' => $person['id'], 'localRev' => $i + 1, 'updatedAt' => $at, 'createdAt' => $at, 'deletedAt' => null,
            'createdByDeviceId' => $deviceId, 'syncState' => 'local_only', 'roleId' => $role, 'name' => ucfirst($name),
            'username' => $name, 'passwordHash' => password_hash($person['password'], PASSWORD_BCRYPT, ['cost' => 4]), 'status' => 'active',
        ]];
    }
    return $as($key, 'push_changes', 'POST', ['changes' => $changes])['status'] === 200;
};
$asAdmin = static fn (array $body) => $body + ['user_id' => $admin['id'], 'password' => $admin['password']];
$status = static function (int $shopId) use ($pdo): array {
    $stmt = $pdo->prepare('SELECT * FROM shop_signins WHERE shop_id = ?');
    $stmt->execute([$shopId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
};

// ---- TOTP itself: the RFC 6238 test vector (SHA-1, 8 digits there; the last 6 here) -----------------------------
check(ShopSignin::code('12345678901234567890', intdiv(59, 30)) === '287082', 'TOTP matches RFC 6238 at T=59 (94287082 -> 287082)');
check(ShopSignin::matchingStep($secret, ShopSignin::code((string) ShopSignin::base32($secret), 1000), 0, 30000) === 1000, 'a code is matched to its step');
check(ShopSignin::matchingStep($secret, ShopSignin::code((string) ShopSignin::base32($secret), 1000), 1000, 30000) === null, 'a step already used is refused');
check(ShopSignin::matchingStep($secret, ShopSignin::code((string) ShopSignin::base32($secret), 1003), 0, 30000) === null, 'a code from two steps away is refused');
check(ShopSignin::masked('joseph@example.com') === 'jo***@example.com' && ShopSignin::masked('a@b.co') === 'a***@b.co', 'an email is masked when told to someone else');

// ---- a shop that paid: on by default with the email its license was bought with ----------------------------------------
$main = "signin-main-$suffix";
$paidEmail = "paid-owner-$suffix@signin.test";
$licenses([$main => $active], [$main => ['email' => ' Paid-Owner-' . $suffix . '@Signin.test ', 'proven' => true]]);
$mainKey = $register($main);
$shop = (int) $row($main)['shop_id'];
check($people($mainKey, $main), 'the shop has an administrator and a cashier');
$till = "signin-till-$suffix";
$tillKey = $register($till);
$invite = $as($mainKey, 'generate_invite', 'POST', []);
$join = $as($tillKey, 'join_shop', 'POST', ['invite_code' => $invite['body']['code'] ?? '']);
check($join['status'] === 200 && (int) $row($till)['shop_id'] === $shop, 'a till joined the shop with an invite code');

$before = $mark();
$r = $as($mainKey, 'shop_signin');
check($r['status'] === 200 && $r['body']['enabled'] === true && $r['body']['email'] === $paidEmail, 'the main device finds it ON, with the email the license was bought with (lower-cased, trimmed)');
check($r['body']['email_confirmed'] === true && $r['body']['authenticator'] === false && $r['body']['needs_email'] === false, '...confirmed (a code proved it on the license server), no authenticator, nothing to ask');
check(($status($shop)['email_proof'] ?? '') === 'paid', '...stored as proven by the paid license');
$notice = $mailsTo($paidEmail, $before);
check(count($notice) === 1 && str_contains($notice[0]['subject'], 'Sign in on new devices is on') && str_contains($notice[0]['text'], 'take over as the shop\'s main device'),
    'the owner is emailed once that it is on, and what a code there can do');
$r = $as($mainKey, 'shop_signin');
check($r['body']['enabled'] === true && $paidCalls() === 1 && count($mailsTo($paidEmail, $before)) === 1, 'asked again: the license server is not asked again, no second email');
$r = $as($tillKey, 'shop_signin');
check($r['status'] === 403, 'a joined till cannot see it');
$r = call($baseUrl, 'shop_signin');
check($r['status'] === 401, 'no device key: 401');

// ---- a shop whose paid email was never proved: only suggested --------------------------------------------------------------
$main2 = "signin-main2-$suffix";
$licenses([$main2 => $active], [$main2 => ['email' => "unproven-$suffix@signin.test", 'proven' => false]]);
$main2Key = $register($main2);
$shop2 = (int) $row($main2)['shop_id'];
check($people($main2Key, $main2), 'the second shop has its people');
$r = $as($main2Key, 'shop_signin');
check($r['status'] === 200 && $r['body']['enabled'] === false && $r['body']['needs_email'] === true && $r['body']['suggested_email'] === "unproven-$suffix@signin.test",
    'an email never proved by a code is only suggested: the dashboard asks for an email');
$as($main2Key, 'shop_signin');
check($paidCalls() === 1, 'the license server is asked at most every few hours');

// ---- a shop with no license, and a license server that cannot answer -------------------------------------------------------
$main3 = "signin-main3-$suffix";
$licenses([], [], true);
$main3Key = $register($main3);
$shop3 = (int) $row($main3)['shop_id'];
check($people($main3Key, $main3), 'the third shop has its people');
$r = $as($main3Key, 'shop_signin');
check($r['status'] === 200 && $r['body']['needs_email'] === true && $r['body']['suggested_email'] === null, 'the license server down: it asks for an email, suggests none');
$checked = $pdo->query("SELECT TIMESTAMPDIFF(MINUTE, checked_at, UTC_TIMESTAMP()) FROM shop_signin_checks WHERE shop_id = $shop3")->fetchColumn();
check((int) $checked >= 299 && (int) $checked <= 301, 'and asks it again in an hour, not on every screen');
$licenses([$main => $active]);

// ---- confirming an email from the main device ---------------------------------------------------------------------------
$email3 = "owner3-$suffix@signin.test";
$r = $as($tillKey, 'shop_signin_email_start', 'POST', $asAdmin(['email' => $email3]));
check($r['status'] === 403 && str_contains((string) $r['body']['message'], 'main device'), 'a till cannot set the email');
$r = $as($main3Key, 'shop_signin_email_start', 'POST', ['email' => $email3]);
check($r['status'] === 403 && ($r['body']['reason'] ?? '') === 'not_admin', 'no administrator named: refused');
$r = $as($main3Key, 'shop_signin_email_start', 'POST', ['email' => $email3, 'user_id' => $cashier['id'], 'password' => $cashier['password']]);
check($r['status'] === 403 && ($r['body']['reason'] ?? '') === 'not_admin', 'a cashier (with the right password) cannot set it');
$r = $as($main3Key, 'shop_signin_email_start', 'POST', ['email' => $email3, 'user_id' => $admin['id'], 'password' => 'wrong']);
check($r['status'] === 403 && ($r['body']['reason'] ?? '') === 'wrong_password', 'an administrator\'s wrong password is refused');
$pdo->exec('DELETE FROM payment_inbox_auth_failures');
$r = $as($main3Key, 'shop_signin_email_start', 'POST', $asAdmin(['email' => 'not-an-email']));
check($r['status'] === 422 && str_contains((string) $r['body']['message'], 'valid email'), 'a bad email is refused');
check(count($mailsTo($email3)) === 0, 'no code is sent for any of those');
$before = $mark();
$r = $as($main3Key, 'shop_signin_email_start', 'POST', $asAdmin(['email' => ' ' . strtoupper($email3) . ' ']));
$confirmMail = $mailsTo($email3, $before);
$code3 = $lastCode($email3, $before);
check($r['status'] === 200 && $r['body']['email'] === $email3 && count($confirmMail) === 1 && $code3 !== '', 'an administrator\'s password sends a code to the email');
check(str_contains($confirmMail[0]['subject'], $code3) && str_contains($confirmMail[0]['text'], 'Admin is setting this email up'), 'the email names the code (subject too) and who asked');
$stored = $pdo->query("SELECT code_hash FROM shop_signin_codes WHERE shop_id = $shop3 AND purpose = 'confirm' ORDER BY id DESC LIMIT 1")->fetchColumn();
check(strlen((string) $stored) === 64 && !str_contains((string) $stored, $code3), 'only the code\'s hash is kept');
$r = $as($main3Key, 'shop_signin_email_confirm', 'POST', ['email' => $email3, 'code' => $otherCode($code3)]);
check($r['status'] === 422 && str_contains((string) $r['body']['message'], 'not right'), 'a wrong code is refused');
$r = $as($main3Key, 'shop_signin_email_confirm', 'POST', ['email' => "other-$suffix@signin.test", 'code' => $code3]);
check($r['status'] === 422, 'the code confirms only the email it was sent to');
$r = $as($tillKey, 'shop_signin_email_confirm', 'POST', ['email' => $email3, 'code' => $code3]);
check($r['status'] === 403, 'a till cannot use it');
$r = $as($main3Key, 'shop_signin');
check($r['body']['enabled'] === false, 'nothing is on before the code');
$r = $as($main3Key, 'shop_signin_email_confirm', 'POST', ['email' => $email3, 'code' => $code3]);
check($r['status'] === 200 && $r['body']['enabled'] === true && $r['body']['email'] === $email3 && $r['body']['email_confirmed'] === true && $r['body']['authenticator'] === false,
    'the right code: the email is set, confirmed, and sign-in is on');
check(($status($shop3)['email_proof'] ?? '') === 'code', '...stored as proven by a code');
$r = $as($main3Key, 'shop_signin_email_confirm', 'POST', ['email' => $email3, 'code' => $code3]);
check($r['status'] === 422 && str_contains((string) $r['body']['message'], 'run out'), 'a code confirms once');
// Five wrong tries use a code up.
$before = $mark();
$as($main3Key, 'shop_signin_email_start', 'POST', $asAdmin(['email' => $email3]));
$code = $lastCode($email3, $before);
for ($i = 0; $i < 5; $i++) {
    $as($main3Key, 'shop_signin_email_confirm', 'POST', ['email' => $email3, 'code' => $otherCode($code)]);
}
$r = $as($main3Key, 'shop_signin_email_confirm', 'POST', ['email' => $email3, 'code' => $code]);
check($r['status'] === 422 && str_contains((string) $r['body']['message'], 'run out'), 'five wrong tries use a code up (even the right one is refused after)');

$fresh();
// ---- confirming with the administrator's authenticator: signing in needs its code too ----------------------------------------
$before = $mark();
$as($main3Key, 'shop_signin_email_start', 'POST', $asAdmin(['email' => $email3]));
$code = $lastCode($email3, $before);
$r = $as($main3Key, 'shop_signin_email_confirm', 'POST', ['email' => $email3, 'code' => $code, 'secret' => $secret, 'secret_code' => $otherCode($codeAt(0))]);
check($r['status'] === 422 && str_contains((string) $r['body']['message'], 'did not match'), 'an authenticator key whose code does not match is refused (and the emailed code is not used up)');
$r = $as($main3Key, 'shop_signin_email_confirm', 'POST', ['email' => $email3, 'code' => $code, 'secret' => 'jbsw y3dp ehpk 3pxp', 'secret_code' => $codeAt(0)]);
check($r['status'] === 200 && $r['body']['authenticator'] === true, 'confirmed with the administrator\'s authenticator (key with spaces and small letters taken)');
$sealed = (string) ($status($shop3)['secret_sealed'] ?? '');
check(str_starts_with($sealed, 'v1:') && !str_contains($sealed, $secret), 'the key is kept encrypted, never in the clear');

// ---- changing the email: the former one is told ----------------------------------------------------------------------------
$newPaid = "changed-$suffix@signin.test";
$before = $mark();
$as($mainKey, 'shop_signin_email_start', 'POST', $asAdmin(['email' => $newPaid]));
$r = $as($mainKey, 'shop_signin_email_confirm', 'POST', ['email' => $newPaid, 'code' => $lastCode($newPaid, $before)]);
check($r['status'] === 200 && $r['body']['email'] === $newPaid && $r['body']['email_confirmed'] === true, 'the email is changed with a code sent to the new one');
$told = $mailsTo($paidEmail, $before);
check(count($told) === 1 && str_contains($told[0]['subject'], 'Sign-in email changed') && str_contains($told[0]['text'], 'ch***@signin.test') && !str_contains($told[0]['text'], $newPaid),
    'the former email is told, with the new one masked');
$paidEmail = $newPaid;

// ---- signing in on a new device (no authenticator) ---------------------------------------------------------------------------
$newbie = "signin-new-$suffix";
$newKey = $register($newbie);
$r = $as($newKey, 'shop_signin_join', 'POST', ['email' => $paidEmail, 'code' => '123456']);
check($r['status'] === 422 && ($r['body']['reason'] ?? '') === 'update_required' && str_contains((string) $r['body']['message'], 'Update NexaPOS'),
    '2.1.28/2.1.29 (authenticator code alone) are told to update');
$before = $mark();
$unknown = $as($newKey, 'shop_signin_code', 'POST', ['email' => "nobody-$suffix@signin.test"]);
$known = $as($newKey, 'shop_signin_code', 'POST', ['email' => strtoupper($paidEmail)]);
check($unknown['status'] === 200 && $known['status'] === 200 && $unknown['body']['message'] === $known['body']['message'], 'asking for a code: the same answer for an email no shop uses');
check(count($mailsTo("nobody-$suffix@signin.test", $before)) === 0, '...and nothing is sent to it');
$signinMail = $mailsTo($paidEmail, $before);
$code = $lastCode($paidEmail, $before);
check(count($signinMail) === 1 && $code !== '' && str_contains($signinMail[0]['subject'], $code), 'the shop\'s email gets a sign-in code (in the subject too)');
check(str_contains($signinMail[0]['text'], "Till $newbie") && str_contains($signinMail[0]['text'], 'take over as the shop\'s main device'), '...naming the device and what the code can do');
$r = $as($newKey, 'shop_signin_join', 'POST', ['email' => $paidEmail, 'email_code' => $otherCode($code)]);
$wrong = $r;
$r = $as($newKey, 'shop_signin_join', 'POST', ['email' => "nobody-$suffix@signin.test", 'email_code' => $code]);
check($wrong['status'] === 422 && $r['status'] === 422 && $wrong['body']['message'] === $r['body']['message'], 'a wrong code and an unknown email get the same answer');
check((int) $row($newbie)['shop_id'] !== $shop, 'a refused device is not moved');
$other = "signin-other-$suffix";
$otherKey = $register($other);
$r = $as($otherKey, 'shop_signin_join', 'POST', ['email' => $paidEmail, 'email_code' => $code]);
check($r['status'] === 422 && (int) $row($other)['shop_id'] !== $shop, 'the code works only on the device that asked for it');
$r = $as($newKey, 'shop_signin_join', 'POST', ['email' => $paidEmail, 'email_code' => $code]);
check($r['status'] === 200 && (int) $r['body']['shop_id'] === $shop, 'the right code moves the new device into the shop');
check(preg_match('/^[0-9a-f]{64}$/', (string) $r['body']['primary_token']) === 1 && (int) $r['body']['grant_hours'] === 24, 'with a one-time grant to become the main device (24 hours)');
check(($r['body']['primary']['label'] ?? '') === "Till $main" && array_key_exists('last_seen_at', $r['body']['primary']), 'and is told which device is the main one now');
$grantToken = (string) $r['body']['primary_token'];
$n = $row($newbie);
check((int) $n['is_owner'] === 0 && $n['status'] !== 'disabled', 'the new device joined as a till, not the owner');
$hashOnly = $pdo->prepare('SELECT COUNT(*) FROM shop_signin_grants WHERE token_hash = ?');
$hashOnly->execute([hash('sha256', $grantToken)]);
check((int) $hashOnly->fetchColumn() === 1, 'only the grant\'s hash is kept');
$r = $as($tillKey, 'shop_signin_code', 'POST', ['email' => $paidEmail]);
check($r['status'] === 409, 'a device whose shop has other devices cannot ask for a code');
$r = $as($tillKey, 'shop_signin_join', 'POST', ['email' => $paidEmail, 'email_code' => $code]);
check($r['status'] === 409, '...nor sign in elsewhere');
$r = $as($newKey, 'shop_signin_take_primary', 'POST', ['token' => str_repeat('a', 64)]);
check($r['status'] === 422 && (int) $row($main)['is_owner'] === 1, 'a made-up grant changes nothing');
$r = $as($tillKey, 'shop_signin_take_primary', 'POST', ['token' => $grantToken]);
check($r['status'] === 422 && (int) $row($till)['is_owner'] === 0, 'another device cannot use the new device\'s grant');

// ---- a web (browser) device signs in, but is never offered the main role ---------------------------------------------
$web = "signin-web-$suffix";
$webKey = $register($web, 'browser');
$before = $mark();
$as($webKey, 'shop_signin_code', 'POST', ['email' => $paidEmail]);
$r = $as($webKey, 'shop_signin_join', 'POST', ['email' => $paidEmail, 'email_code' => $lastCode($paidEmail, $before)]);
check($r['status'] === 200 && $r['body']['primary_token'] === null && (int) $row($web)['shop_id'] === $shop, 'a web device signs in without a grant to be the main device');

// ---- taking over ------------------------------------------------------------------------------------------------------
$r = $as($newKey, 'shop_signin_take_primary', 'POST', ['token' => $grantToken]);
check($r['status'] === 200 && $r['body']['removed'] === ["Till $main"], 'the new device becomes the main device and is told which one left');
$m = $row($main);
check((int) $m['is_owner'] === 0 && $m['status'] === 'disabled', 'the former main device left the shop (disabled), as the owner chose');
check((int) $row($newbie)['is_owner'] === 1, 'the new device is the main device');
check($row($till)['status'] !== 'disabled' && $row($web)['status'] !== 'disabled', 'the other tills stay');
$r = $as($mainKey, 'client_status');
check($r['status'] === 403, 'the former main device is refused from now on (it goes back to the payments page)');
$r = $as($newKey, 'list_devices');
check($r['status'] === 200 && count($r['body']['devices']) === 3, 'the new main device manages the shop\'s devices');
$r = $as($newKey, 'shop_signin_take_primary', 'POST', ['token' => $grantToken]);
check($r['status'] === 422, 'a grant works once');
$r = $as($newKey, 'shop_signin');
check($r['status'] === 200 && $r['body']['enabled'] === true && $r['body']['email'] === $paidEmail, 'sign-in stays on for the shop after the change');

// ---- an old grant ------------------------------------------------------------------------------------------------------
$late = "signin-late-$suffix";
$lateKey = $register($late);
$before = $mark();
$as($lateKey, 'shop_signin_code', 'POST', ['email' => $paidEmail]);
$r = $as($lateKey, 'shop_signin_join', 'POST', ['email' => $paidEmail, 'email_code' => $lastCode($paidEmail, $before)]);
$pdo->prepare('UPDATE shop_signin_grants SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE token_hash = ?')
    ->execute([hash('sha256', (string) ($r['body']['primary_token'] ?? ''))]);
$r = $as($lateKey, 'shop_signin_take_primary', 'POST', ['token' => (string) ($r['body']['primary_token'] ?? '')]);
check($r['status'] === 422 && (int) $row($newbie)['is_owner'] === 1, 'a grant older than 24 hours changes nothing');

// ---- an old code ----------------------------------------------------------------------------------------------------------
// (Codes used up so far are forgotten, so the limits on codes asked for - all from this one address - are not reached.)
$pdo->exec('DELETE FROM shop_signin_codes WHERE used_at IS NOT NULL');
$slow = "signin-slow-$suffix";
$slowKey = $register($slow);
$before = $mark();
$as($slowKey, 'shop_signin_code', 'POST', ['email' => $paidEmail]);
$code = $lastCode($paidEmail, $before);
$pdo->prepare("UPDATE shop_signin_codes c JOIN clients k ON k.id = c.client_id SET c.expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE k.device_id = ?")->execute([$slow]);
$r = $as($slowKey, 'shop_signin_join', 'POST', ['email' => $paidEmail, 'email_code' => $code]);
check($r['status'] === 422 && (int) $row($slow)['shop_id'] !== $shop, 'a code older than 15 minutes opens nothing');
$before = $mark();
$as($slowKey, 'shop_signin_code', 'POST', ['email' => $paidEmail]);
$first = $lastCode($paidEmail, $before);
$before = $mark();
$as($slowKey, 'shop_signin_code', 'POST', ['email' => $paidEmail]);
$second = $lastCode($paidEmail, $before);
$r = $as($slowKey, 'shop_signin_join', 'POST', ['email' => $paidEmail, 'email_code' => $first]);
check($first !== $second && $r['status'] === 422, 'a new code replaces the device\'s earlier one');
$pdo->exec('DELETE FROM shop_signin_attempts');

$fresh();
// ---- a shop with an authenticator: the emailed code AND the authenticator code --------------------------------------------
$auth1 = "signin-auth1-$suffix";
$auth1Key = $register($auth1);
$before = $mark();
$as($auth1Key, 'shop_signin_code', 'POST', ['email' => $email3]);
$code = $lastCode($email3, $before);
$r = $as($auth1Key, 'shop_signin_join', 'POST', ['email' => $email3, 'email_code' => $code]);
check($r['status'] === 422 && ($r['body']['reason'] ?? '') === 'authenticator_required' && (int) $row($auth1)['shop_id'] !== $shop3,
    'the right emailed code alone: asked for the authenticator code too, not moved');
check((int) $pdo->query('SELECT COUNT(*) FROM shop_signin_attempts')->fetchColumn() === 0, '...and that is not counted as a wrong try');
$r = $as($auth1Key, 'shop_signin_join', 'POST', ['email' => $email3, 'email_code' => $code, 'code' => $otherCode($codeAt(0))]);
check($r['status'] === 422 && ($r['body']['reason'] ?? '') === 'authenticator_required' && str_contains((string) $r['body']['message'], 'wrong'), 'a wrong authenticator code is refused');
$r = $as($auth1Key, 'shop_signin_join', 'POST', ['email' => $email3, 'email_code' => $otherCode($code), 'code' => $codeAt(0)]);
check($r['status'] === 422 && !isset($r['body']['reason']) && (int) $row($auth1)['shop_id'] !== $shop3, 'a right authenticator code with a wrong emailed code opens nothing (and says nothing of the authenticator)');
$rewind($shop3);
$r = $as($auth1Key, 'shop_signin_join', 'POST', ['email' => $email3, 'email_code' => $code, 'code' => $codeAt(0)]);
check($r['status'] === 200 && (int) $row($auth1)['shop_id'] === $shop3, 'both right: the device signs in');
$auth2 = "signin-auth2-$suffix";
$auth2Key = $register($auth2);
$before = $mark();
$as($auth2Key, 'shop_signin_code', 'POST', ['email' => $email3]);
$r = $as($auth2Key, 'shop_signin_join', 'POST', ['email' => $email3, 'email_code' => $lastCode($email3, $before), 'code' => $codeAt(0)]);
check($r['status'] === 422 && (int) $row($auth2)['shop_id'] !== $shop3, 'the same authenticator code cannot sign in a second device');
$pdo->exec('DELETE FROM shop_signin_attempts');

// ---- adding and removing the authenticator ------------------------------------------------------------------------------------
$r = $as($main3Key, 'shop_signin_authenticator', 'POST', ['remove' => true]);
check($r['status'] === 403 && $status($shop3)['secret_sealed'] !== null, 'removing the authenticator needs an administrator\'s password');
$r = $as($main3Key, 'shop_signin_authenticator', 'POST', ['remove' => true, 'user_id' => $cashier['id'], 'password' => $cashier['password']]);
check($r['status'] === 403, '...not a cashier\'s');
$r = $as($main3Key, 'shop_signin_authenticator', 'POST', $asAdmin(['remove' => true]));
check($r['status'] === 200 && $r['body']['authenticator'] === false && $status($shop3)['secret_sealed'] === null, 'removed with an administrator\'s password');
$r = $as($auth2Key, 'shop_signin_join', 'POST', ['email' => $email3, 'email_code' => $lastCode($email3, $before)]);
check($r['status'] === 200 && (int) $row($auth2)['shop_id'] === $shop3, 'without it, the emailed code alone signs in');
$fresh();
$r = $as($main3Key, 'shop_signin_authenticator', 'POST', $asAdmin(['secret' => $secret, 'code' => $otherCode($codeAt(0))]));
check($r['status'] === 422, 'an authenticator whose code does not match is not added');
$r = $as($main3Key, 'shop_signin_authenticator', 'POST', $asAdmin(['secret' => $secret, 'code' => $codeAt(0)]));
check($r['status'] === 200 && $r['body']['authenticator'] === true, 'added again with an administrator\'s password');
$r = $as($main2Key, 'shop_signin_authenticator', 'POST', $asAdmin(['secret' => $secret, 'code' => $codeAt(0)]));
check($r['status'] === 422 && str_contains((string) $r['body']['message'], 'email first'), 'a shop with no email cannot add one');

// ---- limits -----------------------------------------------------------------------------------------------------------
$guess = "signin-guess-$suffix";
$guessKey = $register($guess);
$before = $mark();
$as($guessKey, 'shop_signin_code', 'POST', ['email' => $paidEmail]);
$code = $lastCode($paidEmail, $before);
$statuses = [];
for ($i = 0; $i < 6; $i++) {
    $statuses[] = $as($guessKey, 'shop_signin_join', 'POST', ['email' => $paidEmail, 'email_code' => sprintf('%06d', 100000 + $i) === $code ? '999999' : sprintf('%06d', 100000 + $i)])['status'];
}
check(array_slice($statuses, 0, 5) === [422, 422, 422, 422, 422] && $statuses[5] === 429, 'five wrong codes, then "too many tries" (per device)');
$r = $as($guessKey, 'shop_signin_join', 'POST', ['email' => $paidEmail, 'email_code' => $code]);
check($r['status'] === 429 && (int) $row($guess)['shop_id'] !== $shop, 'even the right code waits once the limit is reached');
$pdo->exec('DELETE FROM shop_signin_attempts');
$r = $as($guessKey, 'shop_signin_join', 'POST', ['email' => $paidEmail, 'email_code' => $code]);
check($r['status'] === 422, 'five wrong tries also used the code up');
$pdo->exec('DELETE FROM shop_signin_attempts');
$pdo->exec('DELETE FROM shop_signin_codes');
$asks = [];
for ($i = 0; $i < 6; $i++) {
    $asks[] = $as($guessKey, 'shop_signin_code', 'POST', ['email' => "nobody$i-$suffix@signin.test"])['status'];
    sleep(1);
}
check(array_slice($asks, 0, 5) === [200, 200, 200, 200, 200] && $asks[5] === 429, 'five codes an hour per device (an unused email counts the same)');
$pdo->exec('DELETE FROM shop_signin_codes');
$before = $mark();
$askers = [];
for ($i = 0; $i < 6; $i++) {
    $askers[$i] = $register("signin-asker$i-$suffix");
    $asks[$i] = $as($askers[$i], 'shop_signin_code', 'POST', ['email' => $paidEmail])['status'];
    sleep(1);
}
check(array_slice($asks, 0, 5) === [200, 200, 200, 200, 200] && $asks[5] === 429 && count($mailsTo($paidEmail, $before)) === 5, 'five codes an hour per email, whatever the device');
$pdo->exec('DELETE FROM shop_signin_codes');
$pdo->exec("DELETE FROM shop_signin_codes WHERE purpose = 'confirm'");
$confirms = [];
for ($i = 0; $i < 6; $i++) {
    $confirms[] = $as($main3Key, 'shop_signin_email_start', 'POST', $asAdmin(['email' => $email3]))['status'];
}
check(array_slice($confirms, 0, 5) === [200, 200, 200, 200, 200] && $confirms[5] === 429, 'five confirming codes an hour per shop');
$pdo->exec('DELETE FROM shop_signin_codes');

// ---- turning it off, and back on ------------------------------------------------------------------------------------------------
$r = $as($newKey, 'shop_signin', 'POST', ['enabled' => false]);
check($r['status'] === 200 && $r['body']['enabled'] === false && $r['body']['email'] === $paidEmail && $r['body']['needs_email'] === false,
    'the main device turns it off; the email is kept and nothing asks for one');
$offer = "signin-off-$suffix";
$offKey = $register($offer);
$before = $mark();
$as($offKey, 'shop_signin_code', 'POST', ['email' => $paidEmail]);
check(count($mailsTo($paidEmail, $before)) === 0, 'switched off, no code is sent');
$r = $as($newKey, 'shop_signin');
check($r['body']['enabled'] === false, 'and it is not switched on again by itself');
$r = $as($main2Key, 'shop_signin', 'POST', ['enabled' => true]);
check($r['status'] === 422, 'a shop with no email cannot just switch it on');
$r = $as($newKey, 'shop_signin', 'POST', ['enabled' => true]);
check($r['status'] === 200 && $r['body']['enabled'] === true, 'switched back on');
$before = $mark();
$as($offKey, 'shop_signin_code', 'POST', ['email' => $paidEmail]);
$r = $as($offKey, 'shop_signin_join', 'POST', ['email' => $paidEmail, 'email_code' => $lastCode($paidEmail, $before)]);
check($r['status'] === 200 && (int) $row($offer)['shop_id'] === $shop, 'and signing in works again');
check($as($offKey, 'shop_signin_code', 'POST', ['email' => $paidEmail])['status'] === 409, '(a device in a shop with others asks no more codes)');

$fresh();
// ---- 2.1.28/2.1.29's way to turn it on (email + authenticator) still works --------------------------------------------------
$r = $as($main2Key, 'shop_signin', 'POST', ['email' => "old-$suffix@signin.test", 'secret' => $secret, 'code' => $codeAt(0)]);
check($r['status'] === 200 && $r['body']['enabled'] === true && $r['body']['email'] === "old-$suffix@signin.test" && $r['body']['email_confirmed'] === false && $r['body']['authenticator'] === true,
    'the old way turns it on, the email not confirmed (the app offers to confirm it)');
$r = $as($main3Key, 'shop_signin', 'POST', ['email' => $email3, 'secret' => $secret, 'code' => $codeAt(0)]);
check($r['status'] === 200 && $r['body']['email_confirmed'] === true, '...and the same email keeps its proof');
$r = $as($tillKey, 'shop_signin', 'POST', ['email' => $email3, 'secret' => $secret, 'code' => $codeAt(1)]);
check($r['status'] === 403, 'a till cannot use it');

// ---- one email, two shops: each its own code ------------------------------------------------------------------------------------
$shared = "shared-$suffix@signin.test";
foreach ([$main2Key, $main3Key] as $key) {
    $before = $mark();
    $as($key, 'shop_signin_email_start', 'POST', $asAdmin(['email' => $shared]));
    $as($key, 'shop_signin_email_confirm', 'POST', ['email' => $shared, 'code' => $lastCode($shared, $before)]);
}
$pdo->prepare('UPDATE shop_signins SET secret_sealed = NULL WHERE shop_id IN (?, ?)')->execute([$shop2, $shop3]);
$two = "signin-two-$suffix";
$twoKey = $register($two);
$before = $mark();
$as($twoKey, 'shop_signin_code', 'POST', ['email' => $shared]);
$both = $mailsTo($shared, $before);
preg_match_all('/: (\d{6})\r?$/m', $both[0]['text'] ?? '', $found);
check(count($both) === 1 && count($found[1]) === 2 && $found[1][0] !== $found[1][1] && str_contains($both[0]['subject'], 'codes'), 'an email used by two shops gets one message with a code for each');
$r = $as($twoKey, 'shop_signin_join', 'POST', ['email' => $shared, 'email_code' => $found[1][1]]);
check($r['status'] === 200 && (int) $row($two)['shop_id'] === $shop3, 'the second code opens the second shop');

// ---- the free trial is for one device -----------------------------------------------------------------------------------
$trialMain = "signin-trial-$suffix";
$licenses([$trialMain => $trial]);
$trialKey = $register($trialMain);
check($people($trialKey, $trialMain), 'the trial shop has its people');
$trialEmail = "trial-$suffix@signin.test";
$before = $mark();
$as($trialKey, 'shop_signin_email_start', 'POST', $asAdmin(['email' => $trialEmail]));
$r = $as($trialKey, 'shop_signin_email_confirm', 'POST', ['email' => $trialEmail, 'code' => $lastCode($trialEmail, $before)]);
check($r['status'] === 200 && $r['body']['enabled'] === true, 'a shop on its trial can turn it on');
$trialNew = "signin-trialnew-$suffix";
$trialNewKey = $register($trialNew);
$before = $mark();
$as($trialNewKey, 'shop_signin_code', 'POST', ['email' => $trialEmail]);
$code = $lastCode($trialEmail, $before);
$r = $as($trialNewKey, 'shop_signin_join', 'POST', ['email' => $trialEmail, 'email_code' => $code]);
check($r['status'] === 409 && ($r['body']['reason'] ?? '') === 'trial' && (int) $row($trialNew)['shop_id'] !== (int) $row($trialMain)['shop_id'],
    'but a second device cannot sign in to a shop on its free trial');
check((int) $pdo->query("SELECT COUNT(*) FROM shop_signin_codes WHERE used_at IS NULL AND code_hash = '" . hash('sha256', "signin|$trialEmail|$code") . "'")->fetchColumn() === 1,
    '...and the code is not used up by that');

// ---- nothing is sent as HTML, and no email carries a secret -----------------------------------------------------------------
$all = mails($capture);
check(array_filter($all, static fn (array $m): bool => str_contains($m['text'], '<html') || str_contains($m['text'], $secret)) === [], 'every email is plain text and never names the authenticator key');

echo $failures === 0 ? "\nALL PASS\n" : "\n$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
