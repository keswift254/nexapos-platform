<?php
// A stand-in for the license server's license_status and license_paid_email actions, for
// tests/integration/license_check.php and shop_signin.php.
// What it answers comes from the JSON file named by FAKE_LICENSE_STATE, which the test writes:
//   {"devices": {"<device id>": {"state": "active", "valid_until": null, "never_expires": true, "licenses": 1}, ...},
//    "fail": false, "calls": 0}
// A device not listed is "none"; "fail": true answers 500. Every request counts in "calls".
// Run: FAKE_LICENSE_STATE=/tmp/licenses.json php -S 127.0.0.1:8092 tests/integration/fake_license_router.php
declare(strict_types=1);

$stateFile = getenv('FAKE_LICENSE_STATE') ?: sys_get_temp_dir() . '/nexapos-fake-licenses.json';
$secret = getenv('FAKE_LICENSE_SECRET') ?: (getenv('PLATFORM_ADMIN_SECRET') ?: 'integration-admin');
header('Content-Type: application/json');
$state = is_file($stateFile) ? (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];
$state['calls'] = (int) ($state['calls'] ?? 0) + 1;
file_put_contents($stateFile, json_encode($state));

$action = (string) ($_GET['action'] ?? '');
if (!in_array($action, ['license_status', 'license_paid_email'], true) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Unknown action.']);
    return true;
}
$given = $_SERVER['HTTP_X_ADMIN_SECRET'] ?? '';
if (!hash_equals($secret, (string) $given)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Invalid or missing admin secret.']);
    return true;
}
if (($state['fail'] ?? false) === true) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error.']);
    return true;
}
$ids = json_decode((string) file_get_contents('php://input'), true)['device_ids'] ?? [];
if ($action === 'license_paid_email') {
    // {"paid_emails": {"<device id>": {"email": "...", "proven": true}}}: only the devices listed are answered.
    $state['paid_calls'] = (int) ($state['paid_calls'] ?? 0) + 1;
    file_put_contents($stateFile, json_encode($state));
    $devices = [];
    foreach ($ids as $id) {
        if (isset($state['paid_emails'][$id])) {
            $devices[$id] = $state['paid_emails'][$id];
        }
    }
    echo json_encode(['success' => true, 'devices' => (object) $devices]);
    return true;
}
$devices = [];
foreach ($ids as $id) {
    $devices[$id] = $state['devices'][$id] ?? ['state' => 'none', 'valid_until' => null, 'never_expires' => false, 'licenses' => 0];
}
echo json_encode(['success' => true, 'checked_at' => gmdate('Y-m-d H:i:s'), 'devices' => $devices]);
return true;
