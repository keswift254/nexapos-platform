<?php

declare(strict_types=1);

namespace Platform\Services;

use PDO;

/**
 * Settings > Payment Settings (app 2.1.16): a shop takes M-Pesa prompts through Paystack (as before), through its OWN
 * Safaricom Daraja keys, or has both on and picks one for the prompts. The apps (and the lite till) keep asking for a
 * prompt with charge_mobile_money and checking it with verify_transaction; the server sends it the shop's chosen way and
 * answers verify_transaction in Paystack's words either way, so every app version and the lite till work unchanged.
 *
 * Everything here that talks to Safaricom gets a DarajaClient from [$clientFor], so tests can stand one in.
 */
final class DarajaPayments
{
    /** Safaricom's own limit on one M-Pesa payment, in shillings. */
    public const MAX_SHILLINGS = 250000;

    /** A prompt still "sending" (no answer from Safaricom recorded) after this long is over. */
    private const SENDING_GIVE_UP_SECONDS = 120;

    /**
     * A prompt Safaricom still calls "under processing" after this long never reached the phone (a prompt on a phone
     * times out in about a minute): it is called failed, with NOT_DELIVERED, so the till can stop waiting. Safaricom's
     * own later "paid" still wins (see refresh), so no payment is lost.
     */
    private const WAITING_GIVE_UP_SECONDS = 180;
    public const NOT_DELIVERED = 'NODELIVERY';

    /** How often one prompt may be looked up with Safaricom's STK query. */
    private const QUERY_EVERY_SECONDS = 4;

    // ---- the shop's choices ------------------------------------------------------------------------------------------

    /** The shop's stored choices; defaults (Paystack only) when it has never saved any. */
    public static function options(PDO $pdo, int $shopId): array
    {
        $read = $pdo->prepare('SELECT * FROM shop_payment_options WHERE shop_id = ?');
        $read->execute([$shopId]);
        $row = $read->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'paystack_enabled' => (bool) ($row['paystack_enabled'] ?? true),
            'daraja_enabled' => (bool) ($row['daraja_enabled'] ?? false),
            'prompt_via' => (string) ($row['prompt_via'] ?? 'paystack'),
            'daraja_environment' => $row['daraja_environment'] ?? null,
            'daraja_type' => $row['daraja_type'] ?? null,
            'daraja_shortcode' => $row['daraja_shortcode'] ?? null,
            'daraja_party' => $row['daraja_party'] ?? null,
            'daraja_account' => $row['daraja_account'] ?? null,
            'daraja_secrets' => $row['daraja_secrets'] ?? null,
            'daraja_key_hint' => $row['daraja_key_hint'] ?? null,
            'daraja_checked_at' => $row['daraja_checked_at'] ?? null,
        ];
    }

    /** Whether the Daraja details are complete (keys saved, a shortcode, and a till number for a till). */
    public static function darajaReady(array $options): bool
    {
        return ($options['daraja_secrets'] ?? null) !== null
            && (string) ($options['daraja_shortcode'] ?? '') !== ''
            && (($options['daraja_type'] ?? '') === 'paybill' || (string) ($options['daraja_party'] ?? '') !== '');
    }

    /** Which way an M-Pesa prompt goes: 'paystack', 'daraja', or null when the shop has both turned off. */
    public static function promptRoute(array $options): ?string
    {
        $daraja = $options['daraja_enabled'] && self::darajaReady($options);
        if ($daraja && ($options['prompt_via'] === 'daraja' || !$options['paystack_enabled'])) {
            return 'daraja';
        }
        return $options['paystack_enabled'] ? 'paystack' : null;
    }

    /** What any device of the shop may see: never the keys, only the last 4 characters of the consumer key. */
    public static function publicView(array $options): array
    {
        return [
            'paystack_enabled' => $options['paystack_enabled'],
            'daraja_enabled' => $options['daraja_enabled'],
            'prompt_via' => self::promptRoute($options),
            'daraja' => [
                'configured' => self::darajaReady($options),
                'environment' => $options['daraja_environment'],
                'type' => $options['daraja_type'],
                'shortcode' => $options['daraja_shortcode'],
                'party' => $options['daraja_party'],
                'account' => $options['daraja_account'],
                'key_hint' => $options['daraja_key_hint'],
                'checked_at' => $options['daraja_checked_at'] === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($options['daraja_checked_at'] . ' UTC')),
            ],
        ];
    }

    /**
     * Saves what the shop's owner chose. [$body]: paystack_enabled, daraja_enabled, prompt_via (when both are on),
     * daraja {environment, type, shortcode, party, account, consumer_key, consumer_secret, passkey} when the Daraja
     * details are entered or changed (an empty key keeps the saved one), daraja_forget to remove the keys.
     * New or changed Daraja details are tried with Safaricom (an access token) before they are kept.
     * @param callable(array):DarajaClient $clientFor
     * @throws \InvalidArgumentException with the words to show
     */
    public static function save(PDO $pdo, int $shopId, int $clientId, array $body, DarajaVault $vault, callable $clientFor): array
    {
        $current = self::options($pdo, $shopId);
        $next = $current;
        foreach (['paystack_enabled', 'daraja_enabled'] as $flag) {
            if (array_key_exists($flag, $body)) {
                if (!is_bool($body[$flag])) {
                    throw new \InvalidArgumentException("$flag must be true or false.");
                }
                $next[$flag] = $body[$flag];
            }
        }

        if (($body['daraja_forget'] ?? false) === true) {
            foreach (['daraja_environment', 'daraja_type', 'daraja_shortcode', 'daraja_party', 'daraja_account', 'daraja_secrets', 'daraja_key_hint', 'daraja_checked_at'] as $field) {
                $next[$field] = null;
            }
            $next['daraja_enabled'] = false;
        } elseif (is_array($body['daraja'] ?? null)) {
            $next = self::withDaraja($next, $body['daraja'], $vault, $clientFor);
        } elseif (array_key_exists('daraja', $body)) {
            throw new \InvalidArgumentException('daraja must be an object.');
        }

        if ($next['daraja_enabled'] && !self::darajaReady($next)) {
            throw new \InvalidArgumentException('Enter the M-Pesa Daraja details first.');
        }
        if ($next['daraja_enabled'] && $next['paystack_enabled']) {
            $via = $body['prompt_via'] ?? $current['prompt_via'];
            if (!in_array($via, ['paystack', 'daraja'], true)) {
                throw new \InvalidArgumentException('Choose which one sends the M-Pesa prompts.');
            }
            $next['prompt_via'] = $via;
        } else {
            $next['prompt_via'] = $next['daraja_enabled'] ? 'daraja' : 'paystack';
        }

        $write = $pdo->prepare('
            INSERT INTO shop_payment_options (shop_id, paystack_enabled, daraja_enabled, prompt_via, daraja_environment, daraja_type,
                daraja_shortcode, daraja_party, daraja_account, daraja_secrets, daraja_key_hint, daraja_checked_at, updated_at, updated_by_client_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), ?)
            ON DUPLICATE KEY UPDATE paystack_enabled = VALUES(paystack_enabled), daraja_enabled = VALUES(daraja_enabled),
                prompt_via = VALUES(prompt_via), daraja_environment = VALUES(daraja_environment), daraja_type = VALUES(daraja_type),
                daraja_shortcode = VALUES(daraja_shortcode), daraja_party = VALUES(daraja_party), daraja_account = VALUES(daraja_account),
                daraja_secrets = VALUES(daraja_secrets), daraja_key_hint = VALUES(daraja_key_hint),
                daraja_checked_at = VALUES(daraja_checked_at), updated_at = VALUES(updated_at), updated_by_client_id = VALUES(updated_by_client_id)
        ');
        $write->execute([
            $shopId, $next['paystack_enabled'] ? 1 : 0, $next['daraja_enabled'] ? 1 : 0, $next['prompt_via'],
            $next['daraja_environment'], $next['daraja_type'], $next['daraja_shortcode'], $next['daraja_party'], $next['daraja_account'],
            $next['daraja_secrets'], $next['daraja_key_hint'], $next['daraja_checked_at'], $clientId,
        ]);
        return self::options($pdo, $shopId);
    }

    /** [$options] with the Daraja details from [$given], checked, and tried with Safaricom when anything changed. */
    private static function withDaraja(array $options, array $given, DarajaVault $vault, callable $clientFor): array
    {
        $environment = (string) ($given['environment'] ?? 'live');
        if (!in_array($environment, ['live', 'sandbox'], true)) {
            throw new \InvalidArgumentException('Choose live or sandbox.');
        }
        $type = (string) ($given['type'] ?? '');
        if (!in_array($type, ['till', 'paybill'], true)) {
            throw new \InvalidArgumentException('Choose Till (Buy Goods) or Paybill.');
        }
        $digits = static fn ($value): string => preg_replace('/\D/', '', (string) $value) ?? '';
        $shortcode = $digits($given['shortcode'] ?? '');
        if (strlen($shortcode) < 5 || strlen($shortcode) > 8) {
            throw new \InvalidArgumentException($type === 'till'
                ? 'Enter the store number (head office number) Safaricom gave the till - 5 to 8 digits.'
                : 'Enter the paybill number - 5 to 8 digits.');
        }
        $party = null;
        $account = null;
        if ($type === 'till') {
            $party = $digits($given['party'] ?? '');
            if (strlen($party) < 5 || strlen($party) > 8) {
                throw new \InvalidArgumentException('Enter the till number customers pay - 5 to 8 digits.');
            }
        } else {
            $account = trim((string) ($given['account'] ?? ''));
            if ($account !== '' && preg_match('/^[A-Za-z0-9 \-]{1,12}$/', $account) !== 1) {
                throw new \InvalidArgumentException('The account number can have up to 12 letters, numbers, spaces and dashes.');
            }
            $account = $account === '' ? null : $account;
        }

        $saved = $options['daraja_secrets'] === null ? [] : ($vault->open($options['daraja_secrets']) ?? []);
        $secrets = [];
        $names = ['consumer_key' => 'Consumer Key', 'consumer_secret' => 'Consumer Secret', 'passkey' => 'Passkey'];
        $newKeys = false;
        foreach ($names as $name => $label) {
            $value = trim((string) ($given[$name] ?? ''));
            if ($value !== '') {
                if (strlen($value) > 200 || preg_match('/^[\x21-\x7E]+$/', $value) !== 1) {
                    throw new \InvalidArgumentException("The $label does not look right. Copy it again from the Daraja portal.");
                }
                $secrets[$name] = $value;
                $newKeys = true;
            } elseif (($saved[$name] ?? '') !== '') {
                $secrets[$name] = $saved[$name];
            } else {
                throw new \InvalidArgumentException("Enter the $label from the Daraja portal.");
            }
        }

        $changed = $newKeys || $environment !== $options['daraja_environment'] || $type !== $options['daraja_type']
            || $shortcode !== $options['daraja_shortcode'] || $party !== $options['daraja_party'] || $account !== $options['daraja_account'];
        $options['daraja_environment'] = $environment;
        $options['daraja_type'] = $type;
        $options['daraja_shortcode'] = $shortcode;
        $options['daraja_party'] = $party;
        $options['daraja_account'] = $account;
        if ($changed) {
            $client = $clientFor(self::clientSettings($options, $secrets));
            if ($client->newToken() === null) {
                throw new \InvalidArgumentException('Safaricom did not accept this Consumer Key and Consumer Secret' . ($environment === 'live'
                    ? ' (are they the live app\'s keys, not the sandbox ones?).' : ' for the sandbox.') . ' Nothing was changed.');
            }
            $options['daraja_secrets'] = $vault->seal($secrets);
            $options['daraja_key_hint'] = substr($secrets['consumer_key'], -4);
            $options['daraja_checked_at'] = gmdate('Y-m-d H:i:s');
        }
        return $options;
    }

    /** The settings a DarajaClient needs, from the stored options and the opened keys. */
    public static function clientSettings(array $options, array $secrets): array
    {
        return [
            'environment' => $options['daraja_environment'],
            'type' => $options['daraja_type'],
            'shortcode' => $options['daraja_shortcode'],
            'party' => $options['daraja_party'],
            'account' => $options['daraja_account'],
            'consumer_key' => $secrets['consumer_key'] ?? '',
            'consumer_secret' => $secrets['consumer_secret'] ?? '',
            'passkey' => $secrets['passkey'] ?? '',
        ];
    }

    // ---- prompts -----------------------------------------------------------------------------------------------------

    /**
     * charge_mobile_money on the shop's own keys. Answers like Paystack's charge: {status: true, data: {status:
     * 'pay_offline', reference}} when the prompt is on the customer's phone, else {status: false, message} and an HTTP
     * error. Nothing is kept for a prompt that was not sent.
     * @param callable(array):DarajaClient $clientFor
     * @return array{0:int, 1:array} HTTP status and answer
     */
    public static function send(PDO $pdo, array $client, array $options, DarajaVault $vault, callable $clientFor, int $amountMinor, string $reference, string $phone, string $callbackBase): array
    {
        if ($amountMinor % 100 !== 0) {
            return [422, ['status' => false, 'message' => 'M-Pesa takes whole shillings. Make the total a whole number of shillings.']];
        }
        $shillings = intdiv($amountMinor, 100);
        if ($shillings < 1 || $shillings > self::MAX_SHILLINGS) {
            return [422, ['status' => false, 'message' => 'An M-Pesa payment must be between 1 and ' . number_format(self::MAX_SHILLINGS) . ' shillings.']];
        }
        $secrets = $vault->open($options['daraja_secrets']);
        if ($secrets === null) {
            return [422, ['status' => false, 'message' => 'Enter the M-Pesa Daraja keys again in Settings > Payment Settings.']];
        }
        $shopId = (int) $client['shop_id'];

        $recent = $pdo->prepare('SELECT COUNT(*) FROM daraja_payments WHERE client_id = ? AND created_at > (UTC_TIMESTAMP() - INTERVAL 10 MINUTE)');
        $recent->execute([$client['id']]);
        if ((int) $recent->fetchColumn() >= 12) {
            return [429, ['status' => false, 'message' => 'Too many payment requests from this device. Wait a few minutes and try again.']];
        }

        $existing = self::find($pdo, $shopId, $reference);
        if ($existing !== null) {
            $existing = self::refresh($pdo, $existing, $options, $vault, $clientFor, true);
            if ($existing['state'] === 'paid') {
                return [409, ['status' => false, 'message' => 'This sale is already paid.']];
            }
            if ($existing['state'] !== 'failed') {
                return [409, ['status' => false, 'message' => 'An M-Pesa prompt for this sale is already on the customer\'s phone.']];
            }
            $pdo->prepare('DELETE FROM daraja_payments WHERE id = ?')->execute([$existing['id']]);
        }

        $token = bin2hex(random_bytes(24));
        try {
            $pdo->prepare('INSERT INTO daraja_payments (shop_id, client_id, reference, amount_minor, phone, callback_token_hash, state, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, \'sending\', UTC_TIMESTAMP(), UTC_TIMESTAMP())')
                ->execute([$shopId, $client['id'], $reference, $amountMinor, $phone, hash('sha256', $token)]);
        } catch (\PDOException $e) {
            return [409, ['status' => false, 'message' => 'An M-Pesa prompt for this sale is already on the customer\'s phone.']];
        }
        $id = (int) $pdo->lastInsertId();
        $forget = static function () use ($pdo, $id): void {
            $pdo->prepare('DELETE FROM daraja_payments WHERE id = ?')->execute([$id]);
        };

        $daraja = $clientFor(self::clientSettings($options, $secrets));
        $accessToken = $daraja->newToken();
        if ($accessToken === null) {
            $forget();
            return [502, ['status' => false, 'message' => 'M-Pesa could not be reached just now, or Safaricom refused the shop\'s Daraja keys. Try again in a moment.']];
        }
        // Worded like the online shop's prompts, which Safaricom delivers: no words it refuses in callback addresses
        // (such as "mpesa"). The older daraja_callback/token address still works for prompts sent before.
        $callback = $callbackBase . (str_contains($callbackBase, '?') ? '&' : '?') . http_build_query(['action' => 'sale_pay_notice', 'k' => $token]);
        $sent = $daraja->prompt(ltrim($phone, '+'), $shillings, $reference, $callback, $accessToken);
        if (!$sent['ok']) {
            $forget();
            return [422, ['status' => false, 'message' => 'The M-Pesa prompt could not be sent' . ($sent['message'] !== '' ? ': ' . $sent['message'] : '.')]];
        }
        $pdo->prepare('UPDATE daraja_payments SET checkout_request_id = ?, state = \'waiting\', updated_at = UTC_TIMESTAMP() WHERE id = ?')
            ->execute([$sent['checkout_id'], $id]);
        return [200, ['status' => true, 'message' => 'The M-Pesa prompt was sent.', 'data' => ['status' => 'pay_offline', 'reference' => $reference, 'gateway' => 'daraja']]];
    }

    public static function find(PDO $pdo, int $shopId, string $reference): ?array
    {
        $read = $pdo->prepare('SELECT * FROM daraja_payments WHERE shop_id = ? AND reference = ?');
        $read->execute([$shopId, $reference]);
        return $read->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * A prompt that is not over yet, looked up with Safaricom (at most every few seconds, unless [$now]). Only Safaricom's
     * own answer to our query moves it to paid or failed.
     * @param callable(array):DarajaClient $clientFor
     */
    public static function refresh(PDO $pdo, array $row, array $options, DarajaVault $vault, callable $clientFor, bool $now = false, ?string $receipt = null): array
    {
        $gaveUp = $row['state'] === 'failed' && $row['result_code'] === self::NOT_DELIVERED;
        if (!in_array($row['state'], ['sending', 'waiting'], true) && !($gaveUp && $now)) {
            return $row;
        }
        $age = time() - (int) strtotime($row['created_at'] . ' UTC');
        if ($row['checkout_request_id'] === null) {
            if ($age >= self::SENDING_GIVE_UP_SECONDS) {
                return self::settle($pdo, $row, 'failed', '', 'The M-Pesa prompt was not sent.', null);
            }
            return $row;
        }
        $lastQuery = $row['last_query_at'] === null ? null : (int) strtotime($row['last_query_at'] . ' UTC');
        if (!$now && $lastQuery !== null && time() - $lastQuery < self::QUERY_EVERY_SECONDS) {
            return $row;
        }
        $pdo->prepare('UPDATE daraja_payments SET last_query_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$row['id']]);
        $secrets = $vault->open($options['daraja_secrets']);
        if ($secrets === null) {
            return $row;
        }
        $daraja = $clientFor(self::clientSettings($options, $secrets));
        $accessToken = $daraja->newToken();
        if ($accessToken === null) {
            return $row;
        }
        $answer = $daraja->query((string) $row['checkout_request_id'], $accessToken);
        if ($gaveUp) {
            // Only Safaricom's "paid" changes a prompt we stopped waiting for.
            return $answer['state'] === 'paid' ? self::settle($pdo, $row, 'paid', $answer['code'], $answer['message'], $receipt) : $row;
        }
        if ($answer['state'] === 'paid' || $answer['state'] === 'failed') {
            return self::settle($pdo, $row, $answer['state'], $answer['code'], $answer['message'], $answer['state'] === 'paid' ? $receipt : null);
        }
        if ($age >= self::WAITING_GIVE_UP_SECONDS) {
            return self::settle($pdo, $row, 'failed', self::NOT_DELIVERED,
                'Safaricom did not put the M-Pesa prompt on the phone. Check the number and try again; if it keeps happening, check the shop\'s Daraja details.', null);
        }
        return $row;
    }

    private static function settle(PDO $pdo, array $row, string $state, string $code, string $message, ?string $receipt): array
    {
        $receipt = $receipt === null ? null : substr(preg_replace('/[^A-Z0-9]/', '', strtoupper($receipt)) ?? '', 0, 30);
        $pdo->prepare('UPDATE daraja_payments SET state = ?, result_code = ?, result_desc = ?, receipt = COALESCE(?, receipt), updated_at = UTC_TIMESTAMP()
            WHERE id = ? AND (state IN (\'sending\', \'waiting\') OR (state = \'failed\' AND result_code = ? AND ? = \'paid\'))')
            ->execute([$state, $code === '' ? null : $code, $message === '' ? null : substr($message, 0, 255), $receipt === '' ? null : $receipt, $row['id'], self::NOT_DELIVERED, $state]);
        $read = $pdo->prepare('SELECT * FROM daraja_payments WHERE id = ?');
        $read->execute([$row['id']]);
        return $read->fetch(PDO::FETCH_ASSOC) ?: $row;
    }

    /** verify_transaction's answer for a Daraja prompt, in Paystack's words (success / failed / ongoing). */
    public static function verifyAnswer(array $row): array
    {
        $status = ['paid' => 'success', 'failed' => 'failed'][$row['state']] ?? 'ongoing';
        $message = match ($status) {
            'success' => 'Payment received.',
            'failed' => (string) ($row['result_desc'] ?? '') !== '' ? (string) $row['result_desc'] : 'The M-Pesa payment did not go through.',
            default => 'Waiting for the customer to enter their M-Pesa PIN.',
        };
        return [
            'status' => true,
            'message' => $message,
            'data' => [
                'status' => $status,
                'reference' => $row['reference'],
                'amount' => (int) $row['amount_minor'],
                'currency' => 'KES',
                'gateway' => 'daraja',
                'gateway_response' => $message,
                'receipt' => $row['receipt'],
            ],
        ];
    }

    /**
     * Safaricom's callback for the prompt whose token is [$token]: never trusted on its own - it only makes us ask
     * Safaricom now. The receipt number it carries is kept only when our own query says the prompt was paid.
     * @param callable(array):DarajaClient $clientFor
     */
    public static function callback(PDO $pdo, string $token, array $body, DarajaVault $vault, callable $clientFor): void
    {
        if ($token === '' || strlen($token) > 100) {
            return;
        }
        $read = $pdo->prepare('SELECT * FROM daraja_payments WHERE callback_token_hash = ?');
        $read->execute([hash('sha256', $token)]);
        $row = $read->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }
        $result = $body['Body']['stkCallback'] ?? null;
        if (!is_array($result) || (string) ($result['CheckoutRequestID'] ?? '') !== (string) $row['checkout_request_id']) {
            return;
        }
        $receipt = null;
        foreach ($result['CallbackMetadata']['Item'] ?? [] as $item) {
            if (is_array($item) && ($item['Name'] ?? '') === 'MpesaReceiptNumber' && is_scalar($item['Value'] ?? null)) {
                $receipt = (string) $item['Value'];
            }
        }
        if ($row['state'] === 'paid') {
            // Already confirmed by our own query (a poll got there first): only the receipt number is new.
            if ($receipt !== null && $row['receipt'] === null && (string) ($result['ResultCode'] ?? '') === '0') {
                $clean = substr(preg_replace('/[^A-Z0-9]/', '', strtoupper($receipt)) ?? '', 0, 30);
                $pdo->prepare('UPDATE daraja_payments SET receipt = ? WHERE id = ? AND receipt IS NULL')->execute([$clean === '' ? null : $clean, $row['id']]);
            }
            return;
        }
        self::refresh($pdo, $row, self::options($pdo, (int) $row['shop_id']), $vault, $clientFor, true, $receipt);
    }
}
