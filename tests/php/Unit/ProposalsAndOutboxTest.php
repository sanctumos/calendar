<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Unit;

use CalDomainException;
use InvalidArgumentException;
use PDO;
use SanctumCalendar\Tests\TestCase;
use Symfony\Component\Process\Process;

final class ProposalsAndOutboxTest extends TestCase
{
    private const NOW = '2026-06-01T12:00:00Z';
    private const FAR_START = '2026-06-03T15:00:00Z';
    private const FAR_END = '2026-06-03T15:30:00Z';

    private PDO $db;
    private array $alice;
    private array $bob;
    private array $admin;
    private array $agent;
    private int $cal;
    private ?Process $srv = null;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/api_auth.php';
        require_once __DIR__ . '/../../../public/includes/proposals.php';
        putenv('CALENDAR_CRYPTO_KEY=unit-test-key');
        $this->db = $this->memDb();
        $GLOBALS['__cal_db'] = $this->db;
        $mk = fn(string $n, array $x = []) => calCreateUser(array_merge(['username' => $n, 'email' => "$n@example.com", 'password' => 'correct-horse'], $x), $this->db);
        $this->alice = $mk('alice');
        $this->bob = $mk('bob');
        $this->admin = $mk('root', ['role' => 'admin']);
        $this->agent = $mk('amy', ['account_type' => 'agent']);
        $this->cal = calCreateCalendar($this->alice['id'], ['name' => 'Work'], $this->db)['id'];
        $this->policy('propose_hold');
    }

    protected function tearDown(): void
    {
        $this->srv?->stop();
        parent::tearDown();
    }

    private function policy(string $level, array $extra = []): array
    {
        return calUpsertAgentPolicy($this->alice['id'], array_merge(['agent_user_id' => $this->agent['id'], 'permission_level' => $level], $extra), $this->alice, $this->db);
    }

    private function propose(array $extra = [], ?array $actor = null, ?string $now = null): array
    {
        return calCreateProposal(array_merge([
            'calendar_id' => $this->cal, 'title' => 'Renewal check-in', 'start_utc' => self::FAR_START, 'end_utc' => self::FAR_END,
            'rationale' => '  Jordan asked for it.  ', 'source_type' => 'crm', 'source_url' => 'https://crm.example.com/deal/482',
            'attendees' => [['email' => 'jordan@example.com', 'name' => 'Jordan']],
        ], $extra), $actor ?? $this->agent, $this->db, $now ?? self::NOW);
    }

    private function busy(string $s = '2026-06-03T00:00:00Z', string $e = '2026-06-04T00:00:00Z'): array
    {
        return calComputeBusyBlocks($this->alice['id'], $s, $e, ['now_utc' => self::NOW], $this->db)['busy'];
    }

    private function code(callable $fn): CalDomainException
    {
        try {
            $fn();
        } catch (CalDomainException $e) {
            return $e;
        }
        $this->fail('Expected CalDomainException');
    }

    private function pubDns(): callable
    {
        return static fn(string $h): array => ['93.184.216.34'];
    }

    // ---------------------------------------------------------------- TTL + imminent guard

    public function testTtlIsMinOfPolicyAndTwoHoursBeforeSlot(): void
    {
        $r = calComputeProposalExpiresAt('2026-06-03T15:00:00Z', 60, self::NOW);
        $this->assertSame(['expires_at' => '2026-06-01T13:00:00Z', 'is_imminent' => false], $r);
        // policy TTL longer than slot-2h => capped at slot-2h
        $r = calComputeProposalExpiresAt('2026-06-01T20:00:00Z', 1440, self::NOW);
        $this->assertSame(['expires_at' => '2026-06-01T18:00:00Z', 'is_imminent' => false], $r);
        // zero/negative TTL never yields a non-future expiry
        $this->assertSame('2026-06-01T12:01:00Z', calComputeProposalExpiresAt('2026-06-03T15:00:00Z', 0, self::NOW)['expires_at']);
        // default clock
        $far = gmdate('Y-m-d\TH:i:s\Z', time() + 5 * 86400);
        $this->assertFalse(calComputeProposalExpiresAt($far, 10)['is_imminent']);
    }

    public function testImminentSlotGuardAndPastSlot(): void
    {
        $this->assertSame(['expires_at' => null, 'is_imminent' => true], calComputeProposalExpiresAt('2026-06-01T14:00:00Z', 60, self::NOW)); // exactly now+2h
        $this->assertSame(['expires_at' => null, 'is_imminent' => true], calComputeProposalExpiresAt('2026-06-01T12:00:01Z', 60, self::NOW));
        $this->assertNotNull(calComputeProposalExpiresAt('2026-06-01T14:00:01Z', 60, self::NOW)['expires_at']);
        foreach (['2026-06-01T12:00:00Z', '2026-06-01T11:00:00Z'] as $past) {
            $e = $this->code(fn() => calComputeProposalExpiresAt($past, 60, self::NOW));
            $this->assertSame('proposal.past_slot', $e->errorCode);
            $this->assertSame(422, $e->status);
        }
    }

    public function testImminentProposalHasNoExpirySortsFirstAndExpiresWhenSlotStarts(): void
    {
        $normal = $this->propose();
        $imminent = $this->propose(['title' => 'Urgent', 'start_utc' => '2026-06-01T13:00:00Z', 'end_utc' => '2026-06-01T13:30:00Z']);
        $this->assertNull($imminent['expires_at']);
        $this->assertTrue($imminent['is_imminent']);
        $this->assertTrue($imminent['urgent']);
        $this->assertFalse($normal['is_imminent']);

        $soon = $this->propose(['title' => 'Soon', 'start_utc' => '2026-06-01T16:00:00Z', 'end_utc' => '2026-06-01T16:30:00Z']);
        $list = calListProposals($this->alice['id'], [], $this->db, self::NOW);
        $this->assertSame([$imminent['id'], $soon['id'], $normal['id']], array_column($list, 'id'));

        // The imminent hold is protected right up until the slot starts...
        $this->assertSame(3, calCountPendingProposals($this->alice['id'], $this->db, '2026-06-01T12:59:59Z'));
        // ...and expires once slot_start <= now.
        $this->assertSame(2, calCountPendingProposals($this->alice['id'], $this->db, '2026-06-01T13:00:00Z'));
        $p = calGetProposal($imminent['id'], $this->db, '2026-06-01T13:00:00Z');
        $this->assertSame('expired', $p['status']);
        $this->assertSame('cancelled', $p['event']['status']);
    }

    // ---------------------------------------------------------------- create / hold / reject

    public function testProposeCreatesOpaqueTentativeHoldThatBlocksFreeBusyUntilRejected(): void
    {
        $this->assertSame([], $this->busy());
        $p = $this->propose();
        $this->assertSame('pending', $p['status']);
        $this->assertSame('create_event', $p['action_type']);
        $this->assertSame('Jordan asked for it.', $p['rationale']);
        $this->assertSame('amy', $p['proposed_by']);
        $this->assertSame('2026-06-02T12:00:00Z', $p['expires_at']);
        $this->assertSame([], $p['conflicts']);
        $ev = $p['event'];
        $this->assertSame('tentative', $ev['status']);
        $this->assertSame('opaque', $ev['transparency']);
        $this->assertSame('crm', $ev['source_type']);
        $this->assertSame('jordan@example.com', $ev['attendees'][0]['email']);
        $this->assertSame($ev['id'], $p['hold_event_id']);
        $this->assertCount(1, $this->busy());
        $this->assertSame(1, calCountPendingProposals($this->alice['id'], $this->db, self::NOW));
        $this->assertSame('proposal.created', calPollOutboxEvents($this->alice['id'], 0, 10, null, $this->db)['events'][0]['event_type']);

        $r = calRejectProposal($p['id'], $this->alice, '  Not this week  ', $this->db, self::NOW);
        $this->assertSame('rejected', $r['status']);
        $this->assertSame('Not this week', $r['decision_note']);
        $this->assertSame('cancelled', $r['event']['status']);
        $this->assertSame([], $this->busy());
        $this->assertSame(0, calCountPendingProposals($this->alice['id'], $this->db, self::NOW));
        $this->assertSame('not_pending', substr($this->code(fn() => calRejectProposal($p['id'], $this->alice, null, $this->db, self::NOW))->errorCode, 9));
        $types = array_column(calPollOutboxEvents($this->alice['id'], 0, 10, null, $this->db)['events'], 'event_type');
        $this->assertSame(['proposal.created', 'proposal.rejected'], $types);
    }

    public function testProposeForPastSlotAndValidationErrors(): void
    {
        $e = $this->code(fn() => $this->propose(['start_utc' => '2026-06-01T11:00:00Z', 'end_utc' => '2026-06-01T11:30:00Z']));
        $this->assertSame(['proposal.past_slot', 422], [$e->errorCode, $e->status]);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM events')->fetchColumn());
        foreach ([
            ['action_type' => 'bogus'],
            ['calendar_id' => 0],
            ['rationale' => str_repeat('x', 2001)],
            ['title' => ''],
        ] as $bad) {
            try {
                $this->propose($bad);
                $this->fail('expected InvalidArgumentException ' . json_encode($bad));
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame(404, $this->code(fn() => $this->propose(['calendar_id' => 9999]))->status);
    }

    public function testAgentPolicyGatesProposals(): void
    {
        $this->policy('read_details');
        $this->assertSame('policy.insufficient_permission', $this->code(fn() => $this->propose())->errorCode);
        $this->policy('freebusy_only', ['is_active' => false]);
        $this->assertSame(403, $this->code(fn() => $this->propose())->status);
        // an agent with no policy on someone else's calendar
        $bobCal = calCreateCalendar($this->bob['id'], ['name' => 'Bob'], $this->db)['id'];
        $this->assertSame('policy.no_policy', $this->code(fn() => $this->propose(['calendar_id' => $bobCal]))->errorCode);
        // human who does not own the calendar
        $this->assertSame('auth.forbidden', $this->code(fn() => $this->propose([], $this->bob))->errorCode);
        // owner and admin may propose themselves
        $this->assertSame('pending', $this->propose([], $this->alice)['status']);
        $this->assertSame('pending', $this->propose(['start_utc' => '2026-06-04T15:00:00Z', 'end_utc' => '2026-06-04T15:30:00Z'], $this->admin)['status']);
    }

    public function testHoldTtlComesFromPolicy(): void
    {
        $this->policy('propose_hold', ['hold_ttl_minutes' => 30]);
        $this->assertSame('2026-06-01T12:30:00Z', $this->propose()['expires_at']);
    }

    // ---------------------------------------------------------------- approve

    public function testApproveConfirmsHoldAndBumpsVersion(): void
    {
        $p = $this->propose();
        $holdVersion = $p['event']['version'];
        $a = calApproveProposal($p['id'], $this->alice, ['decision_note' => 'ok'], $this->db, self::NOW);
        $this->assertSame('approved', $a['status']);
        $this->assertSame('ok', $a['decision_note']);
        $this->assertSame($this->alice['id'], $a['decided_by_user_id']);
        $this->assertSame('confirmed', $a['event']['status']);
        $this->assertSame($holdVersion + 1, $a['event']['version']);
        $this->assertCount(1, $this->busy());
        $this->assertSame(['proposal.created', 'proposal.approved', 'event.created'], array_column(calPollOutboxEvents($this->alice['id'], 0, 10, null, $this->db)['events'], 'event_type'));
        $this->assertSame('proposal.not_pending', $this->code(fn() => calApproveProposal($p['id'], $this->alice, [], $this->db, self::NOW))->errorCode);
        $this->assertSame([], calListProposals($this->alice['id'], [], $this->db, self::NOW));
        $this->assertCount(1, calListProposals($this->alice['id'], ['status' => 'approved'], $this->db, self::NOW));
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'proposal.approve'")->fetchColumn());
    }

    public function testEditAndApprove(): void
    {
        $p = $this->propose();
        $cal2 = calCreateCalendar($this->alice['id'], ['name' => 'Other'], $this->db)['id'];
        $a = calApproveProposal($p['id'], $this->alice, [
            'title' => 'Renewal (edited)', 'start_utc' => '2026-06-03T16:00:00Z', 'end_utc' => '2026-06-03T16:45:00Z',
            'location' => 'Zoom', 'description' => 'Agenda', 'attendees' => [['email' => 'sam@example.com']], 'calendar_id' => $cal2,
            'bogus_key' => 'ignored',
        ], $this->db, self::NOW);
        $this->assertSame('Renewal (edited)', $a['event']['title']);
        $this->assertSame('2026-06-03T16:00:00Z', $a['event']['start_utc']);
        $this->assertSame('Zoom', $a['event']['location']);
        $this->assertSame($cal2, $a['event']['calendar_id']);
        $this->assertSame($cal2, $a['calendar_id']);
        $this->assertSame('sam@example.com', $a['event']['attendees'][0]['email']);
        $this->assertSame('crm', $a['event']['source_type']);
    }

    public function testEditCalendarMustBelongToOwner(): void
    {
        $p = $this->propose();
        $bobCal = calCreateCalendar($this->bob['id'], ['name' => 'Bob'], $this->db)['id'];
        $this->assertSame(403, $this->code(fn() => calApproveProposal($p['id'], $this->alice, ['calendar_id' => $bobCal], $this->db, self::NOW))->status);
        $this->assertSame('pending', calGetProposal($p['id'], $this->db, self::NOW)['status']);
    }

    public function testLiveConflictBlocksApproveUnlessForced(): void
    {
        $p = $this->propose();
        calCreateEvent(['calendar_id' => $this->cal, 'title' => 'Dentist', 'start_utc' => '2026-06-03T15:15:00Z', 'end_utc' => '2026-06-03T16:00:00Z'], $this->alice, $this->db);
        // list shows the live conflict (own hold excluded), with a title for the human owner and none for agents
        $card = calListProposals($this->alice['id'], [], $this->db, self::NOW)[0];
        $this->assertCount(1, $card['conflicts']);
        $this->assertSame('Dentist', $card['conflicts'][0]['title']);
        $agentView = calListProposals($this->alice['id'], ['detail' => false], $this->db, self::NOW)[0];
        $this->assertArrayNotHasKey('title', $agentView['conflicts'][0]);
        $this->assertSame([], calListProposals($this->alice['id'], ['include_conflicts' => false], $this->db, self::NOW)[0]['conflicts'] ?? []);

        $e = $this->code(fn() => calApproveProposal($p['id'], $this->alice, [], $this->db, self::NOW));
        $this->assertSame(['proposal.conflict_detected', 409], [$e->errorCode, $e->status]);
        $this->assertCount(1, $e->details['conflicts']);
        $this->assertSame('pending', calGetProposal($p['id'], $this->db, self::NOW)['status']);
        $this->assertSame('tentative', calGetEvent($p['hold_event_id'], false, $this->db)['status']);

        $a = calApproveProposal($p['id'], $this->alice, ['force_conflicts' => true], $this->db, self::NOW);
        $this->assertSame('approved', $a['status']);
        $this->assertSame('confirmed', $a['event']['status']);
    }

    public function testAgentsAndOutsidersCannotDecide(): void
    {
        $p = $this->propose();
        foreach ([fn() => calApproveProposal($p['id'], $this->agent, [], $this->db, self::NOW), fn() => calRejectProposal($p['id'], $this->agent, null, $this->db, self::NOW)] as $fn) {
            $e = $this->code($fn);
            $this->assertSame(['auth.human_required', 403], [$e->errorCode, $e->status]);
        }
        $this->assertSame('auth.forbidden', $this->code(fn() => calApproveProposal($p['id'], $this->bob, [], $this->db, self::NOW))->errorCode);
        $this->assertSame(404, $this->code(fn() => calApproveProposal(9999, $this->alice, [], $this->db, self::NOW))->status);
        $this->assertSame(404, $this->code(fn() => calRejectProposal(9999, $this->alice, null, $this->db, self::NOW))->status);
        $this->assertSame('pending', calGetProposal($p['id'], $this->db, self::NOW)['status']);
        // a human admin may decide
        $this->assertSame('approved', calApproveProposal($p['id'], $this->admin, [], $this->db, self::NOW)['status']);
    }

    public function testApproveAfterExpiryFails(): void
    {
        $p = $this->propose();
        $e = $this->code(fn() => calApproveProposal($p['id'], $this->alice, [], $this->db, '2026-06-02T12:00:00Z'));
        $this->assertSame('proposal.expired', $e->errorCode);
        $this->assertSame('proposal.expired', $this->code(fn() => calRejectProposal($p['id'], $this->alice, null, $this->db, '2026-06-02T12:00:00Z'))->errorCode);
    }

    public function testCreateHoldFalseCreatesEventOnlyOnApproval(): void
    {
        $p = $this->propose(['create_hold' => false]);
        $this->assertNull($p['hold_event_id']);
        $this->assertSame([], $this->busy());
        $this->assertSame(self::FAR_START, $p['start_utc']);
        $a = calApproveProposal($p['id'], $this->alice, [], $this->db, self::NOW);
        $this->assertSame('confirmed', $a['event']['status']);
        $this->assertSame('jordan@example.com', $a['event']['attendees'][0]['email']);
        $this->assertCount(1, $this->busy());
        // rejecting a hold-less proposal is fine too
        $q = $this->propose(['create_hold' => false, 'start_utc' => '2026-06-05T15:00:00Z', 'end_utc' => '2026-06-05T15:30:00Z']);
        $this->assertSame('rejected', calRejectProposal($q['id'], $this->alice, null, $this->db, self::NOW)['status']);
    }

    public function testApproveRecreatesEventWhenHoldWasCancelledManually(): void
    {
        $p = $this->propose();
        calDeleteEvent($p['hold_event_id'], $this->alice, false, $this->db);
        $a = calApproveProposal($p['id'], $this->alice, [], $this->db, self::NOW);
        $this->assertSame('confirmed', $a['event']['status']);
        $this->assertNotSame($p['hold_event_id'], $a['hold_event_id']);
    }

    public function testRescheduleAndCancelProposals(): void
    {
        $ev = calCreateEvent(['calendar_id' => $this->cal, 'title' => 'Standup', 'start_utc' => '2026-06-02T15:00:00Z', 'end_utc' => '2026-06-02T15:30:00Z'], $this->alice, $this->db);

        $r = calCreateProposal(['action_type' => 'reschedule_event', 'target_event_id' => $ev['id'], 'start_utc' => '2026-06-02T17:00:00Z', 'end_utc' => '2026-06-02T17:30:00Z', 'rationale' => 'Clash'], $this->agent, $this->db, self::NOW);
        $this->assertSame('reschedule', $r['action']);
        $this->assertNull($r['hold_event_id']);
        $this->assertSame('Standup', $r['title']);
        $this->assertSame([], $r['conflicts']);
        $this->assertSame('confirmed', $r['target_event']['status']);
        $a = calApproveProposal($r['id'], $this->alice, ['title' => 'Standup (moved)'], $this->db, self::NOW);
        $moved = calGetEvent($ev['id'], true, $this->db);
        $this->assertSame('2026-06-02T17:00:00Z', $moved['start_utc']);
        $this->assertSame('Standup (moved)', $moved['title']);
        $this->assertSame('confirmed', $moved['status']);
        $this->assertSame(2, $moved['version']);
        $this->assertSame('approved', $a['status']);

        $c = calCreateProposal(['action_type' => 'cancel_event', 'target_event_id' => $ev['id']], $this->agent, $this->db, self::NOW);
        $this->assertSame('cancel_event', $c['action_type']);
        $this->assertSame('2026-06-02T17:00:00Z', $c['start_utc']);
        $this->assertSame([], $c['conflicts']);
        calApproveProposal($c['id'], $this->alice, [], $this->db, self::NOW);
        $this->assertSame('cancelled', calGetEvent($ev['id'], false, $this->db)['status']);
        $this->assertContains('event.cancelled', array_column(calPollOutboxEvents($this->alice['id'], 0, 50, null, $this->db)['events'], 'event_type'));
        $this->assertContains('event.updated', array_column(calPollOutboxEvents($this->alice['id'], 0, 50, null, $this->db)['events'], 'event_type'));

        // cancelled / missing targets
        $this->assertSame('event.cancelled', $this->code(fn() => calCreateProposal(['action_type' => 'cancel_event', 'target_event_id' => $ev['id']], $this->agent, $this->db, self::NOW))->errorCode);
        $this->assertSame(404, $this->code(fn() => calCreateProposal(['action_type' => 'cancel_event', 'target_event_id' => 9999], $this->agent, $this->db, self::NOW))->status);
    }

    public function testTargetDeletedBeforeApprovalIsRejectedAs409(): void
    {
        $ev = calCreateEvent(['calendar_id' => $this->cal, 'title' => 'X', 'start_utc' => '2026-06-02T15:00:00Z', 'end_utc' => '2026-06-02T15:30:00Z'], $this->alice, $this->db);
        $r = calCreateProposal(['action_type' => 'reschedule_event', 'target_event_id' => $ev['id'], 'start_utc' => '2026-06-02T17:00:00Z', 'end_utc' => '2026-06-02T17:30:00Z'], $this->agent, $this->db, self::NOW);
        $c = calCreateProposal(['action_type' => 'cancel_event', 'target_event_id' => $ev['id']], $this->agent, $this->db, self::NOW);
        calDeleteEvent($ev['id'], $this->alice, false, $this->db);
        $this->assertSame('proposal.target_missing', $this->code(fn() => calApproveProposal($r['id'], $this->alice, [], $this->db, self::NOW))->errorCode);
        $this->assertSame('proposal.target_missing', $this->code(fn() => calApproveProposal($c['id'], $this->alice, [], $this->db, self::NOW))->errorCode);
    }

    public function testRescheduleConflictsAreDetectedOnApprove(): void
    {
        $ev = calCreateEvent(['calendar_id' => $this->cal, 'title' => 'A', 'start_utc' => '2026-06-02T15:00:00Z', 'end_utc' => '2026-06-02T15:30:00Z'], $this->alice, $this->db);
        $r = calCreateProposal(['action_type' => 'reschedule_event', 'target_event_id' => $ev['id'], 'start_utc' => '2026-06-02T17:00:00Z', 'end_utc' => '2026-06-02T17:30:00Z'], $this->agent, $this->db, self::NOW);
        calCreateEvent(['calendar_id' => $this->cal, 'title' => 'B', 'start_utc' => '2026-06-02T17:10:00Z', 'end_utc' => '2026-06-02T17:20:00Z'], $this->alice, $this->db);
        $this->assertSame('proposal.conflict_detected', $this->code(fn() => calApproveProposal($r['id'], $this->alice, [], $this->db, self::NOW))->errorCode);
    }

    public function testExternalBusyBlocksCountAsConflicts(): void
    {
        require_once __DIR__ . '/../../../public/includes/external_feeds.php';
        $feed = calCreateExternalFeed($this->alice['id'], ['name' => 'Ext', 'url' => 'https://cal.example.org/f.ics'], $this->db, $this->pubDns());
        $this->db->prepare("INSERT INTO external_busy_blocks (feed_id, event_uid, starts_at, ends_at, summary, transparency, synced_at) VALUES (:f, 'u1', '2026-06-03T15:10:00Z', '2026-06-03T15:20:00Z', 'Ext meeting', 'OPAQUE', :t)")
            ->execute([':f' => $feed['id'], ':t' => self::NOW]);
        $p = $this->propose();
        $this->assertSame('external', $p['conflicts'][0]['source']);
    }

    // ---------------------------------------------------------------- expiry GC

    public function testStaleExpiryGcFreesHoldsAndIsIdempotent(): void
    {
        $p = $this->propose();
        $this->assertSame(['expired' => 0, 'proposal_ids' => []], calExpireStaleProposals($this->db, '2026-06-02T11:59:59Z'));
        $this->assertCount(1, $this->busy());
        $r = calExpireStaleProposals($this->db, '2026-06-02T12:00:00Z');
        $this->assertSame([$p['id']], $r['proposal_ids']);
        $this->assertSame(0, calExpireStaleProposals($this->db, '2026-06-02T12:00:01Z')['expired']);
        $this->assertSame([], $this->busy());
        $this->assertSame('expired', calGetProposal($p['id'], $this->db, '2026-06-02T12:00:00Z')['status']);
        $this->assertSame(0, calCountPendingProposals($this->alice['id'], $this->db, '2026-06-02T12:00:00Z'));
        $this->assertSame(['proposal.created', 'proposal.expired'], array_column(calPollOutboxEvents($this->alice['id'], 0, 10, null, $this->db)['events'], 'event_type'));
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'proposal.expire'")->fetchColumn());
        // default-clock variant runs cleanly
        $this->assertSame(0, calExpireStaleProposals($this->db)['expired'] >= 0 ? 0 : 1);
    }

    public function testImminentCancelAndHoldlessProposalsExpireByTargetOrPayloadStart(): void
    {
        $ev = calCreateEvent(['calendar_id' => $this->cal, 'title' => 'Soon', 'start_utc' => '2026-06-01T13:00:00Z', 'end_utc' => '2026-06-01T13:30:00Z'], $this->alice, $this->db);
        $c = calCreateProposal(['action_type' => 'cancel_event', 'target_event_id' => $ev['id']], $this->agent, $this->db, self::NOW);
        $this->assertTrue($c['is_imminent']);
        $h = $this->propose(['create_hold' => false, 'start_utc' => '2026-06-01T13:30:00Z', 'end_utc' => '2026-06-01T14:00:00Z']);
        $this->assertSame([$c['id']], calExpireStaleProposals($this->db, '2026-06-01T13:00:00Z')['proposal_ids']);
        $this->assertSame([$h['id']], calExpireStaleProposals($this->db, '2026-06-01T13:30:00Z')['proposal_ids']);
    }

    public function testListFiltersAndNotFound(): void
    {
        $a = $this->propose();
        $b = $this->propose(['start_utc' => '2026-06-04T15:00:00Z', 'end_utc' => '2026-06-04T15:30:00Z'], $this->alice);
        $this->assertCount(2, calListProposals($this->alice['id'], ['status' => 'all'], $this->db, self::NOW));
        $this->assertSame([$a['id']], array_column(calListProposals($this->alice['id'], ['proposed_by_user_id' => $this->agent['id']], $this->db, self::NOW), 'id'));
        $this->assertCount(1, calListProposals($this->alice['id'], ['limit' => 1], $this->db, self::NOW));
        $this->assertCount(2, calListProposals($this->alice['id'], ['calendar_id' => $this->cal], $this->db, self::NOW));
        calRejectProposal($b['id'], $this->alice, null, $this->db, self::NOW);
        $all = calListProposals($this->alice['id'], ['status' => 'all'], $this->db, self::NOW);
        $this->assertSame([$a['id'], $b['id']], array_column($all, 'id')); // pending first
        $this->assertSame([], calListProposals($this->bob['id'], [], $this->db, self::NOW));
        $this->assertNull(calGetProposal(9999, $this->db, self::NOW));
        try {
            calListProposals($this->alice['id'], ['status' => 'nope'], $this->db, self::NOW);
            $this->fail();
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }
    }

    public function testLongProposalRangeDoesNotBreakListing(): void
    {
        $p = $this->propose(['start_utc' => '2026-06-03T15:00:00Z', 'end_utc' => '2026-09-03T15:00:00Z']);
        $this->assertSame([], calListProposals($this->alice['id'], [], $this->db, self::NOW)[0]['conflicts']);
        $this->assertSame($p['id'], calGetProposal($p['id'], $this->db, self::NOW)['id']);
    }

    public function testViewerScoping(): void
    {
        $p = $this->propose();
        $own = calProposalScope($this->alice, null, $this->db);
        $this->assertSame($this->alice['id'], $own['owner_user_id']);
        $this->assertSame(['detail' => true], $own['filters']);
        $this->assertSame($this->alice['id'], calProposalScope($this->admin, $this->alice['id'], $this->db)['owner_user_id']);
        $this->assertSame('auth.forbidden', $this->code(fn() => calProposalScope($this->bob, $this->alice['id'], $this->db))->errorCode);

        $a = calProposalScope($this->agent, $this->alice['id'], $this->db);
        $this->assertSame(['proposed_by_user_id' => $this->agent['id'], 'detail' => false], $a['filters']);
        $this->assertSame($this->agent['id'], calProposalScope($this->agent, $this->agent['id'], $this->db)['owner_user_id']);
        try {
            calProposalScope($this->agent, null, $this->db);
            $this->fail();
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }
        $this->policy('freebusy_only');
        $this->assertSame(403, $this->code(fn() => calProposalScope($this->agent, $this->alice['id'], $this->db))->status);

        $full = calGetProposal($p['id'], $this->db, self::NOW);
        calProposalAssertViewable($this->alice, $full, $this->db);
        $this->assertSame(404, $this->code(fn() => calProposalAssertViewable($this->bob, $full, $this->db))->status);
        $this->assertSame(404, $this->code(fn() => calProposalAssertViewable($this->agent, $full, $this->db))->status); // policy no longer allows
        $this->assertSame(404, $this->code(fn() => calProposalAssertViewable($this->alice, null, $this->db))->status);
        $this->policy('propose_hold');
        calProposalAssertViewable($this->agent, $full, $this->db);
        $other = $this->propose([], $this->alice);
        $this->assertSame(404, $this->code(fn() => calProposalAssertViewable($this->agent, $other, $this->db))->status); // not theirs
    }

    // ---------------------------------------------------------------- outbox

    public function testOutboxPollingCursor(): void
    {
        $ids = [];
        for ($i = 1; $i <= 5; $i++) {
            $ids[] = calEmitOutboxEvent($this->alice['id'], $i % 2 ? 'event.created' : 'event.updated', ['n' => $i], $this->db)['id'];
        }
        calEmitOutboxEvent($this->bob['id'], 'event.created', ['n' => 'bob'], $this->db);
        calEmitOutboxEvent($this->alice['id'], 'event.cancelled', [], $this->db);

        $page = calPollOutboxEvents($this->alice['id'], 0, 2, null, $this->db);
        $this->assertSame([$ids[0], $ids[1]], array_column($page['events'], 'id'));
        $this->assertSame($ids[1], $page['next_after_id']);
        $page2 = calPollOutboxEvents($this->alice['id'], $page['next_after_id'], 100, null, $this->db);
        $this->assertSame([$ids[2], $ids[3], $ids[4], $ids[4] + 2], array_column($page2['events'], 'id')); // bob's id skipped
        $this->assertSame(['n' => 3], $page2['events'][0]['payload']);
        $empty = calPollOutboxEvents($this->alice['id'], $page2['next_after_id'], 10, null, $this->db);
        $this->assertSame([], $empty['events']);
        $this->assertSame($page2['next_after_id'], $empty['next_after_id']);
        $this->assertCount(2, calPollOutboxEvents($this->alice['id'], 0, 50, 'event.updated', $this->db)['events']);
        $this->assertCount(1, calPollOutboxEvents($this->bob['id'], 0, 0, '', $this->db)['events']);
        $this->assertSame([], calEmitOutboxEvent($this->alice['id'], 'event.created', [], $this->db)['payload']);
        $this->expectException(InvalidArgumentException::class);
        calEmitOutboxEvent($this->alice['id'], 'Bad Type', [], $this->db);
    }

    public function testOutboxOwnerForViewer(): void
    {
        $this->assertSame($this->alice['id'], calOutboxOwnerForViewer($this->alice, null, $this->db));
        $this->assertSame($this->alice['id'], calOutboxOwnerForViewer($this->admin, $this->alice['id'], $this->db));
        $this->assertSame(403, $this->code(fn() => calOutboxOwnerForViewer($this->bob, $this->alice['id'], $this->db))->status);
        $this->assertSame($this->alice['id'], calOutboxOwnerForViewer($this->agent, $this->alice['id'], $this->db));
        $this->assertSame($this->agent['id'], calOutboxOwnerForViewer($this->agent, $this->agent['id'], $this->db));
        $this->policy('freebusy_only');
        $this->assertSame(403, $this->code(fn() => calOutboxOwnerForViewer($this->agent, $this->alice['id'], $this->db))->status);
        $this->expectException(InvalidArgumentException::class);
        calOutboxOwnerForViewer($this->agent, null, $this->db);
    }

    // ---------------------------------------------------------------- webhook CRUD

    private function hook(array $extra = []): array
    {
        return calCreateWebhookSubscription($this->alice['id'], $extra + ['name' => 'Broca', 'url' => 'https://hooks.example.com/in?token=abc'], $this->alice, $this->db, $this->pubDns());
    }

    public function testWebhookSecretShownOnceAndEncryptedAtRest(): void
    {
        $h = $this->hook();
        $this->assertMatchesRegularExpression('/^whsec_[0-9a-f]{48}$/', $h['signing_secret']);
        $this->assertSame(['*'], $h['event_types']);
        $this->assertSame('https://hooks.example.com/…', $h['url']);
        $listed = calListWebhookSubscriptions($this->alice['id'], $this->db);
        $this->assertCount(1, $listed);
        $this->assertStringNotContainsString($h['signing_secret'], json_encode($listed));
        $this->assertStringNotContainsString('token=abc', json_encode($listed));
        $this->assertSame(substr($h['signing_secret'], 0, 10) . '…', $listed[0]['secret_prefix']);
        $stored = (string)$this->db->query('SELECT secret_ciphertext FROM webhooks')->fetchColumn();
        $this->assertStringStartsWith('v1:', $stored);
        $this->assertStringNotContainsString($h['signing_secret'], $stored);
        $this->assertSame([], calListWebhookSubscriptions($this->bob['id'], $this->db));
        $this->assertStringNotContainsString($h['signing_secret'], json_encode($this->db->query('SELECT details_json FROM audit_logs')->fetchAll(PDO::FETCH_COLUMN)));
    }

    public function testWebhookSsrfAndValidation(): void
    {
        foreach (['http://127.0.0.1/hook', 'http://169.254.169.254/latest', 'https://10.0.0.5/x', 'ftp://example.com/x', 'http://user:pw@example.com/x', 'not a url'] as $url) {
            try {
                $this->hook(['url' => $url]);
                $this->fail("accepted $url");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Webhook URL rejected', $e->getMessage());
            }
        }
        try { // hostname resolving to a private address
            calCreateWebhookSubscription($this->alice['id'], ['url' => 'https://evil.example.com/x'], $this->alice, $this->db, static fn() => ['10.1.2.3']);
            $this->fail();
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }
        $this->assertSame([], calListWebhookSubscriptions($this->alice['id'], $this->db));
        foreach ([['url' => ''], ['event_types' => ['Bad Type']], ['event_types' => []], ['event_types' => 5], ['name' => str_repeat('n', 121)]] as $bad) {
            try {
                $this->hook($bad);
                $this->fail('accepted ' . json_encode($bad));
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame(['proposal.created', 'event.updated'], $this->hook(['event_types' => 'proposal.created, event.updated'])['event_types']);
        $this->assertSame(['*'], $this->hook(['event_types' => ['proposal.created', '*']])['event_types']);
        $this->assertSame('hooks.example.com', $this->hook(['name' => ''])['name']);
        $this->assertFalse($this->hook(['is_active' => false])['is_active']);
    }

    public function testWebhookUpdateDeleteAndPermissions(): void
    {
        $h = $this->hook();
        $u = calUpdateWebhookSubscription($h['id'], ['name' => 'Renamed', 'url' => 'https://other.example.com/x', 'event_types' => ['proposal.approved'], 'is_active' => false], $this->alice, $this->db, $this->pubDns());
        $this->assertSame(['Renamed', ['proposal.approved'], false], [$u['name'], $u['event_types'], $u['is_active']]);
        $this->assertArrayNotHasKey('signing_secret', $u);
        $this->assertSame('Renamed', calUpdateWebhookSubscription($h['id'], [], $this->alice, $this->db)['name']);
        try {
            calUpdateWebhookSubscription($h['id'], ['url' => 'http://192.168.1.1/x'], $this->alice, $this->db, $this->pubDns());
            $this->fail();
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }
        $rot = calUpdateWebhookSubscription($h['id'], ['rotate_secret' => true], $this->admin, $this->db);
        $this->assertNotSame($h['signing_secret'], $rot['signing_secret']);
        $this->assertSame(substr($rot['signing_secret'], 0, 10) . '…', $rot['secret_prefix']);

        foreach ([$this->bob, $this->agent] as $outsider) {
            $this->assertSame(403, $this->code(fn() => calUpdateWebhookSubscription($h['id'], ['name' => 'x'], $outsider, $this->db))->status);
            $this->assertSame(403, $this->code(fn() => calDeleteWebhookSubscription($h['id'], $outsider, $this->db))->status);
            $this->assertSame(403, $this->code(fn() => calCreateWebhookSubscription($this->alice['id'], ['url' => 'https://a.example.com'], $outsider, $this->db, $this->pubDns()))->status);
        }
        $this->assertSame(404, $this->code(fn() => calUpdateWebhookSubscription(999, [], $this->alice, $this->db))->status);
        $this->assertSame(404, $this->code(fn() => calDeleteWebhookSubscription(999, $this->alice, $this->db))->status);
        $this->assertTrue(calDeleteWebhookSubscription($h['id'], $this->alice, $this->db));
        $this->assertSame([], calListWebhookSubscriptions($this->alice['id'], $this->db));
    }

    // ---------------------------------------------------------------- webhook delivery

    public function testDeliverySignsBodyWithHmacSha256(): void
    {
        $h = $this->hook(['event_types' => ['proposal.created']]);
        $this->hook(['name' => 'inactive', 'is_active' => false]);
        $this->hook(['name' => 'other-type', 'event_types' => ['event.deleted']]);
        $p = $this->propose();
        $calls = [];
        $sender = function (string $url, array $headers, string $body, ?string $ip) use (&$calls): array {
            $calls[] = compact('url', 'headers', 'body', 'ip');
            return ['status' => 204, 'error' => null];
        };
        $s = calDispatchOutboxWebhooks($this->db, $sender, $this->pubDns(), 50, self::NOW);
        $this->assertSame(['processed' => 1, 'delivered' => 1, 'retry_scheduled' => 0, 'failed' => 0, 'skipped' => 0], $s);
        $this->assertCount(1, $calls);
        $c = $calls[0];
        $this->assertSame('https://hooks.example.com/in?token=abc', $c['url']);
        $this->assertSame('93.184.216.34', $c['ip']);
        $ts = (int)$c['headers']['X-Sanctum-Timestamp'];
        $this->assertSame(strtotime(self::NOW), $ts);
        $expected = 'sha256=' . hash_hmac('sha256', $ts . '.' . $c['body'], $h['signing_secret']);
        $this->assertSame($expected, $c['headers']['X-Sanctum-Signature']);
        $this->assertSame('proposal.created', $c['headers']['X-Sanctum-Event']);
        $this->assertSame('application/json', $c['headers']['Content-Type']);
        $body = json_decode($c['body'], true);
        $this->assertSame('proposal.created', $body['event_type']);
        $this->assertSame($p['id'], $body['payload']['proposal']['id']);
        $this->assertSame($body['id'], (int)$c['headers']['X-Sanctum-Delivery']);
        // delivered once only
        $ev = calPollOutboxEvents($this->alice['id'], 0, 5, null, $this->db)['events'][0];
        $this->assertSame(['delivered', self::NOW], [$ev['status'], $ev['delivered_at']]);
        $this->assertSame(0, calDispatchOutboxWebhooks($this->db, $sender, $this->pubDns(), 50, self::NOW)['processed']);
        $this->assertCount(1, $calls);
    }

    public function testDeliveryRetriesWithExponentialBackoffThenSucceeds(): void
    {
        $this->hook();
        calEmitOutboxEvent($this->alice['id'], 'event.created', ['x' => 1], $this->db);
        $mode = 'http500';
        $sender = function () use (&$mode): array {
            if ($mode === 'throw') {
                throw new \RuntimeException('connection refused');
            }
            return $mode === 'http500' ? ['status' => 500] : ($mode === 'err' ? ['status' => 0, 'error' => 'timeout'] : ['status' => 200]);
        };
        $t0 = strtotime(self::NOW);
        $s = calDispatchOutboxWebhooks($this->db, $sender, $this->pubDns(), 50, self::NOW);
        $this->assertSame(1, $s['retry_scheduled']);
        $ev = fn() => $this->db->query('SELECT * FROM outbox_events')->fetch();
        $this->assertSame(gmdate('Y-m-d\TH:i:s\Z', $t0 + 30), $ev()['next_attempt_at']);
        $this->assertSame('pending', $ev()['status']);
        // not due yet
        $this->assertSame(0, calDispatchOutboxWebhooks($this->db, $sender, $this->pubDns(), 50, gmdate('Y-m-d\TH:i:s\Z', $t0 + 10))['processed']);
        // second failure (thrown) -> 60s
        $mode = 'throw';
        calDispatchOutboxWebhooks($this->db, $sender, $this->pubDns(), 50, gmdate('Y-m-d\TH:i:s\Z', $t0 + 30));
        $this->assertSame(gmdate('Y-m-d\TH:i:s\Z', $t0 + 30 + 60), $ev()['next_attempt_at']);
        $this->assertSame('connection refused', $this->db->query('SELECT last_error FROM outbox_deliveries')->fetchColumn());
        // third failure (transport error) -> 120s
        $mode = 'err';
        calDispatchOutboxWebhooks($this->db, $sender, $this->pubDns(), 50, gmdate('Y-m-d\TH:i:s\Z', $t0 + 90));
        $this->assertSame(gmdate('Y-m-d\TH:i:s\Z', $t0 + 90 + 120), $ev()['next_attempt_at']);
        $this->assertSame(3, (int)$ev()['attempts']);
        // success
        $mode = 'ok';
        $s = calDispatchOutboxWebhooks($this->db, $sender, $this->pubDns(), 50, gmdate('Y-m-d\TH:i:s\Z', $t0 + 210));
        $this->assertSame(1, $s['delivered']);
        $this->assertSame('delivered', $ev()['status']);
        $this->assertSame(4, (int)$ev()['attempts']);
        $this->assertSame([30, 60, 120, 240, 480, 960, 1920, 3600, 3600], array_map('calOutboxBackoffSeconds', range(1, 9)));
    }

    public function testDeliveryGivesUpAfterMaxAttemptsButStaysPollable(): void
    {
        $this->hook();
        $good = $this->hook(['name' => 'good', 'url' => 'https://good.example.com/x']);
        calEmitOutboxEvent($this->alice['id'], 'event.created', [], $this->db);
        $sender = static fn(string $url, array $h, string $b, ?string $ip): array => ['status' => $url === 'https://hooks.example.com/in?token=abc' ? 503 : 200];
        $now = strtotime(self::NOW);
        for ($i = 0; $i < 8; $i++) {
            $now += 4000;
            calDispatchOutboxWebhooks($this->db, $sender, $this->pubDns(), 50, gmdate('Y-m-d\TH:i:s\Z', $now));
        }
        $ev = calPollOutboxEvents($this->alice['id'], 0, 5, null, $this->db)['events'][0];
        $this->assertSame('failed', $ev['status']);
        $this->assertSame(8, $ev['attempts']);
        $this->assertSame(0, calDispatchOutboxWebhooks($this->db, $sender, $this->pubDns(), 50, gmdate('Y-m-d\TH:i:s\Z', $now + 99999))['processed']);
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM outbox_deliveries WHERE status = 'delivered'")->fetchColumn());
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM outbox_deliveries WHERE status = 'failed'")->fetchColumn());
        unset($good);
    }

    public function testDeliveryRevalidatesSsrfAtSendTimeAndSkipsUnsubscribed(): void
    {
        $this->hook();
        calEmitOutboxEvent($this->alice['id'], 'event.created', [], $this->db);
        $sent = 0;
        $sender = function () use (&$sent): array {
            $sent++;
            return ['status' => 200];
        };
        // DNS now points at an internal address (rebinding): blocked, never sent
        $s = calDispatchOutboxWebhooks($this->db, $sender, static fn() => ['10.0.0.9'], 50, self::NOW);
        $this->assertSame([0, 1], [$sent, $s['retry_scheduled']]);
        $this->assertStringContainsString('Blocked', (string)$this->db->query('SELECT last_error FROM outbox_deliveries')->fetchColumn());

        // events for owners with no subscribers are marked handled but stay pollable
        calEmitOutboxEvent($this->bob['id'], 'event.created', [], $this->db);
        $s = calDispatchOutboxWebhooks($this->db, $sender, $this->pubDns(), 50, gmdate('Y-m-d\TH:i:s\Z', strtotime(self::NOW) + 3600));
        $this->assertSame(1, $s['skipped']);
        $this->assertSame(1, $s['delivered']);
        $this->assertCount(1, calPollOutboxEvents($this->bob['id'], 0, 5, null, $this->db)['events']);
    }

    public function testDeliveryFailsWhenSecretCannotBeDecrypted(): void
    {
        $h = $this->hook();
        $this->db->prepare('UPDATE webhooks SET secret_ciphertext = :s WHERE id = :id')->execute([':s' => 'garbage', ':id' => $h['id']]);
        $this->assertNull(calListWebhookSubscriptions($this->alice['id'], $this->db)[0]['secret_prefix']);
        calEmitOutboxEvent($this->alice['id'], 'event.created', [], $this->db);
        $s = calDispatchOutboxWebhooks($this->db, static fn() => ['status' => 200], $this->pubDns(), 50, self::NOW);
        $this->assertSame(1, $s['retry_scheduled']);
        $this->assertStringContainsString('decrypted', (string)$this->db->query('SELECT last_error FROM outbox_deliveries')->fetchColumn());
    }

    public function testDeliveryToMultipleHooksTracksEachIndependently(): void
    {
        $this->hook(['name' => 'a', 'url' => 'https://a.example.com/x']);
        $this->hook(['name' => 'b', 'url' => 'https://b.example.com/x']);
        calEmitOutboxEvent($this->alice['id'], 'event.created', [], $this->db);
        $failB = true;
        $sender = function (string $url) use (&$failB): array {
            return ['status' => str_contains($url, 'b.example') && $failB ? 500 : 200];
        };
        $s = calDispatchOutboxWebhooks($this->db, $sender, $this->pubDns(), 50, self::NOW);
        $this->assertSame([1, 1], [$s['delivered'], $s['retry_scheduled']]);
        $failB = false;
        $sent = [];
        $s = calDispatchOutboxWebhooks($this->db, function (string $url) use (&$sent): array {
            $sent[] = $url;
            return ['status' => 200];
        }, $this->pubDns(), 50, gmdate('Y-m-d\TH:i:s\Z', strtotime(self::NOW) + 60));
        $this->assertSame(['https://b.example.com/x'], $sent); // a is not re-sent
        $this->assertSame('delivered', $this->db->query('SELECT status FROM outbox_events')->fetchColumn());
    }

    public function testCurlSenderPostsBodyAndHeaders(): void
    {
        $dir = $this->tmpDir . '/recv';
        mkdir($dir);
        file_put_contents($dir . '/index.php', '<?php if (($_SERVER["REQUEST_URI"] ?? "") === "/fail") { http_response_code(500); exit; }'
            . ' file_put_contents(__DIR__ . "/got.json", json_encode(["m" => $_SERVER["REQUEST_METHOD"], "sig" => $_SERVER["HTTP_X_SANCTUM_SIGNATURE"] ?? null, "body" => file_get_contents("php://input")])); http_response_code(202);');
        $port = random_int(40001, 60000);
        $this->srv = new Process([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $dir]);
        $this->srv->start();
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline && @fsockopen('127.0.0.1', $port) === false) {
            usleep(100000);
        }
        $r = calOutboxCurlSend("http://127.0.0.1:$port/hook", ['X-Sanctum-Signature' => 'sha256=abc', 'Content-Type' => 'application/json'], '{"a":1}', null);
        $this->assertSame([202, null], [$r['status'], $r['error']]);
        $got = json_decode((string)file_get_contents($dir . '/got.json'), true);
        $this->assertSame(['POST', 'sha256=abc', '{"a":1}'], [$got['m'], $got['sig'], $got['body']]);
        // pinned address (host name is mapped to the pinned IP) and a 5xx
        $r = calOutboxCurlSend("http://hook.test:$port/fail", [], '{}', '127.0.0.1');
        $this->assertSame(500, $r['status']);
        $r = calOutboxCurlSend("http://[::1]:$port/hook", [], '{}', null);
        $this->assertNotNull($r['error']);
        $r = calOutboxCurlSend('http://hook6.test:1/hook', [], '{}', '::1');
        $this->assertNotNull($r['error']);
    }
}
