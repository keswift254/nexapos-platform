<?php

declare(strict_types=1);

// M-Pesa prompts on a shop's OWN Safaricom Daraja keys (app 2.1.16, Settings > Payment Settings), against the running
// platform and the stand-in Safaricom (tests/integration/fake_daraja_router.php, PLATFORM_DARAJA_API_BASE):
//  - the shop's choices: Paystack only until it chooses otherwise; only its main device in the installed app may change
//    them; Daraja details are tried with Safaricom before they are kept; the keys are kept encrypted and never sent back;
//  - charge_mobile_money goes the chosen way, and verify_transaction answers a Daraja prompt in Paystack's words, so every
//    app version and the lite till work unchanged;
//  - Safaricom's callback is never trusted on its own, and another shop cannot read a shop's prompt.
//
//   php tests/integration/daraja.php

spl_autoload_register(function (string $class): void {
    $prefix = 'Platform\\';
    if (str_starts_with($class, $prefix)) {
        require __DIR__ . '/../../app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

use Platform\Core\Database;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function call(string $baseUrl, string $action, string $method = 'GET', ?array $body = null, ?string $key = null, array $query = []): array
{
    $ch = curl_init($baseUrl . '?' . http_build_query(['action' => $action] + $query));
    $headers = ['Accept: application/json'];
    if ($key !== null) {
        $headers[] = 'Authorization: Bearer ' . $key;
    }
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
    $raw = curl_exec($ch);
    if ($raw === false) {
        throw new RuntimeException(curl_error($ch));
    }
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => json_decode($raw, true), 'raw' => $raw];
}

$baseUrl = getenv('TEST_PLATFORM_URL') ?: 'http://127.0.0.1:8080/index.php';
$stateFile = getenv('FAKE_DARAJA_STATE') ?: sys_get_temp_dir() . '/nexapos-fake-daraja.json';
@unlink($stateFile);
$fake = static fn (): array => is_file($stateFile) ? (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];
$pdo = Database::connection();
$run = bin2hex(random_bytes(3));

$register = static function (string $id, string $channel = 'native') use ($baseUrl): string {
    $made = call($baseUrl, 'register_device', 'POST', ['device_id' => $id, 'device_label' => $id, 'registration_secret' => 'secret-' . $id, 'channel' => $channel]);
    check($made['status'] === 201, "Could not register $id: " . $made['raw']);
    return $made['body']['api_key'];
};
$owner = $register("daraja-owner-$run");
$other = $register("daraja-other-$run");
$browser = $register("daraja-browser-$run", 'browser');
$joined = $register("daraja-joined-$run");
$invite = call($baseUrl, 'generate_invite', 'POST', [], $owner);
check($invite['status'] === 200 && call($baseUrl, 'join_shop', 'POST', ['invite_code' => $invite['body']['code']], $joined)['status'] === 200, 'Could not join the second device.');

// ---- the shop's choices --------------------------------------------------------------------------------------------
$view = call($baseUrl, 'payment_options', 'GET', null, $owner);
check($view['status'] === 200 && $view['body']['paystack_enabled'] === true && $view['body']['daraja_enabled'] === false
    && $view['body']['prompt_via'] === 'paystack' && $view['body']['daraja']['configured'] === false,
    'A shop that never chose was not Paystack only: ' . $view['raw']);
check(call($baseUrl, 'payment_options')['status'] === 401, 'The payment settings were readable with no key.');

$save = static fn (array $body, string $key) => call($baseUrl, 'payment_options_save', 'POST', $body, $key);
$details = ['environment' => 'sandbox', 'type' => 'till', 'shortcode' => '174379', 'party' => '600 000',
    'consumer_key' => 'good-key', 'consumer_secret' => 'good-secret', 'passkey' => 'good-passkey'];
check($save(['daraja_enabled' => true], $owner)['status'] === 422, 'M-Pesa Daraja was turned on with no details.');
$tokensBefore = (int) ($fake()['tokens'] ?? 0);
$refused = $save(['daraja_enabled' => true, 'daraja' => ['consumer_secret' => 'wrong'] + $details], $owner);
check($refused['status'] === 422 && str_contains($refused['body']['message'], 'Safaricom did not accept'), 'Keys Safaricom refused were not refused: ' . $refused['raw']);
check((int) ($fake()['tokens'] ?? 0) === $tokensBefore + 1, 'The keys were not tried with Safaricom.');
check(call($baseUrl, 'payment_options', 'GET', null, $owner)['body']['daraja']['configured'] === false, 'Refused keys were kept.');
foreach ([['shortcode' => '12'], ['party' => ''], ['type' => 'bank'], ['environment' => 'test'], ['passkey' => '']] as $bad) {
    check($save(['daraja' => $bad + $details], $owner)['status'] === 422, 'Bad Daraja details were accepted: ' . json_encode($bad));
}
check($save(['daraja' => $details], $joined)['status'] === 403, 'A joined device changed the payment settings.');
check($save(['daraja' => $details], $browser)['status'] === 403, 'A browser session changed the payment settings.');

$saved = $save(['daraja_enabled' => true, 'prompt_via' => 'daraja', 'daraja' => $details], $owner);
check($saved['status'] === 200 && $saved['body']['daraja_enabled'] === true && $saved['body']['prompt_via'] === 'daraja'
    && $saved['body']['daraja'] === ['configured' => true, 'environment' => 'sandbox', 'type' => 'till', 'shortcode' => '174379', 'party' => '600000',
        'account' => null, 'key_hint' => '-key', 'checked_at' => $saved['body']['daraja']['checked_at']] && $saved['body']['daraja']['checked_at'] !== null,
    'The Daraja details were not saved as given: ' . $saved['raw']);
$ownerShop = (int) $pdo->query("SELECT shop_id FROM clients WHERE device_id = 'daraja-owner-$run'")->fetchColumn();
$stored = (string) $pdo->query("SELECT daraja_secrets FROM shop_payment_options WHERE shop_id = $ownerShop")->fetchColumn();
check(str_starts_with($stored, 'v1:') && !str_contains($stored, 'good-'), 'The keys were not kept encrypted.');
$joinedView = call($baseUrl, 'payment_options', 'GET', null, $joined);
foreach ([$saved, $joinedView] as $answer) {
    check(!str_contains($answer['raw'], 'good-secret') && !str_contains($answer['raw'], 'good-passkey') && !str_contains($answer['raw'], 'good-key'),
        'A key was sent back: ' . $answer['raw']);
}
check($joinedView['status'] === 200 && $joinedView['body']['prompt_via'] === 'daraja', 'A joined device did not see the shop\'s choice: ' . $joinedView['raw']);
// Saving again without the keys keeps them (the app never has them to send back); nothing is tried with Safaricom.
$tokensBefore = (int) ($fake()['tokens'] ?? 0);
$kept = $save(['paystack_enabled' => true, 'daraja_enabled' => true, 'prompt_via' => 'daraja',
    'daraja' => ['consumer_key' => '', 'consumer_secret' => '', 'passkey' => ''] + $details], $owner);
check($kept['status'] === 200 && $kept['body']['daraja']['key_hint'] === '-key' && (int) ($fake()['tokens'] ?? 0) === $tokensBefore,
    'Saving without the keys lost them or tried them again: ' . $kept['raw']);
check($save(['paystack_enabled' => true, 'daraja_enabled' => true, 'prompt_via' => 'card'], $owner)['status'] === 422, 'A made-up prompt choice was accepted.');

// ---- prompts on the shop's own keys ----------------------------------------------------------------------------------
$prompt = static fn (string $reference, string $phone, int $amount = 5000, ?string $key = null) => call($baseUrl, 'charge_mobile_money', 'POST',
    ['amount' => $amount, 'currency' => 'KES', 'reference' => $reference, 'phone' => $phone], $key ?? $owner);
$verify = static fn (string $reference, ?string $key = null) => call($baseUrl, 'verify_transaction', 'GET', null, $key ?? $owner, ['reference' => $reference]);

$paid = $prompt("D1-$run", '0700 000 001');
check($paid['status'] === 200 && $paid['body']['status'] === true && $paid['body']['data']['status'] === 'pay_offline' && $paid['body']['data']['reference'] === "D1-$run",
    'The prompt was not answered like Paystack\'s: ' . $paid['raw']);
$asked = end($fake()['prompts']);
check($asked['TransactionType'] === 'CustomerBuyGoodsOnline' && $asked['BusinessShortCode'] === '174379' && $asked['PartyB'] === '600000'
    && $asked['Amount'] === 50 && $asked['PhoneNumber'] === '254700000001' && $asked['PartyA'] === '254700000001'
    && str_contains($asked['CallBackURL'], 'action=sale_pay_notice') && str_contains($asked['CallBackURL'], '&k=')
    && stripos($asked['CallBackURL'], 'mpesa') === false && stripos($asked['CallBackURL'], 'daraja') === false
    && preg_match('/^[A-Za-z0-9]{1,12}$/', $asked['AccountReference']) === 1 && $asked['AccountReference'] === substr(str_replace('-', '', "D1-$run"), 0, 12)
    && $asked['TransactionDesc'] === 'Sale',
    'Safaricom was not asked for the shop\'s till: ' . json_encode($asked));
$paidVerify = $verify("D1-$run");
check($paidVerify['status'] === 200 && $paidVerify['body']['status'] === true && $paidVerify['body']['data']['status'] === 'success'
    && $paidVerify['body']['data']['amount'] === 5000 && $paidVerify['body']['data']['currency'] === 'KES',
    'A paid prompt was not answered "success" with its amount: ' . $paidVerify['raw']);
check($prompt("D1-$run", '0700 000 001')['status'] === 409, 'A paid sale was prompted again.');

$cancelled = $prompt("D2-$run", '0700 000 002');
check($cancelled['status'] === 200, 'Could not send the second prompt: ' . $cancelled['raw']);
$cancelledVerify = $verify("D2-$run");
check($cancelledVerify['body']['data']['status'] === 'failed' && $cancelledVerify['body']['message'] === 'Request cancelled by user',
    'A cancelled prompt was not answered "failed": ' . $cancelledVerify['raw']);
check($prompt("D2-$run", '0700 000 001')['status'] === 200 && $verify("D2-$run")['body']['data']['status'] === 'success',
    'A prompt the customer cancelled could not be sent again.');

$waiting = $prompt("D3-$run", '0700 000 003');
check($waiting['status'] === 200 && $verify("D3-$run")['body']['data']['status'] === 'ongoing', 'A prompt still on the phone was not "ongoing".');
check($prompt("D3-$run", '0700 000 003')['status'] === 409, 'A second prompt was sent while the first was still on the phone.');
// Safaricom's callback is never believed on its own: "paid" for a prompt our own query says is still waiting changes nothing.
$waitingCallback = $fake()['prompts'];
$waitingCallback = $waitingCallback[array_key_last($waitingCallback)]['CallBackURL'];
parse_str((string) parse_url($waitingCallback, PHP_URL_QUERY), $callbackQuery);
$callback = static fn (string $token, string $checkoutId, string $code = '0', ?string $receipt = 'QAB12CD34', string $action = 'sale_pay_notice', string $param = 'k') => call($baseUrl, $action, 'POST',
    ['Body' => ['stkCallback' => ['MerchantRequestID' => 'm', 'CheckoutRequestID' => $checkoutId, 'ResultCode' => $code, 'ResultDesc' => 'x',
        'CallbackMetadata' => ['Item' => [['Name' => 'Amount', 'Value' => 50], ['Name' => 'MpesaReceiptNumber', 'Value' => $receipt]]]]]], null, [$param => $token]);
$waitingId = (string) $pdo->query("SELECT checkout_request_id FROM daraja_payments WHERE shop_id = $ownerShop AND reference = 'D3-$run'")->fetchColumn();
$forged = $callback($callbackQuery['k'], $waitingId);
check($forged['status'] === 200 && ($forged['body']['ResultCode'] ?? null) === 0, 'Safaricom\'s callback was not answered "accepted".');
check($verify("D3-$run")['body']['data']['status'] === 'ongoing', 'A callback alone marked a prompt paid.');
check($callback('not-a-token', $waitingId)['status'] === 200, 'A callback with a wrong token was not answered calmly.');
// The paid prompt's callback brings its M-Pesa receipt number.
$paidRow = $pdo->query("SELECT checkout_request_id FROM daraja_payments WHERE shop_id = $ownerShop AND reference = 'D1-$run'")->fetchColumn();
$paidUrl = $fake()['prompts'][$paidRow]['CallBackURL'];
parse_str((string) parse_url($paidUrl, PHP_URL_QUERY), $paidQuery);
$callback($paidQuery['k'], 'ws_CO_other', '0', 'WRONG1');
// (through the older daraja_callback/token address, which prompts sent before still use)
$callback($paidQuery['k'], (string) $paidRow, '0', 'QAB12CD34', 'daraja_callback', 'token');
check($verify("D1-$run")['body']['data']['receipt'] === 'QAB12CD34', 'The receipt number of a paid prompt was not kept.');

// Safaricom's LIVE system answers "ResultCode 4999, the transaction is still under processing" while a prompt is on its
// way or on the phone (seen on the first real till, 2026-12-20: every prompt was wrongly called failed within seconds).
// That must stay "ongoing" until a real answer comes; here the 4th query says paid.
check($prompt("L1-$run", '0700 000 004')['status'] === 200, 'A prompt could not be sent.');
check($verify("L1-$run")['body']['data']['status'] === 'ongoing', '"Still under processing" (4999) was not "ongoing".');
$liveRow = (string) $pdo->query("SELECT checkout_request_id FROM daraja_payments WHERE shop_id = $ownerShop AND reference = 'L1-$run'")->fetchColumn();
parse_str((string) parse_url($fake()['prompts'][$liveRow]['CallBackURL'], PHP_URL_QUERY), $liveQuery);
$callback($liveQuery['k'], $liveRow);
$callback($liveQuery['k'], $liveRow);
$stillWaiting = $pdo->query("SELECT state, result_code FROM daraja_payments WHERE shop_id = $ownerShop AND reference = 'L1-$run'")->fetch(PDO::FETCH_ASSOC);
check($stillWaiting['state'] === 'waiting' && $stillWaiting['result_code'] === null, '"Still under processing" was kept as an answer: ' . json_encode($stillWaiting));
$callback($liveQuery['k'], $liveRow);
check($verify("L1-$run")['body']['data']['status'] === 'success', 'A prompt paid after "still under processing" was not "success".');
// A prompt Safaricom keeps "under processing" for more than 3 minutes never reached the phone (first real till,
// 2026-12-20: held for 16+ minutes): the till stops waiting with a clear message. If Safaricom says paid after all, it is paid.
check($prompt("L2-$run", '0700 000 004')['status'] === 200, 'A prompt could not be sent.');
$pdo->exec("UPDATE daraja_payments SET created_at = UTC_TIMESTAMP() - INTERVAL 10 MINUTE WHERE shop_id = $ownerShop AND reference = 'L2-$run'");
$gaveUp = $verify("L2-$run")['body'];
check($gaveUp['data']['status'] === 'failed' && str_contains($gaveUp['message'], 'did not put the M-Pesa prompt on the phone'),
    'A prompt held "under processing" for 10 minutes was not given up: ' . json_encode($gaveUp));
check($verify("L2-$run")['body']['data']['status'] === 'failed', 'A given-up prompt did not stay failed.');
$lateRow = (string) $pdo->query("SELECT checkout_request_id FROM daraja_payments WHERE shop_id = $ownerShop AND reference = 'L2-$run'")->fetchColumn();
parse_str((string) parse_url($fake()['prompts'][$lateRow]['CallBackURL'], PHP_URL_QUERY), $lateQuery);
$callback($lateQuery['k'], $lateRow);
$callback($lateQuery['k'], $lateRow);
check($verify("L2-$run")['body']['data']['status'] === 'failed', 'Safaricom\'s "still under processing" changed a given-up prompt.');
$callback($lateQuery['k'], $lateRow);
check($verify("L2-$run")['body']['data']['status'] === 'success', 'Safaricom\'s late "paid" did not win over giving up.');
check(\Platform\Services\DarajaClient::stillProcessing('4999', '') && \Platform\Services\DarajaClient::stillProcessing('1', 'The transaction is being processed')
    && !\Platform\Services\DarajaClient::stillProcessing('1032', 'Request cancelled by user') && !\Platform\Services\DarajaClient::stillProcessing('1037', 'DS timeout user cannot be reached'),
    'Safaricom\'s "not over yet" answers were not told apart from real ones.');

check($prompt("D4-$run", '0700 000 001', 5050)['status'] === 422, 'An amount with cents was sent to M-Pesa.');
check($prompt("D4-$run", '0800 000 001')['status'] === 422, 'A number that is not a Kenyan mobile was prompted.');
check($verify("D1-$run", $other)['status'] === 404, 'Another shop read this shop\'s prompt.');
$fromJoined = $prompt("D5-$run", '0700 000 001', 10000, $joined);
check($fromJoined['status'] === 200 && $verify("D5-$run", $joined)['body']['data']['status'] === 'success', 'A joined till could not take a prompt on the shop\'s keys.');

// ---- the other choices ------------------------------------------------------------------------------------------------
// Paystack chosen: the prompt goes to Paystack (this shop has no Paystack payout set up, so Paystack's own refusal).
check($save(['paystack_enabled' => true, 'daraja_enabled' => true, 'prompt_via' => 'paystack'], $owner)['body']['prompt_via'] === 'paystack', 'Could not choose Paystack.');
$viaPaystack = $prompt("D6-$run", '0700 000 001');
check($viaPaystack['status'] === 422 && str_contains($viaPaystack['raw'], 'Complete payment settings'), 'The prompt did not go to Paystack: ' . $viaPaystack['raw']);
// Paystack off: Daraja whatever was chosen before, and no Paystack payment page.
$darajaOnly = $save(['paystack_enabled' => false, 'daraja_enabled' => true], $owner);
check($darajaOnly['body']['prompt_via'] === 'daraja' && $prompt("D7-$run", '0700 000 001')['status'] === 200, 'With Paystack off the prompt did not use Daraja: ' . $darajaOnly['raw']);
$page = call($baseUrl, 'initialize_transaction', 'POST', ['email' => 'a@example.com', 'amount' => 5000, 'currency' => 'KES', 'reference' => "D8-$run"], $owner);
check($page['status'] === 422 && str_contains($page['raw'], 'Paystack is turned off'), 'The Paystack page opened with Paystack off: ' . $page['raw']);
// Both off.
check($save(['paystack_enabled' => false, 'daraja_enabled' => false], $owner)['body']['prompt_via'] === null, 'Both off still named a way to prompt.');
$none = $prompt("D9-$run", '0700 000 001');
check($none['status'] === 422 && str_contains($none['raw'], 'turned off'), 'A prompt went out with both turned off: ' . $none['raw']);
// Earlier prompts still answer after the choice changed.
check($verify("D1-$run")['body']['data']['status'] === 'success', 'A Daraja prompt stopped answering after the choice changed.');
// Removing the keys.
$forgot = $save(['paystack_enabled' => true, 'daraja_forget' => true], $owner);
check($forgot['status'] === 200 && $forgot['body']['daraja']['configured'] === false && $forgot['body']['daraja_enabled'] === false && $forgot['body']['prompt_via'] === 'paystack',
    'The Daraja keys were not removed: ' . $forgot['raw']);
check($pdo->query("SELECT daraja_secrets FROM shop_payment_options WHERE shop_id = $ownerShop")->fetchColumn() === null, 'Removed keys stayed in the database.');
// A paybill.
$paybill = $save(['daraja_enabled' => true, 'paystack_enabled' => false, 'daraja' => ['type' => 'paybill', 'shortcode' => '600100', 'account' => 'SHOP 1',
    'party' => '', 'consumer_key' => 'other-key', 'consumer_secret' => 'other-secret', 'passkey' => 'good-passkey', 'environment' => 'live']], $owner);
check($paybill['status'] === 200 && $paybill['body']['daraja']['type'] === 'paybill' && $paybill['body']['daraja']['party'] === null, 'Could not save a paybill: ' . $paybill['raw']);
check($prompt("D10-$run", '0700 000 001')['status'] === 200, 'Could not prompt on a paybill.');
$asked = end($fake()['prompts']);
check($asked['TransactionType'] === 'CustomerPayBillOnline' && $asked['PartyB'] === '600100' && $asked['AccountReference'] === 'SHOP 1',
    'Safaricom was not asked for the shop\'s paybill: ' . json_encode($asked));

echo "Daraja tests passed: own keys tried, kept encrypted and never sent back; prompts go the chosen way and answer like Paystack; callbacks never trusted alone.\n";
