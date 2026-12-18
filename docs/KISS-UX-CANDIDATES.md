# Sanctum Calendar — Top 10 KISS Interface Decisions (P0-2)

> **Status:** Candidate decisions for P0-3 review (Athena & Mark). Locks into `docs/VISUAL-SPEC.md` after review.
> **Inputs:** P0-1 Visionboard (Cal.com, Notion Calendar/Cron, HEY Calendar, Fantastical, UX reviews) and the shipped Sanctum skins in
> `sanctum-invoicing/public/includes/skin-lab-env.php` and `sanctum-{invoicing,tasks}/public/assets/skins/{hey,ledger,brutalist,obsidian}.css`.
> **Stack constraint:** PHP 8.3 + SQLite + Bootstrap 5 + vanilla ES modules + CSS custom properties. No Node, no SPA, no build step.

**Guiding rule:** Every screen has one main job and one primary button. If a feature needs a tutorial, cut it from v1.

---

## 1. Top navigation & information architecture

**Decision:** Five primary items, plus Settings on the right. Nothing else goes in the top bar.

```
[◆ Calendar]  Calendar · Proposals (3) · Booking Types · Agent Policies · Sources        ⚙ Settings
```

| Item | Route | Job |
|---|---|---|
| **Calendar** | `/admin/index.php` | See and edit time. Landing page. |
| **Proposals** `(n)` | `/admin/proposals.php` | Approve or reject agent holds. The badge shows the pending count. |
| **Booking Types** | `/admin/booking-types.php` | Public booking links (Cal.com-style event types). |
| **Agent Policies** | `/admin/policies.php` | What each agent may do on its own. |
| **Sources** | `/admin/sources.php` | Calendars, colors and external `.ics` feeds (show/hide, sync status). |
| ⚙ **Settings** | `/admin/settings.php` | Appearance (skin), timezone, week start, 12h/24h, account. |

- **Proposals badge:** a pill with the pending count, polled every 60s from a lightweight `GET /api/proposals/count`. Hidden at 0, never "0". Below 768px the nav collapses into Bootstrap's `navbar-expand-md` hamburger. The hamburger itself carries a dot when proposals are pending, so the badge never disappears behind the collapse.
- **Booked meetings have no separate page.** They are events on the Calendar, filterable in the rail.
- **Light-nav rule** (carried over from `invSkinUsesLightNav`): `hey`, `ledger` and `brutalist` use `navbar-light`. `obsidian` uses `data-bs-theme="dark"`. This avoids the invisible white hamburger on light chrome.
- **No Skin Lab bar** (`calSkinShouldShowCompBar()` returns `false`). The skin is set in Settings → Appearance. The resolution chain matches Tasks and Invoicing: `?preview_skin=` → `admin_users.skin_slug` → `config.default_skin_slug` → `hey`.

---

## 2. Default views & responsive breakpoints

**Decision:** Desktop opens to a 7-day Week view and mobile opens to Agenda. Month and Day are always one click away. The URL is the only state: `?view=week&date=2026-12-18`. That makes views deep-linkable and keeps the Back button working, with no local storage.

| Width | Default view | Filter rail | Notes |
|---|---|---|---|
| `< 768px` | **Agenda** (today and the next 14 days, grouped by day, sticky day headers) | Hidden; filters live in a sheet behind a toolbar icon | View switcher becomes a compact `Agenda · Day · Month` segmented control. No Week view on mobile. |
| `768–1199px` | **Week** | Collapsed to a 44px icon strip; expands as an overlay | Grid hours 07:00–20:00 visible; scrolls to `now − 1h` on load. |
| `≥ 1200px` | **Week** | Expanded, 220px, collapsible with `[` | Mini-month at the top of the rail, then calendar checkboxes with color swatches, then a "Busy (external)" toggle. |

**Toolbar (all views):** `[Today]  ‹ ›  Dec 14 – 20, 2026        Day · Week · Month · Agenda   [+ New]`

- **Today pill:** the today column header shows the date number inside a filled pill (`--cal-today-bg`/`--cal-today-fg`). The `[Today]` button only jumps; the pill marks the day.
- **Current-time hairline:** 1px `--cal-now` across today's column with a 7px dot at the gutter edge, repositioned every 60s. Other days show a faint 1px tick at the same height so you can read the time across the week.
- **Month view:** events render as single-line chips, max 3 per cell, then `+N more`, which opens Day view.
- **Day view:** the same column as the Week grid, full width.
- **Keyboard (desktop):** `T` today · `←`/`→` previous/next range · `D`/`W`/`M`/`A` switch view · `N` new event · `[` toggle rail · `G` then `P` go to Proposals · `?` cheat-sheet modal. All shortcuts are ignored while focus is in an input.

---

## 3. Event block visual grammar

**Decision:** There are three states, and each is distinguishable without color: fill/border pattern, a text label and an icon all differ. Text on an event always uses `--cal-text-primary` on a soft tint, never colored text on a colored fill.

| | **Confirmed** | **Tentative agent hold** | **External `.ics` busy (ghost)** |
|---|---|---|---|
| Fill | `color-mix(in srgb, var(--ev) var(--cal-ev-fill-pct), var(--cal-bg-surface))` | Same tint, overlaid with 45° hatching: `repeating-linear-gradient(45deg, var(--cal-hold-hatch) 0 2px, transparent 2px 7px)` | `--cal-ghost-bg` (neutral, about 6% ink) |
| Border | **3px solid left rail** in `--ev`; no other border | **1.5px dashed** border on all sides in `--ev`; left rail also dashed | None |
| Title | `--cal-text-primary`, weight 600 | Prefixed **"Hold · "** (visible text, read by screen readers) | Literal **"Busy"** in `--cal-ghost-fg`; source name only in the tooltip |
| Chips | none | **TTL chip** top-right: `⏳ 2h 14m` (tabular-nums). Turns `--cal-danger` when under 15m. **Provenance chip** bottom: agent glyph + `Amy · CRM #482` | none |
| Interaction | Click opens the edit drawer; drag moves; bottom-edge drag resizes | Click opens the **proposal card** inline (Approve / Reject / Edit & Approve), not the generic editor | Not clickable or draggable (`pointer-events: none`) except the tooltip |
| Layering | Takes part in overlap-lane layout | Takes part in overlap-lane layout | **Background layer:** painted full-width behind events, never takes up an overlap lane |

- **Conflict:** any confirmed event or hold that overlaps another confirmed event gets a 2px `--cal-danger` outline and a `⚠` glyph next to the title.
- **Expired hold:** while it waits for server GC (garbage collection), the block drops to ghost opacity (0.45) with a strikethrough title. It never disappears silently while you are looking at it.
- **Short blocks (< 30 min):** one line only. Chips collapse to icon-only (`⏳`, agent glyph) with full text in `title=`/`aria-label`.
- **Color source:** each calendar or source picks from the skin's six-swatch palette `--cal-ev-1…6` (see §8). Hex values are never stored per event.

---

## 4. Event create/edit ergonomics

**Decision:** One editor component. It is a right-side slide-over on desktop and a full-height sheet on mobile, both Bootstrap Offcanvas (`offcanvas-end` / `offcanvas-bottom h-100`). The grid stays visible behind it on desktop.

- **Create:** drag across empty grid time (desktop), click an empty slot (default 30 min), press `N`, or tap `+ New` in the mobile toolbar. **There is no mobile FAB (floating action button)**; bottom-right belongs to Ask Amy (§9).
- **Width:** 420px desktop. The drawer footer is sticky: `[Delete]` on the left (text link, with confirm), `[Cancel] [Save]` on the right.
- **Fields, in order:** Title (autofocused) → When (date + start, then duration chips `15 · 30 · 45 · 60 · custom`; the end time is derived) → Calendar (swatch select) → Location / video link → Attendees → Notes. Everything after Calendar sits under a **"More"** disclosure that stays open once used.
- **Optimistic UI:** on Save the block moves or appears immediately and the drawer closes. A failure reverts the block and reopens the drawer with the error.
- **Optimistic lock:** every form carries `version` (integer, incremented on every write). On `409 Conflict` the drawer stays open with a banner pinned above the fields:

  > ⚠ **This event changed while you were editing** — Amy moved it to 3:00 PM, 2 min ago.
  > `[Review changes]` `[Keep mine & overwrite]`

  *Review changes* highlights the differing fields inline (theirs vs. yours). Overwrite resubmits with the new `version`. Silent overwrite never happens.
- **Escape** closes the drawer if nothing changed. If something changed, it asks "Discard changes?" first.
- **Undo toast** (8s, bottom-left so it never collides with Amy) for move, resize and delete.

---

## 5. Proposals approval inbox (`/admin/proposals.php`)

**Decision:** A single-column list of cards sorted by **TTL ascending** (soonest to expire first). Each card can be decided in one click without opening anything.

```
┌───────────────────────────────────────────────────────────────────┐
│ ◉ Amy  ·  for Jordan Lee (Acme)                     ⏳ expires 1h 52m │
│                                                                   │
│ Thu Dec 21 · 2:00 – 2:30 PM PST   (30 min, Google Meet)           │
│ "Renewal check-in Jordan requested in Tuesday's email."           │
│                                                                   │
│ ● No conflicts          ↗ CRM · Deal #482 "Acme renewal"          │
│                                                                   │
│ [ Approve ]   [ Edit & Approve ]   Reject                         │
└───────────────────────────────────────────────────────────────────┘
```

- **Header:** agent avatar and name, who the meeting is with, and the TTL countdown (right-aligned, tabular-nums, `--cal-danger` under 1h).
- **Slot line:** the largest text on the card, in the viewer's timezone, with duration and location type.
- **Rationale:** a single sentence written by the agent, max 140 characters, truncated with a `title=` tooltip.
- **Live conflict badge:** `● No conflicts` (`--cal-ok`) or `▲ Overlaps "Dentist" 2:15 PM` (`--cal-danger`). Rechecked when the page regains focus and every 60s. The server always rechecks on Approve; a new conflict returns 409 and the card updates in place.
- **Provenance link:** a typed chip, `CRM`, `Tasks` or `Email`, that opens the source record in a new tab. A proposal without provenance shows `Agent-initiated` in muted text.
- **Actions:**
  - **Approve** (primary): converts the hold to confirmed. The card collapses with an **Undo** toast (8s).
  - **Edit & Approve** (secondary): opens the §4 drawer prefilled; its button reads **"Save & Approve"**.
  - **Reject** (text button): rejects immediately. An optional one-line "Tell Amy why" field appears in the undo toast and can be ignored.
- **Keyboard:** `J`/`K` move focus between cards · `A` approve · `E` edit & approve · `R` reject.
- **Empty state:** "Nothing waiting. Agents will put proposals here." plus a link to Agent Policies.
- **Mobile:** the same cards, full width. Actions stay inline in the card (no sticky bottom bar), so they can never sit under the Amy bubble.

---

## 6. Agent Policies & Booking Types ergonomics

### Agent Policies (`/admin/policies.php`)
**Decision:** One row per agent. Each row has a **5-level segmented control** (Bootstrap `btn-group`), with a plain-English sentence under it that restates what was selected.

| Level | Label | Meaning (sentence shown under the selector) |
|---|---|---|
| 0 | **Off** | "Amy cannot touch your calendar." |
| 1 | **Suggest** | "Amy can suggest times in chat but places nothing on the calendar." |
| 2 | **Hold & Ask** *(default)* | "Amy places tentative holds; you approve each one in Proposals." |
| 3 | **Auto: Internal** | "Amy books internal and known contacts automatically within your guardrails; others need approval." |
| 4 | **Autopilot** | "Amy books anything within your guardrails. You'll see it on the calendar." |

**Guardrails** (one shared card under the agent rows; per-agent overrides behind "Customize for this agent"):
Working hours (start/end + weekday checkboxes) · Minimum notice (hours) · Buffer between meetings (min) · Max agent-booked meetings per day · Default hold TTL (hours, default 24) · Protected blocks (pick a calendar whose events can never be moved by agents).

- Levels 3–4 show a one-time confirm the first time they are selected: "Amy will create confirmed events without asking."
- Saving is explicit (`[Save policies]`) and audit-logged. There is no autosave for permissions.

### Booking Types (`/admin/booking-types.php`)
**Decision:** A card grid. Each card shows **Name · duration · location type · active toggle**, plus a **one-click `Copy link`** button. The button uses `navigator.clipboard`, its label changes to `Copied ✓` for 2s, and it falls back to a select-all input.

- A secondary `↗ Preview` link opens `/book.php?slug=…` in a new tab.
- Create and edit reuse the §4 drawer pattern: Name, slug (auto-derived and editable, uniqueness validated inline), duration chips, location, availability (reuses the Guardrails working hours by default), and a "Requires approval" toggle that routes bookings into Proposals.

---

## 7. Public Booking Page (`/book.php?slug=…`)

**Decision:** A Cal.com-style single card with **its own minimal stylesheet** (`assets/book.css`). Public pages load **no admin skin, no Google Fonts and no Amy bubble**. They use the system font stack and one configurable `--book-accent` (default `#0047ff`, contrast-checked against white).

**Desktop (≥ 992px): one card, max-width 1060px, three columns `280px | 1fr | 260px`**

| Left: context | Center: date | Right: time |
|---|---|---|
| Host avatar and name · booking type title · `⏱ 30 min` · `📹 Google Meet` · description (clamped to 4 lines) · **timezone select** | Month grid with `‹ ›`. Available days are bold with an accent dot; unavailable days are muted and `disabled`. Today is ringed. | Selected day header + **`12h / 24h` toggle**. Vertical list of slot buttons, each with a green availability dot. |

- **Selecting a slot** expands that button inline into `[ 2:00 PM ] [Confirm →]`, the Cal.com split pattern. Confirm swaps the card to a two-column step: summary on the left, then Name, Email and Notes on the right, then `[Book]`.
- **Timezone:** auto-detected with `Intl.DateTimeFormat().resolvedOptions().timeZone`. The select is searchable and grouped by region. Changing it re-renders slots client-side; no reload.
- **12h/24h:** the default comes from the browser locale's `hourCycle`. The visitor's choice persists in `localStorage`.
- **On success:** a confirmation screen with the slot in both the visitor's and the host's timezone. The `.ics` download starts **immediately** from the submit response (`Content-Disposition: attachment`, triggered once), and a big `Download .ics again` button and an "Add to Google Calendar" link are also shown.
- **Race condition:** submit re-validates on the server. A taken slot returns `409`, which shows "That time was just taken. Here are the nearest open times," with the slot list refreshed in place.
- **Mobile (< 768px):** a vertical two-step flow. **Step 1** shows the collapsed host header (one line, tap to expand details) and the month grid. **Step 2** shows `‹ Back` + the day + the slot list, then the form. The timezone and 12h/24h controls sit above the slot list.
- **Accessibility:** the month grid uses real `<button>` elements with full `aria-label="Thursday, December 21, 5 times available"`. Arrow keys move between days.

---

## 8. Understated 4-skin token contract (`--cal-*`)

**Decision:** Port the shared skin layer by renaming `--st-*`/`--inv-*` to `--cal-*` with **identical base values**, which keeps the suite at parity. Then add one small block of **calendar-only tokens per skin**. Calendar components may only use `--cal-*` tokens; hard-coded colors in component CSS fail review.

### 8a. Base tokens (copied 1:1 from the Tasks/Invoicing skins)
`--cal-bg-app · bg-surface · bg-soft · bg-elevated · bg-input · border-subtle · border-strong · text-primary · text-secondary · text-muted · accent · accent-soft · accent-hover · shadow-sm · shadow-md · radius · radius-sm`

### 8b. Calendar-only tokens

| Token | `hey` (HEY Bold) | `ledger` (Ledger & Ink) | `brutalist` (Brutalist Signal) | `obsidian` (Obsidian Focus) |
|---|---|---|---|---|
| `--cal-today-bg` / `-fg` | `#0047ff` / `#fff` | `#1a1814` / `#fffdf8` | `#000` / `#fff` (square) | `#e8a838` / `#0a0b0f` |
| `--cal-now` | `#e5252a` | `#9b1c1c` (oxblood) | `#ff2a00` (signal) | `#e8a838` |
| `--cal-grid-line` / `-hour` | `rgba(0,0,0,.08)` / `.16` | `rgba(26,24,20,.08)` / `.18` | `rgba(0,0,0,.18)` / `#000` | `rgba(242,235,227,.06)` / `.12` |
| `--cal-ev-fill-pct` | `14%` | `12%` | `18%` | `24%` |
| `--cal-hold-hatch` | `rgba(0,71,255,.16)` | `rgba(26,24,20,.12)` | `rgba(0,0,0,.22)` | `rgba(242,235,227,.14)` |
| `--cal-ghost-bg` / `-fg` | `rgba(0,0,0,.05)` / `#444` | `rgba(26,24,20,.05)` / `#6b6458` | `rgba(0,0,0,.08)` / `#333` | `rgba(242,235,227,.05)` / `#8f877c` |
| `--cal-ok` | `#0a7a3d` | `#2f5d3a` | `#006b2e` | `#6fcf8e` |
| `--cal-danger` | `#c8102e` | `#9b1c1c` | `#b00000` | `#ff6b6b` |
| `--cal-ev-radius` | `6px` | `0` | `0` | `6px` |
| `--cal-ev-1…6` | Bright primaries (blue, red, green, amber, violet, teal) | Muted inks (ink-blue, oxblood, forest, ochre, plum, slate) | Saturated signal set; 4px rail | Desaturated pastels tuned for the dark surface |
| `--cal-focus-ring` | `0 0 0 3px #e8f0ff, 0 0 0 5px #0047ff` | `0 0 0 2px #1a1814` | `0 0 0 3px #000` (offset 2px) | `0 0 0 3px rgba(232,168,56,.35)` |

### 8c. Skin guardrails learned from the existing CSS
1. **`ledger` and `brutalist` use black as the accent** (`#1a1814`, `#000`). Never derive event colors or "selected" states from `--cal-accent`. Use the `--cal-ev-*` palette, plus `--cal-ok` and `--cal-danger` for state.
2. **`ledger` sets every `status-*-soft` token to `transparent`**, and `brutalist` defines none. Calendar code must not rely on the status tokens.
3. **Brutalist display type is enormous** (`h1` up to 5.4rem; lane labels up to 7.4rem via `::after`). Scope it to `.page-header__title` only. Grid text, event titles and drawer fields use body size (0.8–0.95rem) and are **never `text-transform: uppercase`**. Condensed caps are allowed only for day headers.
4. **HEY "stamp frames"** (2px black border + offset shadow) go on cards, drawers, proposal cards and buttons only, **never on event blocks**, which would turn the week into a black mesh. Events keep only the rail.
5. **Brutalist has no shadows.** Drawer and modal elevation must fall back to `border: 2px solid var(--cal-border-strong)`. Never rely on `--cal-shadow-md` alone to separate layers.
6. **Obsidian:** keep the amber TTL warning separate from the gold accent by using `--cal-danger` (red) for urgency. Gold is identity, never alarm.
7. **Verified contrast** (WCAG, measured on the shipped values): muted text on its surface is ≥ 5.1:1 in all four skins, and the accent on the surface is ≥ 6.2:1 where the accent is colored (`hey` 6.28, `obsidian` 8.69). The proposed `--cal-ok`/`--cal-danger` values are ≥ 5.4:1 on their surfaces. Any new `--cal-ev-*` swatch must keep `text-primary` at ≥ 4.5:1 on its tinted fill; the PR checklist runs a contrast script.

---

## 9. Ask Amy bubble & companion drawer

**Decision:** A 56px bubble fixed at the bottom right on every `/admin/*` page. **It hides whenever any drawer, sheet or modal is open.** The right edge holds one drawer at a time.

- **Position:** `right: 24px; bottom: 24px` on desktop. On mobile, `right: 16px; bottom: calc(16px + env(safe-area-inset-bottom) + var(--cal-bottom-bar-h, 0px))`. Any page that adds a sticky bottom bar sets `--cal-bottom-bar-h`, so the bubble lifts above it automatically.
- **Single-drawer rule:** the Amy drawer and the event drawer (§4) share the same `offcanvas-end` slot, 400–420px wide. Opening one closes the other. When Amy drafts an event, the Amy drawer swaps to the event drawer prefilled, with a `‹ Back to Amy` link. The bubble can therefore never cover **Save**, **Approve** or **Book**.
- **Mobile:** Amy opens as a full-height bottom sheet with the input pinned above the keyboard.
- **Context handoff:** the drawer reads `data-amy-context` from `<main>`: the visible range, the selected event id, and the focused proposal id. "Move this to Friday" then works without restating what "this" is.
- **Attention dot:** a small `--cal-danger` dot on the bubble when Amy has asked a question you haven't seen. There are no bouncing or pulsing animations, and `prefers-reduced-motion` is respected throughout.
- **Shortcut:** `/` opens Amy, which doubles as v1 command/search.
- **Never on public pages** (`/book.php`).

---

## 10. Open forks for P0-3 (Athena & Mark)

1. **Bulk approve in v1?** Should Proposals include an `Approve all conflict-free (n)` button, or stay strictly one at a time? *Recommendation:* one at a time for v1, to build trust in agent judgment; add bulk once the audit log shows a low reject rate.
2. **Default autonomy and hold TTL.** Should new agents start at **Level 2 (Hold & Ask, 24h TTL)** or the more conservative **Level 1 (Suggest)**? And should the TTL be a fixed duration, or "until N hours before the slot," whichever comes first? *Recommendation:* Level 2 with `min(24h, slot_start − 2h)`.
3. **Public booking branding.** Should `/book.php` stay fully neutral (system fonts, `--book-accent` only), or inherit the **site default skin's accent and display font** for brand continuity? Note that `ledger` and `brutalist` have black accents, which make weak CTAs. *Recommendation:* neutral page, with an accent picker in Booking Types settings.

---

### Explicitly out of v1 (KISS cuts)
Multi-timezone side-by-side gutters · natural-language quick-add bar (Amy covers it via `/`) · drag between calendars in the rail · round-robin or team booking · recurring-event exception editor beyond "this / all" · per-event custom hex colors.
