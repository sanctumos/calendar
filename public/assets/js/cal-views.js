// Sanctum Calendar — Calendar workspace (vanilla ES module, no build step).
// Week / Day / Month / Agenda views, overlap lanes, mini-month + filter rail, shared #cal-drawer
// event editor (with the 409 optimistic-lock banner) and the inline proposal decision card.
// Contract: docs/VISUAL-SPEC.md §2-§6 and §13. All DOM is built with createElement/textContent (no innerHTML).
//
// cal-shell.js (loaded first, same document order) exposes calApiFetch, calToast, calSetAmyContext and
// calRegisterShortcut on window; they are used through window so a second module instance is never created.

const doc = document;
const W = window;
const app = doc.getElementById('cal-app');

// ====================================================================== small helpers

/** Safe DOM builder: strings become text nodes, never HTML. */
function h(tag, props = {}, ...kids) {
    const el = doc.createElement(tag);
    for (const [k, v] of Object.entries(props ?? {})) {
        if (v === null || v === undefined || v === false) {
            continue;
        }
        if (k === 'class') {
            el.className = v;
        } else if (k === 'text') {
            el.textContent = String(v);
        } else if (k === 'dataset') {
            for (const [dk, dv] of Object.entries(v)) {
                if (dv !== null && dv !== undefined) {
                    el.dataset[dk] = String(dv);
                }
            }
        } else if (k === 'style') {
            for (const [sk, sv] of Object.entries(v)) {
                el.style.setProperty(sk, String(sv));
            }
        } else if (k.startsWith('on') && typeof v === 'function') {
            el.addEventListener(k.slice(2), v);
        } else if (k === 'value' || k === 'checked') {
            el[k] = v;
        } else {
            el.setAttribute(k, v === true ? '' : String(v));
        }
    }
    for (const kid of kids.flat(Infinity)) {
        if (kid === null || kid === undefined || kid === false) {
            continue;
        }
        el.append(kid instanceof Node ? kid : String(kid));
    }
    return el;
}

const api = (url, opts) => W.calApiFetch(url, opts);
const toast = (msg, opts) => (typeof W.calToast === 'function' ? W.calToast(msg, opts) : () => {});
const qs = (params) => new URLSearchParams(Object.entries(params).filter(([, v]) => v !== null && v !== undefined && v !== '')).toString();

function errorMessage(res, fallback = 'Something went wrong.') {
    return res?.data?.error_object?.message ?? res?.data?.error ?? fallback;
}

function safeHttpUrl(raw) {
    if (typeof raw !== 'string' || raw.trim() === '') {
        return null;
    }
    try {
        const u = new URL(raw, W.location.origin);
        return u.protocol === 'http:' || u.protocol === 'https:' ? u.href : null;
    } catch {
        return null;
    }
}

// ====================================================================== dates (plain YYYY-MM-DD) and time zones

const pad = (n) => String(n).padStart(2, '0');
const MIN = 60000;
const DAY_MIN = 1440;

function ymdParts(ymd) {
    const [y, m, d] = ymd.split('-').map(Number);
    return { y, m, d };
}

function ymdUtcMs(ymd) {
    const { y, m, d } = ymdParts(ymd);
    return Date.UTC(y, m - 1, d);
}

function msToYmd(ms) {
    return new Date(ms).toISOString().slice(0, 10);
}

function addDays(ymd, n) {
    const { y, m, d } = ymdParts(ymd);
    return msToYmd(Date.UTC(y, m - 1, d + n));
}

function addMonths(ymd, n) {
    const { y, m, d } = ymdParts(ymd);
    const last = new Date(Date.UTC(y, m - 1 + n + 1, 0)).getUTCDate();
    return msToYmd(Date.UTC(y, m - 1 + n, Math.min(d, last)));
}

function firstOfMonth(ymd) {
    return ymd.slice(0, 8) + '01';
}

/** Monday = 0 … Sunday = 6. */
function dow(ymd) {
    return (new Date(ymdUtcMs(ymd)).getUTCDay() + 6) % 7;
}

function startOfWeek(ymd) {
    return addDays(ymd, -dow(ymd));
}

function daysBetween(a, b) {
    return Math.round((ymdUtcMs(b) - ymdUtcMs(a)) / 86400000);
}

function isYmd(s) {
    if (typeof s !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(s)) {
        return false;
    }
    return msToYmd(ymdUtcMs(s)) === s;
}

const TZ = (() => {
    const wanted = app?.dataset.tz || 'UTC';
    try {
        new Intl.DateTimeFormat('en-US', { timeZone: wanted });
        return wanted;
    } catch {
        return 'UTC';
    }
})();

const partsFmt = new Intl.DateTimeFormat('en-US', {
    timeZone: TZ, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', second: '2-digit',
});

function zoneParts(ms) {
    const o = {};
    for (const p of partsFmt.formatToParts(new Date(ms))) {
        o[p.type] = p.value;
    }
    const hour = Number(o.hour) % 24;
    return { y: Number(o.year), m: Number(o.month), d: Number(o.day), h: hour, mi: Number(o.minute), s: Number(o.second) };
}

/** Wall-clock date + minute-of-day of a UTC instant in the user's zone. */
function wall(ms) {
    const p = zoneParts(ms);
    return { ymd: `${p.y}-${pad(p.m)}-${pad(p.d)}`, min: p.h * 60 + p.mi };
}

function zoneOffsetMs(ms) {
    const p = zoneParts(ms);
    return Date.UTC(p.y, p.m - 1, p.d, p.h, p.mi, p.s) - Math.floor(ms / 1000) * 1000;
}

/** UTC instant for a wall-clock date + minute-of-day in the user's zone (DST-safe). */
function zonedMs(ymd, minutes = 0) {
    const guess = ymdUtcMs(ymd) + minutes * MIN;
    const o1 = zoneOffsetMs(guess);
    let t = guess - o1;
    const o2 = zoneOffsetMs(t);
    if (o2 !== o1) {
        t = guess - o2;
    }
    return t;
}

function isoUtc(ms) {
    return new Date(ms).toISOString().replace(/\.\d{3}Z$/, 'Z');
}

function nowMs() {
    return Date.now();
}

function todayYmd() {
    return wall(nowMs()).ymd;
}

const fmtTime = new Intl.DateTimeFormat(undefined, { timeZone: TZ, hour: 'numeric', minute: '2-digit' });
const fmtTimeTz = new Intl.DateTimeFormat(undefined, { timeZone: TZ, hour: 'numeric', minute: '2-digit', timeZoneName: 'short' });
const fmtHour = new Intl.DateTimeFormat(undefined, { timeZone: 'UTC', hour: 'numeric' });
const fmtDow = new Intl.DateTimeFormat('en-US', { timeZone: 'UTC', weekday: 'short' });
const fmtDowLong = new Intl.DateTimeFormat('en-US', { timeZone: 'UTC', weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' });
const fmtMon = new Intl.DateTimeFormat('en-US', { timeZone: 'UTC', month: 'short' });
const fmtMonthLong = new Intl.DateTimeFormat('en-US', { timeZone: 'UTC', month: 'long', year: 'numeric' });
const fmtDayLabel = new Intl.DateTimeFormat('en-US', { timeZone: 'UTC', weekday: 'short', month: 'short', day: 'numeric' });

const timeLabel = (ms) => fmtTime.format(new Date(ms));
const dayLabel = (ymd) => fmtDayLabel.format(new Date(ymdUtcMs(ymd)));

function minutesLabel(mins) {
    if (mins < 60) {
        return `${mins} min`;
    }
    const hrs = Math.floor(mins / 60);
    const rest = mins % 60;
    return rest ? `${hrs} h ${rest} min` : `${hrs} h`;
}

function agoLabel(iso) {
    const t = Date.parse(iso ?? '');
    if (Number.isNaN(t)) {
        return 'just now';
    }
    const mins = Math.max(0, Math.round((nowMs() - t) / MIN));
    if (mins < 1) {
        return 'just now';
    }
    if (mins < 60) {
        return `${mins} min ago`;
    }
    const hrs = Math.round(mins / 60);
    return hrs < 48 ? `${hrs} h ago` : `${Math.round(hrs / 24)} days ago`;
}

/** "Dec 14 – 20, 2026", "Nov 30 – Dec 6, 2026", "Dec 28, 2026 – Jan 3, 2027". */
function rangeTitle(startYmd, endYmd) {
    const a = ymdParts(startYmd);
    const b = ymdParts(endYmd);
    const ma = fmtMon.format(new Date(ymdUtcMs(startYmd)));
    const mb = fmtMon.format(new Date(ymdUtcMs(endYmd)));
    if (a.y !== b.y) {
        return `${ma} ${a.d}, ${a.y} – ${mb} ${b.d}, ${b.y}`;
    }
    if (a.m !== b.m) {
        return `${ma} ${a.d} – ${mb} ${b.d}, ${b.y}`;
    }
    return `${ma} ${a.d} – ${b.d}, ${b.y}`;
}

// ====================================================================== state

const VIEWS = ['day', 'week', 'month', 'agenda'];
const mqDesktop = W.matchMedia('(min-width: 768px)');
const mqWide = W.matchMedia('(min-width: 1200px)');

const state = {
    urlView: '',          // ?view= as requested ('' = responsive default)
    view: 'week',         // effective view
    date: app?.dataset.date || todayYmd(),
    today: todayYmd(),
    events: [],
    busy: [],
    proposalsByHold: new Map(),
    hiddenCalendars: new Set(),
    showBusy: true,
    selectedEventId: null,
    focusedProposalId: null,
    loadSeq: 0,
    dom: null,
    railCollapsed: false, // >= 1200 only
    railOverlay: false,   // 768–1199 overlay
    railSheet: false,     // < 768 filter sheet
    miniMonth: null,
    scrolledFor: '',
    userNames: null,
};

const me = Number(app?.dataset.userId || 0);

function effectiveView(urlView) {
    const desktop = mqDesktop.matches;
    if (!VIEWS.includes(urlView)) {
        return desktop ? 'week' : 'agenda';
    }
    return urlView === 'week' && !desktop ? 'day' : urlView;
}

/** [startYmd, endYmdExclusive) for a view. */
function rangeFor(view, date) {
    switch (view) {
        case 'day':
            return [date, addDays(date, 1)];
        case 'agenda':
            return [date, addDays(date, 15)];
        case 'month': {
            const start = startOfWeek(firstOfMonth(date));
            return [start, addDays(start, 42)];
        }
        default: {
            const start = startOfWeek(date);
            return [start, addDays(start, 7)];
        }
    }
}

function stepDate(view, date, dir) {
    switch (view) {
        case 'day':
            return addDays(date, dir);
        case 'month':
            return addMonths(date, dir);
        case 'agenda':
            return addDays(date, 14 * dir);
        default:
            return addDays(date, 7 * dir);
    }
}

function urlFor(view, date) {
    return '?' + qs({ view, date });
}

// ====================================================================== calendars (server-rendered rail)

function calendars() {
    return [...doc.querySelectorAll('#cal-calendar-filters input[data-calendar-id]')].map((el) => ({
        id: Number(el.dataset.calendarId),
        ev: el.dataset.ev,
        name: el.dataset.calendarName,
        isDefault: el.dataset.default === '1',
        el,
    }));
}

function calendarById(id) {
    return calendars().find((c) => c.id === Number(id)) ?? null;
}

/** Palette slot "1"…"6"; any hex / unknown colour maps to "1" (VISUAL-SPEC §4.1). */
function slotForCalendar(id) {
    const ev = calendarById(id)?.ev;
    return /^[1-6]$/.test(ev ?? '') ? ev : '1';
}

function defaultCalendarId() {
    const cals = calendars();
    const visible = cals.filter((c) => !state.hiddenCalendars.has(c.id));
    return (visible.find((c) => c.isDefault) ?? visible[0] ?? cals.find((c) => c.isDefault) ?? cals[0])?.id ?? null;
}

// ====================================================================== event model

function normalizeEvent(raw) {
    const startMs = Date.parse(raw.start_utc);
    const endMs = Date.parse(raw.end_utc);
    const proposal = raw.status === 'tentative' ? state.proposalsByHold.get(Number(raw.id)) ?? null : null;
    const long = endMs - startMs >= DAY_MIN * MIN;
    return {
        raw,
        id: Number(raw.id),
        key: `${raw.id}@${raw.start_utc}`,
        calendarId: Number(raw.calendar_id),
        ev: slotForCalendar(raw.calendar_id),
        title: raw.title ?? '',
        status: raw.status === 'tentative' ? 'tentative' : 'confirmed',
        startMs,
        endMs: Math.max(endMs, startMs + MIN),
        allDay: Boolean(raw.all_day) || long,
        version: raw.version ?? '',
        proposal,
        conflict: false,
    };
}

function visibleEvents() {
    return state.events.filter((e) => !state.hiddenCalendars.has(e.calendarId));
}

/** A confirmed event or hold that overlaps another confirmed (timed) event is a conflict (§4). */
function markConflicts(list) {
    const timed = list.filter((e) => !e.allDay);
    for (const e of timed) {
        e.conflict = timed.some((o) => o !== e && o.id !== e.id && o.status === 'confirmed'
            && o.startMs < e.endMs && e.startMs < o.endMs);
    }
}

/** TTL chip model for a hold (§4 table). The UI only counts down to expires_at; it never computes TTLs. */
function ttlInfo(proposal, now = nowMs()) {
    if (!proposal) {
        return null;
    }
    if (proposal.expires_at === null || proposal.expires_at === undefined || proposal.urgent) {
        return { icon: '⚡', text: 'Decide now', cls: 'cal-ev__ttl--urgent', expired: false };
    }
    const diff = Date.parse(proposal.expires_at) - now;
    if (!(diff > 0)) {
        return { icon: '⏳', text: 'Expired', cls: 'cal-ev__ttl--soon', expired: true };
    }
    const mins = Math.max(1, Math.floor(diff / MIN));
    let text;
    if (mins < 60) {
        text = `${mins}m`;
    } else if (mins < DAY_MIN) {
        text = `${Math.floor(mins / 60)}h ${mins % 60}m`;
    } else {
        text = `${Math.floor(mins / DAY_MIN)}d ${Math.floor((mins % DAY_MIN) / 60)}h`;
    }
    return { icon: '⏳', text, cls: diff < 15 * MIN ? 'cal-ev__ttl--soon' : '', expired: false };
}

function ttlChip(info) {
    const full = `${info.icon} ${info.text}`;
    return h('span', { class: `cal-ev__ttl ${info.cls}`.trim(), title: full, 'aria-label': full },
        h('span', { 'aria-hidden': 'true', text: info.icon }),
        h('span', { class: 'cal-ev__ttl-text', text: ` ${info.text}` }));
}

function eventTimeText(e) {
    if (e.allDay) {
        return 'All day';
    }
    return `${timeLabel(e.startMs)} – ${timeLabel(e.endMs)}`;
}

/**
 * Event block (button). Holds get NO "Hold · " text in the DOM: calendar-base.css adds it once via
 * `.cal-ev[data-status="tentative"] .cal-ev__title::before`. No provenance chip on the grid (locked 4a).
 */
function eventBlock(e, { short = false } = {}) {
    const ttl = e.status === 'tentative' ? ttlInfo(e.proposal) : null;
    const label = [
        e.status === 'tentative' ? `Hold: ${e.title}` : e.title,
        eventTimeText(e),
        e.conflict ? 'conflicts with another event' : null,
        ttl ? (ttl.text === 'Decide now' ? 'decide now' : `expires in ${ttl.text}`) : null,
    ].filter(Boolean).join(', ');
    const el = h('button', {
        type: 'button',
        class: 'cal-ev' + (short ? ' cal-ev--short' : '') + (state.selectedEventId === e.id ? ' is-selected' : ''),
        title: `${e.title} · ${eventTimeText(e)}`,
        'aria-label': label,
        dataset: {
            eventId: e.id,
            status: e.status,
            ev: e.ev,
            version: e.version,
            holdExpiresAt: e.status === 'tentative' && e.proposal ? (e.proposal.expires_at ?? '') : null,
            conflict: e.conflict ? '1' : null,
            expired: ttl?.expired ? '1' : null,
        },
    },
    h('span', { class: 'cal-ev__title' },
        e.conflict ? h('span', { class: 'cal-ev__conflict', 'aria-hidden': 'true', text: '⚠' }) : null,
        e.title),
    h('span', { class: 'cal-ev__time', text: eventTimeText(e) }),
    ttl ? ttlChip(ttl) : null);
    el.addEventListener('click', (ev) => {
        ev.stopPropagation();
        openForEvent(e);
    });
    return el;
}

function busyBlock(b, extraClass = '') {
    return h('div', {
        class: `cal-busy ${extraClass}`.trim(),
        title: b.feed_name ? `Busy · ${b.feed_name}` : 'Busy',
        'aria-hidden': extraClass ? null : 'true',
        dataset: { busyFeedId: b.feed_id },
    }, 'Busy');
}

// ====================================================================== overlap lanes

/**
 * Assign overlap lanes to timed segments of one day. Each segment gets `lane` and `lanes`
 * (lane count of its overlap cluster). Ghost busy blocks never take part.
 */
export function layoutLanes(segs) {
    const sorted = [...segs].sort((a, b) => a.s - b.s || b.e - a.e);
    let cluster = [];
    let lanes = [];
    let clusterEnd = -Infinity;
    const flush = () => {
        for (const it of cluster) {
            it.lanes = lanes.length;
        }
        cluster = [];
        lanes = [];
    };
    for (const sg of sorted) {
        if (sg.s >= clusterEnd) {
            flush();
            clusterEnd = -Infinity;
        }
        let lane = lanes.findIndex((end) => end <= sg.s);
        if (lane === -1) {
            lane = lanes.length;
            lanes.push(sg.e);
        } else {
            lanes[lane] = sg.e;
        }
        sg.lane = lane;
        cluster.push(sg);
        clusterEnd = Math.max(clusterEnd, sg.e);
    }
    flush();
    return sorted;
}

/** Timed segment of an event inside one day, in minutes from local midnight. */
function segmentFor(e, ymd) {
    const dayStart = zonedMs(ymd, 0);
    const dayEnd = zonedMs(addDays(ymd, 1), 0);
    const s = Math.max(e.startMs, dayStart);
    const en = Math.min(e.endMs, dayEnd);
    if (en <= s) {
        return null;
    }
    const top = Math.max(0, Math.round((s - dayStart) / MIN));
    const dur = Math.max(1, Math.round((en - s) / MIN));
    // Visual end keeps tiny blocks readable: lanes are computed on it so short blocks never overlap visually.
    return { top, dur, end: Math.min(DAY_MIN, top + Math.max(dur, 20)) };
}

function eventsOnDay(list, ymd) {
    const ds = zonedMs(ymd, 0);
    const de = zonedMs(addDays(ymd, 1), 0);
    return list.filter((e) => e.startMs < de && e.endMs > ds);
}

// ====================================================================== rendering: skeletons

const stage = doc.getElementById('cal-stage');

function hourHeight() {
    const v = parseFloat(getComputedStyle(app).getPropertyValue('--cal-hour-h'));
    return Number.isFinite(v) && v > 0 ? v : 44;
}

function renderTimeGrid(days) {
    const today = state.today;
    const cols = new Map();
    const alldayCells = new Map();
    const head = h('div', { class: 'cal-tg__head' }, h('div', { class: 'cal-tg__gutter', 'aria-hidden': 'true' }));
    const allday = h('div', { class: 'cal-tg__allday' }, h('div', { class: 'cal-tg__allday-label', text: 'all-day' }));
    const gutter = h('div', { class: 'cal-tg__gutter', 'aria-hidden': 'true' });
    for (let hr = 1; hr < 24; hr++) {
        gutter.append(h('span', {
            class: 'cal-tg__hourlabel',
            style: { top: `calc(var(--cal-hour-h) * ${hr})` },
            text: fmtHour.format(new Date(Date.UTC(2000, 0, 1, hr))),
        }));
    }
    const body = h('div', { class: 'cal-tg__body' }, gutter);
    for (const ymd of days) {
        const isToday = ymd === today;
        const dnum = String(ymdParts(ymd).d);
        head.append(h('a', {
            class: 'cal-tg__dayhead cal-grid__dayhead',
            href: urlFor('day', ymd),
            dataset: { goView: 'day', goDate: ymd },
            'aria-label': fmtDowLong.format(new Date(ymdUtcMs(ymd))) + (isToday ? ' (today)' : ''),
            'aria-current': isToday ? 'date' : null,
        },
        h('span', { class: 'cal-tg__dow', text: fmtDow.format(new Date(ymdUtcMs(ymd))) }),
        h('span', { class: 'cal-tg__dnum' + (isToday ? ' cal-today-pill' : ''), text: dnum })));
        const cell = h('div', { class: 'cal-tg__allday-cell', dataset: { date: ymd } });
        allday.append(cell);
        alldayCells.set(ymd, cell);
        const col = h('div', {
            class: 'cal-tg__col' + (isToday ? ' is-today' : ''),
            dataset: { date: ymd },
            role: 'group',
            'aria-label': fmtDowLong.format(new Date(ymdUtcMs(ymd))),
        });
        col.addEventListener('click', (ev) => {
            if (ev.target !== col) {
                return;
            }
            const y = ev.clientY - col.getBoundingClientRect().top;
            const mins = Math.max(0, Math.min(DAY_MIN - 30, Math.floor((y / hourHeight()) * 4) * 15));
            openCreate({ date: ymd, startMin: mins });
        });
        body.append(col);
        cols.set(ymd, col);
    }
    const scroll = h('div', { class: 'cal-tg__scroll' }, body);
    const grid = h('div', { class: 'cal-grid cal-tg', style: { '--cal-days': days.length } }, head, allday, scroll);
    stage.replaceChildren(grid);
    return { kind: 'grid', days, cols, alldayCells, scroll };
}

function renderMonth(start) {
    const cells = new Map();
    const grid = h('div', { class: 'cal-grid cal-month', role: 'grid', 'aria-label': fmtMonthLong.format(new Date(ymdUtcMs(state.date))) });
    for (let i = 0; i < 7; i++) {
        grid.append(h('div', { class: 'cal-month__dow cal-grid__dayhead', role: 'columnheader', text: fmtDow.format(new Date(ymdUtcMs(addDays(start, i)))) }));
    }
    const month = state.date.slice(0, 7);
    for (let i = 0; i < 42; i++) {
        const ymd = addDays(start, i);
        const isToday = ymd === state.today;
        const cell = h('div', {
            class: 'cal-month__cell' + (ymd.slice(0, 7) !== month ? ' is-outside' : ''),
            role: 'gridcell',
            dataset: { date: ymd },
        }, h('a', {
            class: 'cal-month__dnum' + (isToday ? ' cal-today-pill' : ''),
            href: urlFor('day', ymd),
            dataset: { goView: 'day', goDate: ymd },
            'aria-label': fmtDowLong.format(new Date(ymdUtcMs(ymd))),
            'aria-current': isToday ? 'date' : null,
            text: String(ymdParts(ymd).d),
        }));
        cell.addEventListener('click', (ev) => {
            if (ev.target === cell) {
                openCreate({ date: ymd, startMin: 9 * 60 });
            }
        });
        grid.append(cell);
        cells.set(ymd, cell);
    }
    stage.replaceChildren(grid);
    return { kind: 'month', cells };
}

function renderAgendaShell() {
    const root = h('div', { class: 'cal-grid cal-agenda' });
    stage.replaceChildren(root);
    return { kind: 'agenda', root };
}

// ====================================================================== rendering: data

function populate() {
    const dom = state.dom;
    if (!dom) {
        return;
    }
    const list = visibleEvents();
    markConflicts(list);
    const busy = state.showBusy ? state.busy : [];
    if (dom.kind === 'grid') {
        populateGrid(dom, list, busy);
    } else if (dom.kind === 'month') {
        populateMonth(dom, list);
    } else {
        populateAgenda(dom, list, busy);
    }
    refreshLive();
}

function populateGrid(dom, list, busy) {
    for (const ymd of dom.days) {
        const col = dom.cols.get(ymd);
        const cell = dom.alldayCells.get(ymd);
        col.replaceChildren();
        cell.replaceChildren();
        const dayStart = zonedMs(ymd, 0);
        const dayEnd = zonedMs(addDays(ymd, 1), 0);

        // ghost layer first: full width, behind events, never a lane
        for (const b of busy) {
            const s = Math.max(Date.parse(b.starts_at), dayStart);
            const en = Math.min(Date.parse(b.ends_at), dayEnd);
            if (en <= s) {
                continue;
            }
            const top = (s - dayStart) / MIN;
            const dur = Math.max(15, (en - s) / MIN);
            const el = busyBlock(b);
            el.style.setProperty('top', `calc(var(--cal-hour-h) * ${top / 60})`);
            el.style.setProperty('height', `calc(var(--cal-hour-h) * ${dur / 60})`);
            col.append(el);
        }

        const onDay = eventsOnDay(list, ymd);
        for (const e of onDay.filter((x) => x.allDay)) {
            cell.append(eventBlock(e, { short: true }));
        }
        const segs = onDay.filter((x) => !x.allDay).map((e) => {
            const sg = segmentFor(e, ymd);
            return sg ? { ev: e, top: sg.top, dur: sg.dur, s: sg.top, e: sg.end } : null;
        }).filter(Boolean);
        for (const sg of layoutLanes(segs)) {
            const el = eventBlock(sg.ev, { short: sg.dur < 30 });
            const width = 100 / sg.lanes;
            el.style.setProperty('top', `calc(var(--cal-hour-h) * ${sg.top / 60})`);
            el.style.setProperty('height', `calc(var(--cal-hour-h) * ${sg.dur / 60} - 2px)`);
            el.style.setProperty('left', `${sg.lane * width}%`);
            el.style.setProperty('width', `${width}%`);
            col.append(el);
        }
    }
    // Scroll once per view/range: 07:00 normally, or now − 1h when now is outside 07:00–20:00.
    const key = `${state.view}|${dom.days[0]}`;
    if (state.scrolledFor !== key) {
        state.scrolledFor = key;
        const nowMin = wall(nowMs()).min;
        const target = dom.days.includes(state.today) && (nowMin < 7 * 60 || nowMin > 20 * 60)
            ? Math.max(0, nowMin - 60) : 7 * 60;
        dom.scroll.scrollTop = (target / 60) * hourHeight();
    }
}

function populateMonth(dom, list) {
    for (const [ymd, cell] of dom.cells) {
        for (const old of [...cell.querySelectorAll('.cal-ev, .cal-month__more')]) {
            old.remove();
        }
        const items = eventsOnDay(list, ymd).sort((a, b) => (b.allDay - a.allDay) || a.startMs - b.startMs);
        for (const e of items.slice(0, 3)) {
            cell.append(eventBlock(e, { short: true }));
        }
        if (items.length > 3) {
            cell.append(h('a', {
                class: 'cal-month__more',
                href: urlFor('day', ymd),
                dataset: { goView: 'day', goDate: ymd },
                text: `+${items.length - 3} more`,
            }));
        }
    }
}

function populateAgenda(dom, list, busy) {
    const [start, end] = rangeFor('agenda', state.date);
    const frag = doc.createDocumentFragment();
    let any = false;
    for (let ymd = start; ymd < end; ymd = addDays(ymd, 1)) {
        const dayStart = zonedMs(ymd, 0);
        const dayEnd = zonedMs(addDays(ymd, 1), 0);
        const rows = eventsOnDay(list, ymd).map((e) => ({ sort: e.allDay ? -1 : Math.max(e.startMs, dayStart), e }));
        for (const b of busy) {
            const s = Date.parse(b.starts_at);
            const en = Date.parse(b.ends_at);
            if (s < dayEnd && en > dayStart) {
                rows.push({ sort: Math.max(s, dayStart), b, s, en });
            }
        }
        if (rows.length === 0) {
            continue;
        }
        any = true;
        rows.sort((a, b) => a.sort - b.sort);
        const isToday = ymd === state.today;
        const ul = h('ul', { class: 'cal-agenda__list' });
        for (const r of rows) {
            const when = r.e ? eventTimeText(r.e) : `${timeLabel(r.s)} – ${timeLabel(r.en)}`;
            ul.append(h('li', { class: 'cal-agenda__row' },
                h('span', { class: 'cal-agenda__time', text: when }),
                r.e ? eventBlock(r.e) : busyBlock(r.b, 'cal-busy--static')));
        }
        frag.append(h('section', { class: 'cal-agenda__day', dataset: { date: ymd }, 'aria-label': dayLabel(ymd) },
            h('h2', { class: 'cal-agenda__head cal-grid__dayhead' },
                isToday ? h('span', { class: 'cal-today-pill', text: 'Today' }) : null,
                h('a', { href: urlFor('day', ymd), dataset: { goView: 'day', goDate: ymd }, text: dayLabel(ymd) })),
            ul));
    }
    if (!any) {
        frag.append(h('p', { class: 'cal-stage__empty', text: 'Nothing scheduled in the next two weeks.' }));
    }
    dom.root.replaceChildren(frag);
}

/** Now line + ticks and TTL chips; runs on every populate and every 60s. */
function refreshLive() {
    const dom = state.dom;
    const now = nowMs();
    if (dom?.kind === 'grid') {
        for (const el of stage.querySelectorAll('.cal-now-line, .cal-now-tick')) {
            el.remove();
        }
        if (dom.days.includes(state.today)) {
            const top = `calc(var(--cal-hour-h) * ${wall(now).min / 60})`;
            for (const [ymd, col] of dom.cols) {
                const el = h('div', { class: ymd === state.today ? 'cal-now-line' : 'cal-now-tick', 'aria-hidden': 'true' });
                el.style.setProperty('top', top);
                col.append(el);
            }
        }
    }
    for (const el of stage.querySelectorAll('.cal-ev[data-status="tentative"][data-hold-expires-at]')) {
        const e = state.events.find((x) => x.id === Number(el.dataset.eventId));
        const info = ttlInfo(e?.proposal, now);
        if (!info) {
            continue;
        }
        el.querySelector('.cal-ev__ttl')?.replaceWith(ttlChip(info));
        if (info.expired) {
            el.dataset.expired = '1';
        }
    }
}

// ====================================================================== toolbar, mini-month, rail

function syncToolbar() {
    const [start, endEx] = rangeFor(state.view, state.date);
    const last = addDays(endEx, -1);
    let title;
    if (state.view === 'day') {
        title = fmtDowLong.format(new Date(ymdUtcMs(state.date)));
    } else if (state.view === 'month') {
        title = fmtMonthLong.format(new Date(ymdUtcMs(state.date)));
    } else {
        title = rangeTitle(start, last);
    }
    const titleEl = doc.getElementById('cal-range-title');
    if (titleEl) {
        titleEl.textContent = title;
    }
    doc.title = `${title} · Calendar · Sanctum Calendar`;
    const keepView = state.urlView || null;
    for (const a of app.querySelectorAll('[data-nav-action]')) {
        const action = a.dataset.navAction;
        const date = action === 'today' ? state.today : stepDate(state.view, state.date, action === 'prev' ? -1 : 1);
        a.setAttribute('href', urlFor(keepView, date));
    }
    for (const a of app.querySelectorAll('[data-view-link]')) {
        const v = a.dataset.viewLink;
        a.setAttribute('href', urlFor(v, state.date));
        const on = v === state.view;
        a.classList.toggle('active', on);
        if (on) {
            a.setAttribute('aria-current', 'page');
        } else {
            a.removeAttribute('aria-current');
        }
    }
}

function renderMiniMonth() {
    const host = doc.getElementById('cal-minimonth');
    if (!host) {
        return;
    }
    const month = state.miniMonth ?? firstOfMonth(state.date);
    const start = startOfWeek(month);
    const [rs, re] = rangeFor(state.view, state.date);
    const grid = h('div', { class: 'cal-minimonth__grid', role: 'grid' });
    for (let i = 0; i < 7; i++) {
        grid.append(h('span', { class: 'cal-minimonth__dow', 'aria-hidden': 'true', text: fmtDow.format(new Date(ymdUtcMs(addDays(start, i)))).slice(0, 2) }));
    }
    for (let i = 0; i < 42; i++) {
        const ymd = addDays(start, i);
        const cls = ['cal-minimonth__day'];
        if (ymd.slice(0, 7) !== month.slice(0, 7)) {
            cls.push('is-outside');
        }
        if (ymd >= rs && ymd < re && state.view !== 'month' && state.view !== 'agenda') {
            cls.push('is-in-range');
        }
        if (ymd === state.today) {
            cls.push('is-today');
        }
        grid.append(h('button', {
            type: 'button',
            class: cls.join(' '),
            'aria-label': fmtDowLong.format(new Date(ymdUtcMs(ymd))),
            'aria-current': ymd === state.date ? 'date' : null,
            onclick: () => go({ date: ymd }),
            text: String(ymdParts(ymd).d),
        }));
    }
    host.replaceChildren(
        h('div', { class: 'cal-minimonth__head' },
            h('button', { type: 'button', class: 'cal-minimonth__step', 'aria-label': 'Previous month', text: '‹', onclick: () => { state.miniMonth = addMonths(month, -1); renderMiniMonth(); } }),
            h('span', { text: fmtMonthLong.format(new Date(ymdUtcMs(month))) }),
            h('button', { type: 'button', class: 'cal-minimonth__step', 'aria-label': 'Next month', text: '›', onclick: () => { state.miniMonth = addMonths(month, 1); renderMiniMonth(); } })),
        grid);
}

const rail = doc.getElementById('cal-rail');
const railToggle = doc.getElementById('cal-rail-toggle');
const filterBtn = doc.getElementById('cal-filter-btn');

function syncRail() {
    if (!rail) {
        return;
    }
    const desktop = mqDesktop.matches;
    const wide = mqWide.matches;
    let expanded;
    if (!desktop) {
        expanded = state.railSheet;
        rail.classList.toggle('is-sheet', state.railSheet);
        rail.classList.remove('is-expanded');
        doc.body.dataset.calRail = 'collapsed';
    } else {
        state.railSheet = false;
        rail.classList.remove('is-sheet');
        expanded = wide ? !state.railCollapsed : state.railOverlay;
        rail.classList.toggle('is-expanded', expanded);
        doc.body.dataset.calRail = wide && !state.railCollapsed ? 'expanded' : 'collapsed';
    }
    railToggle?.setAttribute('aria-expanded', String(expanded));
    filterBtn?.setAttribute('aria-expanded', String(!desktop && state.railSheet));
    // The filter sheet is an overlay too: keep the Amy bubble out of the way (§2.2).
    if (!desktop) {
        if (state.railSheet) {
            doc.body.dataset.calOverlay = 'open';
        } else if (!doc.querySelector('.offcanvas.show, .modal.show')) {
            doc.body.dataset.calOverlay = 'closed';
        }
    }
}

function toggleRail(force) {
    if (!mqDesktop.matches) {
        state.railSheet = force ?? !state.railSheet;
    } else if (mqWide.matches) {
        state.railCollapsed = force === undefined ? !state.railCollapsed : !force;
    } else {
        state.railOverlay = force ?? !state.railOverlay;
    }
    syncRail();
}

// ====================================================================== navigation + loading

function readUrl() {
    const p = new URLSearchParams(W.location.search);
    const v = p.get('view') ?? '';
    state.urlView = VIEWS.includes(v) ? v : '';
    const d = p.get('date');
    state.date = isYmd(d) ? d : state.today;
}

function go(patch, { push = true } = {}) {
    if ('view' in patch) {
        state.urlView = VIEWS.includes(patch.view) ? patch.view : '';
    }
    if ('date' in patch && isYmd(patch.date)) {
        state.date = patch.date;
    }
    if (push) {
        const url = urlFor(state.urlView || null, state.date);
        if (url !== W.location.search) {
            W.history.pushState({}, '', url || W.location.pathname);
        }
    }
    state.railOverlay = false;
    if (state.railSheet) {
        state.railSheet = false;
    }
    syncRail();
    render();
}

function render() {
    state.today = todayYmd();
    state.view = effectiveView(state.urlView);
    state.miniMonth = firstOfMonth(state.date);
    const [start, endEx] = rangeFor(state.view, state.date);
    if (state.view === 'week' || state.view === 'day') {
        const days = [];
        for (let d = start; d < endEx; d = addDays(d, 1)) {
            days.push(d);
        }
        state.dom = renderTimeGrid(days);
    } else if (state.view === 'month') {
        state.dom = renderMonth(start);
    } else {
        state.dom = renderAgendaShell();
    }
    app.dataset.view = state.view;
    syncToolbar();
    renderMiniMonth();
    syncAmy();
    populate();
    load();
}

function syncAmy() {
    const [start, endEx] = rangeFor(state.view, state.date);
    W.calSetAmyContext?.({
        page: 'calendar',
        view: state.view,
        range_start: start,
        range_end: addDays(endEx, -1),
        tz: TZ,
        selected_event_id: state.selectedEventId,
        focused_proposal_id: state.focusedProposalId,
    });
}

async function load() {
    const seq = ++state.loadSeq;
    const [start, endEx] = rangeFor(state.view, state.date);
    const range = { start_utc: isoUtc(zonedMs(start, 0)), end_utc: isoUtc(zonedMs(endEx, 0)) };
    stage.setAttribute('aria-busy', 'true');
    try {
        const [evRes, busyRes, propRes] = await Promise.all([
            api('/api/list-events.php?' + qs(range)),
            api('/api/list-external-busy.php?' + qs(range)),
            api('/api/list-proposals.php?' + qs({ status: 'pending', include_conflicts: '0', limit: 500 })),
        ]);
        if (seq !== state.loadSeq) {
            return;
        }
        if (!evRes.ok) {
            throw new Error(errorMessage(evRes, 'Could not load events.'));
        }
        state.proposalsByHold = new Map();
        for (const p of (propRes.ok ? propRes.data?.data?.proposals ?? propRes.data?.proposals ?? [] : [])) {
            if (p.hold_event_id) {
                state.proposalsByHold.set(Number(p.hold_event_id), p);
            }
        }
        state.events = (evRes.data?.data?.events ?? evRes.data?.events ?? []).map(normalizeEvent);
        state.busy = busyRes.ok ? (busyRes.data?.data?.blocks ?? busyRes.data?.blocks ?? []) : [];
        populate();
    } catch (err) {
        if (seq === state.loadSeq) {
            toast(err instanceof Error ? err.message : 'Could not load the calendar.', { tone: 'danger' });
        }
    } finally {
        if (seq === state.loadSeq) {
            stage.setAttribute('aria-busy', 'false');
        }
    }
}

// ====================================================================== shared drawer

const drawerEl = doc.getElementById('cal-drawer');
const drawerBody = doc.getElementById('cal-drawer-body');
const drawerTitle = doc.getElementById('cal-drawer-title');
let editor = null;        // active event editor controller
let proposalCtl = null;   // active proposal card controller
let allowClose = false;

function offcanvas() {
    return drawerEl && W.bootstrap?.Offcanvas ? W.bootstrap.Offcanvas.getOrCreateInstance(drawerEl) : null;
}

function openDrawer(mode, title, content, focusSel) {
    if (!drawerEl) {
        return;
    }
    proposalCtl?.stop();
    proposalCtl = null;
    editor = null;
    drawerEl.dataset.drawerMode = mode;
    drawerTitle.textContent = title;
    drawerBody.replaceChildren(content);
    const focus = () => drawerBody.querySelector(focusSel ?? '[autofocus]')?.focus();
    if (drawerEl.classList.contains('show')) {
        focus();
    } else {
        drawerEl.addEventListener('shown.bs.offcanvas', focus, { once: true });
        offcanvas()?.show();
    }
}

function closeDrawer() {
    allowClose = true;
    offcanvas()?.hide();
}

drawerEl?.addEventListener('hide.bs.offcanvas', (e) => {
    if (!allowClose && editor?.isDirty() && !W.confirm('Discard changes?')) {
        e.preventDefault();
    }
});

drawerEl?.addEventListener('hidden.bs.offcanvas', () => {
    allowClose = false;
    if (drawerEl.dataset.drawerMode === 'event' || drawerEl.dataset.drawerMode === 'proposal') {
        proposalCtl?.stop();
        proposalCtl = null;
        editor = null;
        drawerBody.replaceChildren();
        setSelection(null, null);
    }
});

function setSelection(eventId, proposalId) {
    state.selectedEventId = eventId;
    state.focusedProposalId = proposalId;
    for (const el of stage.querySelectorAll('.cal-ev.is-selected')) {
        el.classList.remove('is-selected');
    }
    if (eventId !== null) {
        for (const el of stage.querySelectorAll(`.cal-ev[data-event-id="${Number(eventId)}"]`)) {
            el.classList.add('is-selected');
        }
    }
    syncAmy();
}

function openForEvent(e) {
    if (e.status === 'tentative' && e.proposal) {
        openProposal(e.proposal.id, e.id);
    } else {
        openEditEvent(e.id);
    }
}

async function openEditEvent(id) {
    setSelection(id, null);
    openDrawer('event', 'Edit event', h('p', { class: 'cal-stage__loading', text: 'Loading…' }));
    const res = await api('/api/get-event.php?' + qs({ id }));
    if (!res.ok) {
        drawerBody.replaceChildren(h('p', { class: 'cal-stage__error', role: 'alert', text: errorMessage(res, 'Event not found.') }));
        return;
    }
    openEditor({ event: res.data?.data?.event ?? res.data?.event });
}

function openCreate(prefill = {}) {
    setSelection(null, null);
    openEditor({ prefill });
}

// ---------------------------------------------------------------------- event editor (§5.1)

const DURATIONS = [15, 30, 45, 60];
const RRULE_PRESETS = { daily: 'FREQ=DAILY', weekly: 'FREQ=WEEKLY', monthly: 'FREQ=MONTHLY' };
const FIELD_LABELS = {
    title: 'title', when: 'time', calendar_id: 'calendar', location: 'location', meeting_url: 'video URL',
    attendees: 'attendees', rrule: 'recurrence', description: 'notes',
};
const EMAIL_RE = /^[^\s@<>,;]+@[^\s@<>,;]+\.[^\s@<>,;]+$/;

/** Form model from an API event (or a create prefill). */
function modelFromEvent(ev, prefill = {}) {
    if (!ev) {
        const date = isYmd(prefill.date) ? prefill.date : state.date;
        let startMin = prefill.startMin;
        if (typeof startMin !== 'number') {
            const n = wall(nowMs());
            startMin = n.ymd === date ? Math.min(DAY_MIN - 30, Math.ceil((n.min + 1) / 30) * 30) : 9 * 60;
        }
        return {
            title: '', date, startMin, durMin: prefill.durMin ?? 30, allDay: false, allDaySpan: 1,
            calendarId: prefill.calendarId ?? defaultCalendarId(), location: '', meetingUrl: '', attendees: '',
            rrule: '', description: '',
        };
    }
    const s = Date.parse(ev.start_utc);
    const e = Date.parse(ev.end_utc);
    const ws = wall(s);
    const allDay = Boolean(ev.all_day);
    return {
        title: ev.title ?? '',
        date: ws.ymd,
        startMin: allDay ? 9 * 60 : ws.min,
        durMin: allDay ? 30 : Math.max(1, Math.round((e - s) / MIN)),
        allDay,
        allDaySpan: allDay ? Math.max(1, daysBetween(ws.ymd, wall(e).ymd)) : 1,
        calendarId: Number(ev.calendar_id),
        location: ev.location ?? '',
        meetingUrl: ev.meeting_url ?? '',
        attendees: (ev.attendees ?? []).map((a) => (a.name ? `${a.name} <${a.email}>` : a.email)).join('\n'),
        rrule: (ev.rrule ?? '').replace(/^RRULE:/i, ''),
        description: ev.description ?? '',
    };
}

function parseAttendees(text, existing = []) {
    const byEmail = new Map(existing.map((a) => [String(a.email).toLowerCase(), a]));
    const out = [];
    const bad = [];
    for (const part of text.split(/[\n,;]+/)) {
        const raw = part.trim();
        if (!raw) {
            continue;
        }
        const m = raw.match(/^(.*?)<([^>]+)>$/);
        const email = (m ? m[2] : raw).trim().toLowerCase();
        const name = m ? m[1].trim().replace(/^"|"$/g, '') : null;
        if (!EMAIL_RE.test(email)) {
            bad.push(raw);
            continue;
        }
        const prev = byEmail.get(email);
        const a = { email, name: name || prev?.name || null };
        if (prev?.role) {
            a.role = prev.role;
        }
        if (prev?.response_status) {
            a.response_status = prev.response_status;
        }
        out.push(a);
    }
    return { list: out, bad };
}

/** API payload from a form model. */
function payloadFromModel(m, existingAttendees) {
    const att = parseAttendees(m.attendees, existingAttendees);
    const p = {
        title: m.title.trim(),
        calendar_id: Number(m.calendarId),
        timezone: TZ,
        all_day: m.allDay,
        location: m.location.trim() || null,
        meeting_url: m.meetingUrl.trim() || null,
        attendees: att.list,
        rrule: m.rrule.trim() || null,
        description: m.description.trim() || null,
    };
    if (m.allDay) {
        p.start_utc = m.date;
        p.end_utc = addDays(m.date, Math.max(1, m.allDaySpan));
    } else {
        const s = zonedMs(m.date, m.startMin);
        p.start_utc = isoUtc(s);
        p.end_utc = isoUtc(s + Math.max(1, m.durMin) * MIN);
    }
    return { payload: p, badAttendees: att.bad };
}

/** Field-level differences between two API events (for the 409 banner). */
function diffEvents(a, b) {
    const norm = (ev) => {
        const m = modelFromEvent(ev);
        return {
            title: m.title, when: `${ev.start_utc}|${ev.end_utc}|${Boolean(ev.all_day)}`, calendar_id: String(m.calendarId),
            location: m.location, meeting_url: m.meetingUrl,
            attendees: (ev.attendees ?? []).map((x) => String(x.email).toLowerCase()).sort().join(','),
            rrule: m.rrule, description: m.description,
        };
    };
    const na = norm(a);
    const nb = norm(b);
    return Object.keys(na).filter((k) => na[k] !== nb[k]);
}

function describeField(ev, key) {
    const m = modelFromEvent(ev);
    switch (key) {
        case 'when':
            return m.allDay ? `${dayLabel(m.date)} · all day` : `${dayLabel(m.date)} · ${timeLabel(Date.parse(ev.start_utc))} – ${timeLabel(Date.parse(ev.end_utc))}`;
        case 'calendar_id':
            return calendarById(m.calendarId)?.name ?? `#${m.calendarId}`;
        case 'attendees':
            return (ev.attendees ?? []).map((x) => x.email).join(', ') || '(none)';
        case 'meeting_url':
            return m.meetingUrl || '(none)';
        case 'rrule':
            return m.rrule || 'Does not repeat';
        case 'description':
            return m.description ? (m.description.length > 80 ? m.description.slice(0, 79) + '…' : m.description) : '(empty)';
        default:
            return m[key] || '(empty)';
    }
}

async function userName(id) {
    if (Number(id) === me) {
        return 'you (in another window)';
    }
    if (state.userNames === null) {
        state.userNames = new Map();
        try {
            const res = await api('/api/list-users.php');
            for (const u of (res.ok ? res.data?.data?.users ?? res.data?.users ?? [] : [])) {
                state.userNames.set(Number(u.id), u.username);
            }
        } catch {
            // non-admins cannot list users; fall back to a neutral label
        }
    }
    return state.userNames.get(Number(id)) ?? 'someone else';
}

function provenanceLabel(type) {
    return { crm: 'CRM', tasks: 'Tasks', email: 'Email' }[String(type ?? '').toLowerCase()] ?? 'Agent';
}

function sourceRefText(ref) {
    if (ref === null || ref === undefined || ref === '') {
        return '';
    }
    if (typeof ref === 'string' || typeof ref === 'number') {
        return String(ref);
    }
    if (typeof ref === 'object') {
        const v = ref.label ?? ref.title ?? ref.name ?? ref.id ?? ref.ref ?? null;
        return v === null ? '' : String(v);
    }
    return '';
}

function provenanceChip(type, url) {
    const href = safeHttpUrl(url);
    const label = provenanceLabel(type);
    return href
        ? h('a', { class: 'cal-prov', href, target: '_blank', rel: 'noopener noreferrer', text: `${label} ↗` })
        : h('span', { class: 'cal-prov', text: label });
}

/**
 * Event create/edit form inside #cal-drawer.
 * opts: { event?: apiEvent, prefill?: {}, proposal?: apiProposal (Edit & Approve) }
 */
function openEditor({ event = null, prefill = {}, proposal = null } = {}) {
    const cals = calendars();
    if (cals.length === 0) {
        openDrawer('event', 'New event', h('div', { class: 'cal-editor' },
            h('p', { text: 'You have no calendars yet. Create one to start adding events.' }),
            h('button', {
                type: 'button', class: 'btn btn-primary', autofocus: true, text: 'Create “Personal” calendar',
                onclick: async () => {
                    const res = await api('/api/create-calendar.php', { method: 'POST', body: { name: 'Personal', color: 'ev-1' } });
                    if (res.ok) {
                        W.location.reload();
                    } else {
                        toast(errorMessage(res, 'Could not create the calendar.'), { tone: 'danger' });
                    }
                },
            })));
        return;
    }

    const isNew = !event;
    const approving = Boolean(proposal);
    let base = event;                       // server version the user is editing
    let version = event?.version ?? null;
    const model = modelFromEvent(event, prefill);
    if (!isNew && !cals.some((c) => c.id === model.calendarId)) {
        model.calendarId = cals[0].id;
    }

    // --- fields
    const field = (key, ...kids) => h('div', { class: 'cal-field', dataset: { field: key } }, ...kids);
    const uid = (n) => `cal-ed-${n}`;

    const titleInput = h('input', {
        id: uid('title'), class: 'form-control cal-editor__title', type: 'text', maxlength: 300, required: true,
        autocomplete: 'off', autofocus: true, placeholder: 'Add title', value: model.title,
    });
    const dateInput = h('input', { id: uid('date'), class: 'form-control', type: 'date', required: true, value: model.date, 'aria-label': 'Date' });
    const timeInput = h('input', {
        id: uid('start'), class: 'form-control', type: 'time', step: 300, 'aria-label': 'Start time',
        value: `${pad(Math.floor(model.startMin / 60))}:${pad(model.startMin % 60)}`,
    });
    const customInput = h('input', {
        class: 'form-control form-control-sm cal-chip--custom', type: 'number', min: 1, max: 10080, step: 5,
        'aria-label': 'Custom duration in minutes', value: String(model.durMin),
    });
    let durMin = model.durMin;
    let custom = !DURATIONS.includes(durMin);
    const chipBtns = [];
    const chips = h('div', { class: 'cal-chips', role: 'group', 'aria-label': 'Duration' });
    for (const d of [...DURATIONS, 'custom']) {
        const btn = h('button', { type: 'button', class: 'cal-chip', dataset: { dur: d }, text: d === 'custom' ? 'Custom' : String(d) });
        btn.addEventListener('click', () => {
            if (d === 'custom') {
                custom = true;
                customInput.value = String(durMin);
                customInput.focus();
            } else {
                custom = false;
                durMin = d;
            }
            syncWhen();
        });
        chipBtns.push(btn);
        chips.append(btn);
    }
    chips.append(customInput);
    customInput.addEventListener('input', () => {
        const v = Math.round(Number(customInput.value));
        if (v > 0) {
            durMin = v;
        }
        syncWhen();
    });
    const allDayInput = h('input', { id: uid('allday'), class: 'form-check-input', type: 'checkbox', role: 'switch', checked: model.allDay });
    const derived = h('span', { class: 'cal-editor__derived', 'aria-live': 'polite' });
    let allDaySpan = model.allDaySpan;

    const calSelect = h('select', { id: uid('cal'), class: 'form-select' },
        cals.map((c) => h('option', { value: String(c.id), text: c.name })));
    calSelect.value = String(model.calendarId);
    const calSwatch = h('span', { class: 'cal-swatch', 'aria-hidden': 'true' });
    const syncSwatch = () => {
        calSwatch.dataset.ev = slotForCalendar(calSelect.value);
    };
    calSelect.addEventListener('change', syncSwatch);
    syncSwatch();

    const locInput = h('input', { id: uid('loc'), class: 'form-control', type: 'text', maxlength: 500, placeholder: 'Room, address…', value: model.location });
    const urlInput = h('input', { id: uid('url'), class: 'form-control', type: 'url', placeholder: 'https://meet…', value: model.meetingUrl });
    const attInput = h('textarea', { id: uid('att'), class: 'form-control', rows: 3, placeholder: 'name@example.com, Jordan Lee <jordan@example.com>' });
    attInput.value = model.attendees;

    const presetFor = (r) => Object.entries(RRULE_PRESETS).find(([, v]) => v === r.toUpperCase())?.[0] ?? (r ? 'custom' : 'none');
    const recSelect = h('select', { id: uid('rec'), class: 'form-select' },
        h('option', { value: 'none', text: 'Does not repeat' }),
        h('option', { value: 'daily', text: 'Daily' }),
        h('option', { value: 'weekly', text: 'Weekly' }),
        h('option', { value: 'monthly', text: 'Monthly' }),
        h('option', { value: 'custom', text: 'Custom RRULE…' }));
    recSelect.value = presetFor(model.rrule);
    const rruleInput = h('input', { class: 'form-control form-control-sm mt-2', type: 'text', placeholder: 'FREQ=WEEKLY;BYDAY=MO,WE', 'aria-label': 'Raw RRULE', value: model.rrule });
    const syncRec = () => {
        rruleInput.hidden = recSelect.value !== 'custom';
    };
    recSelect.addEventListener('change', () => {
        if (recSelect.value !== 'custom') {
            rruleInput.value = RRULE_PRESETS[recSelect.value] ?? '';
        }
        syncRec();
    });
    syncRec();
    const notesInput = h('textarea', { id: uid('notes'), class: 'form-control', rows: 4 });
    notesInput.value = model.description;

    function syncWhen() {
        const allDay = allDayInput.checked;
        timeInput.hidden = allDay;
        chips.hidden = allDay;
        for (const b of chipBtns) {
            const d = b.dataset.dur;
            b.setAttribute('aria-pressed', String(d === 'custom' ? custom : !custom && Number(d) === durMin));
        }
        customInput.hidden = !custom;
        if (allDay) {
            derived.textContent = allDaySpan > 1 ? `All day · ${allDaySpan} days` : 'All day';
            return;
        }
        const [hh, mm] = (timeInput.value || '00:00').split(':').map(Number);
        const date = isYmd(dateInput.value) ? dateInput.value : model.date;
        const s = zonedMs(date, hh * 60 + mm);
        derived.textContent = `Ends ${timeLabel(s + durMin * MIN)} (${minutesLabel(durMin)})`;
    }
    for (const el of [timeInput, dateInput, allDayInput]) {
        el.addEventListener('input', syncWhen);
        el.addEventListener('change', syncWhen);
    }

    const readModel = () => {
        const [hh, mm] = (timeInput.value || '09:00').split(':').map(Number);
        return {
            title: titleInput.value,
            date: dateInput.value,
            startMin: hh * 60 + mm,
            durMin,
            allDay: allDayInput.checked,
            allDaySpan,
            calendarId: Number(calSelect.value),
            location: locInput.value,
            meetingUrl: urlInput.value,
            attendees: attInput.value,
            rrule: recSelect.value === 'none' ? '' : rruleInput.value,
            description: notesInput.value,
        };
    };
    const writeModel = (m) => {
        titleInput.value = m.title;
        dateInput.value = m.date;
        timeInput.value = `${pad(Math.floor(m.startMin / 60))}:${pad(m.startMin % 60)}`;
        durMin = m.durMin;
        custom = !DURATIONS.includes(durMin);
        customInput.value = String(durMin);
        allDayInput.checked = m.allDay;
        allDaySpan = m.allDaySpan;
        calSelect.value = String(m.calendarId);
        syncSwatch();
        locInput.value = m.location;
        urlInput.value = m.meetingUrl;
        attInput.value = m.attendees;
        recSelect.value = presetFor(m.rrule);
        rruleInput.value = m.rrule;
        syncRec();
        notesInput.value = m.description;
        syncWhen();
    };
    let pristine = JSON.stringify(model);

    // --- layout
    const bannerSlot = h('div', { class: 'cal-editor__banner' });
    const errorBox = h('div', { class: 'cal-field-error', role: 'alert' });
    const more = h('details', { class: 'cal-more' },
        h('summary', { text: 'More' }),
        h('div', { class: 'cal-more__fields' },
            field('location', h('label', { class: 'form-label', for: uid('loc'), text: 'Location' }), locInput),
            field('meeting_url', h('label', { class: 'form-label', for: uid('url'), text: 'Video URL' }), urlInput),
            field('attendees', h('label', { class: 'form-label', for: uid('att'), text: 'Attendees' }), attInput,
                h('div', { class: 'form-text', text: 'One email per line, or separated by commas.' })),
            approving ? null : field('rrule', h('label', { class: 'form-label', for: uid('rec'), text: 'Recurrence' }), recSelect, rruleInput),
            field('description', h('label', { class: 'form-label', for: uid('notes'), text: 'Notes' }), notesInput)));
    if (model.location || model.meetingUrl || model.attendees || model.rrule || model.description) {
        more.open = true;
    }

    const prov = event && event.source_type && event.source_type !== 'manual'
        ? h('div', { class: 'cal-prov-row' }, provenanceChip(event.source_type, event.source_url),
            sourceRefText(event.source_ref_json) ? h('span', { text: sourceRefText(event.source_ref_json) }) : null)
        : null;

    const saveBtn = h('button', { type: 'submit', class: 'btn btn-primary', text: approving ? 'Save & Approve' : 'Save' });
    const cancelBtn = h('button', { type: 'button', class: 'btn btn-outline-secondary', text: 'Cancel', onclick: () => offcanvas()?.hide() });
    let deleteArmed = 0;
    const deleteBtn = isNew || approving ? null : h('button', { type: 'button', class: 'cal-link-danger', text: 'Delete' });
    deleteBtn?.addEventListener('click', () => {
        if (!deleteArmed) {
            deleteBtn.textContent = 'Confirm delete';
            deleteArmed = W.setTimeout(() => {
                deleteArmed = 0;
                deleteBtn.textContent = 'Delete';
            }, 4000);
            return;
        }
        W.clearTimeout(deleteArmed);
        deleteArmed = 0;
        doDelete();
    });

    const form = h('form', { class: 'cal-editor', novalidate: true },
        h('div', { class: 'cal-editor__fields' },
            approving ? h('a', {
                href: '#', class: 'cal-backlink', text: '‹ Back to proposal',
                onclick: (e) => { e.preventDefault(); allowClose = true; openProposal(proposal.id, event?.id ?? null); allowClose = false; },
            }) : null,
            bannerSlot,
            prov,
            field('title', h('label', { class: 'form-label visually-hidden', for: uid('title'), text: 'Title' }), titleInput),
            field('when',
                h('fieldset', { class: 'cal-editor__when' },
                    h('legend', { class: 'form-label fs-6', text: 'When' }),
                    h('div', { class: 'cal-editor__row' }, dateInput, timeInput),
                    h('div', { class: 'cal-editor__row mt-2' }, chips),
                    h('div', { class: 'cal-editor__row mt-2' },
                        approving ? null : h('div', { class: 'form-check form-switch m-0' }, allDayInput,
                            h('label', { class: 'form-check-label', for: uid('allday'), text: 'All day' })),
                        derived))),
            field('calendar_id', h('label', { class: 'form-label', for: uid('cal'), text: 'Calendar' }),
                h('div', { class: 'cal-select-swatch' }, calSwatch, calSelect)),
            event?.rrule ? h('p', { class: 'cal-editor__note', text: '↻ Repeating event — changes apply to the whole series.' }) : null,
            more,
            errorBox),
        h('div', { class: 'cal-drawer__footer' },
            deleteBtn ?? h('span'),
            h('div', { class: 'cal-drawer__footer-right' }, cancelBtn, saveBtn)));
    syncWhen();

    // --- conflict banner (409 event.version_conflict)
    const clearConflict = () => {
        bannerSlot.replaceChildren();
        for (const f of form.querySelectorAll('.cal-field.is-conflict')) {
            f.classList.remove('is-conflict');
            f.querySelector('.cal-field__theirs')?.remove();
        }
    };
    const markFields = (keys, src, prefix) => {
        for (const k of keys) {
            const f = form.querySelector(`.cal-field[data-field="${k}"]`);
            if (!f) {
                continue;
            }
            f.classList.add('is-conflict');
            f.querySelector('.cal-field__theirs')?.remove();
            f.append(h('span', { class: 'cal-field__theirs', text: `${prefix}: ${describeField(src, k)}` }));
            if (['location', 'meeting_url', 'attendees', 'rrule', 'description'].includes(k)) {
                more.open = true;
            }
        }
    };
    async function showVersionConflict(current, mine) {
        clearConflict();
        const changed = diffEvents(base, current);
        const who = await userName(current.updated_by_user_id);
        const what = changed.length ? `changed the ${changed.map((k) => FIELD_LABELS[k]).join(', ')}` : 'saved a newer version';
        markFields(changed, current, 'Theirs');
        bannerSlot.replaceChildren(h('div', { class: 'cal-conflict-banner', role: 'alert', dataset: { currentVersion: current.version } },
            h('p', { class: 'cal-conflict-banner__msg' },
                h('span', { class: 'cal-conflict-banner__glyph', 'aria-hidden': 'true', text: '⚠ ' }),
                `This event changed while you were editing — ${who} ${what}, ${agoLabel(current.updated_at)}.`),
            changed.length ? h('ul', { class: 'cal-conflict-banner__diff' },
                changed.map((k) => h('li', { text: `${FIELD_LABELS[k]}: ${describeField(current, k)}` }))) : null,
            h('div', { class: 'cal-conflict-banner__actions' },
                h('button', {
                    type: 'button', class: 'btn btn-sm btn-outline-secondary', text: 'Review changes',
                    onclick: () => {
                        const yours = { ...(base ?? {}), ...mine };
                        base = current;
                        version = current.version;
                        writeModel(modelFromEvent(current));
                        pristine = JSON.stringify(readModel());
                        clearConflict();
                        markFields(changed, yours, 'Yours was');
                        bannerSlot.append(h('p', { class: 'cal-editor__note', role: 'status', text: 'Showing the latest version. Re-apply anything you still need, then Save.' }));
                    },
                }),
                h('button', {
                    type: 'button', class: 'btn btn-sm btn-danger', text: 'Keep mine & overwrite',
                    onclick: () => {
                        base = current;
                        version = current.version;
                        submit();
                    },
                }))));
        bannerSlot.scrollIntoView?.({ block: 'nearest' });
    }

    function showApproveConflict(res) {
        clearConflict();
        const conflicts = res.data?.conflicts ?? res.data?.error_object?.details?.conflicts ?? [];
        bannerSlot.replaceChildren(h('div', { class: 'cal-conflict-banner', role: 'alert' },
            h('p', { class: 'cal-conflict-banner__msg' },
                h('span', { class: 'cal-conflict-banner__glyph', 'aria-hidden': 'true', text: '▲ ' }),
                errorMessage(res, 'The slot now conflicts with another event.')),
            conflicts.length ? h('ul', { class: 'cal-conflict-banner__diff' }, conflicts.slice(0, 5).map((c) => h('li', { text: conflictText(c) }))) : null,
            h('div', { class: 'cal-conflict-banner__actions' },
                h('button', { type: 'button', class: 'btn btn-sm btn-danger', text: 'Approve anyway', onclick: () => submit({ force: true }) }))));
    }

    // --- submit
    let busy = false;
    async function submit({ force = false } = {}) {
        if (busy) {
            return;
        }
        errorBox.textContent = '';
        const m = readModel();
        if (!m.title.trim()) {
            errorBox.textContent = 'Add a title.';
            titleInput.focus();
            return;
        }
        if (!isYmd(m.date)) {
            errorBox.textContent = 'Pick a valid date.';
            dateInput.focus();
            return;
        }
        if (!m.allDay && !(m.durMin > 0)) {
            errorBox.textContent = 'Duration must be at least 1 minute.';
            return;
        }
        const { payload, badAttendees } = payloadFromModel(m, base?.attendees ?? []);
        if (badAttendees.length) {
            more.open = true;
            errorBox.textContent = `Not a valid email: ${badAttendees.join(', ')}`;
            attInput.focus();
            return;
        }
        busy = true;
        saveBtn.disabled = true;
        try {
            let res;
            if (approving) {
                const edits = {};
                for (const k of ['title', 'start_utc', 'end_utc', 'location', 'description', 'attendees', 'calendar_id', 'meeting_url', 'timezone']) {
                    edits[k] = payload[k];
                }
                res = await api('/api/approve-proposal.php', { method: 'POST', body: { id: proposal.id, edits, force_conflicts: force } });
                if (res.status === 409 && res.data?.error_object?.code === 'proposal.conflict_detected') {
                    showApproveConflict(res);
                    return;
                }
            } else if (isNew) {
                res = await api('/api/create-event.php', { method: 'POST', body: payload });
            } else {
                res = await api('/api/update-event.php', { method: 'POST', body: { id: base.id, expected_version: version, ...payload } });
                if (res.status === 409 && res.data?.error_object?.code === 'event.version_conflict' && res.data?.current_event) {
                    await showVersionConflict(res.data.current_event, payload);
                    return;
                }
            }
            if (!res.ok) {
                errorBox.textContent = errorMessage(res, 'Could not save.');
                return;
            }
            const saved = res.data?.data?.event ?? res.data?.event ?? null;
            closeDrawer();
            toast(approving ? `Approved “${payload.title}”` : isNew ? `Added “${payload.title}”` : 'Saved', { tone: 'success', timeout: 4000 });
            if (saved && isYmd(wall(Date.parse(saved.start_utc)).ymd) && isNew) {
                const d = wall(Date.parse(saved.start_utc)).ymd;
                const [rs, re] = rangeFor(state.view, state.date);
                if (d < rs || d >= re) {
                    go({ date: d });
                    return;
                }
            }
            load();
        } catch {
            errorBox.textContent = 'Network error — your changes are still here. Try again.';
        } finally {
            busy = false;
            saveBtn.disabled = false;
        }
    }

    async function doDelete() {
        const res = await api('/api/delete-event.php', { method: 'POST', body: { id: base.id } });
        if (!res.ok) {
            errorBox.textContent = errorMessage(res, 'Could not delete.');
            return;
        }
        const cancelled = res.data?.data?.event ?? res.data?.event ?? null;
        const prevStatus = base.status === 'tentative' ? 'tentative' : 'confirmed';
        closeDrawer();
        load();
        toast(`Deleted “${base.title}”`, {
            undo: async () => {
                const r = await api('/api/update-event.php', {
                    method: 'POST',
                    body: { id: base.id, status: prevStatus, ...(cancelled?.version ? { expected_version: cancelled.version } : {}) },
                });
                if (r.ok) {
                    toast('Restored', { tone: 'success', timeout: 3000 });
                    load();
                } else {
                    toast(errorMessage(r, 'Could not restore the event.'), { tone: 'danger' });
                }
            },
        });
    }

    form.addEventListener('submit', (e) => {
        e.preventDefault();
        submit();
    });

    const title = approving ? 'Edit & approve' : isNew ? 'New event' : 'Edit event';
    openDrawer('event', title, form, '.cal-editor__title');
    editor = { isDirty: () => JSON.stringify(readModel()) !== pristine };
    if (event) {
        setSelection(event.id, approving ? proposal.id : null);
    }
}

// ---------------------------------------------------------------------- proposal decision card (§5.2 / §6.1)

function conflictText(c) {
    const when = c.start_utc ? ` ${timeLabel(Date.parse(c.start_utc))}` : '';
    if (c.title) {
        return `Overlaps “${c.title}”${when}`;
    }
    return c.source === 'event' ? `Overlaps another event${when}` : `Overlaps busy time${when}`;
}

function proposalTtl(p) {
    if (p.status !== 'pending') {
        return null;
    }
    if (p.expires_at === null || p.urgent) {
        return { text: '⚡ Decide now', soon: true };
    }
    const info = ttlInfo(p);
    const diff = Date.parse(p.expires_at) - nowMs();
    return { text: info.expired ? '⏳ expired' : `⏳ expires ${info.text}`, soon: diff < 60 * MIN };
}

function slotLine(p) {
    const s = Date.parse(p.start_utc);
    const e = Date.parse(p.end_utc);
    if (!Number.isFinite(s) || !Number.isFinite(e)) {
        return p.title ?? '';
    }
    const day = dayLabel(wall(s).ymd);
    const slot = `${day} · ${timeLabel(s)} – ${fmtTimeTz.format(new Date(e))}`;
    const extras = [minutesLabel(Math.round((e - s) / MIN)), p.event?.location || null].filter(Boolean).join(', ');
    if (p.action === 'reschedule') {
        return `Move “${p.target_event?.title ?? p.title ?? ''}” → ${slot}`;
    }
    if (p.action === 'cancel') {
        return `Cancel “${p.target_event?.title ?? p.title ?? ''}” · ${slot}`;
    }
    return `${slot}   (${extras})`;
}

async function openProposal(proposalId, holdEventId) {
    setSelection(holdEventId ?? null, proposalId);
    openDrawer('proposal', 'Proposal', h('p', { class: 'cal-stage__loading', text: 'Loading…' }));
    const host = h('div', { class: 'cal-proposal-host' });
    let proposal = null;
    let timer = 0;
    let stopped = false;

    async function fetchProposal() {
        const res = await api('/api/get-proposal.php?' + qs({ id: proposalId }));
        if (!res.ok) {
            throw new Error(errorMessage(res, 'Proposal not found.'));
        }
        return res.data?.data?.proposal ?? res.data?.proposal;
    }

    function badge(p) {
        const conflicts = p.conflicts ?? [];
        if (!conflicts.length) {
            return h('span', { class: 'cal-conflict-ok', dataset: { conflictBadge: '' }, text: '● No conflicts' });
        }
        return h('span', { class: 'cal-conflict-bad', dataset: { conflictBadge: '' } },
            `▲ ${conflictText(conflicts[0])}`, conflicts.length > 1 ? ` +${conflicts.length - 1} more` : '');
    }

    function card(p, notice = null) {
        const ttl = proposalTtl(p);
        const attendees = (p.event?.attendees ?? []).map((a) => a.name || a.email);
        const why = String(p.rationale ?? '');
        const ref = sourceRefText(p.source_ref);
        const pending = p.status === 'pending';
        const noteInput = h('input', { class: 'form-control form-control-sm', type: 'text', maxlength: 500, placeholder: 'Tell Amy why (optional, sent with Reject)', 'aria-label': 'Reason for rejecting (optional)' });
        const statusBox = h('div', { class: 'cal-proposal__status', role: 'status' }, notice);
        const actions = pending ? h('div', { class: 'cal-proposal__actions' },
            h('button', { type: 'button', class: 'btn btn-primary', autofocus: true, text: 'Approve', onclick: () => decide('approve') }),
            h('button', {
                type: 'button', class: 'btn btn-outline-secondary', text: 'Edit & Approve', disabled: !p.event,
                onclick: () => {
                    allowClose = true;
                    openEditor({ event: p.event, proposal: p });
                    allowClose = false;
                },
            }),
            h('button', { type: 'button', class: 'cal-proposal__reject', text: 'Reject', onclick: () => decide('reject', noteInput.value) })) : null;

        async function decide(kind, reason = '', force = false) {
            for (const b of actions?.querySelectorAll('button') ?? []) {
                b.disabled = true;
            }
            const url = kind === 'approve' ? '/api/approve-proposal.php' : '/api/reject-proposal.php';
            const body = kind === 'approve' ? { id: p.id, force_conflicts: force } : { id: p.id, ...(reason.trim() ? { reason: reason.trim() } : {}) };
            const res = await api(url, { method: 'POST', body });
            if (res.ok) {
                closeDrawer();
                toast(kind === 'approve' ? `Approved “${p.title ?? 'proposal'}”` : `Rejected “${p.title ?? 'proposal'}”`, { tone: 'success' });
                load();
                return;
            }
            const code = res.data?.error_object?.code;
            if (res.status === 409 && code === 'proposal.conflict_detected') {
                const conflicts = res.data?.conflicts ?? res.data?.error_object?.details?.conflicts ?? [];
                const updated = { ...p, conflicts };
                const next = card(updated, h('span', {},
                    errorMessage(res), ' ',
                    h('button', { type: 'button', class: 'btn btn-sm btn-danger ms-1', text: 'Approve anyway', onclick: () => decide('approve', '', true) })));
                host.replaceChildren(next);
                return;
            }
            if (res.status === 409) {
                // expired / already decided: refresh the card in place and the grid underneath
                try {
                    proposal = await fetchProposal();
                    host.replaceChildren(card(proposal, errorMessage(res)));
                } catch {
                    statusBox.textContent = errorMessage(res);
                }
                load();
                return;
            }
            statusBox.textContent = errorMessage(res, 'Could not record the decision.');
            for (const b of actions?.querySelectorAll('button') ?? []) {
                b.disabled = false;
            }
        }

        return h('article', {
            class: 'cal-proposal cal-proposal--drawer',
            dataset: { proposalId: p.id, version: p.event?.version ?? '', urgent: p.urgent ? '1' : '0' },
            tabindex: '-1',
        },
        h('div', { class: 'cal-proposal__head' },
            h('span', {}, `◉ ${p.proposed_by ?? 'Agent'}`, attendees.length ? `  ·  for ${attendees.slice(0, 3).join(', ')}` : ''),
            ttl ? h('span', { class: 'cal-proposal__ttl' + (ttl.soon ? ' cal-proposal__ttl--soon' : ''), text: ttl.text }) : null),
        h('div', { class: 'cal-proposal__slot', text: slotLine(p) }),
        why ? h('div', { class: 'cal-proposal__why', title: why, text: why.length > 140 ? `“${why.slice(0, 139)}…”` : `“${why}”` }) : null,
        h('div', { class: 'cal-proposal__meta' },
            pending ? badge(p) : h('span', { text: `Status: ${p.status}` }),
            h('span', { class: 'cal-prov-row' }, provenanceChip(p.source_type, p.source_url), ref ? h('span', { text: ref }) : null)),
        statusBox,
        pending ? h('div', { class: 'cal-proposal__note' }, noteInput) : null,
        actions);
    }

    try {
        proposal = await fetchProposal();
    } catch (err) {
        drawerBody.replaceChildren(h('p', { class: 'cal-stage__error', role: 'alert', text: err.message }));
        return;
    }
    host.replaceChildren(card(proposal));
    drawerTitle.textContent = proposal.status === 'pending' ? 'Review hold' : 'Proposal';
    drawerBody.replaceChildren(host);
    host.querySelector('[autofocus]')?.focus();

    // Live conflict badge: rechecked every 60s and on window focus (§6.1).
    const recheck = async () => {
        if (stopped || doc.hidden) {
            return;
        }
        try {
            const fresh = await fetchProposal();
            if (stopped) {
                return;
            }
            proposal = fresh;
            const current = host.querySelector('.cal-proposal');
            current?.querySelector('[data-conflict-badge]')?.replaceWith(badge(fresh));
            const ttl = proposalTtl(fresh);
            const ttlEl = current?.querySelector('.cal-proposal__ttl');
            if (ttlEl && ttl) {
                ttlEl.textContent = ttl.text;
                ttlEl.classList.toggle('cal-proposal__ttl--soon', ttl.soon);
            }
        } catch {
            // keep the last known state
        }
    };
    timer = W.setInterval(recheck, 60000);
    W.addEventListener('focus', recheck);
    proposalCtl = {
        stop() {
            stopped = true;
            W.clearInterval(timer);
            W.removeEventListener('focus', recheck);
        },
    };
}

// ====================================================================== wiring

function wire() {
    // Internal navigation links (toolbar, day headers, +N more) use pushState instead of a reload.
    app.addEventListener('click', (e) => {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) {
            return;
        }
        const a = e.target instanceof Element ? e.target.closest('a[data-nav-action], a[data-view-link], a[data-go-view]') : null;
        if (!a) {
            return;
        }
        e.preventDefault();
        if (a.dataset.navAction === 'today') {
            go({ date: todayYmd() });
        } else if (a.dataset.navAction) {
            go({ date: stepDate(state.view, state.date, a.dataset.navAction === 'prev' ? -1 : 1) });
        } else if (a.dataset.viewLink) {
            go({ view: a.dataset.viewLink });
        } else {
            go({ view: a.dataset.goView, date: a.dataset.goDate });
        }
    });

    W.addEventListener('popstate', () => {
        readUrl();
        render();
    });

    doc.getElementById('cal-new-btn')?.addEventListener('click', () => openCreate());
    railToggle?.addEventListener('click', () => toggleRail());
    filterBtn?.addEventListener('click', () => toggleRail(true));
    doc.getElementById('cal-rail-close')?.addEventListener('click', () => toggleRail(false));

    for (const c of calendars()) {
        c.el.addEventListener('change', () => {
            if (c.el.checked) {
                state.hiddenCalendars.delete(c.id);
            } else {
                state.hiddenCalendars.add(c.id);
            }
            populate();
        });
    }
    const busyToggle = doc.getElementById('cal-busy-toggle');
    busyToggle?.addEventListener('change', () => {
        state.showBusy = busyToggle.checked;
        populate();
    });

    // Responsive default view + rail mode follow the viewport (the URL stays the only view state).
    const onViewport = () => {
        state.railOverlay = false;
        syncRail();
        if (effectiveView(state.urlView) !== state.view) {
            render();
        }
    };
    mqDesktop.addEventListener?.('change', onViewport);
    mqWide.addEventListener?.('change', onViewport);

    // Keyboard (§13), ignored while typing (cal-shell handles that) and while an overlay is open.
    const blocked = () => doc.body.dataset.calOverlay === 'open';
    const sc = (key, fn) => W.calRegisterShortcut?.(key, (e) => {
        if (!blocked()) {
            fn(e);
        }
    });
    sc('t', () => go({ date: todayYmd() }));
    sc('d', () => go({ view: 'day' }));
    sc('w', () => go({ view: 'week' }));
    sc('m', () => go({ view: 'month' }));
    sc('a', () => go({ view: 'agenda' }));
    sc('n', () => openCreate());
    sc('[', () => toggleRail());

    doc.addEventListener('keydown', (e) => {
        if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey) {
            return;
        }
        const t = e.target;
        const typing = t instanceof Element && (t.isContentEditable || t.closest('input, textarea, select, [contenteditable]') !== null);
        if (e.key === 'Escape' && (state.railSheet || state.railOverlay)) {
            state.railSheet = false;
            state.railOverlay = false;
            syncRail();
            return;
        }
        if (typing || blocked()) {
            return;
        }
        if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
            e.preventDefault();
            go({ date: stepDate(state.view, state.date, e.key === 'ArrowLeft' ? -1 : 1) });
        }
    });

    // Close the 768–1199 overlay rail when clicking outside it.
    doc.addEventListener('click', (e) => {
        if (state.railOverlay && rail && e.target instanceof Node && !rail.contains(e.target)) {
            state.railOverlay = false;
            syncRail();
        }
    });

    // Now line + TTL chips every 60s; a new day re-renders (today pill moves).
    W.setInterval(() => {
        if (todayYmd() !== state.today) {
            render();
        } else {
            refreshLive();
        }
    }, 60000);
    doc.addEventListener('visibilitychange', () => {
        if (!doc.hidden) {
            load();
        }
    });
}

if (app && stage) {
    readUrl();
    wire();
    syncRail();
    render();
}

// Exposed for debugging and tests in a browser console.
export const calViews = { state, layoutLanes, rangeFor, effectiveView, ttlInfo, zonedMs, wall, render, load };
