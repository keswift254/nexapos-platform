<?php

// paystack_secret_key must come from platform.local.php (gitignored) -
// never hardcode a real key here. Use a TEST-mode key (sk_test_...)
// until the verification checklist in docs/ has been run end-to-end.
$config = [
    'paystack_api_base' => getenv('PLATFORM_PAYSTACK_API_BASE') ?: 'https://api.paystack.co',
    'paystack_secret_key' => getenv('PLATFORM_PAYSTACK_SECRET_KEY') ?: '',
    // NexaPOS commission is zero; initialization also overrides older subaccount splits.
    'default_percentage_charge' => 0.0,
    'paystack_connect_timeout' => (int) (getenv('PLATFORM_PAYSTACK_CONNECT_TIMEOUT') ?: 25),
    'paystack_timeout' => (int) (getenv('PLATFORM_PAYSTACK_TIMEOUT') ?: 60),
    // How long a generate_invite code stays redeemable via join_shop.
    'sync_invite_expiry_minutes' => (int) (getenv('PLATFORM_SYNC_INVITE_EXPIRY_MINUTES') ?: 15),
    // Temporary hard ceiling for pre-batching app releases. Current
    // clients send 200; lower this to 200 after those releases dominate.
    'sync_legacy_batch_limit' => (int) (getenv('PLATFORM_SYNC_LEGACY_BATCH_LIMIT') ?: 1000),
    'sync_request_payload_limit_bytes' => (int) (getenv('PLATFORM_SYNC_REQUEST_LIMIT_BYTES') ?: 16777216),
    'sync_history_retention_days' => (int) (getenv('PLATFORM_SYNC_HISTORY_RETENTION_DAYS') ?: 90),
    'join_attempt_retention_days' => (int) (getenv('PLATFORM_JOIN_ATTEMPT_RETENTION_DAYS') ?: 7),
    // register_device needs no account, and each new device creates a shop: at most this many new ones per network
    // address, and in all, per hour (a shop setting up its tills does a handful; mobile networks share addresses).
    'registrations_per_ip_per_hour' => (int) (getenv('PLATFORM_REGISTRATIONS_PER_IP_PER_HOUR') ?: 30),
    'registrations_per_hour' => (int) (getenv('PLATFORM_REGISTRATIONS_PER_HOUR') ?: 600),
    // wrong admin secrets one network address may send in 15 minutes before it is refused (requireAdmin)
    'admin_failures_per_ip' => (int) (getenv('PLATFORM_ADMIN_FAILURES_PER_IP') ?: 10),
    // Where the sync server asks what licenses its shops' devices hold (LicenseCheck), and the secret it asks with
    // (empty: the admin secret, the same value both servers have today).
    'license_api_url' => getenv('PLATFORM_LICENSE_API_URL') ?: 'https://license.nexapos.cc/index.php',
    'license_api_secret' => getenv('PLATFORM_LICENSE_API_SECRET') ?: '',
    'license_check_timeout' => (int) (getenv('PLATFORM_LICENSE_CHECK_TIMEOUT') ?: 15),
    // A shop's license is checked again when it is older than this (client_status, report_shop_license; and every
    // night with the maintenance run).
    'license_check_max_age_hours' => (int) (getenv('PLATFORM_LICENSE_CHECK_MAX_AGE_HOURS') ?: 6),
    'invite_retention_days' => (int) (getenv('PLATFORM_INVITE_RETENTION_DAYS') ?: 30),
    'maintenance_batch_size' => (int) (getenv('PLATFORM_MAINTENANCE_BATCH_SIZE') ?: 1000),
    'maintenance_max_batches' => (int) (getenv('PLATFORM_MAINTENANCE_MAX_BATCHES') ?: 10),
    // Gates list_all_devices (the cross-shop admin device dashboard) -
    // same value as nexapos_license's admin_secret by the user's own
    // choice, but a separate env var, so each service still owns its
    // own config independently. Never hardcode a real value here.
    'admin_secret' => getenv('PLATFORM_ADMIN_SECRET') ?: '',
    // Set in the private platform.local.php after creating the mailbox in
    // DirectAdmin. An empty address keeps ticket email disabled.
    'support_email_from' => getenv('PLATFORM_SUPPORT_EMAIL_FROM') ?: '',
    // Authenticated SMTP for ticket emails. The hosting account is not allowed to use the
    // server's local sendmail (PHP mail() fails), so production sends through a real
    // mailbox: put host/user/pass in the private config/support.local.php. Left empty,
    // the old mail() path is used (local development and tests).
    'support_smtp' => [
        'host' => getenv('PLATFORM_SUPPORT_SMTP_HOST') ?: '',
        'port' => (int) (getenv('PLATFORM_SUPPORT_SMTP_PORT') ?: 0),
        'secure' => getenv('PLATFORM_SUPPORT_SMTP_SECURE') ?: 'tls',
        'user' => getenv('PLATFORM_SUPPORT_SMTP_USER') ?: '',
        'pass' => getenv('PLATFORM_SUPPORT_SMTP_PASS') ?: '',
    ],
    // Browser-hosted admin dashboard origins. Flutter/curl requests do
    // not send Origin and are unaffected by CORS.
    'cors_allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', getenv('PLATFORM_CORS_ALLOWED_ORIGINS') ?: 'https://license.nexapos.cc,https://keswift254.github.io,https://nexapos.cc,https://www.nexapos.cc')
    ))),
    // IntaSend collection (M-Pesa STK push into a per-shop wallet) - see
    // IntaSendClient's class doc. Use sandbox.intasend.com and
    // ISSecretKey_test.../ISPubKey_test... keys until verified end-to-end;
    // never hardcode real values here.
    'intasend_api_base' => getenv('PLATFORM_INTASEND_API_BASE') ?: 'https://sandbox.intasend.com/api/v1',
    'intasend_secret_key' => getenv('PLATFORM_INTASEND_SECRET_KEY') ?: '',
    'intasend_publishable_key' => getenv('PLATFORM_INTASEND_PUBLISHABLE_KEY') ?: '',
    // Shared secret configured in the IntaSend dashboard's webhook setup
    // screen - IntaSend echoes it back in every webhook payload's
    // `challenge` field since it doesn't sign webhooks with an HMAC the
    // way Paystack does. Never hardcode a real value here.
    'intasend_webhook_challenge' => getenv('PLATFORM_INTASEND_WEBHOOK_CHALLENGE') ?: '',
    'intasend_connect_timeout' => (int) (getenv('PLATFORM_INTASEND_CONNECT_TIMEOUT') ?: 25),
    'intasend_timeout' => (int) (getenv('PLATFORM_INTASEND_TIMEOUT') ?: 60),
    // M-Pesa prompts on a shop's OWN Safaricom Daraja keys (app 2.1.16, Settings > Payment Settings). Safaricom calls
    // back to this address (with a per-payment token); the answer is only ever trusted from our own STK query.
    'public_url' => getenv('PLATFORM_PUBLIC_URL') ?: 'https://sync.nexapos.cc/index.php',
    // Empty: Safaricom's own address for the shop's chosen environment (live or sandbox). Tests point it at a stand-in.
    'daraja_api_base' => getenv('PLATFORM_DARAJA_API_BASE') ?: '',
    // The key a shop's Daraja keys are encrypted with (base64 of 32 bytes). Empty: config/daraja_vault.key, which the
    // server creates the first time a shop saves keys (see DarajaVault). Never commit either.
    'daraja_vault_key' => getenv('PLATFORM_DARAJA_VAULT_KEY') ?: '',
];

$localConfig = __DIR__ . '/platform.local.php';
if (getenv('NEXAPOS_IGNORE_LOCAL_CONFIG') !== '1' && is_file($localConfig)) {
    $config = array_replace_recursive($config, require $localConfig);
}

// Optional separate support settings avoid editing payment credentials.
$supportConfig = __DIR__ . '/support.local.php';
if (getenv('NEXAPOS_IGNORE_LOCAL_CONFIG') !== '1' && is_file($supportConfig)) {
    $support = require $supportConfig;
    $config['support_email_from'] = (string) ($support['support_email_from'] ?? $config['support_email_from']);
    foreach (['host', 'port', 'secure', 'user', 'pass', 'verify_peer', 'timeout'] as $key) {
        if (array_key_exists('smtp_' . $key, $support)) {
            $config['support_smtp'][$key] = $support['smtp_' . $key];
        }
    }
}

return $config;
