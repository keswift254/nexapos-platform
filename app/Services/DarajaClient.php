<?php

declare(strict_types=1);

namespace Platform\Services;

/**
 * Safaricom's Daraja API on a SHOP'S OWN keys (app 2.1.16, Settings > Payment Settings): the M-Pesa PIN prompt ("STK
 * push") on the customer's phone, paid straight into the shop's own till or paybill - no Paystack in between. Raw curl,
 * like PaystackClient; the same calls as the licence server's Daraja class (the nexapos.cc shop), here per shop.
 *
 * Settings: environment ('live' | 'sandbox'), type ('till' | 'paybill'), shortcode (for a till: the store / head office
 * number Daraja gives it; for a paybill: the paybill number), party (the till number customers pay; a paybill pays its
 * own shortcode), account (a paybill's account number; empty: the sale's own number), consumer_key, consumer_secret,
 * passkey. base_url replaces Safaricom's address (tests).
 *
 * Nothing Safaricom's callback says is trusted on its own: a payment counts only when Safaricom answers our own question
 * (the STK query) that this exact prompt was paid.
 */
final class DarajaClient
{
    private string $key;
    private string $secret;
    private string $passkey;
    private string $shortcode;
    private string $type;
    private string $party;
    private string $account;
    private string $baseUrl;

    public function __construct(array $settings)
    {
        $this->key = trim((string) ($settings['consumer_key'] ?? ''));
        $this->secret = trim((string) ($settings['consumer_secret'] ?? ''));
        $this->passkey = trim((string) ($settings['passkey'] ?? ''));
        $this->shortcode = self::digits($settings['shortcode'] ?? '');
        $this->type = ($settings['type'] ?? '') === 'paybill' ? 'paybill' : 'till';
        $this->party = $this->type === 'paybill' ? $this->shortcode : self::digits($settings['party'] ?? '');
        $this->account = substr(trim((string) preg_replace('/[^A-Za-z0-9 \-]/', '', (string) ($settings['account'] ?? ''))), 0, 12);
        $base = trim((string) ($settings['base_url'] ?? ''));
        if ($base === '') {
            $base = ($settings['environment'] ?? 'live') === 'sandbox' ? 'https://sandbox.safaricom.co.ke' : 'https://api.safaricom.co.ke';
        }
        $this->baseUrl = rtrim($base, '/');
    }

    private static function digits($value): string
    {
        return preg_replace('/\D/', '', (string) $value) ?? '';
    }

    /** Kenya time, as Daraja wants it in the password and timestamp. */
    private static function timestamp(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Africa/Nairobi')))->format('YmdHis');
    }

    /** A fresh access token (they last an hour); null when Safaricom cannot be reached or refuses the keys. */
    public function newToken(): ?string
    {
        $ch = curl_init($this->baseUrl . '/oauth/v1/generate?grant_type=client_credentials');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Basic ' . base64_encode($this->key . ':' . $this->secret), 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if ($status !== 200 || !is_array($data) || !is_string($data['access_token'] ?? null) || $data['access_token'] === '') {
            error_log('[nexapos_platform] Daraja token refused (HTTP ' . $status . ').');
            return null;
        }
        return $data['access_token'];
    }

    /**
     * Ask for the M-Pesa PIN prompt on [$phone] (254XXXXXXXXX) for [$shillings] (whole shillings).
     * @return array{ok:bool, checkout_id?:string, message:string}
     */
    public function prompt(string $phone, int $shillings, string $reference, string $callbackUrl, string $token): array
    {
        $time = self::timestamp();
        [$status, $data] = $this->call('/mpesa/stkpush/v1/processrequest', [
            'BusinessShortCode' => $this->shortcode,
            'Password' => base64_encode($this->shortcode . $this->passkey . $time),
            'Timestamp' => $time,
            'TransactionType' => $this->type === 'paybill' ? 'CustomerPayBillOnline' : 'CustomerBuyGoodsOnline',
            'Amount' => $shillings,
            'PartyA' => $phone,
            'PartyB' => $this->party,
            'PhoneNumber' => $phone,
            'CallBackURL' => $callbackUrl,
            // Letters and numbers only, as the online shop sends them (its prompts reach the phone): a sale number's
            // dashes are dropped. A paybill keeps the account the shop entered.
            'AccountReference' => $this->account !== '' ? $this->account : self::plainReference($reference),
            'TransactionDesc' => 'Sale',
        ], $token);
        if ($status === 200 && (string) ($data['ResponseCode'] ?? '') === '0' && is_string($data['CheckoutRequestID'] ?? null) && $data['CheckoutRequestID'] !== '') {
            return ['ok' => true, 'checkout_id' => $data['CheckoutRequestID'], 'message' => (string) ($data['CustomerMessage'] ?? '')];
        }
        error_log('[nexapos_platform] Daraja prompt refused (HTTP ' . $status . ', ' . substr((string) ($data['errorCode'] ?? $data['ResponseCode'] ?? ''), 0, 40) . ')');
        return ['ok' => false, 'message' => substr((string) ($data['errorMessage'] ?? $data['ResponseDescription'] ?? 'M-Pesa did not accept the request.'), 0, 200)];
    }

    /** [$reference] as letters and digits only, at most 12 (Safaricom's AccountReference); "Sale" if nothing is left. */
    public static function plainReference(string $reference): string
    {
        $plain = substr(preg_replace('/[^A-Za-z0-9]/', '', $reference) ?? '', 0, 12);
        return $plain === '' ? 'Sale' : $plain;
    }

    /** Safaricom's "not over yet" answers to a query: ResultCode 4999, or a description saying it is still being processed. */
    public static function stillProcessing(string $resultCode, string $resultDesc): bool
    {
        return $resultCode === '4999' || preg_match('/(still|being)\s+(under\s+)?process/i', $resultDesc) === 1;
    }

    /**
     * Ask Safaricom how a prompt ended. state: paid | failed (cancelled, wrong PIN, no money, timed out...) | waiting
     * (still on the customer's phone) | unknown (no answer now - ask again later).
     * @return array{state:string, code:string, message:string}
     */
    public function query(string $checkoutId, string $token): array
    {
        $time = self::timestamp();
        [$status, $data] = $this->call('/mpesa/stkpushquery/v1/query', [
            'BusinessShortCode' => $this->shortcode,
            'Password' => base64_encode($this->shortcode . $this->passkey . $time),
            'Timestamp' => $time,
            'CheckoutRequestID' => $checkoutId,
        ], $token);
        $result = $data['ResultCode'] ?? null;
        if ($status === 200 && $result !== null && (string) ($data['ResponseCode'] ?? '0') === '0') {
            $result = (string) $result;
            // Safaricom's live system answers a prompt that is still on its way or on the customer's phone with
            // ResultCode 4999 "The transaction is still under processing" (its test system uses errorCode 500.001.1001,
            // below). That is not an answer from the customer: keep waiting.
            if (self::stillProcessing($result, (string) ($data['ResultDesc'] ?? ''))) {
                return ['state' => 'waiting', 'code' => '', 'message' => ''];
            }
            return ['state' => $result === '0' ? 'paid' : 'failed', 'code' => $result, 'message' => substr((string) ($data['ResultDesc'] ?? ''), 0, 200)];
        }
        // "The transaction is being processed": the customer has not answered the prompt yet
        if ((string) ($data['errorCode'] ?? '') === '500.001.1001') {
            return ['state' => 'waiting', 'code' => '', 'message' => ''];
        }
        return ['state' => 'unknown', 'code' => substr((string) ($data['errorCode'] ?? ''), 0, 12), 'message' => substr((string) ($data['errorMessage'] ?? ''), 0, 200)];
    }

    /** @return array{0:int, 1:array} */
    private function call(string $path, array $body, string $token): array
    {
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 30,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return [$status, is_array($data) ? $data : []];
    }
}
