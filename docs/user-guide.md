# Sanctum Calendar — user guide

How to use the signed-in calendar and the public booking page. API details are in [api.md](api.md). Policy levels are in [agent-policies.md](agent-policies.md).

Screenshots below are from a local run of this repo. They are **CC BY-SA 4.0** (see [LICENSE-DOCS](../LICENSE-DOCS)).

## Sign in

1. Open `/admin/login.php`.
2. Sign in with the username and password from `tools/bootstrap-admin.php`.
3. You land on the week view. The top bar is **Calendar**, **Proposals**, **Booking Types**, **Agents**, then **Settings** and your name.

On a phone the same pages fold into a menu button. Agenda is the default mobile layout.

## Read the week

![Week view, hey skin](screenshots/week-hey-desktop.png)

*Week view, `hey` skin, Wednesday seed. Solid blocks are confirmed events. The hatched block is a tentative hold. The grey block is Busy from an external feed (no title).*

- **Today**, the arrows, and the mini-month jump the visible range.
- **Day / Week / Month / Agenda** change the grid.
- **Filters** on the left toggle calendars and the external Busy overlay.
- **+ New** opens the create-event drawer.
- Times are shown in your timezone (**Settings**). Stored times are UTC.

The same week in the other skins:

| ledger | brutalist | obsidian |
|---|---|---|
| ![ledger](screenshots/week-ledger-desktop.png) | ![brutalist](screenshots/week-brutalist-desktop.png) | ![obsidian](screenshots/week-obsidian-desktop.png) |

Change skin under **Settings → Appearance**. Public booking pages stay neutral and ignore skins.

## Create and edit an event

1. Click **+ New**, or click an empty slot.
2. Set title, start, end, calendar, location, and description.
3. Save. The event appears on the grid immediately.

Edits use optimistic locking: if someone (or an agent at Full Manage) changed the event first, you get a conflict and the stored version so you can merge.

Recurring events follow RFC 5545 (`DAILY` / `WEEKLY` / `MONTHLY` / `YEARLY` plus the usual BY* fields). Import and export `.ics` from the calendar tools.

## Decide proposals

![Pending proposal](screenshots/proposals-hey-desktop.png)

*Proposals. One pending hold from Amy: Intro Call w/ Jason, no conflicts, 23h 59m left on the hold.*

Agents at **Propose hold** (level 3) cannot put a confirmed meeting on your calendar. They create a **tentative hold**. You:

1. Open **Proposals** (the badge is the pending count).
2. Read the slot, the agent, the reason, and whether anything conflicts.
3. **Approve**, **Edit & Approve**, or **Reject**. Decisions are one at a time. There is no bulk approve in v1.

Keyboard: `J` / `K` move, `A` approve, `E` edit and approve, `R` reject.

Holds expire (default 24 hours, or two hours before the slot, whichever comes first). A slot that has already started cannot be proposed. Run `tools/expire-holds.php` every minute in production.

## Let people book you

1. Open **Booking Types** and create a type (duration, slug, working hours, questions if you want them).
2. Share `https://<your-host>/book.php?slug=<slug>` (the admin page shows the live link).
3. The guest picks a free slot and enters a name and email. You get a confirmed event, unless the type requires approval — then it lands as a proposal.

![Public booking confirmation](screenshots/public-book-confirmed.png)

*Guest confirmation. The public page shows guest time and host time, then offers `.ics` and Google Calendar.*

Public booking needs no account. Rate limits and a honeypot sit on the public endpoints.

## Agents

Open **Agents**. Create an agent account, mint its API key (shown once), and set a policy:

| Level | Typical use |
|---|---|
| Free/busy only | Availability, no titles |
| Read details | Briefings |
| Propose hold | Default for new policies — suggest, you decide |
| Book within rules | Trusted booking, guardrails on |
| Full manage | Fully delegated assistant |

Deny by default: no policy means the agent cannot act on your calendars. Agents never approve their own proposals. Full matrix: [agent-policies.md](agent-policies.md).

## Ask Amy

![Ask Amy](screenshots/ask-amy-desktop.png)

*Ask Amy drawer over the week view. The companion answers from the same calendar you are looking at.*

The floating chat button opens **Ask Amy**. She can read your schedule and propose holds. She uses your hidden bridge key, so she cannot do more than you can.

Ask Amy is off until the host has `CALENDAR_AMY_BRIDGE_POLL_SECRET` and a Broca worker that polls the bridge. The Calendar server never calls an LLM itself.

## External busy feeds

**Settings** (or Feeds) lets you subscribe to a public `.ics` URL. Calendar fetches it on a cron (`tools/poll-feeds.php`). Only busy intervals land on your grid — titles stay off. Feed URLs are stored encrypted.

## Mobile

![Mobile agenda](screenshots/agenda-hey-mobile.png)

*Agenda on a 390×844 viewport. Confirmed events, a booking, a hold, and Busy.*

Use **Agenda** on a phone. Filters and **+ New** stay reachable. The Ask Amy button stays in the corner.

## Settings

- Timezone and appearance (the four skins).
- Availability / working hours (used by find-slots and public booking).
- API keys for scripts and agents.
- Private calendar feed token for Apple / Google / Thunderbird subscription (`/feed.php?token=…`).

## What this app does not do in v1

- No Google / Outlook OAuth. External calendars are read-only `.ics` overlays plus `.ics` import/export.
- No mailbox or DM connectors. Agents read mail elsewhere and talk to Calendar over `/api/*.php`.
- The host is not live until someone deploys it. This repo on GitHub is the source of truth for v1.

## License

Code: [AGPL-3.0-or-later](../LICENSE). This guide and the screenshots: [CC BY-SA 4.0](../LICENSE-DOCS).
