<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Unit;

use CalApiResponse;
use CalDomainException;
use InvalidArgumentException;
use PDO;
use SanctumCalendar\Tests\TestCase;

final class AmyBridgeTest extends TestCase
{
    private PDO $db;
    private array $alice;
    private array $bob;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/amy_bridge.php';
        $GLOBALS['__cal_test_mode'] = true;
        $this->db = $this->memDb();
        $GLOBALS['__cal_db'] = $this->db;
        $this->alice = calCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'correct-horse', 'timezone' => 'America/Chicago'], $this->db);
        $this->bob = calCreateUser(['username' => 'bob', 'email' => 'b@example.com', 'password' => 'correct-horse'], $this->db);
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_AMY_BRIDGE_SECRET']);
        putenv('CALENDAR_AMY_BRIDGE_POLL_SECRET');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__cal_test_mode'], $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_AMY_BRIDGE_SECRET'], $_SERVER['REQUEST_METHOD'], $_GET, $_POST);
        putenv('CALENDAR_AMY_BRIDGE_POLL_SECRET');
        parent::tearDown();
    }

    private function statusOf(callable $fn): int
    {
        try {
            $fn();
        } catch (CalApiResponse $r) {
            return $r->status;
        }
        return 200;
    }

    // ------------------------------------------------------------ secret

    public function testUnconfiguredIs503AndDisabled(): void
    {
        $this->assertFalse(calAmyBridgeEnabled($this->db));
        $this->assertSame(503, $this->statusOf(fn() => calAmyBridgeRequirePollSecret($this->db)));
    }

    public function testSecretVerification(): void
    {
        calSetSetting('amy_bridge_poll_secret', 'db-secret', null, $this->db);
        $this->assertTrue(calAmyBridgeEnabled($this->db));
        $this->assertSame(401, $this->statusOf(fn() => calAmyBridgeRequirePollSecret($this->db)), 'missing');
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer wrong';
        $this->assertSame(401, $this->statusOf(fn() => calAmyBridgeRequirePollSecret($this->db)));
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer db-secret';
        $this->assertSame(200, $this->statusOf(fn() => calAmyBridgeRequirePollSecret($this->db)));
        unset($_SERVER['HTTP_AUTHORIZATION']);
        $_SERVER['HTTP_X_AMY_BRIDGE_SECRET'] = 'db-secret';
        $this->assertSame(200, $this->statusOf(fn() => calAmyBridgeRequirePollSecret($this->db)));
        $_SERVER['HTTP_X_AMY_BRIDGE_SECRET'] = 'nope';
        $this->assertSame(401, $this->statusOf(fn() => calAmyBridgeRequirePollSecret($this->db)));
    }

    public function testEnvSecretTakesPrecedence(): void
    {
        calSetSetting('amy_bridge_poll_secret', 'db-secret', null, $this->db);
        putenv('CALENDAR_AMY_BRIDGE_POLL_SECRET=env-secret');
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer db-secret';
        $this->assertSame(401, $this->statusOf(fn() => calAmyBridgeRequirePollSecret($this->db)));
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer env-secret';
        $this->assertSame(200, $this->statusOf(fn() => calAmyBridgeRequirePollSecret($this->db)));
    }

    // ------------------------------------------------------------ enqueue / list

    public function testEnqueueCapturesNormalizedContextAndReusesThread(): void
    {
        $ctx = ['page' => 'calendar', 'view' => 'week', 'range_start' => '2026-12-14', 'range_end' => '2026-12-20',
            'selected_event_id' => '42', 'focused_proposal_id' => null, 'evil' => '<script>', 'tz' => 'Not/AZone'];
        $r = calAmyEnqueueUserMessage($this->alice, '  Move this to Friday ', $ctx, null, $this->db);
        $this->assertSame('in', $r['message']['direction']);
        $this->assertSame('pending', $r['message']['status']);
        $this->assertSame('Move this to Friday', $r['message']['body']);
        $this->assertArrayNotHasKey('page_context', $r['message']);

        $stored = json_decode((string)$this->db->query('SELECT page_context_json FROM amy_bridge_messages')->fetchColumn(), true);
        $this->assertSame('week', $stored['view']);
        $this->assertSame(42, $stored['selected_event_id']);
        $this->assertSame('America/Chicago', $stored['tz'], 'invalid tz falls back to user tz');
        $this->assertArrayNotHasKey('evil', $stored);

        $r2 = calAmyEnqueueUserMessage($this->alice, 'second', [], $r['thread_id'], $this->db);
        $this->assertSame($r['thread_id'], $r2['thread_id']);
        $r3 = calAmyEnqueueUserMessage($this->alice, 'third', [], null, $this->db);
        $this->assertSame($r['thread_id'], $r3['thread_id']);
        $this->assertCount(3, calAmyListThreadMessages($this->alice['id'], null, 0, 100, $this->db)['messages']);
    }

    public function testEnqueueValidation(): void
    {
        foreach (['   ', str_repeat('x', CAL_AMY_MAX_BODY + 1)] as $bad) {
            try {
                calAmyEnqueueUserMessage($this->alice, $bad, [], null, $this->db);
                $this->fail('expected exception');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testListAfterIdLimitAndEmpty(): void
    {
        $this->assertSame(['thread_id' => null, 'messages' => []], calAmyListThreadMessages($this->alice['id'], null, 0, 100, $this->db));
        $t = calAmyEnqueueUserMessage($this->alice, 'one', [], null, $this->db)['thread_id'];
        $m2 = calAmyEnqueueUserMessage($this->alice, 'two', [], null, $this->db)['message'];
        calAmyEnqueueUserMessage($this->alice, 'three', [], null, $this->db);
        $after = calAmyListThreadMessages($this->alice['id'], $t, $m2['id'] - 1, 1, $this->db);
        $this->assertCount(1, $after['messages']);
        $this->assertSame('two', $after['messages'][0]['body']);
    }

    // ------------------------------------------------------------ isolation

    public function testStrictUserIsolation(): void
    {
        $t = calAmyEnqueueUserMessage($this->alice, 'private', [], null, $this->db)['thread_id'];
        $this->assertSame(['thread_id' => null, 'messages' => []], calAmyListThreadMessages($this->bob['id'], $t, 0, 100, $this->db));
        $this->assertFalse(calAmyClearThread($this->bob['id'], $t, $this->db));
        try {
            calAmyEnqueueUserMessage($this->bob, 'sneaky', [], $t, $this->db);
            $this->fail('expected 404');
        } catch (CalDomainException $e) {
            $this->assertSame(404, $e->status);
        }
        $this->assertCount(1, calAmyListThreadMessages($this->alice['id'], $t, 0, 100, $this->db)['messages']);
        // Bob's default thread is his own.
        $bt = calAmyEnqueueUserMessage($this->bob, 'mine', [], null, $this->db)['thread_id'];
        $this->assertNotSame($t, $bt);
        $this->assertSame('private', calAmyListThreadMessages($this->alice['id'], null, 0, 100, $this->db)['messages'][0]['body']);
    }

    public function testClearThread(): void
    {
        $t = calAmyEnqueueUserMessage($this->alice, 'bye', [], null, $this->db)['thread_id'];
        $this->assertTrue(calAmyClearThread($this->alice['id'], $t, $this->db));
        $this->assertFalse(calAmyClearThread($this->alice['id'], $t, $this->db));
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM amy_bridge_messages')->fetchColumn());
        $t2 = calAmyEnqueueUserMessage($this->alice, 'again', [], null, $this->db)['thread_id'];
        $this->assertNotSame($t, $t2);
    }

    // ------------------------------------------------------------ poll / reply

    public function testPollClaimsAtomicallyAndAttachesKeyOnlyThere(): void
    {
        $a = calAmyEnqueueUserMessage($this->alice, 'hello', ['page' => 'proposals', 'focused_proposal_id' => 7], null, $this->db);
        calAmyEnqueueUserMessage($this->bob, 'hi', [], null, $this->db);

        $batch = calAmyPollPendingMessages($this->db, 20);
        $this->assertCount(2, $batch);
        $first = $batch[0];
        $this->assertSame($a['message']['id'], $first['message_id']);
        $this->assertSame('alice', $first['username']);
        $this->assertSame('America/Chicago', $first['timezone']);
        $this->assertSame(7, $first['page_context']['focused_proposal_id']);
        $this->assertMatchesRegularExpression(CAL_API_KEY_PATTERN, $first['api_key']);
        $this->assertSame($first['api_key'], calGetOrCreateAmyBridgeApiKeyPlaintext($this->alice['id'], $this->db));
        $this->assertNotSame($first['api_key'], $batch[1]['api_key']);

        $this->assertSame([], calAmyPollPendingMessages($this->db), 'never double-claims');
        $this->assertSame('claimed', calAmyListThreadMessages($this->alice['id'], null, 0, 100, $this->db)['messages'][0]['status']);
        $this->assertNotNull($this->db->query('SELECT claimed_at FROM amy_bridge_messages WHERE id = ' . $first['message_id'])->fetchColumn());

        // Browser-facing payloads never contain the key.
        $json = json_encode(calAmyListThreadMessages($this->alice['id'], null, 0, 100, $this->db)) . json_encode($a);
        $this->assertStringNotContainsString($first['api_key'], $json);
        $this->assertStringNotContainsString('api_key', $json);
    }

    public function testPollLimitAndMissingUser(): void
    {
        calAmyEnqueueUserMessage($this->alice, 'one', [], null, $this->db);
        calAmyEnqueueUserMessage($this->alice, 'two', [], null, $this->db);
        $this->assertCount(1, calAmyPollPendingMessages($this->db, 1));
        $this->assertCount(1, calAmyPollPendingMessages($this->db, 0 + 5));

        $this->db->exec('PRAGMA foreign_keys = OFF');
        $this->db->exec("INSERT INTO amy_bridge_threads (id, user_id, created_at, updated_at) VALUES ('ghost', 999, 'x', 'x')");
        $this->db->exec("INSERT INTO amy_bridge_messages (thread_id, user_id, direction, body, status, created_at) VALUES ('ghost', 999, 'in', 'boo', 'pending', 'x')");
        $this->assertSame([], calAmyPollPendingMessages($this->db));
        $this->assertSame('error', $this->db->query("SELECT status FROM amy_bridge_messages WHERE thread_id = 'ghost'")->fetchColumn());
    }

    public function testPostReplyMarksInboundRepliedWithMeta(): void
    {
        $a = calAmyEnqueueUserMessage($this->alice, 'book it', [], null, $this->db);
        calAmyPollPendingMessages($this->db);
        $out = calAmyPostAgentReply($a['thread_id'], 'Drafted!', $a['message']['id'], ['proposal_id' => 12, 'draft_event' => ['title' => 'Sync']], $this->db);
        $this->assertSame('out', $out['direction']);
        $this->assertSame(12, $out['meta']['proposal_id']);
        $this->assertSame($a['message']['id'], $out['in_reply_to_id']);
        $msgs = calAmyListThreadMessages($this->alice['id'], $a['thread_id'], 0, 100, $this->db)['messages'];
        $this->assertSame(['replied', 'delivered'], array_column($msgs, 'status'));
        $this->assertNotNull($this->db->query('SELECT replied_at FROM amy_bridge_messages WHERE id = ' . $a['message']['id'])->fetchColumn());
        $this->assertNull($msgs[0]['meta']);
    }

    public function testPostReplyDefaultsToOldestClaimed(): void
    {
        $a = calAmyEnqueueUserMessage($this->alice, 'q1', [], null, $this->db);
        calAmyPollPendingMessages($this->db);
        $out = calAmyPostAgentReply($a['thread_id'], 'a1', null, [], $this->db);
        $this->assertSame($a['message']['id'], $out['in_reply_to_id']);
        // Unsolicited message with nothing claimed.
        $this->assertNull(calAmyPostAgentReply($a['thread_id'], 'fyi', null, [], $this->db)['in_reply_to_id']);
    }

    public function testPostReplyErrors(): void
    {
        $a = calAmyEnqueueUserMessage($this->alice, 'q', [], null, $this->db);
        $b = calAmyEnqueueUserMessage($this->bob, 'q', [], null, $this->db);
        foreach ([
            ['nope', 'x', null, 404], [$a['thread_id'], 'x', $b['message']['id'], 404], [$a['thread_id'], 'x', 99999, 404],
        ] as [$t, $body, $reply, $status]) {
            try {
                calAmyPostAgentReply($t, $body, $reply, [], $this->db);
                $this->fail('expected exception');
            } catch (CalDomainException $e) {
                $this->assertSame($status, $e->status);
            }
        }
        foreach (['  ', str_repeat('y', 20001)] as $bad) {
            try {
                calAmyPostAgentReply($a['thread_id'], $bad, null, [], $this->db);
                $this->fail('expected exception');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        // The failed insert must not leave a transaction open.
        $this->assertFalse($this->db->inTransaction());
    }

    public function testMarkMessageError(): void
    {
        $a = calAmyEnqueueUserMessage($this->alice, 'q', [], null, $this->db);
        calAmyMarkMessageError($a['message']['id'], str_repeat('e', 900), $this->db);
        $row = $this->db->query('SELECT status, error FROM amy_bridge_messages')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('error', $row['status']);
        $this->assertSame(500, mb_strlen($row['error']));
    }

    public function testRequireBrowserUser(): void
    {
        $this->assertSame(401, $this->statusOf(fn() => calAmyRequireBrowserUser(false)));
    }
}
