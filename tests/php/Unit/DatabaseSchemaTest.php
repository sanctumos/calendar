<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Unit;

use PDO;
use SanctumCalendar\Tests\TestCase;

final class DatabaseSchemaTest extends TestCase
{
    private const TABLES = [
        'users', 'api_keys', 'calendars', 'events', 'event_attendees', 'agent_policies',
        'availability_schedules', 'proposals', 'booking_types', 'external_feeds',
        'external_busy_blocks', 'outbox_events', 'webhooks', 'audit_logs', 'app_settings', 'rate_limits',
    ];

    private function cols(PDO $db, string $t): array
    {
        return array_column($db->query("PRAGMA table_info($t)")->fetchAll(), null, 'name');
    }

    public function testDoubleMigrationIsIdempotent(): void
    {
        $db = $this->memDb();
        $db->exec("INSERT INTO users (username,email,password_hash,created_at,updated_at) VALUES ('a','a@x.io','h','t','t')");
        calEnsureSchema($db);
        calEnsureSchema($db);
        $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn());
    }

    public function testAllTablesExist(): void
    {
        $db = $this->memDb();
        $have = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (self::TABLES as $t) {
            $this->assertContains($t, $have, $t);
        }
    }

    public function testColumnsAndDefaults(): void
    {
        $db = $this->memDb();
        $expect = [
            'users' => ['id','username','email','password_hash','role','account_type','timezone','skin_slug','is_active','must_change_password','created_at','updated_at'],
            'api_keys' => ['id','user_id','name','key_prefix','key_hash','key_kind','key_ciphertext','scopes_json','expires_at','revoked_at','last_used_at','created_at'],
            'calendars' => ['id','owner_user_id','name','slug','color','timezone','is_default','include_in_freebusy','export_token_hash','export_token_ciphertext','export_mode','created_at','updated_at'],
            'events' => ['id','uid','calendar_id','title','description','location','meeting_url','starts_at','ends_at','all_day','timezone','rrule','exdates_json','status','transparency','source_type','source_ref','source_url','created_by_user_id','updated_by_user_id','version','created_at','updated_at'],
            'event_attendees' => ['id','event_id','name','email','role','rsvp_status','crm_contact_ref','created_at'],
            'agent_policies' => ['id','owner_user_id','agent_user_id','calendar_id','permission_level','max_duration_minutes','min_notice_minutes','max_advance_days','allowed_schedule_id','hold_ttl_minutes','allow_double_book','auto_confirm_max_attendees','allowed_source_types_json','is_active','created_at','updated_at'],
            'availability_schedules' => ['id','owner_user_id','name','timezone','rules_json','overrides_json','is_default','created_at','updated_at'],
            'proposals' => ['id','calendar_id','proposed_by_user_id','action','target_event_id','hold_event_id','payload_json','source_type','source_ref','source_url','status','expires_at','decided_by_user_id','decided_at','decision_note','created_at','updated_at'],
            'booking_types' => ['id','owner_user_id','calendar_id','schedule_id','slug','title','description','duration_minutes','buffer_before_minutes','buffer_after_minutes','min_notice_minutes','max_advance_days','location_text','meeting_url_template','requires_approval','is_active','created_at','updated_at'],
            'external_feeds' => ['id','owner_user_id','name','url_ciphertext','url_masked','include_in_freebusy','show_titles_to_owner','poll_interval_minutes','etag','last_modified','last_synced_at','last_status','last_error','is_active','created_at','updated_at'],
            'external_busy_blocks' => ['id','feed_id','event_uid','starts_at','ends_at','summary','transparency','synced_at'],
            'outbox_events' => ['id','event_type','payload_json','ics_payload','status','attempts','next_attempt_at','acked_by_user_id','acked_at','created_at'],
            'webhooks' => ['id','owner_user_id','name','url','secret_ciphertext','event_types_json','is_active','created_at','updated_at'],
            'audit_logs' => ['id','actor_user_id','action','entity_type','entity_id','details_json','ip_address','created_at'],
            'app_settings' => ['key','value','updated_by_user_id','updated_at'],
            'rate_limits' => ['bucket_key','window_start','count'],
        ];
        foreach ($expect as $t => $names) {
            $this->assertSame($names, array_keys($this->cols($db, $t)), $t);
        }
        $u = $this->cols($db, 'users');
        $this->assertSame("'America/Chicago'", $u['timezone']['dflt_value']);
        $this->assertSame('1', $u['is_active']['dflt_value']);
        $this->assertSame('1', $this->cols($db, 'events')['version']['dflt_value']);
        $this->assertSame("'standard'", $this->cols($db, 'api_keys')['key_kind']['dflt_value']);
        $this->assertSame("'needs_action'", $this->cols($db, 'event_attendees')['rsvp_status']['dflt_value']);
    }

    public function testForeignKeys(): void
    {
        $db = $this->memDb();
        $fk = static function (string $t) use ($db): array {
            $out = [];
            foreach ($db->query("PRAGMA foreign_key_list($t)")->fetchAll() as $r) {
                $out[$r['from']] = $r['table'];
            }
            ksort($out);
            return $out;
        };
        $this->assertSame(['user_id' => 'users'], $fk('api_keys'));
        $this->assertSame(['owner_user_id' => 'users'], $fk('calendars'));
        $this->assertSame(['calendar_id' => 'calendars', 'created_by_user_id' => 'users', 'updated_by_user_id' => 'users'], $fk('events'));
        $this->assertSame(['event_id' => 'events'], $fk('event_attendees'));
        $this->assertSame(['agent_user_id' => 'users', 'allowed_schedule_id' => 'availability_schedules', 'calendar_id' => 'calendars', 'owner_user_id' => 'users'], $fk('agent_policies'));
        $this->assertSame(['feed_id' => 'external_feeds'], $fk('external_busy_blocks'));
        $this->assertArrayHasKey('target_event_id', $fk('proposals'));
        $this->assertArrayHasKey('schedule_id', $fk('booking_types'));
        $this->assertArrayHasKey('acked_by_user_id', $fk('outbox_events'));
        $this->assertArrayHasKey('actor_user_id', $fk('audit_logs'));
        $this->assertArrayHasKey('owner_user_id', $fk('webhooks'));
        $this->assertArrayHasKey('owner_user_id', $fk('external_feeds'));
        $this->assertArrayHasKey('owner_user_id', $fk('availability_schedules'));
    }

    public function testConstraintsEnforced(): void
    {
        $db = $this->memDb();
        $ins = "INSERT INTO users (username,email,password_hash,role,created_at,updated_at) VALUES (?,?,'h',?,'t','t')";
        $db->prepare($ins)->execute(['a', 'a@x.io', 'admin']);
        $this->expectException(\PDOException::class);
        $db->prepare($ins)->execute(['a', 'b@x.io', 'admin']);
    }

    public function testRoleCheckAndFkEnforced(): void
    {
        $db = $this->memDb();
        try {
            $db->exec("INSERT INTO users (username,email,password_hash,role,created_at,updated_at) VALUES ('a','a@x','h','root','t','t')");
            $this->fail('role check');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('CHECK', $e->getMessage());
        }
        $this->expectException(\PDOException::class);
        $db->exec("INSERT INTO api_keys (user_id,name,key_prefix,key_hash,created_at) VALUES (99,'n','p','h','t')");
    }

    public function testMissingMigrationThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Migration file missing');
        // Probe with a different constant-free path via reflection-free approach: run in subprocess.
        $p = new \Symfony\Component\Process\Process([PHP_BINARY, '-r',
            'define("CALENDAR_MIGRATIONS_DIR","/nonexistent"); require "' . __DIR__ . '/../../../public/includes/database.php";'
            . 'try { calEnsureSchema(new PDO("sqlite::memory:")); } catch (RuntimeException $e) { fwrite(STDERR,$e->getMessage()); exit(3);} ']);
        $p->run();
        $this->assertSame(3, $p->getExitCode());
        throw new \RuntimeException($p->getErrorOutput());
    }

    public function testGetDbSingletonPragmasAndReset(): void
    {
        $a = calGetDb();
        $this->assertSame($a, calGetDb());
        $this->assertSame(1, (int)$a->query('PRAGMA foreign_keys')->fetchColumn());
        $this->assertSame(5000, (int)$a->query('PRAGMA busy_timeout')->fetchColumn());
        $this->assertSame('wal', $a->query('PRAGMA journal_mode')->fetchColumn());
        calResetDb();
        $this->assertNotSame($a, calGetDb());
    }

    public function testSecurityHeaders(): void
    {
        $this->assertNotContains('Cache-Control: no-store', calSecurityHeaderList());
        $this->assertContains('Cache-Control: no-store', calSecurityHeaderList(true));
        $this->assertContains('X-Frame-Options: SAMEORIGIN', calSecurityHeaderList());
        calSendSecurityHeaders(true); // headers already sent under PHPUnit: must be a safe no-op
        $this->assertTrue(true);
    }

    public function testSettings(): void
    {
        $db = $this->memDb();
        $this->assertNull(calGetSetting('x', null, $db));
        $this->assertSame('d', calGetSetting('x', 'd', $db));
        calSetSetting('x', '1', null, $db);
        calSetSetting('x', '2', null, $db);
        $this->assertSame('2', calGetSetting('x', null, $db));
        calSetSetting('x', null, null, $db);
        $this->assertSame('d', calGetSetting('x', 'd', $db));
        calSetSetting('y', 'v');
        $this->assertSame('v', calGetSetting('y'));
    }

    public function testCryptoRoundTripAndPersistedKey(): void
    {
        $db = $this->memDb();
        $enc = calEncryptSecret('s3cret', $db);
        $this->assertStringStartsWith('v1:', $enc);
        $this->assertNotSame($enc, calEncryptSecret('s3cret', $db));
        $this->assertSame('s3cret', calDecryptSecret($enc, $db));
        $this->assertNotNull(calGetSetting('app.crypto_key', null, $db));
        // corrupt stored key -> regenerated
        calSetSetting('app.crypto_key', 'bad', null, $db);
        $this->assertSame('x', calDecryptSecret(calEncryptSecret('x', $db), $db));
    }

    public function testCryptoEnvKeyAndFailures(): void
    {
        $db = $this->memDb();
        putenv('CALENDAR_CRYPTO_KEY=env-key');
        $enc = calEncryptSecret('abc', $db);
        $this->assertNull(calGetSetting('app.crypto_key', null, $db));
        $this->assertSame('abc', calDecryptSecret($enc, $db));
        putenv('CALENDAR_CRYPTO_KEY=other');
        $this->assertNull(calDecryptSecret($enc, $db));
        $this->assertNull(calDecryptSecret('plain', $db));
        $this->assertNull(calDecryptSecret('v1:!!!', $db));
        $this->assertNull(calDecryptSecret('v1:' . base64_encode('short'), $db));
    }

    public function testTimeHelpers(): void
    {
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', calUtcNow());
        $this->assertSame('2026-01-01T06:00:00Z', calNormalizeIsoUtc('2026-01-01T00:00:00-06:00'));
        $this->assertSame('2026-01-01T06:00:00Z', calNormalizeIsoUtc('2026-01-01 00:00:00', 'America/Chicago'));
        $this->assertSame('2026-01-01T00:00:00Z', calNormalizeIsoUtc('2026-01-01', 'Bogus/Zone'));
        $this->assertNull(calNormalizeIsoUtc(''));
        $this->assertNull(calNormalizeIsoUtc('not a date at all'));
        $this->assertTrue(calIsValidTimezone('America/Chicago'));
        $this->assertFalse(calIsValidTimezone('Nope/Zone'));
        $this->assertFalse(calIsValidTimezone(''));
    }

    public function testBootstrapAdminCliIdempotent(): void
    {
        $args = ['--username=admin', '--email=admin@example.test', '--password=correct-horse-battery'];
        [$c1, $o1] = $this->runCli($args);
        [$c2, $o2] = $this->runCli($args);
        $this->assertSame(0, $c1);
        $this->assertSame(0, $c2);
        $this->assertStringContainsString('created', $o1);
        $this->assertStringContainsString('updated', $o2);

        $db = new PDO('sqlite:' . $this->tmpDir . '/cli.db');
        $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn());
        $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM calendars')->fetchColumn());
        $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM availability_schedules')->fetchColumn());
        $u = $db->query('SELECT * FROM users')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('admin', $u['role']);
        $this->assertSame('human', $u['account_type']);
        $this->assertTrue(password_verify('correct-horse-battery', $u['password_hash']));
        $rules = json_decode((string)$db->query('SELECT rules_json FROM availability_schedules')->fetchColumn(), true);
        $this->assertSame([['start' => '09:00', 'end' => '17:00']], $rules['mon']);
        $this->assertSame([], $rules['sun']);
    }

    public function testBootstrapAdminEnvPassFileAndPasswordUpdate(): void
    {
        $pf = $this->tmpDir . '/pw.txt';
        file_put_contents($pf, "first-password-1\n");
        $env = ['CALENDAR_ADMIN_USERNAME' => 'root', 'CALENDAR_ADMIN_EMAIL' => 'root@example.test'];
        [$c] = $this->runCli(['--pass-file=' . $pf], $env);
        $this->assertSame(0, $c);
        [$c] = $this->runCli([], $env + ['CALENDAR_ADMIN_PASSWORD' => 'second-password-2']);
        $this->assertSame(0, $c);
        $db = new PDO('sqlite:' . $this->tmpDir . '/cli.db');
        $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn());
        $h = $db->query('SELECT password_hash FROM users')->fetchColumn();
        $this->assertTrue(password_verify('second-password-2', $h));
    }

    public function testBootstrapAdminFailures(): void
    {
        [$c, , $e] = $this->runCli(['--username=a']);
        $this->assertNotSame(0, $c);
        $this->assertStringContainsString('Missing', $e);
        [$c] = $this->runCli(['--username=a', '--email=bad', '--password=x']);
        $this->assertNotSame(0, $c);
        [$c] = $this->runCli(['--username=a', '--email=a@x.io', '--pass-file=' . $this->tmpDir . '/nope']);
        $this->assertNotSame(0, $c);
    }

    public function testBootstrapAdminRefusesHttp(): void
    {
        $p = new \Symfony\Component\Process\Process([PHP_BINARY, '-r', 'echo PHP_SAPI;']);
        $p->run();
        $this->assertSame('cli', $p->getOutput());
        // Non-CLI SAPI guard: serve the script through the built-in server.
        $port = random_int(20000, 40000);
        $srv = new \Symfony\Component\Process\Process([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../../../tools']);
        $srv->start();
        try {
            $deadline = microtime(true) + 5;
            $code = 0;
            while (microtime(true) < $deadline) {
                $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 2]]);
                $body = @file_get_contents("http://127.0.0.1:$port/bootstrap-admin.php", false, $ctx);
                if ($body !== false) {
                    preg_match('#\s(\d{3})\s#', $http_response_header[0], $m);
                    $code = (int)$m[1];
                    break;
                }
                usleep(100000);
            }
            $this->assertSame(403, $code);
        } finally {
            $srv->stop();
        }
    }
}
