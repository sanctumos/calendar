<?php
// Sanctum Calendar - idempotent initial admin bootstrap (CLI only).
// Usage: php tools/bootstrap-admin.php --username=U --email=E --password=P | --pass-file=/path
// Env fallbacks: CALENDAR_ADMIN_USERNAME, CALENDAR_ADMIN_EMAIL, CALENDAR_ADMIN_PASSWORD

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../public/includes/database.php';

$opts = getopt('', ['username:', 'email:', 'password:', 'pass-file:']);
$env = static function (string $n): ?string {
    $v = getenv($n);
    return ($v === false || $v === '') ? null : $v;
};

$username = $opts['username'] ?? $env('CALENDAR_ADMIN_USERNAME');
$email = $opts['email'] ?? $env('CALENDAR_ADMIN_EMAIL');
$password = $opts['password'] ?? null;
if ($password === null && isset($opts['pass-file'])) {
    $content = is_file($opts['pass-file']) ? file_get_contents($opts['pass-file']) : false;
    if ($content === false) {
        fwrite(STDERR, "Cannot read pass file\n");
        exit(1);
    }
    $password = rtrim($content, "\r\n");
}
$password = $password ?? $env('CALENDAR_ADMIN_PASSWORD');

if (!$username || !$email || !$password) {
    fwrite(STDERR, "Missing required credentials: --username, --email, --password (or env / --pass-file)\n");
    exit(1);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Invalid email\n");
    exit(1);
}

$db = calGetDb();
$now = calUtcNow();
$hash = password_hash($password, PASSWORD_DEFAULT);

$db->beginTransaction();
try {
    $stmt = $db->prepare('SELECT id FROM users WHERE username = :u OR email = :e ORDER BY (username = :u) DESC LIMIT 1');
    $stmt->execute([':u' => $username, ':e' => $email]);
    $uid = $stmt->fetchColumn();
    if ($uid === false) {
        $db->prepare(
            "INSERT INTO users (username, email, password_hash, role, account_type, created_at, updated_at)
             VALUES (:u, :e, :h, 'admin', 'human', :t, :t)"
        )->execute([':u' => $username, ':e' => $email, ':h' => $hash, ':t' => $now]);
        $uid = (int)$db->lastInsertId();
        $action = 'created';
    } else {
        $uid = (int)$uid;
        $db->prepare(
            "UPDATE users SET username = :u, email = :e, password_hash = :h, role = 'admin', account_type = 'human',
             is_active = 1, updated_at = :t WHERE id = :id"
        )->execute([':u' => $username, ':e' => $email, ':h' => $hash, ':t' => $now, ':id' => $uid]);
        $action = 'updated';
    }

    $c = $db->prepare('SELECT COUNT(*) FROM calendars WHERE owner_user_id = :id AND is_default = 1');
    $c->execute([':id' => $uid]);
    if ((int)$c->fetchColumn() === 0) {
        $db->prepare(
            "INSERT OR IGNORE INTO calendars (owner_user_id, name, slug, is_default, created_at, updated_at)
             VALUES (:id, 'Personal', 'personal', 1, :t, :t)"
        )->execute([':id' => $uid, ':t' => $now]);
        $db->prepare('UPDATE calendars SET is_default = 1 WHERE owner_user_id = :id AND slug = :s')
            ->execute([':id' => $uid, ':s' => 'personal']);
    }

    $s = $db->prepare('SELECT COUNT(*) FROM availability_schedules WHERE owner_user_id = :id AND is_default = 1');
    $s->execute([':id' => $uid]);
    if ((int)$s->fetchColumn() === 0) {
        $rules = [];
        foreach (['mon', 'tue', 'wed', 'thu', 'fri'] as $d) {
            $rules[$d] = [['start' => '09:00', 'end' => '17:00']];
        }
        foreach (['sat', 'sun'] as $d) {
            $rules[$d] = [];
        }
        $db->prepare(
            "INSERT INTO availability_schedules (owner_user_id, name, rules_json, is_default, created_at, updated_at)
             VALUES (:id, 'Working hours', :r, 1, :t, :t)"
        )->execute([':id' => $uid, ':r' => json_encode($rules), ':t' => $now]);
    }
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, 'Bootstrap failed: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "Admin user {$action}: {$username} (id {$uid})\n";
exit(0);
