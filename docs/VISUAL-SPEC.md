# Sanctum Calendar — Visual & UX Contract (P0-3, LOCKED)

> **Status:** LOCKED. This file supersedes `docs/KISS-UX-CANDIDATES.md` wherever the two disagree.
> **Implemented by:** P4-2 (skin layer and tokens), P5-1 (Calendar grid and drawer), P5-2 (Proposals and Agents), P5-3 (Booking Types and `/book.php`), P5-4 (Settings, Feeds and Ask Amy).
> **Stack:** PHP 8.3 + SQLite + Bootstrap 5 + vanilla ES modules + CSS custom properties. No Node, no SPA, no build step.
> **Keywords:** **MUST**, **MUST NOT** and **SHOULD** are normative. Anything not stated here follows `KISS-UX-CANDIDATES.md`.

**Guiding rule:** each screen has one main job and one primary button. If a feature needs a tutorial, it is not in v1.

---

## 0. Athena's locked decisions (verbatim)

1. **No bulk approve in v1** on Proposals — strictly one-by-one Approve / Edit & Approve / Reject to preserve trust.
2. **Default agent policy:** `propose_hold` for every new agent. Hold TTL formula: `min(hold_ttl_minutes, slot_start - 2h)` with an explicit **imminent-slot guard**: if `slot_start - 2h <= now`, do NOT create a negative/zero-TTL expiring hold — surface as an urgent/immediate human decision (no negative TTLs).
3. **Public booking page (`/book.php`):** Neutral clean public brand with configurable `--book-accent` (default `#0047ff`), NEVER inheriting the admin skin (so guests never see brutalist display type).
4. **KISS tweaks locked:**
   - **(a) Grid cleanliness:** Remove the provenance chip from event blocks on the calendar grid. Keep provenance (`CRM` / `Tasks` / `Email` / `Agent`) inside the Event Drawer and on Proposals Inbox cards. On the grid, a tentative hold is purely: dashed border + 45deg hatch + `"Hold · "` prefix + TTL chip.
   - **(b) Top nav trimmed to 4 + Settings:** `Calendar | Proposals (n) | Booking Types | Agents | Settings`. External `.ics` Feeds & personal subscription feed live inside **Settings** (a `Feeds & Sync` tab/section in `/admin/settings.php` AND/OR clean sub-route `/admin/feeds.php` linked under Settings tabs — keep `/admin/feeds.php` working as a Settings tab so routes stay modular!).
   - **(c) Single shared right-side drawer + Ask Amy bubble hides whenever any drawer/modal is open** — locked exactly as proposed.
5. **Canonical backend route & enum alignment (critical so UI matches API 1:1):** see §1 (routes), §7 (`permission_level` labels) and §10 (skins and `--cal-*` tokens).

---

## 1. Routes (canonical, 1:1 with backend)

| Route | Screen | Top-nav item |
|---|---|---|
| `/admin/index.php` | Calendar (landing) | **Calendar** |
| `/admin/proposals.php` | Proposals inbox | **Proposals (n)** |
| `/admin/booking-types.php` | Booking Types | **Booking Types** |
| `/admin/agents.php` | Agents & Policies | **Agents** |
| `/admin/settings.php` | Settings. Tabs: `?tab=appearance` (default), `?tab=availability` | **Settings** |
| `/admin/feeds.php` | Settings → **Feeds & Sync** tab (its own route, rendered inside the Settings shell) | **Settings** (active) |
| `/admin/companion.php` | Ask Amy fullscreen companion | none (reached from the Amy drawer's `⤢ Expand`) |
| `/book.php?slug=…` | Public booking page | n/a (public) |
| `/feed.php?token=…` | Private ICS feed (`text/calendar`) | n/a (public, token-gated) |

- The candidate routes `/admin/policies.php` and `/admin/sources.php` are **retired**. They MUST NOT be created, and links to them MUST NOT exist.
- `/admin/settings.php?tab=feeds` MUST respond `302` to `/admin/feeds.php`, so there is exactly one Feeds & Sync implementation.
- Settings tab bar (identical markup on `settings.php` and `feeds.php`, rendered by one shared include):
  `Appearance` → `/admin/settings.php?tab=appearance` · `Timezone & Availability` → `/admin/settings.php?tab=availability` · `Feeds & Sync` → `/admin/feeds.php`.
  These are real links (`<a class="nav-link">` inside `nav-tabs`), not JS tabs. The active tab carries `aria-current="page"`.

---

## 2. Global chrome & required HTML attributes

### 2.1 `<html>` (every `/admin/*` page)

```html
<html lang="en" data-bs-theme="light|dark" data-skin-comp="hey|ledger|brutalist|obsidian">
```

| Attribute | Values | Rule |
|---|---|---|
| `data-skin-comp` | `hey` · `ledger` · `brutalist` · `obsidian` | The resolved skin slug. All skin CSS is scoped as `html[data-skin-comp="<slug>"]`, the same as Invoicing and Tasks. |
| `data-bs-theme` | `dark` when the skin is `obsidian`; `light` for the other three | Drives Bootstrap 5.3 component theming. |

- **Skin resolution chain:** `?preview_skin=` (admins only, not persisted) → `users.skin_slug` → `app_settings['default_skin_slug']` → `hey`. An unknown slug falls through to the next step.
- **Navbar:** `hey`, `ledger` and `brutalist` use `navbar-light`. `obsidian` relies on `data-bs-theme="dark"`. There is no Skin Lab comp bar in Calendar.

### 2.2 `<body>` overlay state

```html
<body data-cal-overlay="closed|open">
```

`data-cal-overlay="open"` is set while **any** offcanvas, modal or sheet is shown (on Bootstrap `show.bs.offcanvas` / `show.bs.modal`) and reset to `closed` on the final `hidden.bs.*`. The Ask Amy bubble is hidden by CSS alone:
`body[data-cal-overlay="open"] .cal-amy-bubble { display: none; }`

### 2.3 `<main>` Amy context

```html
<main id="cal-main" data-amy-context='{"page":"calendar","view":"week","range_start":"2026-12-14","range_end":"2026-12-20","tz":"America/Chicago","selected_event_id":null,"focused_proposal_id":null}'>
```

- The value is JSON with exactly these keys. `page` ∈ `calendar | proposals | booking-types | agents | settings | feeds`. `view` ∈ `day | week | month | agenda | null`. Absent concepts are `null`, never omitted.
- Pages update it client-side when the range, selection or focused proposal changes. The Amy drawer reads it at send time.
- Server output is JSON-encoded and HTML-attribute-escaped (`htmlspecialchars(json_encode(...), ENT_QUOTES)`).

### 2.4 Top navigation

```
[◆ Calendar]   Calendar · Proposals (3) · Booking Types · Agents                ⚙ Settings
```

- Exactly **4 items + Settings**, in this order. Settings is right-aligned.
- **Proposals badge:** a `badge rounded-pill` with the pending count, polled every 60s from `GET /api/proposals/count` (`{"pending":n,"urgent":m}`). It is hidden at 0 and never renders "0". When `urgent > 0` the badge uses `--cal-danger`.
- **Below 768px** the nav collapses (`navbar-expand-md`). The hamburger toggler carries a 6px dot while `pending > 0`, so the count is never hidden by the collapse.

### 2.5 Shared component attributes (normative hooks for JS and tests)

| Element | Attributes |
|---|---|
| Event block | `data-event-id`, `data-status="confirmed\|tentative"`, `data-ev="1"…"6"`, `data-version`, and `data-hold-expires-at` (ISO-8601 UTC, or empty string when urgent; holds only) |
| External busy block | `data-busy-feed-id` |
| Shared drawer | `#cal-drawer.offcanvas.offcanvas-end` with `data-drawer-mode="event\|proposal\|amy\|booking-type"` |
| Proposal card | `data-proposal-id`, `data-version`, `data-urgent="0\|1"` |
| Ask Amy bubble | `button.cal-amy-bubble` with `aria-label="Ask Amy"` and `data-attention="0\|1"` |

---

## 3. Responsive breakpoints (exact)

Bootstrap 5 defaults are used: `md = 768px`, `lg = 992px`, `xl = 1200px`. Media queries are written mobile-first (`min-width`).

| Range | Calendar default view | Filter rail | Shared drawer | Ask Amy | `/book.php` layout |
|---|---|---|---|---|---|
| `< 768px` | **Agenda** (today + 14 days). Switcher shows `Agenda · Day · Month`; **no Week** | Hidden; filter sheet opens from a toolbar icon | `offcanvas-bottom` at `h-100` (full-height sheet) | Bubble at `right:16px; bottom: calc(16px + env(safe-area-inset-bottom) + var(--cal-bottom-bar-h, 0px))`; drawer is a full-height sheet | Two-step vertical flow |
| `768–991px` | **Week** | 44px icon strip; expands as an overlay | `offcanvas-end`, 420px | `right:24px; bottom:24px` | One card, two columns: context collapsed into a header row, then `date \| time` |
| `992–1199px` | **Week** | 44px icon strip; expands as an overlay | `offcanvas-end`, 420px | same | Three columns `280px \| 1fr \| 260px`, card max-width 1060px |
| `≥ 1200px` | **Week** | Expanded 220px, toggled with `[` | `offcanvas-end`, 420px | same | same |

- An explicit `?view=` in the URL always overrides the default view. If `?view=week` is requested below 768px, it renders as Day.
- The URL is the only view state: `?view=week&date=2026-12-18`. Nothing is kept in local storage.
- The Week grid scrolls to `now − 1h` on load and shows 07:00–20:00 without scrolling at ≥ 768px.

---

## 4. Calendar grid — event visual grammar

Every state is distinguishable **without color**: border pattern, text and icon all differ. Event text is always `--cal-text-primary` on a soft tint, never colored text on a colored fill.

| | **Confirmed** | **Tentative hold** (`status=tentative`) | **External busy (ghost)** |
|---|---|---|---|
| Fill | `color-mix(in srgb, var(--ev) var(--cal-ev-fill-pct), var(--cal-bg-surface))` | The same tint **+ 45° hatch**: `repeating-linear-gradient(45deg, var(--cal-hold-hatch) 0 2px, transparent 2px 7px)` | `--cal-ghost-bg` |
| Border | Solid left rail, `var(--cal-ev-rail-w)` wide, in `--ev` | **1.5px dashed** border on all sides in `--ev`, including the left edge | none |
| Title | `--cal-text-primary`, weight 600 | Visible text prefix **`Hold · `** + title | Literal **`Busy`** in `--cal-ghost-fg`. The feed name (and the title when `show_titles_to_owner=1`) appears in the tooltip only |
| Chips | **none** | **TTL chip only**, top-right (see below) | none |
| Click | Opens the shared drawer in `event` mode | Opens the shared drawer in `proposal` mode | Not interactive (`pointer-events:none`); tooltip only |
| Layering | Takes part in overlap lanes | Takes part in overlap lanes | Background layer, full column width, never takes a lane |

`--ev` is set per block from its calendar's palette slot: `.cal-ev[data-ev="3"] { --ev: var(--cal-ev-3); }`.

**Locked (4a):** event blocks on the grid **MUST NOT** render a provenance chip, agent glyph or source label, in any state or at any size. A hold on the grid is exactly: dashed border + 45° hatch + `Hold · ` prefix + TTL chip. Nothing else.

**TTL chip.** The chip background is `--cal-bg-surface`, the text is tabular-nums, and it has a 1px `--cal-border-subtle` border.

| Condition | Chip text | Color |
|---|---|---|
| `expires_at − now ≥ 15 min` | `⏳ 2h 14m` | `--cal-text-secondary` |
| `0 < expires_at − now < 15 min` | `⏳ 12m` | `--cal-danger` |
| Urgent (no expiry, §6.2) | `⚡ Decide now` | `--cal-danger`, weight 700 |

- **Short blocks (< 30 min):** one line. The chip collapses to its icon (`⏳` or `⚡`), with the full text in `title` and `aria-label`.
- **Conflict:** a confirmed event or hold that overlaps another confirmed event gets a 2px `--cal-danger` outline **and** a `⚠` glyph before the title. Conflict is never signalled by color alone.
- **Expired or lapsed hold** (waiting for server GC): opacity 0.45 and a struck-through title. It is never removed silently while on screen.
- **Today and now:** the today column header date sits in a pill (`--cal-today-bg` / `--cal-today-fg`). The now line is a 1px `--cal-now` hairline with a 7px dot at the gutter; other days get a faint tick at the same height. Both reposition every 60s.
- **Month view:** single-line chips, max 3 per cell, then `+N more`, which opens Day view. Holds keep the dashed border and the `Hold · ` prefix; the hatch is dropped at chip size.

### 4.1 Calendar color storage

Calendars choose a **palette slot**, never a hex value: `calendars.color` ∈ `ev-1 … ev-6`.
> ⚠ **Schema follow-up (for P1/P4-2, not done in P0-3):** `001_initial.sql` currently defaults `calendars.color` to `'#2563eb'`. Change the default to `'ev-1'`. Until then, any non-`ev-N` value MUST render as `ev-1`. The swatch picker (in the filter rail's calendar `⋯` menu and on Feeds & Sync) shows exactly the 6 skin swatches.

---

## 5. Shared right-side drawer (single drawer rule) — locked (4c)

- There is **one** offcanvas element, `#cal-drawer` (`offcanvas-end`, 420px; full-height `offcanvas-bottom` below 768px). Event edit, proposal review, booking-type edit and Ask Amy all render into it, switched by `data-drawer-mode`. Opening one mode replaces the current one; there is never a second drawer.
- When Amy drafts an event, the drawer swaps from `amy` to `event` mode, prefilled, with a `‹ Back to Amy` link in the header.
- **Ask Amy bubble hides whenever any drawer, sheet or modal is open** (§2.2). It can therefore never cover **Save**, **Approve** or **Book**.
- **Elevation:** the drawer and modals use `--cal-shadow-md` **plus** `border-left: 2px solid var(--cal-border-strong)`. This is required because `brutalist` has no shadows.

### 5.1 `event` mode

- **Fields, in order:** Title (autofocused) → When (date + start, then duration chips `15 · 30 · 45 · 60 · custom`; the end is derived) → Calendar (swatch select) → under a **More** disclosure: Location / meeting URL → Attendees → Notes.
- **Provenance (lives here, not on the grid):** when `events.source_type ≠ 'manual'`, a row under the title shows the typed chip (`CRM` / `Tasks` / `Email` / `Agent`, mapping in §6.3) and `source_ref`. The row links to `source_url` in a new tab when one is present.
- **Footer (sticky):** `Delete` on the left (text link, with confirm); `[Cancel] [Save]` on the right.
- **Optimistic lock:** the form carries `version`. On `409` a banner is pinned above the fields: "⚠ This event changed while you were editing — {actor} {change}, {ago}." with `[Review changes]` and `[Keep mine & overwrite]`. Changes are never silently overwritten.
- **Escape** closes immediately when nothing changed; otherwise it asks "Discard changes?".
- **Undo toast:** 8s, **bottom-left**, for move, resize, delete, approve and reject.

### 5.2 `proposal` mode

Opened by clicking a hold on the grid. It renders the same card as §6.1 (including its provenance chip) with the same three actions.

---

## 6. Proposals inbox (`/admin/proposals.php`)

### 6.1 Card

```
┌───────────────────────────────────────────────────────────────────┐
│ ◉ Amy  ·  for Jordan Lee (Acme)                    ⏳ expires 1h 52m │
│ Thu Dec 21 · 2:00 – 2:30 PM CST   (30 min, Google Meet)            │
│ "Renewal check-in Jordan requested in Tuesday's email."            │
│ ● No conflicts                 [CRM] Deal #482 "Acme renewal" ↗    │
│ [ Approve ]   [ Edit & Approve ]   Reject                          │
└───────────────────────────────────────────────────────────────────┘
```

- **Header:** agent name, who the meeting is with, and the TTL (right-aligned, tabular-nums; `--cal-danger` under 1h).
- **Action verb:** for `action=reschedule` the slot line reads `Move "{title}" → {new slot}`. For `action=cancel` it reads `Cancel "{title}" · {slot}`.
- **Slot line:** the largest text on the card, in the viewer's timezone.
- **Rationale:** one sentence, max 140 characters, with the full text in `title`.
- **Live conflict badge:** `● No conflicts` (`--cal-ok`) or `▲ Overlaps "Dentist" 2:15 PM` (`--cal-danger`). Rechecked on focus and every 60s. The server always rechecks on Approve; a `409` updates the card in place.
- **Provenance chip:** required on every card (§6.3).
- **Sort order:** urgent cards first, then by `expires_at` ascending.

### 6.2 Decisions — one at a time (locked #1)

| Action | Style | Effect |
|---|---|---|
| **Approve** | `btn-primary` | Hold → confirmed. The card collapses and an Undo toast (8s) appears. |
| **Edit & Approve** | `btn-outline` | Drawer in `event` mode, prefilled; its primary button reads **Save & Approve**. |
| **Reject** | text button | Rejects immediately. The undo toast offers an optional one-line "Tell Amy why" field, saved to `proposals.decision_note`. |

- **There is no bulk approve in v1.** Proposals MUST NOT have row checkboxes, select-all, `Approve all`, multi-select keyboard chords, or any API endpoint that decides more than one proposal per request.
- **Keyboard:** `J` / `K` move focus between cards. `A`, `E` and `R` act on the **focused card only**.
- **Empty state:** "Nothing waiting. Agents will put proposals here." followed by a link to **Agents**.
- **History:** a collapsed `Decided in the last 7 days` section below the list. It is read-only, shows status (`approved`, `rejected`, `expired`, `withdrawn`), and has no actions.
- **Mobile:** the same cards at full width. Actions are inline in the card; there is no sticky bottom bar.

### 6.3 Provenance chip mapping (`source_type` → label)

| `source_type` | Chip |
|---|---|
| `crm` | `CRM` |
| `tasks` | `Tasks` |
| `email` | `Email` |
| `agent` (default), or any other value | `Agent` |

The chip is a neutral outline pill (`--cal-border-strong`, `--cal-text-secondary`). It links to `source_url` in a new tab when one is present. **Where it appears:** the drawer (event and proposal modes) and Proposals cards. **Never on the grid.**

### 6.4 Hold TTL & imminent-slot guard (locked #2)

The server computes this when a hold proposal is created. The UI never computes TTL itself; it only counts down to `expires_at`.

```
cutoff = slot_start − 120 min
if slot_start <= now:            reject request → 422 "slot_in_past"
elif cutoff <= now:              URGENT: expires_at = NULL  (no expiring hold; no zero/negative TTL)
else:                            expires_at = min(now + hold_ttl_minutes, cutoff)   // always > now
```

- `hold_ttl_minutes` comes from `agent_policies.hold_ttl_minutes` (default `1440`).
- **Urgent proposals:** the API returns `"urgent": true`. The tentative hold event is still placed so the slot is protected, but **without an expiry**. The grid chip reads `⚡ Decide now`, the card sorts first with `data-urgent="1"`, and the nav badge turns `--cal-danger`. The proposal moves to `expired` only when `slot_start` passes (GC), never by a TTL.

---

## 7. Agents & Policies (`/admin/agents.php`)

One row per agent account (`users.account_type='agent'`). Each row has a **5-segment control** (`btn-group` of radio buttons) bound 1:1 to `agent_policies.permission_level`. The sentence under the control restates the selected level.

| Enum value (API / DB) | UI label | Sentence (verbatim) |
|---|---|---|
| `freebusy_only` | **Free/Busy Only** | "Can check open times; never sees titles or attendees." |
| `read_details` | **Read Details** | "Can read events and attendees; cannot create holds or book." |
| `propose_hold` *(default)* | **Hold & Ask** | "Places tentative holds; you approve each one in Proposals." |
| `book_within_rules` | **Book in Rules** | "Auto-books within your guardrails; falls back to Proposals when exceeded." |
| `full_manage` | **Full Manage** | "Full create/edit/cancel on scoped calendars; every action audit-logged." |

- **The default for every new agent is `propose_hold`.** There is no "off" level in the enum. Disabling an agent is the row's `Active` switch (`is_active=0`).
- Segments appear in the order above. Below 768px the control renders as a vertical radio list with the same labels and sentences.
- Selecting `book_within_rules` or `full_manage` for the first time shows a confirm modal: "This agent will create confirmed events without asking."
- **Guardrails** (per policy row, behind `Guardrails ▾`; fields map 1:1 to columns):
  Scope calendar (`calendar_id`; empty means all) · Max meeting length (`max_duration_minutes`) · Minimum notice (`min_notice_minutes`) · Book up to N days ahead (`max_advance_days`) · Availability schedule (`allowed_schedule_id`) · Hold expires after (`hold_ttl_minutes`, entered in hours, stored in minutes) · Allow double-booking (`allow_double_book`) · Auto-confirm up to N attendees (`auto_confirm_max_attendees`) · Allowed sources (`allowed_source_types_json`, checkboxes `crm`/`tasks`/`email`/`agent`).
- Saving is explicit (`[Save policy]`) and audit-logged. There is no autosave.

---

## 8. Booking Types (`/admin/booking-types.php`)

- **Card grid:** title · duration · location · `Active` switch · **`Copy link`** (`navigator.clipboard`; the label changes to `Copied ✓` for 2s; falls back to a select-all input) · `↗ Preview` (opens `/book.php?slug=…` in a new tab).
- **Create/edit** uses the shared drawer in `booking-type` mode. Fields: Title, slug (auto-derived, editable, uniqueness checked inline), duration chips, buffers before/after, minimum notice, max advance days, location / meeting URL template, availability schedule, calendar, and **Requires approval** (routes bookings into Proposals).
- **Public page accent:** one `Public page accent` color input in the page header, stored as `app_settings['book_accent']` (default `#0047ff`). Save MUST reject a value whose contrast against `#ffffff` is below 4.5:1, with an inline error. `#0047ff` measures 6.28:1.

---

## 9. Public booking page (`/book.php?slug=…`) — locked #3

- **Neutral brand, never the admin skin.** The page MUST NOT emit `data-skin-comp`, MUST NOT load any `assets/skins/*.css`, Google Fonts or display faces, and MUST NOT render the Amy bubble. Its `<html>` is exactly `<html lang="en" data-bs-theme="light">`.
- **Stylesheet:** `assets/book.css` only (on top of Bootstrap). It uses the system font stack and these tokens:
  `--book-accent` (from `app_settings['book_accent']`, default `#0047ff`, emitted inline on `<html style="--book-accent:#0047ff">`), `--book-bg: #f6f7f9`, `--book-surface: #ffffff`, `--book-text: #111418`, `--book-muted: #5b6470`, `--book-border: #e3e6ea`, `--book-radius: 12px`.
- **Desktop (≥ 992px):** a single card, max-width 1060px, three columns `280px | 1fr | 260px`: context (host, title, `⏱ 30 min`, location, description clamped to 4 lines, **timezone select**) | month grid | selected day + **12h/24h toggle** + slot list. Picking a slot splits it into `[ 2:00 PM ] [Confirm →]`, which swaps the card to a summary + Name / Email / Notes + `[Book]`.
- **768–991px:** a two-column card (`date | time`) with the context as a collapsed header row.
- **< 768px:** two steps. Step 1 is the collapsed host header and the month grid. Step 2 is `‹ Back`, the day, timezone and 12h/24h, the slots, and then the form.
- **Timezone:** auto-detected from `Intl.DateTimeFormat().resolvedOptions().timeZone`. Changing it re-renders slots client-side. The 12h/24h default comes from the locale `hourCycle`; the visitor's choice persists in `localStorage`.
- **Success:** the slot is shown in both the guest's and the host's timezone. The `.ics` download starts once, automatically, followed by a `Download .ics again` button and an "Add to Google Calendar" link.
- **Race:** a `409` shows "That time was just taken. Here are the nearest open times." and refreshes the slots in place.
- **Accessibility:** days are real `<button>` elements with `aria-label="Thursday, December 21, 5 times available"`, and arrow keys move between days.

---

## 10. Four-skin token contract (`--cal-*`)

Calendar component CSS MAY reference only `--cal-*` tokens (and `--book-*` on `/book.php`). A hard-coded color in component CSS fails review. Each skin file `assets/skins/<slug>.css` declares all tokens under `html[data-skin-comp="<slug>"]`.

### 10.1 Base tokens (1:1 port of the shipped `--inv-*` values)

| Token | `hey` | `ledger` | `brutalist` | `obsidian` |
|---|---|---|---|---|
| `--cal-bg-app` | `#e9edf3` | `#faf6ef` | `#d8d8d6` | `#0a0b0f` |
| `--cal-bg-surface` | `#ffffff` | `#fffdf8` | `#ececea` | `#14161c` |
| `--cal-bg-soft` | `#ffffff` | `#f5f0e6` | `#cfcfcf` | `#101218` |
| `--cal-bg-elevated` | `#ffffff` | `#fffdf8` | `#f2f2f0` | `#1a1d24` |
| `--cal-bg-input` | `#ffffff` | `#ffffff` | `#ffffff` | `#0d1117` |
| `--cal-border-subtle` | `#000000` | `rgba(26,24,20,.14)` | `#000000` | `rgba(242,235,227,.10)` |
| `--cal-border-strong` | `#000000` | `rgba(26,24,20,.28)` | `#000000` | `rgba(242,235,227,.20)` |
| `--cal-text-primary` | `#000000` | `#1a1814` | `#000000` | `#f2ebe3` |
| `--cal-text-secondary` | `#111111` | `#3d3830` | `#111111` | `#cfc5b8` |
| `--cal-text-muted` | `#444444` | `#6b6458` | `#333333` | `#8f877c` |
| `--cal-accent` | `#0047ff` | `#1a1814` | `#000000` | `#e8a838` |
| `--cal-accent-soft` | `#e8f0ff` | `#efe9dc` | `#c8c8c6` | `rgba(232,168,56,.12)` |
| `--cal-accent-hover` | `#0036cc` | `#000000` | `#000000` | `#f0b84a` |
| `--cal-shadow-sm` | `2px 2px 0 rgba(0,0,0,.12)` | `0 1px 2px rgba(26,24,20,.08), 0 5px 14px rgba(26,24,20,.05)` | `none` | `0 1px 2px rgba(0,0,0,.55), 0 7px 18px rgba(0,0,0,.28)` |
| `--cal-shadow-md` | `3px 3px 0 rgba(0,0,0,.14)` | `0 2px 4px rgba(26,24,20,.1), 0 8px 20px rgba(26,24,20,.06)` | `none` | `0 12px 32px rgba(0,0,0,.55)` |
| `--cal-radius` / `-sm` | `12px` / `8px` | `0` / `0` | `0` / `0` | `10px` / `8px` |

### 10.2 Calendar-only tokens

| Token | `hey` | `ledger` | `brutalist` | `obsidian` |
|---|---|---|---|---|
| `--cal-today-bg` / `-fg` | `#0047ff` / `#ffffff` | `#1a1814` / `#fffdf8` | `#000000` / `#ffffff` | `#e8a838` / `#0a0b0f` |
| `--cal-now` | `#e5252a` | `#9b1c1c` | `#ff2a00` | `#e8a838` |
| `--cal-grid-line` | `rgba(0,0,0,.08)` | `rgba(26,24,20,.08)` | `rgba(0,0,0,.18)` | `rgba(242,235,227,.06)` |
| `--cal-grid-hour` | `rgba(0,0,0,.16)` | `rgba(26,24,20,.18)` | `#000000` | `rgba(242,235,227,.12)` |
| `--cal-ev-fill-pct` | `14%` | `12%` | `18%` | `24%` |
| `--cal-ev-rail-w` | `3px` | `3px` | `4px` | `3px` |
| `--cal-ev-radius` | `6px` | `0` | `0` | `6px` |
| `--cal-hold-hatch` | `rgba(0,71,255,.16)` | `rgba(26,24,20,.12)` | `rgba(0,0,0,.22)` | `rgba(242,235,227,.14)` |
| `--cal-ghost-bg` | `rgba(0,0,0,.05)` | `rgba(26,24,20,.05)` | `rgba(0,0,0,.08)` | `rgba(242,235,227,.05)` |
| `--cal-ghost-fg` | `#444444` | `#6b6458` | `#333333` | `#8f877c` |
| `--cal-ok` | `#0a7a3d` | `#2f5d3a` | `#006b2e` | `#6fcf8e` |
| `--cal-danger` | `#c8102e` | `#9b1c1c` | `#b00000` | `#ff6b6b` |
| `--cal-focus-ring` | `0 0 0 3px #e8f0ff, 0 0 0 5px #0047ff` | `0 0 0 2px #1a1814` | `0 0 0 3px #000000` (offset 2px) | `0 0 0 3px rgba(232,168,56,.35)` |

### 10.3 Event palette `--cal-ev-1 … --cal-ev-6` (exact hex)

| Slot | `hey` (bright primaries) | `ledger` (muted inks) | `brutalist` (signal set) | `obsidian` (dark-tuned pastels) |
|---|---|---|---|---|
| `--cal-ev-1` | `#0047ff` blue | `#2b4c7e` ink-blue | `#0033cc` blue | `#8fb3e8` blue |
| `--cal-ev-2` | `#d1242f` red | `#7a2840` claret | `#d40000` red | `#e8949a` rose |
| `--cal-ev-3` | `#16804f` green | `#4a6b3a` moss | `#007a33` green | `#8fcfa6` green |
| `--cal-ev-4` | `#b35c00` amber | `#8a6200` ochre | `#b34700` orange | `#e0be7a` amber |
| `--cal-ev-5` | `#6e3ad6` violet | `#6b3a5e` plum | `#7a00cc` violet | `#b9a2e3` lavender |
| `--cal-ev-6` | `#00777a` teal | `#4a5866` slate | `#006b75` teal | `#86c9c4` teal |

### 10.4 Verified contrast (WCAG 2.x relative luminance)

The fill is `color-mix(ev, fill-pct, bg-surface)`. The **hold** column is the worst case: the tint with a hatch stripe composited on top. The **rail** column is the swatch against `--cal-bg-surface` (non-text, target ≥ 3:1).

| Skin | Slot | Tint | `text-primary` / tint | / tint + hatch | Rail / surface |
|---|---|---|---|---|---|
| hey | ev-1 | `#dbe5ff` | 16.70 | 13.12 | 6.28 |
| hey | ev-2 | `#f9e0e2` | 16.81 | 13.10 | 5.24 |
| hey | ev-3 | `#deede6` | 17.40 | 13.58 | 4.96 |
| hey | ev-4 | `#f4e8db` | 17.45 | 13.56 | 4.72 |
| hey | ev-5 | `#ebe3f9` | 16.93 | 13.25 | 6.48 |
| hey | ev-6 | `#dbecec` | 17.23 | 13.47 | 5.36 |
| ledger | ev-1 | `#e6e8e9` | 14.39 | 11.33 | 8.47 |
| ledger | ev-2 | `#efe3e2` | 14.19 | 11.17 | 9.37 |
| ledger | ev-3 | `#e9ebe1` | 14.77 | 11.62 | 5.98 |
| ledger | ev-4 | `#f1eada` | 14.83 | 11.66 | 5.40 |
| ledger | ev-5 | `#ede6e6` | 14.37 | 11.31 | 8.64 |
| ledger | ev-6 | `#e9e9e6` | 14.60 | 11.49 | 7.18 |
| brutalist | ev-1 | `#c2cbe5` | 12.92 | 7.86 | 7.57 |
| brutalist | ev-2 | `#e8c2c0` | 12.85 | 7.82 | 4.67 |
| brutalist | ev-3 | `#c2d7c9` | 13.89 | 8.41 | 4.63 |
| brutalist | ev-4 | `#e2cec0` | 13.84 | 8.38 | 4.65 |
| brutalist | ev-5 | `#d7c2e5` | 12.70 | 7.74 | 6.58 |
| brutalist | ev-6 | `#c2d5d5` | 13.74 | 8.32 | 5.28 |
| obsidian | ev-1 | `#323c4d` | 9.45 | 6.43 | 8.42 |
| obsidian | ev-2 | `#47343a` | 9.74 | 6.60 | 7.87 |
| obsidian | ev-3 | `#32423d` | 8.93 | 6.12 | 10.03 |
| obsidian | ev-4 | `#453e33` | 8.90 | 6.09 | 10.17 |
| obsidian | ev-5 | `#3c384c` | 9.60 | 6.51 | 8.04 |
| obsidian | ev-6 | `#2f4144` | 9.06 | 6.20 | 9.61 |

Every swatch meets **≥ 4.5:1** for text, and ≥ 6.09:1 even under the hold hatch. State colors on `--cal-bg-surface`:

| Skin | `--cal-ok` | `--cal-danger` | `--cal-ghost-fg` / `--cal-ghost-bg` |
|---|---|---|---|
| hey | 5.43 | 5.88 | 8.72 |
| ledger | 7.52 | 8.02 | 5.21 |
| brutalist | 5.65 | 6.24 | 8.95 |
| obsidian | 9.47 | 6.52 | 4.56 |

P4-2 MUST add a contrast check (PHP CLI, no Node) that recomputes this table from the skin files and fails below 4.5:1 (text) or 3:1 (rail).

### 10.5 Skin guardrails

1. `ledger` and `brutalist` use a black accent. **Never** derive event colors or selected states from `--cal-accent`. Use `--cal-ev-*`, `--cal-ok` and `--cal-danger`.
2. Do not use the Invoicing/Tasks `status-*-soft` tokens; `ledger` sets them transparent and `brutalist` lacks them.
3. Brutalist display type is scoped to `.page-header__title` only. Grid text, event titles, drawer fields and proposal cards use body size (0.8–0.95rem) and are **never** `text-transform: uppercase`. Condensed caps are allowed only on day headers.
4. HEY stamp frames (2px black border + offset shadow) go on cards, drawers, proposal cards and buttons; **never on event blocks**.
5. Brutalist has no shadows. Layer separation always includes a `2px solid var(--cal-border-strong)` border (§5).
6. Obsidian: gold (`--cal-accent`) is identity, never alarm. Urgency always uses `--cal-danger`.
7. `prefers-reduced-motion: reduce` disables drawer slide, bubble and toast transitions. There are no pulsing or bouncing animations in any skin.

---

## 11. Settings (`/admin/settings.php`, `/admin/feeds.php`)

The tab bar is described in §1. Each tab has one primary `[Save]` button.

| Tab | Route | Contents |
|---|---|---|
| **Appearance** | `/admin/settings.php?tab=appearance` | 4 skin cards (`hey`, `ledger`, `brutalist`, `obsidian`), each with a live mini-preview: one confirmed block, one hold and one ghost. Saves `users.skin_slug`. Admins also see the "Site default skin" control (`app_settings['default_skin_slug']`). |
| **Timezone & Availability** | `/admin/settings.php?tab=availability` | Timezone (`users.timezone`), week start, 12h/24h, and the default availability schedule (`availability_schedules`, weekday rows + overrides). |
| **Feeds & Sync** | `/admin/feeds.php` | **(1) My calendars & private feeds:** per calendar its name, swatch (`ev-1…6`), `include_in_freebusy`, export mode (`full` / `busy_only`), and private feed URL `/feed.php?token=…` with `Copy` and `Rotate token` (rotating requires confirmation and invalidates the old URL). **(2) External `.ics` subscriptions** (`external_feeds`): name, masked URL, include in free/busy, show titles to me, poll interval, and a sync status pill (`last_status`, `last_synced_at`, and `last_error` in a tooltip), plus a `Sync now` button. |

---

## 12. Ask Amy

- **Bubble:** 56px, fixed bottom-right on every `/admin/*` page **except** `/admin/companion.php`. It is never shown on `/book.php` or `/feed.php`. Its position follows §3. It hides via `body[data-cal-overlay="open"]` (§2.2).
- **Drawer:** the shared drawer in `amy` mode. On send it reads `#cal-main[data-amy-context]`. A `⤢ Expand` link in the header opens `/admin/companion.php`, carrying the same context as a `?ctx=` parameter (URL-encoded JSON).
- **Companion (`/admin/companion.php`):** a fullscreen chat column (max-width 760px, centred) with the same skin and nav. It shows no bubble.
- **Attention:** a small `--cal-danger` dot (`data-attention="1"`) appears when Amy has asked an unseen question. There is no animation.
- **Shortcut:** `/` opens Amy, unless focus is in an input.

---

## 13. Keyboard (desktop, ignored while typing)

`T` today · `←`/`→` previous/next range · `D`/`W`/`M`/`A` switch view · `N` new event · `[` toggle rail · `G` then `P` Proposals · `/` Ask Amy · `?` cheat-sheet modal · on Proposals: `J`/`K` focus, `A`/`E`/`R` act on the focused card only.

---

## 14. Out of v1

Bulk approve (any form) · multi-timezone gutters · natural-language quick-add bar · dragging between calendars · round-robin/team booking · recurring exception editor beyond "this / all" · per-event or per-calendar custom hex colors · public-page theming beyond `--book-accent` · buffer-between-meetings and max-meetings-per-day agent guardrails (no backing columns in `001_initial.sql`).

---

## 15. Acceptance checklist (for P4-2 / P5-x PR review)

- [ ] The top nav renders exactly `Calendar | Proposals (n) | Booking Types | Agents | Settings`. `policies.php` and `sources.php` do not exist.
- [ ] `/admin/feeds.php` renders inside the Settings shell with the Feeds & Sync tab active; `settings.php?tab=feeds` → 302.
- [ ] `<html>` carries `data-skin-comp` and `data-bs-theme` (`dark` only for `obsidian`). `<main>` carries a valid `data-amy-context` JSON.
- [ ] Grid event blocks contain no provenance chip in any state. A hold = dashed + hatch + `Hold · ` + TTL chip.
- [ ] Provenance chips appear in the drawer and on Proposals cards, using the §6.3 mapping.
- [ ] Opening any offcanvas or modal hides the Amy bubble. Only one `#cal-drawer` exists in the DOM.
- [ ] Proposals has no checkboxes, select-all, or bulk endpoint.
- [ ] The hold TTL follows §6.4. `slot_start − 2h <= now` gives `expires_at = NULL`, `urgent: true` and a `⚡ Decide now` chip; no zero or negative TTL is ever stored.
- [ ] The Agents segmented control writes exactly the 5 enum values and shows the §7 labels and sentences verbatim. New agents default to `propose_hold`.
- [ ] `/book.php` has no `data-skin-comp`, no skin CSS and no Amy bubble. `--book-accent` defaults to `#0047ff`, and saves below 4.5:1 against white are rejected.
- [ ] The contrast script passes for all 4 skins × 6 swatches.
