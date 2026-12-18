# Agent policies

Sanctum Calendar is *agent-first*: AI agents (accounts with `account_type = agent`) get their own API keys and act on a human owner's calendars **only through an explicit policy**. Policies are enforced server-side on every request; SMCP tool profiles are an additional, client-side narrowing layer.

## Principles

* **Deny by default.** No active policy row for `(agent, owner[, calendar])` means `403 policy.no_policy`.
* **Humans own policies.** Only the calendar owner or a human admin can create, change or delete a policy (`upsert-agent-policy.php`, `delete-agent-policy.php`). Agents calling them get `403 auth.human_required`.
* **Calendar-specific beats wildcard.** A policy with `calendar_id` set overrides the owner's wildcard policy (`calendar_id = null`) for that calendar. A disabled calendar-specific policy never silently falls back to a broader wildcard.
* **Agents never decide proposals** and cannot change availability schedules.
* Agents acting on **their own** calendars are not subject to policies.

## Permission levels

Each level includes everything below it.

| # | `permission_level` | Allowed actions | Typical use |
|---|---|---|---|
| 1 | `freebusy_only` | `freebusy` — merged busy intervals, find-slots; **no titles, no details** | Scheduling assistant that only needs availability |
| 2 | `read_details` | + `read_events` — list/get/search events, calendars, poll outbox | Briefing / summarising agents |
| 3 | `propose_hold` | + `propose_hold` — create proposals with tentative holds (**default for new policies**) | CRM / email / task agents suggesting meetings |
| 4 | `book_within_rules` | + `create_event` — only when **all guardrails pass** | Trusted booking agent |
| 5 | `full_manage` | + `update_event`, `delete_event`, guardrail-free `create_event` | Fully delegated assistant |

When an action is denied, the response (`PolicyDeniedError` in the SDK) carries `details`: `action`, `permission_level`, `violations[]`, `fallback_action`. Codes:

| Code | Meaning |
|---|---|
| `policy.no_policy` | No (or inactive) policy for this agent / calendar |
| `policy.not_owner` | Caller is neither the owner nor an agent |
| `policy.insufficient_permission` | Level too low (e.g. `freebusy_only` asking for `read_events`) |
| `policy.approval_required` | Level 3-4 attempting a mutation it may not do directly (`update_event`, `delete_event`); `fallback_action: "propose_hold"` |
| `policy.guardrail_exceeded` | `book_within_rules` `create_event` violated a guardrail; `violations[]` lists each; `fallback_action: "propose_hold"` |

## Guardrails (`book_within_rules`)

Stored on the policy row and returned as policy fields. They are checked for `create_event` at level 4 (level 5 skips them). The `violations[].rule` names are the field names.

| Field | Range / default | Rule |
|---|---|---|
| `max_duration_minutes` | 1-1440, default 60 | Longest allowed event |
| `min_notice_minutes` | 0-525600, default 60 | Start must be at least this far in the future |
| `max_advance_days` (alias `max_horizon_days`) | 0-3650, default 30 | Start may not be further out than this |
| `allowed_schedule_id` | schedule id or `null` | Event must fall inside this working-hours schedule (`outside_schedule`) |
| `allow_double_book` (alias `allow_override_conflicts`) | bool, default false | When false, any overlap with a busy block violates `allow_double_book` |
| `auto_confirm_max_attendees` | 0-500, default 5 | More attendees than this violates the rule |
| `allowed_source_types` | subset of `crm`, `tasks`, `email`, `agent`; `[]` = any | The event's `source_type` (default `agent`) must be listed |
| `hold_ttl_minutes` | 15-10080, default 1440 | Lifetime of holds created by `propose-event` (see below) |
| recurrence | always | Recurring events (`rrule`) can never be auto-booked (`recurrence` violation) |

Example (`upsert-agent-policy`):

```json
{
  "agent_user_id": 7,
  "calendar_id": null,
  "permission_level": "book_within_rules",
  "max_duration_minutes": 45,
  "min_notice_minutes": 120,
  "max_advance_days": 14,
  "allowed_schedule_id": 3,
  "allow_double_book": false,
  "auto_confirm_max_attendees": 3,
  "allowed_source_types": ["crm", "agent"],
  "hold_ttl_minutes": 720,
  "is_active": true
}
```

Dry-run any decision without side effects: `check-agent-policy.php` (SDK `check_agent_policy`, CLI `check-agent-policy`) always answers `200` with `decision.allowed`, `decision.code`, `decision.violations` and `decision.fallback_action`.

## What agents see

* **Free/busy** returns only merged time intervals (optionally title-free `sources` tags). `include_details` is honoured only for a *human* reading their *own* calendar.
* **Calendar scope:** a policy pinned to specific calendars clamps `list-calendars`, `freebusy`, `find-slots`, `search-events` to those calendars. Pinned-only agents with no overlap see nothing.
* **Proposals:** an agent lists only the proposals it created, without event titles/details, and must pass `owner_user_id`.

## Hold TTL and the imminent-slot guard

`propose-event` (action `create_event`) creates a **tentative hold** event that blocks free/busy while a human decides. Expiry (locked product decision, VISUAL-SPEC §6.4):

```
expires_at = min(now + hold_ttl_minutes, slot_start - 2h)
```

**Imminent-slot guard:** if `slot_start - 2h <= now` the hold would get a zero/negative TTL, so none is stored: `expires_at = null`, `is_imminent = true` (alias `urgent = true`) and the UI shows a `⚡ Decide now` chip. A slot that has already started is rejected with `422 proposal.past_slot`. `tools/expire-holds.php` (run every minute) cancels holds past `expires_at` and marks their proposals `expired`; `proposals-count.php` reports `urgent` pending proposals.

Approving re-checks live conflicts: `409 proposal.conflict_detected` (`conflicts[]`) unless `force_conflicts` is set. Rejecting or expiring frees the slot.

## SMCP tool profiles vs server enforcement

`smcp_plugin/calendar/tool_profiles.py` decides which tools an agent *sees*; the server decides what an API key may *do*. Always configure both:

| SMCP profile | Pair with policy level | Notes |
|---|---|---|
| `calendar_freebusy` | `freebusy_only` | `freebusy`, `find-slots`, `list-calendars`, `tool-help`; zero event-detail tools |
| `calendar_scheduler` | `propose_hold` | + `propose-event`, `list-proposals`, `get-proposal`, `proposals-count`, `list-availability` |
| `calendar_assistant` | `read_details` … `full_manage` | + event read/create/update/delete, booking types (read), external busy, ICS export, outbox |
| `calendar_admin` | human admin key | + approvals, calendars, availability, policies, feeds, ICS import, webhooks, users, keys, audit |
| `amy_calendar` | the logged-in human's hidden `amy_bridge` key | Amy's embedded chat tools; no user/key/webhook/feed/policy mutations |
| `full` | any | every command except `health` |

A profile never grants anything: exposing `create-event` to an agent whose policy is `propose_hold` still yields `policy.approval_required`, and the agent is expected to fall back to `propose-event`. Conversely, a narrow profile keeps an over-privileged key from being *used* in ways the deployment did not intend.
