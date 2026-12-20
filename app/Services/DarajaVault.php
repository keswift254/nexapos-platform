<?php

declare(strict_types=1);

namespace Platform\Services;

/**
 * Keeps a shop's own Safaricom Daraja keys (consumer key, consumer secret, passkey) encrypted in the database, so a copy
 * of the database (a backup, a dump) does not carry them in the clear. AES-256-GCM; the key is the config's
 * daraja_vault_key (base64 of 32 bytes) or, when that is empty, config/daraja_vault.key - created here, once, the first
 * time a shop saves keys. Losing that file only means the shops enter their keys again; it is never sent anywhere.
 */
final class DarajaVault
{
    private const PREFIX = 'v1:';

    private string $key;

    private function __construct(string $key)
    {
        $this->key = $key;
    }

    /** @throws \RuntimeException when no key can be read or made */
    public static function fromConfig(array $config, ?string $keyFile = null): self
    {
        $configured = trim((string) ($config['daraja_vault_key'] ?? ''));
        if ($configured !== '') {
            $key = base64_decode($configured, true);
            if ($key === false || strlen($key) !== 32) {
                throw new \RuntimeException('daraja_vault_key must be base64 of 32 bytes.');
            }
            return new self($key);
        }
        $keyFile ??= __DIR__ . '/../../config/daraja_vault.key';
        if (!is_file($keyFile)) {
            // 'x': only one request ever creates it; a second one racing it reads the first one's key below.
            $handle = @fopen($keyFile, 'x');
            if ($handle !== false) {
                fwrite($handle, random_bytes(32));
                fclose($handle);
                @chmod($keyFile, 0600);
            }
        }
        $key = @file_get_contents($keyFile);
        if (!is_string($key) || strlen($key) !== 32) {
            throw new \RuntimeException('The Daraja key store could not be read or created.');
        }
        return new self($key);
    }

    /** @param array<string,string> $secrets */
    public function seal(array $secrets): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(json_encode($secrets, JSON_THROW_ON_ERROR), 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new \RuntimeException('Could not encrypt the Daraja keys.');
        }
        return self::PREFIX . base64_encode($iv . $tag . $cipher);
    }

    /** @return array<string,string>|null null when it cannot be opened (another key, damaged) */
    public function open(?string $sealed): ?array
    {
        if ($sealed === null || !str_starts_with($sealed, self::PREFIX)) {
            return null;
        }
        $raw = base64_decode(substr($sealed, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        if ($plain === false) {
            return null;
        }
        $data = json_decode($plain, true);
        return is_array($data) ? array_map('strval', $data) : null;
    }
}
