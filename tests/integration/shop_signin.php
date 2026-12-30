<?php

declare(strict_types=1);

// Sign in on a new device with the shop's email and authenticator code, end to end over HTTP (ShopSignin and the
// shop_signin / shop_signin_join / shop_signin_take_primary actions): turning it on from the primary device only, a
// new device joining with a right code (and a wrong one, an unknown email, a used code), the one-time grant to become
// the primary device and the former primary device leaving the shop, the limits, turning it off, the free trial.
// Needs the platform server pointed at the fake license server (FAKE_LICENSE_STATE), like license_check.php.
//
//   TEST_PLATFORM_URL=http://127.0.0.1:8961/index.php FAKE_LICENSE_STATE=/tmp/licenses.json php tests/integration/shop_signin.php

$baseUrl = getenv('TEST_PLATFORM_URL') ?: 'http://127.0.0.1:8961/index.php';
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

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Platform\\')) {
        require __DIR__ . '/../../app/' . str_replace('\\', '/', substr($class, 9)) . '.php';
    }
});
use Platform\Services\ShopSignin;

$pdo = Platform\Core\Database::connection();
check($stateFile !== '', 'FAKE_LICENSE_STATE names the fake license server\'s state file');
$licenses = static function (array $devices) use ($stateFile): void {
    file_put_contents($stateFile, json_encode(['devices' => $devices, 'fail' => false, 'calls' => 0]));
};
$active = ['state' => 'active', 'valid_until' => null, 'never_expires' => true, 'licenses' => 1];
$trial = ['state' => 'trial', 'valid_until' => gmdate('Y-m-d H:i:s', time() + 3 * 3600), 'never_expires' => false, 'licenses' => 1];

// A rerun starts clean.
$pdo->exec('DELETE FROM shop_signin_attempts');
$pdo->exec('DELETE FROM shop_signin_grants');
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
// Lets the same 90-second window sign in again (a code works once - see ShopSignin::spend).
$rewind = static fn (string $email) => $pdo->prepare('UPDATE shop_signins SET last_step = 0 WHERE email = ?')->execute([$email]);
// Codes are made from the clock: start a block of checks early in a 30-second step, so a step does not end halfway.
$fresh = static function (): void {
    if (time() % 30 > 18) {
        sleep(31 - time() % 30);
    }
};
$email = "owner-$suffix@signin.test";

// ---- TOTP itself: the RFC 6238 test vector (SHA-1, 8 digits there; the last 6 here) -----------------------------
check(ShopSignin::code('12345678901234567890', intdiv(59, 30)) === '287082', 'TOTP matches RFC 6238 at T=59 (94287082 -> 287082)');
check(ShopSignin::matchingStep($secret, ShopSignin::code((string) ShopSignin::base32($secret), 1000), 0, 30000) === 1000, 'a code is matched to its step');
check(ShopSignin::matchingStep($secret, ShopSignin::code((string) ShopSignin::base32($secret), 1000), 1000, 30000) === null, 'a step already used is refused');
check(ShopSignin::matchingStep($secret, ShopSignin::code((string) ShopSignin::base32($secret), 1003), 0, 30000) === null, 'a code from two steps away is refused');

// ---- the shop -------------------------------------------------------------------------------------------------------
$main = "signin-main-$suffix";
$licenses([$main => $active]);
$mainKey = $register($main);
$shop = (int) $row($main)['shop_id'];
$till = "signin-till-$suffix";
$tillKey = $register($till);
$invite = $as($mainKey, 'generate_invite', 'POST', []);
$join = $as($tillKey, 'join_shop', 'POST', ['invite_code' => $invite['body']['code'] ?? '']);
check($join['status'] === 200 && (int) $row($till)['shop_id'] === $shop, 'a till joined the shop with an invite code');

$fresh();
// ---- turning it on: the primary device only ------------------------------------------------------------------------
$r = $as($mainKey, 'shop_signin');
check($r['status'] === 200 && $r['body']['enabled'] === false && $r['body']['email'] === null, 'not on until the owner turns it on');
$r = $as($tillKey, 'shop_signin', 'POST', ['email' => $email, 'secret' => $secret, 'code' => $codeAt(0)]);
check($r['status'] === 403 && str_contains((string) $r['body']['message'], 'main device'), 'a joined till cannot turn it on');
$r = $as($tillKey, 'shop_signin');
check($r['status'] === 403, 'a joined till cannot even see it');
$r = call($baseUrl, 'shop_signin', 'POST', ['email' => $email, 'secret' => $secret, 'code' => $codeAt(0)]);
check($r['status'] === 401, 'no device key: 401');
$r = $as($mainKey, 'shop_signin', 'POST', ['email' => 'not-an-email', 'secret' => $secret, 'code' => $codeAt(0)]);
check($r['status'] === 422 && str_contains((string) $r['body']['message'], 'email'), 'a bad email is refused');
$r = $as($mainKey, 'shop_signin', 'POST', ['email' => $email, 'secret' => 'SHORT', 'code' => $codeAt(0)]);
check($r['status'] === 422 && str_contains((string) $r['body']['message'], 'authenticator'), 'a key that is not an authenticator key is refused');
$wrong = $codeAt(0) === '000000' ? '111111' : '000000';
$r = $as($mainKey, 'shop_signin', 'POST', ['email' => $email, 'secret' => $secret, 'code' => $wrong]);
check($r['status'] === 422 && str_contains((string) $r['body']['message'], 'did not match'), 'a code that does not match the key is refused');
$r = $as($mainKey, 'shop_signin', 'POST', ['email' => '  ' . strtoupper($email) . ' ', 'secret' => 'jbsw y3dp ehpk 3pxp', 'code' => $codeAt(0)]);
check($r['status'] === 200 && $r['body']['enabled'] === true && $r['body']['email'] === $email, 'turned on (email lowercased, key with spaces and small letters taken)');
$stored = $pdo->prepare('SELECT secret_sealed FROM shop_signins WHERE shop_id = ?');
$stored->execute([$shop]);
$sealed = (string) $stored->fetchColumn();
check(str_starts_with($sealed, 'v1:') && !str_contains($sealed, $secret), 'the key is kept encrypted, never in the clear');
$r = $as($mainKey, 'shop_signin');
check($r['body']['enabled'] === true && $r['body']['email'] === $email, 'the main device sees it is on');

// ---- signing in on a new device ---------------------------------------------------------------------------------------
$newbie = "signin-new-$suffix";
$newKey = $register($newbie);
$r = $as($newKey, 'shop_signin_join', 'POST', ['email' => $email, 'code' => $codeAt(0)]);
check($r['status'] === 422 && str_contains((string) $r['body']['message'], 'works only once'), 'the code used to turn it on cannot sign in (a code works once)');
$r = $as($newKey, 'shop_signin_join', 'POST', ['email' => "nobody-$suffix@signin.test", 'code' => $codeAt(1)]);
$unknown = $r;
$r = $as($newKey, 'shop_signin_join', 'POST', ['email' => $email, 'code' => $wrong]);
check($unknown['status'] === 422 && $r['status'] === 422 && $unknown['body']['message'] === $r['body']['message'], 'an unknown email gets the same answer as a wrong code');
check((int) $row($newbie)['shop_id'] !== $shop, 'a refused device is not moved');
$r = $as($newKey, 'shop_signin_join', 'POST', ['email' => strtoupper($email), 'code' => $codeAt(1)]);
check($r['status'] === 200 && (int) $r['body']['shop_id'] === $shop, 'a right code moves the new device into the shop');
check(preg_match('/^[0-9a-f]{64}$/', (string) $r['body']['primary_token']) === 1 && (int) $r['body']['grant_hours'] === 24, 'with a one-time grant to become the main device (24 hours)');
check(($r['body']['primary']['label'] ?? '') === "Till $main" && array_key_exists('last_seen_at', $r['body']['primary']), 'and is told which device is the main one now');
$grantToken = (string) $r['body']['primary_token'];
$n = $row($newbie);
check((int) $n['is_owner'] === 0 && $n['status'] !== 'disabled', 'the new device joined as a till, not the owner');
$hashOnly = $pdo->prepare('SELECT COUNT(*) FROM shop_signin_grants WHERE token_hash = ?');
$hashOnly->execute([hash('sha256', $grantToken)]);
check((int) $hashOnly->fetchColumn() === 1, 'only the grant\'s hash is kept');
$other = "signin-other-$suffix";
$otherKey = $register($other);
$r = $as($otherKey, 'shop_signin_join', 'POST', ['email' => $email, 'code' => $codeAt(1)]);
check($r['status'] === 422 && (int) $row($other)['shop_id'] !== $shop, 'the same code cannot sign in a second device');
$r = $as($tillKey, 'shop_signin_join', 'POST', ['email' => $email, 'code' => $codeAt(1)]);
check($r['status'] === 409, 'a device whose shop has other devices cannot sign in elsewhere');
$r = $as($newKey, 'shop_signin_take_primary', 'POST', ['token' => str_repeat('a', 64)]);
check($r['status'] === 422 && (int) $row($main)['is_owner'] === 1, 'a made-up grant changes nothing');
$r = $as($tillKey, 'shop_signin_take_primary', 'POST', ['token' => $grantToken]);
check($r['status'] === 422 && (int) $row($till)['is_owner'] === 0, 'another device cannot use the new device\'s grant');

$fresh();
// ---- a web (browser) device signs in, but is never offered the main role ---------------------------------------------
$rewind($email);
$web = "signin-web-$suffix";
$webKey = $register($web, 'browser');
$r = $as($webKey, 'shop_signin_join', 'POST', ['email' => $email, 'code' => $codeAt(0)]);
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
check($r['status'] === 200 && $r['body']['enabled'] === true, 'sign-in stays on for the shop after the change');

$fresh();
// ---- an old grant ------------------------------------------------------------------------------------------------------
$rewind($email);
$late = "signin-late-$suffix";
$lateKey = $register($late);
$r = $as($lateKey, 'shop_signin_join', 'POST', ['email' => $email, 'code' => $codeAt(0)]);
$pdo->prepare('UPDATE shop_signin_grants SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE token_hash = ?')
    ->execute([hash('sha256', (string) ($r['body']['primary_token'] ?? ''))]);
$r = $as($lateKey, 'shop_signin_take_primary', 'POST', ['token' => (string) ($r['body']['primary_token'] ?? '')]);
check($r['status'] === 422 && (int) $row($newbie)['is_owner'] === 1, 'a grant older than 24 hours changes nothing');

// ---- limits -----------------------------------------------------------------------------------------------------------
$pdo->exec('DELETE FROM shop_signin_attempts');
$guess = "signin-guess-$suffix";
$guessKey = $register($guess);
$statuses = [];
for ($i = 0; $i < 6; $i++) {
    $statuses[] = $as($guessKey, 'shop_signin_join', 'POST', ['email' => $email, 'code' => sprintf('%06d', 100000 + $i)])['status'];
}
check(array_slice($statuses, 0, 5) === [422, 422, 422, 422, 422] && $statuses[5] === 429, 'five wrong codes, then "too many tries" (per device)');
$fresh();
$rewind($email);
$r = $as($guessKey, 'shop_signin_join', 'POST', ['email' => $email, 'code' => $codeAt(0)]);
check($r['status'] === 429 && (int) $row($guess)['shop_id'] !== $shop, 'even a right code waits once the limit is reached');
$guess2 = "signin-guess2-$suffix";
$guess2Key = $register($guess2);
$r = $as($guess2Key, 'shop_signin_join', 'POST', ['email' => $email, 'code' => $codeAt(0)]);
check($r['status'] === 429, 'the limit is also per email (a fresh device does not reset it)');
$pdo->exec('DELETE FROM shop_signin_attempts');

$fresh();
// ---- turning it off ---------------------------------------------------------------------------------------------------
$r = $as($newKey, 'shop_signin', 'POST', ['enabled' => false]);
check($r['status'] === 200 && $r['body']['enabled'] === false, 'the main device turns it off');
$rewind($email);
$r = $as($guess2Key, 'shop_signin_join', 'POST', ['email' => $email, 'code' => $codeAt(0)]);
check($r['status'] === 422 && (int) $row($guess2)['shop_id'] !== $shop, 'switched off, the email and code open nothing');

$fresh();
// ---- the free trial is for one device -----------------------------------------------------------------------------------
$trialMain = "signin-trial-$suffix";
$licenses([$trialMain => $trial]);
$trialKey = $register($trialMain);
$trialEmail = "trial-$suffix@signin.test";
$r = $as($trialKey, 'shop_signin', 'POST', ['email' => $trialEmail, 'secret' => $secret, 'code' => $codeAt(0)]);
check($r['status'] === 200, 'a shop on its trial can turn it on');
$pdo->prepare('UPDATE shop_signins SET last_step = 0 WHERE email = ?')->execute([$trialEmail]);
$trialNew = "signin-trialnew-$suffix";
$trialNewKey = $register($trialNew);
$r = $as($trialNewKey, 'shop_signin_join', 'POST', ['email' => $trialEmail, 'code' => $codeAt(0)]);
check($r['status'] === 409 && ($r['body']['reason'] ?? '') === 'trial' && (int) $row($trialNew)['shop_id'] !== (int) $row($trialMain)['shop_id'],
    'but a second device cannot sign in to a shop on its free trial');

echo $failures === 0 ? "\nALL PASS\n" : "\n$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
