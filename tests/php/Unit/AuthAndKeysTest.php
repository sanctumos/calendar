<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Unit;

use CalApiResponse;
use PDO;
use SanctumCalendar\Tests\TestCase;

final class AuthAndKeysTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/api_auth.php';
        $GLOBALS['__cal_test_mode'] = true;
        $_SESSION = [];
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        $_GET = [];
        $_POST = [];
        unset($GLOBALS['__cal_raw_body']);
        $this->db = $this->memDb();
        $GLOBALS['__cal_db'] = $this->db;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__cal_test_mode'], $GLOBALS['__cal_raw_body']);
        $_SESSION = [];
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        $_GET = $_POST = [];
        parent::tearDown();
    }

    private function user(string $name = 'alice', array $extra = []): array
    {
        return calCreateUser(array_merge(['username' => $name, 'email' => "$name@example.com", 'password' => 'correct-horse'], $extra), $this->db);
    }

    /** Run callable expecting an API response; returns [status, body]. */
    private function capture(callable $fn): array
    {
        try {
            $fn();
        } catch (CalApiResponse $r) {
            return [$r->status, $r->body];
        }
        $this->fail('Expected an API response');
    }

    // ------------------------------------------------------------ users

    public function testCreateHumanUserSeedsCalendarAndSchedule(): void
    {
        $u = $this->user('alice', ['timezone' => 'America/New_York', 'skin_slug' => 'dark']);
        $this->assertSame('human', $u['account_type']);
        $this->assertSame('user', $u['role']);
        $this->assertSame('America/New_York', $u['timezone']);
        $this->assertSame('dark', $u['skin_slug']);
        $this->assertArrayNotHasKey('password_hash', $u);
        $cal = $this->db->query('SELECT * FROM calendars WHERE owner_user_id = ' . $u['id'])->fetch();
        $this->assertSame(1, (int)$cal['is_default']);
        $sch = $this->db->query('SELECT * FROM availability_schedules WHERE owner_user_id = ' . $u['id'])->fetch();
        $rules = json_decode($sch['rules_json'], true);
        $this->assertSame([['start' => '09:00', 'end' => '17:00']], $rules['mon']);
        $this->assertSame([['start' => '09:00', 'end' => '17:00']], $rules['fri']);
        $this->assertSame([], $rules['sat']);
    }

    public function testCreateAgentUserHasNoCalendarAndNoPasswordNeeded(): void
    {
        $a = calCreateUser(['username' => 'amy-bot', 'email' => 'amy@example.com', 'account_type' => 'agent'], $this->db);
        $this->assertSame('agent', $a['account_type']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM calendars')->fetchColumn());
        $this->assertNull(calVerifyPassword('amy-bot', '', $this->db));
    }

    /** @dataProvider badUsers */
    #[\PHPUnit\Framework\Attributes\DataProvider('badUsers')]
    public function testCreateUserValidation(array $data): void
    {
        $this->expectException(\InvalidArgumentException::class);
        calCreateUser($data + ['username' => 'bob', 'email' => 'bob@example.com', 'password' => 'longenough'], $this->db);
    }

    public static function badUsers(): array
    {
        return [
            'username' => [['username' => '!']],
            'email' => [['email' => 'nope']],
            'role' => [['role' => 'root']],
            'type' => [['account_type' => 'robot']],
            'tz' => [['timezone' => 'Mars/Base']],
            'skin' => [['skin_slug' => 'Bad Skin!']],
            'short pw' => [['password' => 'short']],
        ];
    }

    public function testDuplicateUserRejected(): void
    {
        $this->user('alice');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('already exists');
        $this->user('ALICE');
    }

    public function testCreateUserRollsBackOnFailureAndJoinsOuterTransaction(): void
    {
        $this->db->exec('DROP TABLE availability_schedules');
        try {
            $this->user('alice');
            $this->fail('expected failure');
        } catch (\PDOException) {
        }
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM users')->fetchColumn());
        calEnsureSchema($this->db);
        $this->db->beginTransaction();
        $this->user('bob');
        $this->assertTrue($this->db->inTransaction());
        $this->db->rollBack();
        $this->assertNull(calGetUserByUsername('bob', $this->db));
    }

    public function testGetListAndSanitize(): void
    {
        $a = $this->user('alice');
        $b = $this->user('bob', ['account_type' => 'agent']);
        $this->assertSame($a['id'], calGetUserById($a['id'], $this->db)['id']);
        $this->assertNull(calGetUserById(999, $this->db));
        $this->assertSame($a['id'], calGetUserByUsername('ALICE@example.com', $this->db)['id']);
        $this->assertCount(2, calListUsers([], $this->db));
        $this->assertCount(1, calListUsers(['account_type' => 'agent'], $this->db));
        calUpdateUser($b['id'], ['is_active' => false], $this->db);
        $this->assertCount(1, calListUsers([], $this->db));
        $this->assertCount(2, calListUsers(['include_inactive' => true], $this->db));
        $san = calSanitizeUserRow(['id' => '3', 'username' => 'x', 'email' => 'e', 'role' => 'user', 'account_type' => 'human',
            'timezone' => 'UTC', 'skin_slug' => null, 'is_active' => 1, 'created_at' => 't', 'updated_at' => 't', 'password_hash' => 'SECRET']);
        $this->assertArrayNotHasKey('password_hash', $san);
        $this->assertSame(3, $san['id']);
        $this->assertFalse($san['must_change_password']);
    }

    public function testUpdateUser(): void
    {
        $a = $this->user('alice');
        $this->user('bob');
        $u = calUpdateUser($a['id'], [
            'email' => 'new@example.com', 'password' => 'brand-new-pass', 'role' => 'admin', 'timezone' => 'UTC',
            'skin_slug' => 'light', 'is_active' => true, 'must_change_password' => '1',
        ], $this->db);
        $this->assertSame('new@example.com', $u['email']);
        $this->assertSame('admin', $u['role']);
        $this->assertTrue($u['must_change_password']);
        $this->assertNotNull(calVerifyPassword('alice', 'brand-new-pass', $this->db));
        $this->assertNull(calVerifyPassword('alice', 'correct-horse', $this->db));
        $this->assertNull(calUpdateUser($a['id'], ['skin_slug' => null], $this->db)['skin_slug']);
        $this->assertSame($a['id'], calUpdateUser($a['id'], [], $this->db)['id']);
        $this->assertNull(calUpdateUser(999, ['timezone' => 'UTC'], $this->db));
    }

    /** @dataProvider badUpdates */
    #[\PHPUnit\Framework\Attributes\DataProvider('badUpdates')]
    public function testUpdateUserValidation(array $fields): void
    {
        $a = $this->user('alice');
        $this->user('bob');
        $this->expectException(\InvalidArgumentException::class);
        calUpdateUser($a['id'], $fields, $this->db);
    }

    public static function badUpdates(): array
    {
        return [
            'email' => [['email' => 'bad']], 'dup email' => [['email' => 'bob@example.com']],
            'pw' => [['password' => 'x']], 'role' => [['role' => 'god']],
            'tz' => [['timezone' => 'Nope']], 'tz type' => [['timezone' => 5]], 'skin' => [['skin_slug' => 'A B']],
        ];
    }

    // ------------------------------------------------- passwords/session

    public function testPasswordHashingAndVerification(): void
    {
        $a = $this->user('alice');
        $hash = $this->db->query('SELECT password_hash FROM users WHERE id = ' . $a['id'])->fetchColumn();
        $this->assertNotSame('correct-horse', $hash);
        $this->assertTrue(password_verify('correct-horse', $hash));
        $this->assertSame($a['id'], calVerifyPassword('alice', 'correct-horse', $this->db)['id']);
        $this->assertSame($a['id'], calVerifyPassword('alice@example.com', 'correct-horse', $this->db)['id']);
        $this->assertNull(calVerifyPassword('alice', 'wrong', $this->db));
        $this->assertNull(calVerifyPassword('ghost', 'correct-horse', $this->db));
        calUpdateUser($a['id'], ['is_active' => false], $this->db);
        $this->assertNull(calVerifyPassword('alice', 'correct-horse', $this->db));
    }

    public function testSessionLoginLogoutAndInactiveUser(): void
    {
        $a = $this->user('alice');
        $this->assertNull(calCurrentSessionUser($this->db));
        calLoginSession($a['id']);
        $this->assertSame($a['id'], calCurrentSessionUser($this->db)['id']);
        calLogoutSession();
        $this->assertNull(calCurrentSessionUser($this->db));
        calLoginSession($a['id']);
        calUpdateUser($a['id'], ['is_active' => false], $this->db);
        $this->assertNull(calCurrentSessionUser($this->db));
        $this->assertArrayNotHasKey('cal_user_id', $_SESSION);
        $_SESSION['cal_user_id'] = 4242;
        $this->assertNull(calCurrentSessionUser($this->db));
    }

    public function testLoginResetsCsrfToken(): void
    {
        $a = $this->user('alice');
        $t1 = calCsrfToken();
        calLoginSession($a['id']);
        $this->assertNotSame($t1, calCsrfToken());
        $this->assertNotSame(calCsrfToken(), calResetCsrfToken());
    }

    public function testStartSessionTestModeAndHttpsDetection(): void
    {
        unset($_SESSION);
        calStartSession();
        $this->assertSame([], $_SESSION);
        $this->assertFalse(calIsHttps());
        $_SERVER['HTTPS'] = 'on';
        $this->assertTrue(calIsHttps());
        unset($_SERVER['HTTPS']);
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        $this->assertTrue(calIsHttps());
    }

    // ------------------------------------------------------------- CSRF

    public function testCsrfVerification(): void
    {
        $t = calCsrfToken();
        $this->assertSame(64, strlen($t));
        $this->assertSame($t, calCsrfToken());
        $this->assertTrue(calVerifyCsrfToken($t));
        $this->assertFalse(calVerifyCsrfToken('x' . $t));
        $this->assertFalse(calVerifyCsrfToken(null));
        $this->assertFalse(calVerifyCsrfToken(''));
    }

    public function testRequireCsrfHeaderPostAndFailure(): void
    {
        $t = calCsrfToken();
        $_SERVER['HTTP_X_CSRF_TOKEN'] = $t;
        calRequireCsrf();
        unset($_SERVER['HTTP_X_CSRF_TOKEN']);
        $_POST['csrf_token'] = $t;
        calRequireCsrf();
        $_POST['csrf_token'] = 'bad';
        [$status, $body] = $this->capture('calRequireCsrf');
        $this->assertSame(403, $status);
        $this->assertSame('auth.csrf_invalid', $body['error_object']['code']);
        $_POST = [];
        [$status] = $this->capture('calRequireCsrf');
        $this->assertSame(403, $status);
    }

    // -------------------------------------------------------- API keys

    public function testCreateApiKeyFormatAndHashing(): void
    {
        $u = $this->user();
        $k = calCreateApiKey($u['id'], 'ci', ['events:read', 'events:read', 'x'], null, 'standard', $this->db);
        $this->assertMatchesRegularExpression('/^cal_[0-9a-f]{48}$/', $k['api_key']);
        $this->assertSame(substr($k['api_key'], 0, 12), $k['key_prefix']);
        $this->assertSame(['events:read', 'x'], $k['scopes']);
        $row = $this->db->query('SELECT * FROM api_keys WHERE id = ' . $k['id'])->fetch();
        $this->assertSame(hash('sha256', $k['api_key']), $row['key_hash']);
        $this->assertNull($row['key_ciphertext']);
        $this->assertStringNotContainsString($k['api_key'], json_encode($row));
    }

    public function testCreateApiKeyValidation(): void
    {
        $u = $this->user();
        foreach ([
            [$u['id'], 'n', [], null, 'weird'],
            [999, 'n', [], null, 'standard'],
            [$u['id'], '  ', [], null, 'standard'],
            [$u['id'], 'n', [], 'not a date at all', 'standard'],
        ] as $args) {
            try {
                calCreateApiKey($args[0], $args[1], $args[2], $args[3], $args[4], $this->db);
                $this->fail('expected exception');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAuthenticateApiKeyLifecycle(): void
    {
        $u = $this->user();
        $k = calCreateApiKey($u['id'], 'ci', ['a'], null, 'standard', $this->db);
        $auth = calAuthenticateApiKey($k['api_key'], $this->db);
        $this->assertSame($u['id'], $auth['id']);
        $this->assertSame(['a'], $auth['api_key_scopes']);
        $this->assertSame('standard', $auth['api_key_kind']);
        $this->assertArrayNotHasKey('password_hash', $auth);
        $this->assertNotNull($this->db->query('SELECT last_used_at FROM api_keys')->fetchColumn());

        $this->assertNull(calAuthenticateApiKey('garbage', $this->db));
        $this->assertNull(calAuthenticateApiKey('cal_' . str_repeat('0', 48), $this->db));

        // Expiry
        $past = calCreateApiKey($u['id'], 'old', [], '2999-01-01T00:00:00Z', 'standard', $this->db);
        $this->assertNotNull(calAuthenticateApiKey($past['api_key'], $this->db));
        $this->db->exec("UPDATE api_keys SET expires_at = '2000-01-01T00:00:00Z' WHERE id = " . $past['id']);
        $this->assertNull(calAuthenticateApiKey($past['api_key'], $this->db));

        // Inactive user
        calUpdateUser($u['id'], ['is_active' => false], $this->db);
        $this->assertNull(calAuthenticateApiKey($k['api_key'], $this->db));
        calUpdateUser($u['id'], ['is_active' => true], $this->db);

        // Revoke
        $this->assertTrue(calRevokeApiKey($k['id'], $u['id'], $this->db));
        $this->assertNull(calAuthenticateApiKey($k['api_key'], $this->db));
        $this->assertFalse(calRevokeApiKey($k['id'], $u['id'], $this->db));
        $this->assertFalse(calRevokeApiKey(9999, $u['id'], $this->db));
    }

    public function testRevokePermissions(): void
    {
        $owner = $this->user('owner');
        $other = $this->user('other');
        $admin = $this->user('boss', ['role' => 'admin']);
        $agentAdmin = calCreateUser(['username' => 'agentadm', 'email' => 'aa@example.com', 'role' => 'admin', 'account_type' => 'agent'], $this->db);
        $k = calCreateApiKey($owner['id'], 'k', [], null, 'standard', $this->db);
        $this->assertFalse(calRevokeApiKey($k['id'], $other['id'], $this->db));
        $this->assertFalse(calRevokeApiKey($k['id'], $agentAdmin['id'], $this->db));
        $this->assertFalse(calRevokeApiKey($k['id'], 9999, $this->db));
        $this->assertTrue(calRevokeApiKey($k['id'], $admin['id'], $this->db));
    }

    public function testBridgeKeyHiddenEncryptedAndReused(): void
    {
        $u = $this->user();
        $std = calCreateApiKey($u['id'], 'visible', [], null, 'standard', $this->db);
        $plain = calGetOrCreateAmyBridgeApiKeyPlaintext($u['id'], $this->db);
        $this->assertMatchesRegularExpression('/^cal_[0-9a-f]{48}$/', $plain);
        $this->assertSame($plain, calGetOrCreateAmyBridgeApiKeyPlaintext($u['id'], $this->db));

        $row = $this->db->query("SELECT * FROM api_keys WHERE key_kind = 'amy_bridge'")->fetch();
        $this->assertStringStartsWith('v1:', $row['key_ciphertext']);
        $this->assertStringNotContainsString($plain, $row['key_ciphertext']);
        $this->assertSame($plain, calDecryptSecret($row['key_ciphertext'], $this->db));
        $this->assertSame(hash('sha256', $plain), $row['key_hash']);

        $this->assertSame([$std['id']], array_column(calListApiKeys($u['id'], false, $this->db), 'id'));
        $all = calListApiKeys($u['id'], true, $this->db);
        $this->assertCount(2, $all);
        $this->assertSame('amy_bridge', $all[1]['key_kind']);
        $this->assertCount(2, calListApiKeys(null, true, $this->db));
        $this->assertSame($u['id'], calAuthenticateApiKey($plain, $this->db)['id']);
    }

    public function testBridgeKeyRegeneratedWhenRevokedOrCorrupt(): void
    {
        $u = $this->user();
        $first = calGetOrCreateAmyBridgeApiKeyPlaintext($u['id'], $this->db);
        $this->db->exec("UPDATE api_keys SET key_ciphertext = 'v1:AAAA'");
        $second = calGetOrCreateAmyBridgeApiKeyPlaintext($u['id'], $this->db);
        $this->assertNotSame($first, $second);
        $this->db->exec("UPDATE api_keys SET revoked_at = '2020-01-01T00:00:00Z'");
        $third = calGetOrCreateAmyBridgeApiKeyPlaintext($u['id'], $this->db);
        $this->assertNotSame($second, $third);
        $this->db->exec('UPDATE api_keys SET key_ciphertext = NULL');
        $this->assertNotSame($third, calGetOrCreateAmyBridgeApiKeyPlaintext($u['id'], $this->db));
    }

    public function testListApiKeysNeverLeaksSecrets(): void
    {
        $u = $this->user();
        $k = calCreateApiKey($u['id'], 'k', [], null, 'standard', $this->db);
        $plain = calGetOrCreateAmyBridgeApiKeyPlaintext($u['id'], $this->db);
        $json = json_encode(calListApiKeys(null, true, $this->db));
        foreach (['key_hash', 'key_ciphertext', $k['api_key'], $plain, hash('sha256', $plain)] as $needle) {
            $this->assertStringNotContainsString($needle, $json);
        }
    }

    // ------------------------------------------------------------ audit

    public function testAuditRecordAndList(): void
    {
        $u = $this->user();
        $_SERVER['REMOTE_ADDR'] = '10.0.0.9';
        $id1 = calRecordAudit($u['id'], 'user.create', 'user', '5', ['a' => 1], null, $this->db);
        $id2 = calRecordAudit(null, 'auth.login_failed', 'user', null, [], '1.2.3.4', $this->db);
        $this->assertGreaterThan($id1, $id2);
        $all = calListAuditLogs([], $this->db);
        $this->assertSame($id2, $all[0]['id']);
        $this->assertNull($all[0]['actor_user_id']);
        $this->assertSame([], $all[0]['details']);
        $this->assertSame('1.2.3.4', $all[0]['ip_address']);
        $this->assertSame(['a' => 1], $all[1]['details']);
        $this->assertSame('10.0.0.9', $all[1]['ip_address']);
        $this->assertCount(1, calListAuditLogs(['actor_user_id' => $u['id']], $this->db));
        $this->assertCount(1, calListAuditLogs(['action' => 'auth.login_failed'], $this->db));
        $this->assertCount(1, calListAuditLogs(['entity_type' => 'user', 'entity_id' => '5'], $this->db));
        $this->assertCount(1, calListAuditLogs(['limit' => 1], $this->db));
        $this->assertCount(1, calListAuditLogs(['limit' => 1, 'offset' => 1], $this->db));
        $this->assertCount(2, calListAuditLogs(['limit' => 'x'], $this->db));
        $this->db->exec("UPDATE audit_logs SET details_json = 'garbage'");
        $this->assertSame([], calListAuditLogs([], $this->db)[0]['details']);
    }

    // ---------------------------------------------------- api_auth.php

    public function testEnvelopeHelpers(): void
    {
        [$s, $b] = $this->capture(fn() => calApiSuccess(['x' => 1], ['m' => 2], 201));
        $this->assertSame(201, $s);
        $this->assertTrue($b['success']);
        $this->assertSame(1, $b['x']);
        $this->assertSame(['x' => 1], $b['data']);
        $this->assertSame(['m' => 2], $b['meta']);
        [, $b] = $this->capture(fn() => calApiSuccess());
        $this->assertArrayNotHasKey('meta', $b);
        [$s, $b] = $this->capture(fn() => calApiError('c.d', 'Bad', 422, ['f' => 1], ['z' => 9]));
        $this->assertSame(422, $s);
        $this->assertFalse($b['success']);
        $this->assertSame('Bad', $b['error']);
        $this->assertSame(['code' => 'c.d', 'message' => 'Bad', 'details' => ['f' => 1]], $b['error_object']);
        $this->assertSame(9, $b['z']);
        $r = null;
        try {
            calJsonResponse(['a' => 1], 202, ['X-Foo' => 'bar']);
        } catch (CalApiResponse $e) {
            $r = $e;
        }
        $this->assertSame(['X-Foo' => 'bar'], $r->extraHeaders);
    }

    public function testEmitJsonWritesBody(): void
    {
        ob_start();
        calEmitJson(['ok' => true], 201, ['X-Foo' => 'bar']);
        $out = ob_get_clean();
        $this->assertSame('{"ok":true}', $out);
    }

    public function testReadJsonBodyAndRequestInput(): void
    {
        $GLOBALS['__cal_raw_body'] = '';
        $this->assertSame([], calReadJsonBody());
        $GLOBALS['__cal_raw_body'] = '{"a":1}';
        $this->assertSame(['a' => 1], calReadJsonBody());
        $this->assertSame(['a' => 1], calRequestInput());
        $GLOBALS['__cal_raw_body'] = '[1';
        $this->assertNull(calReadJsonBody());
        [$s, $b] = $this->capture('calRequestInput');
        $this->assertSame(400, $s);
        $this->assertSame('request.invalid_json', $b['error_object']['code']);
        $GLOBALS['__cal_raw_body'] = '';
        $_POST = ['f' => 'v'];
        $this->assertSame(['f' => 'v'], calRequestInput());
        $GLOBALS['__cal_raw_body'] = 'f=v';
        $this->assertSame([], calReadJsonBody());
        $this->assertSame(['f' => 'v'], calRequestInput());
    }

    public function testRequireMethod(): void
    {
        calRequireMethod('GET', 'POST');
        $_SERVER['REQUEST_METHOD'] = 'DELETE';
        [$s] = $this->capture(fn() => calRequireMethod('GET'));
        $this->assertSame(405, $s);
        unset($_SERVER['REQUEST_METHOD']);
        calRequireMethod('GET');
    }

    public function testGetApiKeyFromRequest(): void
    {
        $this->assertNull(calGetApiKeyFromRequest());
        $_SERVER['HTTP_X_API_KEY'] = '  abc ';
        $this->assertSame('abc', calGetApiKeyFromRequest());
        unset($_SERVER['HTTP_X_API_KEY']);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer tok123';
        $this->assertSame('tok123', calGetApiKeyFromRequest());
        $_SERVER['HTTP_AUTHORIZATION'] = 'Basic zzz';
        $this->assertNull(calGetApiKeyFromRequest());
        foreach (['api_key', 'apikey'] as $q) {
            $_GET = [$q => 'cal_x'];
            [$s, $b] = $this->capture('calGetApiKeyFromRequest');
            $this->assertSame(400, $s);
            $this->assertSame('auth.query_key_rejected', $b['error_object']['code']);
        }
    }

    public function testRequireApiUserViaKeySessionAndFailures(): void
    {
        $u = $this->user();
        $k = calCreateApiKey($u['id'], 'k', ['s'], null, 'standard', $this->db);

        [$s, $b] = $this->capture('calRequireApiUser');
        $this->assertSame(401, $s);
        $this->assertSame('auth.required', $b['error_object']['code']);

        $_SERVER['HTTP_X_API_KEY'] = 'cal_' . str_repeat('1', 48);
        [$s, $b] = $this->capture('calRequireApiUser');
        $this->assertSame(401, $s);
        $this->assertSame('auth.invalid_api_key', $b['error_object']['code']);

        $_SERVER['HTTP_X_API_KEY'] = $k['api_key'];
        $_SERVER['REQUEST_METHOD'] = 'POST'; // API keys never need CSRF
        $user = calRequireApiUser();
        $this->assertSame('api_key', $user['auth_method']);
        $this->assertSame(['s'], $user['api_key_scopes']);
        unset($_SERVER['HTTP_X_API_KEY']);

        calLoginSession($u['id']);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $user = calRequireApiUser();
        $this->assertSame('session', $user['auth_method']);
        $this->assertSame([], $user['api_key_scopes']);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        [$s, $b] = $this->capture('calRequireApiUser');
        $this->assertSame(403, $s);
        $this->assertSame('auth.csrf_invalid', $b['error_object']['code']);
        $this->assertSame('session', calRequireApiUser(false)['auth_method']);
        $_SERVER['HTTP_X_CSRF_TOKEN'] = calCsrfToken();
        $this->assertSame('session', calRequireApiUser()['auth_method']);
    }

    public function testRoleGuards(): void
    {
        $admin = ['role' => 'admin', 'account_type' => 'human'];
        calRequireAdminUser($admin);
        foreach ([['role' => 'user', 'account_type' => 'human'], ['role' => 'admin', 'account_type' => 'agent'], []] as $bad) {
            [$s, $b] = $this->capture(fn() => calRequireAdminUser($bad));
            $this->assertSame(403, $s);
            $this->assertSame('auth.forbidden', $b['error_object']['code']);
        }
        calRequireHumanUser($admin);
        [$s, $b] = $this->capture(fn() => calRequireHumanUser(['account_type' => 'agent']));
        $this->assertSame(403, $s);
        $this->assertSame('auth.human_required', $b['error_object']['code']);
    }
}
