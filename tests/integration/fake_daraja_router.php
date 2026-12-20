<?php

declare(strict_types=1);

// A stand-in for Safaricom's Daraja API, for tests/integration/daraja.php. Keys 'good-key'/'good-secret' (or
// 'other-key'/'other-secret') get a token; the passkey must be 'good-passkey'. How a prompt ends goes by the phone's last
// digits: ...0002 cancelled by the customer, ...0003 still waiting (the test system's answer), ...0004 still waiting the
// way Safaricom's LIVE system says it (ResultCode 4999) for the first 3 queries and then paid, anything else paid. Every prompt is written to
// FAKE_DARAJA_STATE so the test can read what Safaricom was asked.
//
// Run: FAKE_DARAJA_STATE=/tmp/daraja.json php -S 127.0.0.1:8093 tests/integration/fake_daraja_router.php

$stateFile = getenv('FAKE_DARAJA_STATE') ?: sys_get_temp_dir() . '/nexapos-fake-daraja.json';
header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '';
$state = is_file($stateFile) ? (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];
$answer = static function (int $status, array $body): bool {
    http_response_code($status);
    echo json_encode($body);
    return true;
};

if ($path === '/oauth/v1/generate') {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $state['tokens'] = (int) ($state['tokens'] ?? 0) + 1;
    file_put_contents($stateFile, json_encode($state));
    if (in_array($auth, ['Basic ' . base64_encode('good-key:good-secret'), 'Basic ' . base64_encode('other-key:other-secret')], true)) {
        return $answer(200, ['access_token' => 'fake-token', 'expires_in' => '3599']);
    }
    return $answer(400, ['errorCode' => '400.008.01', 'errorMessage' => 'Invalid Authentication passed']);
}

if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer fake-token') {
    return $answer(401, ['errorCode' => '404.001.03', 'errorMessage' => 'Invalid Access Token']);
}
$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
$passwordOk = ($body['Password'] ?? '') === base64_encode(($body['BusinessShortCode'] ?? '') . 'good-passkey' . ($body['Timestamp'] ?? ''));

if ($path === '/mpesa/stkpush/v1/processrequest') {
    if (!$passwordOk) {
        return $answer(400, ['errorCode' => '400.002.02', 'errorMessage' => 'Bad Request - Invalid Password']);
    }
    $id = 'ws_CO_' . (count($state['prompts'] ?? []) + 1);
    $state['prompts'][$id] = $body;
    file_put_contents($stateFile, json_encode($state));
    return $answer(200, ['MerchantRequestID' => 'm-' . $id, 'CheckoutRequestID' => $id, 'ResponseCode' => '0',
        'ResponseDescription' => 'Success. Request accepted for processing', 'CustomerMessage' => 'Success. Request accepted for processing']);
}

if ($path === '/mpesa/stkpushquery/v1/query') {
    $state['queries'] = (int) ($state['queries'] ?? 0) + 1;
    file_put_contents($stateFile, json_encode($state));
    $prompt = $state['prompts'][$body['CheckoutRequestID'] ?? ''] ?? null;
    if (!$passwordOk || $prompt === null) {
        return $answer(400, ['errorCode' => '400.002.02', 'errorMessage' => 'Bad Request - Invalid CheckoutRequestID']);
    }
    $phone = (string) $prompt['PhoneNumber'];
    if (str_ends_with($phone, '0003')) {
        return $answer(500, ['errorCode' => '500.001.1001', 'errorMessage' => 'The transaction is being processed']);
    }
    if (str_ends_with($phone, '0004')) {
        $state['asked'][$body['CheckoutRequestID']] = (int) ($state['asked'][$body['CheckoutRequestID']] ?? 0) + 1;
        file_put_contents($stateFile, json_encode($state));
        if ($state['asked'][$body['CheckoutRequestID']] <= 3) {
            return $answer(200, ['ResponseCode' => '0', 'ResponseDescription' => 'The service request has been accepted successsfully',
                'MerchantRequestID' => 'm-' . $body['CheckoutRequestID'], 'CheckoutRequestID' => $body['CheckoutRequestID'],
                'ResultCode' => '4999', 'ResultDesc' => 'The transaction is still under processing']);
        }
    }
    $cancelled = str_ends_with($phone, '0002');
    return $answer(200, ['ResponseCode' => '0', 'ResponseDescription' => 'The service request has been accepted successsfully',
        'MerchantRequestID' => 'm-' . $body['CheckoutRequestID'], 'CheckoutRequestID' => $body['CheckoutRequestID'],
        'ResultCode' => $cancelled ? '1032' : '0', 'ResultDesc' => $cancelled ? 'Request cancelled by user' : 'The service request is processed successfully.']);
}

return $answer(404, ['errorMessage' => 'Unknown path.']);
