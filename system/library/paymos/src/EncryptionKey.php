<?php

declare(strict_types=1);

namespace PaymosOpenCart;

use Paymos\Plugin\AesGcmEnvelope;

/**
 * Installation master key resolution for OpenCart 4.0.2.0–4.1.0.4.
 *
 * OpenCart 4.1.0.0 removed the `config_encryption` setting. Credentials and
 * connect state are encrypted with a dedicated 32-byte random key stored in
 * `DIR_STORAGE . 'paymos.key'` (outside the database and webroot), combined
 * via HKDF with DB_PASSWORD when defined. If `DIR_STORAGE` is unavailable or
 * not writable, falls back cleanly to HKDF(DB_PASSWORD, DB_DATABASE).
 * Legacy OpenCart 4.0.2.x envelopes sealed with `config_encryption` remain
 * readable as a fallback and are re-sealed with the primary key on save.
 */
final class EncryptionKey
{
    private const KEY_FILENAME = 'paymos.key';
    private const STORAGE_HKDF_INFO = 'paymos-opencart-storage-key-v1';
    private const DB_FALLBACK_HKDF_INFO = 'paymos-opencart-db-fallback-v1';

    /** @var array{storage_dir: ?string, db_password: ?string, db_database: ?string}|null */
    private static $testEnv = null;

    public static function resetForTests(): void
    {
        self::$testEnv = null;
    }

    public static function useEnvironmentForTests(?string $storageDir, ?string $dbPassword = null, ?string $dbDatabase = null): void
    {
        self::$testEnv = array(
            'storage_dir' => $storageDir,
            'db_password' => $dbPassword,
            'db_database' => $dbDatabase,
        );
    }

    public static function resolveForWrite(?string $legacyKey = null): string
    {
        $key = self::resolveInternal($legacyKey, true);
        if ($key === '') {
            throw new \RuntimeException('OpenCart encryption key is not configured.');
        }
        return $key;
    }

    public static function resolveForRead(?string $legacyKey = null): string
    {
        return self::resolveInternal($legacyKey, false);
    }

    /**
     * @return array<string, mixed>
     */
    public static function openEnvelope(
        string $encoded,
        string $aad,
        string $primaryKey,
        string $legacyKey = '',
        ?bool &$usedLegacy = null
    ): array {
        $usedLegacy = false;
        $primaryKey = trim($primaryKey);
        $legacyKey = trim($legacyKey);

        if ($primaryKey !== '') {
            try {
                return AesGcmEnvelope::open($encoded, $primaryKey, $aad);
            } catch (\RuntimeException $primaryError) {
                if ($legacyKey !== '' && !hash_equals($primaryKey, $legacyKey)) {
                    $payload = AesGcmEnvelope::open($encoded, $legacyKey, $aad);
                    $usedLegacy = true;
                    return $payload;
                }
                throw $primaryError;
            }
        }

        if ($legacyKey !== '') {
            $payload = AesGcmEnvelope::open($encoded, $legacyKey, $aad);
            $usedLegacy = true;
            return $payload;
        }

        throw new \RuntimeException('Paymos encryption key material is not configured.');
    }

    public static function migrateEnvelopeIfNeeded(string $encoded, string $aad, ?string $legacyKey = null): string
    {
        $encoded = trim($encoded);
        if ($encoded === '') {
            return '';
        }
        $primary = self::resolveForWrite($legacyKey);
        $legacy = trim((string) $legacyKey);
        $usedLegacy = false;
        $payload = self::openEnvelope($encoded, $aad, $primary, $legacy, $usedLegacy);
        if ($usedLegacy && !hash_equals($primary, $legacy)) {
            return AesGcmEnvelope::seal($payload, $primary, $aad);
        }
        return $encoded;
    }

    private static function resolveInternal(?string $legacyKey, bool $createIfMissing): string
    {
        $storageDir = self::storageDir();
        $dbPassword = self::dbPassword();
        $dbDatabase = self::dbDatabase();

        if ($storageDir !== '') {
            $fileSecret = self::readOrCreateStorageKey($storageDir, $createIfMissing);
            if ($fileSecret !== '') {
                return bin2hex(hash_hkdf('sha256', $fileSecret, 32, self::STORAGE_HKDF_INFO . '|' . $dbPassword));
            }
        }

        if ($dbPassword !== '' || $dbDatabase !== '') {
            return bin2hex(hash_hkdf('sha256', $dbPassword . "\0" . $dbDatabase, 32, self::DB_FALLBACK_HKDF_INFO));
        }

        return trim((string) $legacyKey);
    }

    private static function readOrCreateStorageKey(string $storageDir, bool $createIfMissing): string
    {
        $dir = rtrim($storageDir, '/\\');
        if ($dir === '' || !is_dir($dir)) {
            return '';
        }

        $keyPath = $dir . DIRECTORY_SEPARATOR . self::KEY_FILENAME;
        $existing = self::readValidKeyFile($keyPath);
        if ($existing !== '') {
            return $existing;
        }

        if (!$createIfMissing || !is_writable($dir)) {
            return '';
        }

        $secret = bin2hex(random_bytes(32));
        $tmpPath = $dir . DIRECTORY_SEPARATOR . '.' . self::KEY_FILENAME . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $handle = @fopen($tmpPath, 'xb');
        if ($handle === false) {
            return self::readValidKeyFile($keyPath);
        }

        try {
            @chmod($tmpPath, 0600);
            $written = @fwrite($handle, $secret);
            @fflush($handle);
            @fclose($handle);
            $handle = false;

            if ($written !== strlen($secret)) {
                @unlink($tmpPath);
                return self::readValidKeyFile($keyPath);
            }

            // Atomic non-overwriting install: if another process raced us and
            // created paymos.key first, link() fails and we read their key.
            if (@link($tmpPath, $keyPath)) {
                @unlink($tmpPath);
                @chmod($keyPath, 0600);
                return $secret;
            }

            $raced = self::readValidKeyFile($keyPath);
            if ($raced !== '') {
                @unlink($tmpPath);
                return $raced;
            }

            // Filesystems without hardlink support fall back to atomic rename.
            if (@rename($tmpPath, $keyPath)) {
                @chmod($keyPath, 0600);
                return $secret;
            }

            @unlink($tmpPath);
            return self::readValidKeyFile($keyPath);
        } catch (\Throwable $e) {
            if (is_resource($handle)) {
                @fclose($handle);
            }
            @unlink($tmpPath);
            return self::readValidKeyFile($keyPath);
        }
    }

    private static function readValidKeyFile(string $keyPath): string
    {
        if (!is_file($keyPath) || !is_readable($keyPath)) {
            return '';
        }
        $contents = @file_get_contents($keyPath);
        if (!is_string($contents)) {
            return '';
        }
        $trimmed = trim($contents);
        return strlen($trimmed) >= 32 ? $trimmed : '';
    }

    private static function storageDir(): string
    {
        if (self::$testEnv !== null) {
            return trim((string) (self::$testEnv['storage_dir'] ?? ''));
        }
        return defined('DIR_STORAGE') ? trim((string) constant('DIR_STORAGE')) : '';
    }

    private static function dbPassword(): string
    {
        if (self::$testEnv !== null) {
            return (string) (self::$testEnv['db_password'] ?? '');
        }
        return defined('DB_PASSWORD') ? (string) constant('DB_PASSWORD') : '';
    }

    private static function dbDatabase(): string
    {
        if (self::$testEnv !== null) {
            return (string) (self::$testEnv['db_database'] ?? '');
        }
        return defined('DB_DATABASE') ? (string) constant('DB_DATABASE') : '';
    }
}
