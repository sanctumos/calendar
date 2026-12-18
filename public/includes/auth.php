<?php
// Sanctum Calendar - sessions, users, password auth, API keys.

require_once __DIR__ . '/database.php';

const CAL_API_KEY_PATTERN = '/^cal_[0-9a-f]{48}$/';

/** Test hook: when set, sessions are plain arrays (no headers/cookies) and API responses throw instead of exit. */
function calTestMode(): bool
{
    return !empty($GLOBALS['__cal_test_mode']);
}

function calIsHttps(): bool
{
    $https = strtolower((string)($_SERVER['HTTPS'] ?? ''));
    if ($https !== '' && $https !== 'off') {
        return true;
    }
    return strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function calStartSession(): void
{
    if (calTestMode()) {
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            $_SESSION = [];
        }
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_cache_limiter(''); // keep our own Cache-Control: no-store
    session_name('cal_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => calIsHttps(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_start();
}

// ---------------------------------------------------------------- users

/** Strip secrets and normalise types. Never exposes password_hash. */
function calSanitizeUserRow(array $row): array
{
    return [
        'id' => (int)$row['id'],
        'username' => (string)$row['username'],
        'email' => (string)$row['email'],
        'role' => (string)$row['role'],
        'account_type' => (string)$row['account_type'],
        'timezone' => (string)$row['timezone'],
        'skin_slug' => $row['skin_slug'] ?? null,
        'is_active' => (bool)$row['is_active'],
        'must_change_password' => (bool)($row['must_change_password'] ?? false),
        'created_at' => (string)$row['created_at'],
        'updated_at' => (string)$row['updated_at'],
    ];
}

/** Raw row (includes password_hash) - internal use only. */
function calFetchUserRow(string $where, array $params, ?PDO $db): ?array
{
    $db = $db ?? calGetDb();
    $stmt = $db->prepare("SELECT * FROM users WHERE $where LIMIT 1");
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function calGetUserById(int $id, ?PDO $db = null): ?array
{
    $row = calFetchUserRow('id = :v', [':v' => $id], $db);
    return $row === null ? null : calSanitizeUserRow($row);
}

/** Matches username or email, case-insensitively. */
function calGetUserByUsername(string $username, ?PDO $db = null): ?array
{
    $row = calFetchUserRow('lower(username) = lower(:v) OR lower(email) = lower(:v)', [':v' => $username], $db);
    return $row === null ? null : calSanitizeUserRow($row);
}

/** @return list<array<string,mixed>> */
function calListUsers(array $filters = [], ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    $where = [];
    $params = [];
    if (empty($filters['include_inactive'])) {
        $where[] = 'is_active = 1';
    }
    if (!empty($filters['account_type'])) {
        $where[] = 'account_type = :at';
        $params[':at'] = (string)$filters['account_type'];
    }
    $stmt = $db->prepare('SELECT * FROM users' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id ASC');
    $stmt->execute($params);
    return array_map('calSanitizeUserRow', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function calValidateSkinSlug(?string $slug): bool
{
    return $slug === null || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $slug) === 1;
}

/**
 * Create a user. Humans get a default calendar and Mon-Fri 09:00-17:00 schedule.
 * Agents may omit the password (a random unusable one is set).
 *
 * @throws InvalidArgumentException on validation failure or duplicate username/email
 */
function calCreateUser(array $data, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    $username = trim((string)($data['username'] ?? ''));
    $email = trim((string)($data['email'] ?? ''));
    $role = (string)($data['role'] ?? 'user');
    $type = (string)($data['account_type'] ?? 'human');
    $tz = (string)($data['timezone'] ?? 'America/Chicago');
    $skin = isset($data['skin_slug']) && $data['skin_slug'] !== '' ? (string)$data['skin_slug'] : null;
    $password = isset($data['password']) ? (string)$data['password'] : '';

    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{1,63}$/', $username) !== 1) {
        throw new InvalidArgumentException('Invalid username (2-64 chars: letters, digits, _ . -).');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Invalid email.');
    }
    if (!in_array($role, ['admin', 'user'], true)) {
        throw new InvalidArgumentException('Invalid role.');
    }
    if (!in_array($type, ['human', 'agent'], true)) {
        throw new InvalidArgumentException('Invalid account_type.');
    }
    if (!calIsValidTimezone($tz)) {
        throw new InvalidArgumentException('Invalid timezone.');
    }
    if (!calValidateSkinSlug($skin)) {
        throw new InvalidArgumentException('Invalid skin_slug.');
    }
    if ($password === '' && $type === 'agent') {
        $password = bin2hex(random_bytes(24));
    }
    if (strlen($password) < 8) {
        throw new InvalidArgumentException('Password must be at least 8 characters.');
    }
    if (calFetchUserRow('lower(username) = lower(:u) OR lower(email) = lower(:e)', [':u' => $username, ':e' => $email], $db) !== null) {
        throw new InvalidArgumentException('Username or email already exists.');
    }

    $now = calUtcNow();
    $started = !$db->inTransaction();
    if ($started) {
        $db->beginTransaction();
    }
    try {
        $db->prepare(
            'INSERT INTO users (username, email, password_hash, role, account_type, timezone, skin_slug, is_active, must_change_password, created_at, updated_at)
             VALUES (:u, :e, :h, :r, :a, :tz, :s, 1, :m, :t, :t)'
        )->execute([
            ':u' => $username, ':e' => $email, ':h' => password_hash($password, PASSWORD_DEFAULT),
            ':r' => $role, ':a' => $type, ':tz' => $tz, ':s' => $skin,
            ':m' => empty($data['must_change_password']) ? 0 : 1, ':t' => $now,
        ]);
        $uid = (int)$db->lastInsertId();
        if ($type === 'human') {
            $db->prepare(
                "INSERT INTO calendars (owner_user_id, name, slug, timezone, is_default, created_at, updated_at)
                 VALUES (:id, 'Personal', 'personal', :tz, 1, :t, :t)"
            )->execute([':id' => $uid, ':tz' => $tz, ':t' => $now]);
            $rules = [];
            foreach (['mon', 'tue', 'wed', 'thu', 'fri'] as $d) {
                $rules[$d] = [['start' => '09:00', 'end' => '17:00']];
            }
            foreach (['sat', 'sun'] as $d) {
                $rules[$d] = [];
            }
            $db->prepare(
                "INSERT INTO availability_schedules (owner_user_id, name, timezone, rules_json, is_default, created_at, updated_at)
                 VALUES (:id, 'Working hours', :tz, :r, 1, :t, :t)"
            )->execute([':id' => $uid, ':tz' => $tz, ':r' => json_encode($rules), ':t' => $now]);
        }
        if ($started) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($started) {
            $db->rollBack();
        }
        throw $e;
    }
    return calGetUserById($uid, $db);
}

/**
 * Update allowed fields: email, password, role, timezone, skin_slug, is_active, must_change_password.
 * Returns the updated user, or null when the user does not exist.
 *
 * @throws InvalidArgumentException on invalid values
 */
function calUpdateUser(int $id, array $fields, ?PDO $db = null): ?array
{
    $db = $db ?? calGetDb();
    if (calGetUserById($id, $db) === null) {
        return null;
    }
    $sets = [];
    $params = [':id' => $id];
    if (array_key_exists('email', $fields)) {
        $email = trim((string)$fields['email']);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid email.');
        }
        $dup = calFetchUserRow('lower(email) = lower(:e) AND id != :id', [':e' => $email, ':id' => $id], $db);
        if ($dup !== null) {
            throw new InvalidArgumentException('Username or email already exists.');
        }
        $sets[] = 'email = :email';
        $params[':email'] = $email;
    }
    if (array_key_exists('password', $fields)) {
        $pw = (string)$fields['password'];
        if (strlen($pw) < 8) {
            throw new InvalidArgumentException('Password must be at least 8 characters.');
        }
        $sets[] = 'password_hash = :ph';
        $params[':ph'] = password_hash($pw, PASSWORD_DEFAULT);
    }
    if (array_key_exists('role', $fields)) {
        if (!in_array($fields['role'], ['admin', 'user'], true)) {
            throw new InvalidArgumentException('Invalid role.');
        }
        $sets[] = 'role = :role';
        $params[':role'] = $fields['role'];
    }
    if (array_key_exists('timezone', $fields)) {
        if (!is_string($fields['timezone']) || !calIsValidTimezone($fields['timezone'])) {
            throw new InvalidArgumentException('Invalid timezone.');
        }
        $sets[] = 'timezone = :tz';
        $params[':tz'] = $fields['timezone'];
    }
    if (array_key_exists('skin_slug', $fields)) {
        $skin = $fields['skin_slug'] === null || $fields['skin_slug'] === '' ? null : $fields['skin_slug'];
        if ($skin !== null && (!is_string($skin) || !calValidateSkinSlug($skin))) {
            throw new InvalidArgumentException('Invalid skin_slug.');
        }
        $sets[] = 'skin_slug = :skin';
        $params[':skin'] = $skin;
    }
    foreach (['is_active', 'must_change_password'] as $flag) {
        if (array_key_exists($flag, $fields)) {
            $sets[] = "$flag = :$flag";
            $params[":$flag"] = filter_var($fields[$flag], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        }
    }
    if ($sets) {
        $sets[] = 'updated_at = :now';
        $params[':now'] = calUtcNow();
        $db->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = :id')->execute($params);
    }
    return calGetUserById($id, $db);
}

// ------------------------------------------------------- password/session

/** Verify credentials by username or email. Returns the sanitized active user, or null. */
function calVerifyPassword(string $login, string $password, ?PDO $db = null): ?array
{
    static $dummy = null;
    $dummy = $dummy ?? password_hash('cal-dummy-password', PASSWORD_DEFAULT);
    $row = calFetchUserRow('lower(username) = lower(:v) OR lower(email) = lower(:v)', [':v' => $login], $db);
    // Always run one hash verification to keep timing uniform for unknown users.
    $ok = password_verify($password, $row['password_hash'] ?? $dummy);
    if ($row === null || !$ok || !(int)$row['is_active']) {
        return null;
    }
    return calSanitizeUserRow($row);
}

function calLoginSession(int $userId): void
{
    calStartSession();
    if (!calTestMode()) {
        session_regenerate_id(true);
    }
    $_SESSION['cal_user_id'] = $userId;
    unset($_SESSION['cal_csrf']);
}

function calLogoutSession(): void
{
    calStartSession();
    $_SESSION = [];
    if (calTestMode()) {
        return;
    }
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 3600, 'path' => $p['path'], 'domain' => $p['domain'],
            'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax',
        ]);
    }
    session_destroy();
}

function calCurrentSessionUser(?PDO $db = null): ?array
{
    calStartSession();
    $id = $_SESSION['cal_user_id'] ?? null;
    if (!is_int($id)) {
        return null;
    }
    $user = calGetUserById($id, $db);
    if ($user === null || !$user['is_active']) {
        unset($_SESSION['cal_user_id']);
        return null;
    }
    return $user;
}

// ------------------------------------------------------------- API keys

/**
 * Create a key. Returns metadata plus `api_key` (plaintext, shown only here).
 *
 * @param list<string> $scopes
 */
function calCreateApiKey(int $userId, string $name, array $scopes = [], ?string $expiresAt = null, string $keyKind = 'standard', ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    if (!in_array($keyKind, ['standard', 'amy_bridge'], true)) {
        throw new InvalidArgumentException('Invalid key kind.');
    }
    if (calGetUserById($userId, $db) === null) {
        throw new InvalidArgumentException('User not found.');
    }
    $name = trim($name);
    if ($name === '') {
        throw new InvalidArgumentException('Key name is required.');
    }
    if ($expiresAt !== null) {
        $expiresAt = calNormalizeIsoUtc($expiresAt);
        if ($expiresAt === null) {
            throw new InvalidArgumentException('Invalid expires_at.');
        }
    }
    $scopes = array_values(array_unique(array_map('strval', $scopes)));
    $plain = 'cal_' . bin2hex(random_bytes(24));
    $cipher = $keyKind === 'amy_bridge' ? calEncryptSecret($plain, $db) : null;
    $now = calUtcNow();
    $db->prepare(
        'INSERT INTO api_keys (user_id, name, key_prefix, key_hash, key_kind, key_ciphertext, scopes_json, expires_at, created_at)
         VALUES (:u, :n, :p, :h, :k, :c, :s, :x, :t)'
    )->execute([
        ':u' => $userId, ':n' => $name, ':p' => substr($plain, 0, 12), ':h' => hash('sha256', $plain),
        ':k' => $keyKind, ':c' => $cipher, ':s' => json_encode($scopes), ':x' => $expiresAt, ':t' => $now,
    ]);
    $id = (int)$db->lastInsertId();
    return [
        'id' => $id,
        'user_id' => $userId,
        'name' => $name,
        'key_prefix' => substr($plain, 0, 12),
        'key_kind' => $keyKind,
        'scopes' => $scopes,
        'expires_at' => $expiresAt,
        'created_at' => $now,
        'api_key' => $plain,
    ];
}

/** Returns the sanitized user plus api_key_id / api_key_scopes / api_key_kind, or null if the key is not valid. */
function calAuthenticateApiKey(string $rawKey, ?PDO $db = null): ?array
{
    if (preg_match(CAL_API_KEY_PATTERN, $rawKey) !== 1) {
        return null;
    }
    $db = $db ?? calGetDb();
    $hash = hash('sha256', $rawKey);
    $stmt = $db->prepare('SELECT * FROM api_keys WHERE key_hash = :h');
    $stmt->execute([':h' => $hash]);
    $key = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($key === false || !hash_equals((string)$key['key_hash'], $hash) || $key['revoked_at'] !== null) {
        return null;
    }
    $now = calUtcNow();
    if ($key['expires_at'] !== null && (string)$key['expires_at'] <= $now) {
        return null;
    }
    $user = calGetUserById((int)$key['user_id'], $db);
    if ($user === null || !$user['is_active']) {
        return null;
    }
    $db->prepare('UPDATE api_keys SET last_used_at = :t WHERE id = :id')->execute([':t' => $now, ':id' => $key['id']]);
    $scopes = json_decode((string)$key['scopes_json'], true);
    $user['api_key_id'] = (int)$key['id'];
    $user['api_key_kind'] = (string)$key['key_kind'];
    $user['api_key_scopes'] = is_array($scopes) ? $scopes : [];
    return $user;
}

/** Plaintext of the user's hidden amy_bridge key (server-side use only); created on demand. */
function calGetOrCreateAmyBridgeApiKeyPlaintext(int $userId, ?PDO $db = null): string
{
    $db = $db ?? calGetDb();
    $stmt = $db->prepare(
        "SELECT * FROM api_keys WHERE user_id = :u AND key_kind = 'amy_bridge' AND revoked_at IS NULL
         AND (expires_at IS NULL OR expires_at > :now) ORDER BY id DESC"
    );
    $stmt->execute([':u' => $userId, ':now' => calUtcNow()]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $plain = $row['key_ciphertext'] === null ? null : calDecryptSecret((string)$row['key_ciphertext'], $db);
        if ($plain !== null && hash_equals((string)$row['key_hash'], hash('sha256', $plain))) {
            return $plain;
        }
    }
    return calCreateApiKey($userId, 'Ask Amy bridge', [], null, 'amy_bridge', $db)['api_key'];
}

/**
 * Metadata only - never key_hash or key_ciphertext.
 *
 * @return list<array<string,mixed>>
 */
function calListApiKeys(?int $userId = null, bool $includeBridge = false, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    $where = [];
    $params = [];
    if ($userId !== null) {
        $where[] = 'user_id = :u';
        $params[':u'] = $userId;
    }
    if (!$includeBridge) {
        $where[] = "key_kind = 'standard'";
    }
    $stmt = $db->prepare(
        'SELECT id, user_id, name, key_prefix, key_kind, scopes_json, expires_at, revoked_at, last_used_at, created_at FROM api_keys'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id ASC'
    );
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $scopes = json_decode((string)$r['scopes_json'], true);
        $out[] = [
            'id' => (int)$r['id'],
            'user_id' => (int)$r['user_id'],
            'name' => $r['name'],
            'key_prefix' => $r['key_prefix'],
            'key_kind' => $r['key_kind'],
            'scopes' => is_array($scopes) ? $scopes : [],
            'expires_at' => $r['expires_at'],
            'revoked_at' => $r['revoked_at'],
            'last_used_at' => $r['last_used_at'],
            'created_at' => $r['created_at'],
        ];
    }
    return $out;
}

/** Revoke a key. Allowed for its owner or an admin actor. False if missing, already revoked, or not permitted. */
function calRevokeApiKey(int $keyId, int $actorUserId, ?PDO $db = null): bool
{
    $db = $db ?? calGetDb();
    $stmt = $db->prepare('SELECT user_id, revoked_at FROM api_keys WHERE id = :id');
    $stmt->execute([':id' => $keyId]);
    $key = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($key === false || $key['revoked_at'] !== null) {
        return false;
    }
    if ((int)$key['user_id'] !== $actorUserId) {
        $actor = calGetUserById($actorUserId, $db);
        if ($actor === null || !$actor['is_active'] || $actor['role'] !== 'admin' || $actor['account_type'] !== 'human') {
            return false;
        }
    }
    $db->prepare('UPDATE api_keys SET revoked_at = :t WHERE id = :id AND revoked_at IS NULL')
        ->execute([':t' => calUtcNow(), ':id' => $keyId]);
    return true;
}
