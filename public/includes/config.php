<?php
// Sanctum Calendar - configuration, time helpers, settings, secret encryption.

if (!defined('CALENDAR_VERSION')) {
    define('CALENDAR_VERSION', '1.0.0');
}
if (!defined('CALENDAR_ROOT')) {
    define('CALENDAR_ROOT', dirname(__DIR__, 2));
}
if (!defined('CALENDAR_DB_PATH')) {
    $calEnvDb = getenv('CALENDAR_DB_PATH');
    define('CALENDAR_DB_PATH', ($calEnvDb !== false && $calEnvDb !== '') ? $calEnvDb : CALENDAR_ROOT . '/db/calendar.db');
}
if (!defined('CALENDAR_MIGRATIONS_DIR')) {
    define('CALENDAR_MIGRATIONS_DIR', CALENDAR_ROOT . '/tools/migrations');
}

function calUtcNow(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
}

/** Normalize any parseable date/time string to UTC `Y-m-d\TH:i:s\Z`; null if invalid. */
function calNormalizeIsoUtc(string $value, string $defaultTz = 'UTC'): ?string
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    try {
        $tz = calIsValidTimezone($defaultTz) ? new DateTimeZone($defaultTz) : new DateTimeZone('UTC');
        $dt = new DateTimeImmutable($value, $tz);
    } catch (Exception $e) {
        return null;
    }
    return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
}

function calIsValidTimezone(string $tz): bool
{
    return $tz !== '' && in_array($tz, DateTimeZone::listIdentifiers(), true);
}

function calGetSetting(string $key, ?string $default = null, ?PDO $db = null): ?string
{
    $db = $db ?? calGetDb();
    $stmt = $db->prepare('SELECT value FROM app_settings WHERE key = :k');
    $stmt->execute([':k' => $key]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false || $row['value'] === null) {
        return $default;
    }
    return (string)$row['value'];
}

function calSetSetting(string $key, ?string $value, ?int $userId = null, ?PDO $db = null): void
{
    $db = $db ?? calGetDb();
    $stmt = $db->prepare(
        'INSERT INTO app_settings (key, value, updated_by_user_id, updated_at) VALUES (:k, :v, :u, :t)
         ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_by_user_id = excluded.updated_by_user_id, updated_at = excluded.updated_at'
    );
    $stmt->execute([':k' => $key, ':v' => $value, ':u' => $userId, ':t' => calUtcNow()]);
}

/** 32-byte raw key from env CALENDAR_CRYPTO_KEY (any string, hashed) or generated + persisted in app_settings. */
function calCryptoKey(?PDO $db = null): string
{
    $env = getenv('CALENDAR_CRYPTO_KEY');
    if ($env !== false && $env !== '') {
        return hash('sha256', $env, true);
    }
    $stored = calGetSetting('app.crypto_key', null, $db);
    if ($stored === null || strlen($raw = (string)base64_decode($stored, true)) !== 32) {
        $raw = random_bytes(32);
        calSetSetting('app.crypto_key', base64_encode($raw), null, $db);
    }
    return $raw;
}

/** AES-256-GCM; returns "v1:" . base64(iv . tag . ciphertext). */
function calEncryptSecret(string $plaintext, ?PDO $db = null): string
{
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plaintext, 'aes-256-gcm', calCryptoKey($db), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if ($ct === false) {
        throw new RuntimeException('Encryption failed');
    }
    return 'v1:' . base64_encode($iv . $tag . $ct);
}

function calDecryptSecret(string $payload, ?PDO $db = null): ?string
{
    if (strncmp($payload, 'v1:', 3) !== 0) {
        return null;
    }
    $raw = base64_decode(substr($payload, 3), true);
    if ($raw === false || strlen($raw) < 28) {
        return null;
    }
    $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', calCryptoKey($db), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $pt === false ? null : $pt;
}
