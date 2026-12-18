// Sanctum Calendar - public booking page controller (/book.php). VISUAL-SPEC §9.
// Vanilla ES module, no dependencies. All visitor/server text is written with textContent; no HTML string injection anywhere.

const API_SLOTS = '/api/public-booking-slots.php';
const API_BOOK = '/api/public-book.php';
const CLOCK_KEY = 'sanctum.book.clock';
const SERVER_SLOT_CAP = 500; // calBookingOpenSlots() default max per request
const MAX_RANGE_MS = 30 * 86400000; // server clips ranges at 31 days
const TZ_MARGIN_MS = 14 * 3600000; // widest UTC offset: month edges in any zone
const DESKTOP_MQ = '(min-width: 768px)';

const LOCATION_LABELS = { video: 'Video call', in_person: 'In person', phone: 'Phone call', custom: 'Details after booking' };

const root = document.getElementById('book-app');
if (root) {
    init(root);
}

function init(app) {
    let meta;
    try {
        meta = JSON.parse(app.dataset.bookMeta || '{}');
    } catch {
        return;
    }

    const $ = (sel) => app.querySelector(sel);
    const el = {
        tzSelect: $('#book-tz-select'),
        tzSearch: $('#book-tz-search'),
        monthLabel: $('#book-month-label'),
        weekdays: $('.book-cal__weekdays'),
        grid: $('.book-cal__grid'),
        calStatus: $('.book-cal__status'),
        prev: $('[data-nav="-1"]'),
        next: $('[data-nav="1"]'),
        timesHeading: $('#book-times-heading'),
        slots: $('.book-slots'),
        timesEmpty: $('.book-times__empty'),
        race: $('.book-race'),
        clockBtns: [...app.querySelectorAll('[data-clock]')],
        details: $('.book-details'),
        form: $('.book-form'),
        formError: $('.book-form .book-banner--error'),
        questions: $('.book-questions'),
        submit: $('.book-form [type="submit"]'),
        done: $('.book-done'),
        live: $('[data-live]'),
    };

    // ------------------------------------------------------------------ state

    const serverZones = new Set([...el.tzSelect.options].map((o) => o.value));
    const hostTz = meta.host_timezone || 'UTC';
    const state = {
        tz: pickInitialTz(hostTz),
        hour12: readClockPref(),
        view: null, // {y, m} month in visitor tz (m: 0-11)
        selectedDate: null, // 'YYYY-MM-DD' in visitor tz
        selectedSlot: null, // start_utc
        focusDate: null,
        slots: new Map(), // start_utc -> slot
        loadedMonths: new Set(),
        pending: new Map(), // month key -> Promise
        loadError: false,
        race: null, // {nearest:[...]} while a 409 banner is shown
        result: null,
        icsDownloaded: false,
        submitting: false,
    };
    const nowMs = () => Date.now();
    const maxMs = () => nowMs() + (Number(meta.max_advance_days) || 30) * 86400000;
    const isWide = () => window.matchMedia(DESKTOP_MQ).matches;

    // ------------------------------------------------------------------ Intl helpers (formatters cached per tz/locale/clock)

    const fmtCache = new Map();
    function fmt(key, opts) {
        const k = key + '|' + state.tz + '|' + state.hour12;
        if (!fmtCache.has(k)) {
            fmtCache.set(k, new Intl.DateTimeFormat(undefined, { timeZone: state.tz, ...opts }));
        }
        return fmtCache.get(k);
    }
    function fmtIn(tz, opts) {
        return new Intl.DateTimeFormat(undefined, { timeZone: tz, ...opts });
    }
    function dayKey(ms, tz = state.tz) {
        const k = 'day|' + tz;
        if (!fmtCache.has(k)) {
            fmtCache.set(k, new Intl.DateTimeFormat('en-CA', { timeZone: tz, year: 'numeric', month: '2-digit', day: '2-digit' }));
        }
        const p = Object.fromEntries(fmtCache.get(k).formatToParts(new Date(ms)).map((x) => [x.type, x.value]));
        return `${p.year}-${p.month}-${p.day}`;
    }
    const timeOpts = () => ({ hour: 'numeric', minute: '2-digit', hour12: state.hour12 });
    const fmtTime = (ms) => fmt('time', timeOpts()).format(new Date(ms));
    // Date-only labels: format the calendar date at UTC noon so no zone can shift it.
    const keyToDate = (key) => new Date(key + 'T12:00:00Z');
    const fmtDateKey = (key, opts) => new Intl.DateTimeFormat(undefined, { timeZone: 'UTC', ...opts }).format(keyToDate(key));
    const pad = (n) => String(n).padStart(2, '0');
    const makeKey = (y, m, d) => `${y}-${pad(m + 1)}-${pad(d)}`;
    const monthKey = (v) => `${v.y}-${pad(v.m + 1)}`;
    const tzLabel = (tz) => tz.replace(/_/g, ' ');

    function tzOffsetLabel(tz, ms = nowMs()) {
        try {
            const p = new Intl.DateTimeFormat('en-US', { timeZone: tz, timeZoneName: 'shortOffset' }).formatToParts(new Date(ms));
            return (p.find((x) => x.type === 'timeZoneName') || {}).value || '';
        } catch {
            return '';
        }
    }

    function announce(msg) {
        el.live.textContent = '';
        window.setTimeout(() => { el.live.textContent = msg; }, 30);
    }

    // ------------------------------------------------------------------ timezone select (searchable + grouped)

    const tzMaster = [...el.tzSelect.querySelectorAll('optgroup')].map((g) => ({
        label: g.label,
        zones: [...g.querySelectorAll('option')].map((o) => ({ value: o.value, label: o.textContent })),
    }));
    if (!serverZones.has(state.tz)) {
        // Browser alias (e.g. Asia/Calcutta) that PHP does not list: still usable client-side.
        tzMaster.unshift({ label: 'Detected', zones: [{ value: state.tz, label: tzLabel(state.tz) }] });
    }

    function renderTzOptions(filter = '') {
        const q = filter.trim().toLowerCase().replace(/[\s_/]+/g, ' ');
        const frag = document.createDocumentFragment();
        let current = null;
        let count = 0;
        for (const g of tzMaster) {
            const og = document.createElement('optgroup');
            og.label = g.label;
            for (const z of g.zones) {
                const hay = (z.value + ' ' + z.label).toLowerCase().replace(/[\s_/]+/g, ' ');
                if (q && !hay.includes(q) && z.value !== state.tz) {
                    continue;
                }
                const o = document.createElement('option');
                o.value = z.value;
                o.textContent = z.label;
                if (z.value === state.tz) {
                    current = o;
                }
                og.append(o);
                count++;
            }
            if (og.children.length) {
                frag.append(og);
            }
        }
        el.tzSelect.replaceChildren(frag);
        if (current) {
            current.selected = true;
        }
        return count;
    }

    el.tzSearch.addEventListener('input', () => renderTzOptions(el.tzSearch.value));
    el.tzSearch.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || e.key === 'ArrowDown') {
            e.preventDefault();
            el.tzSelect.focus();
        }
    });
    el.tzSelect.addEventListener('change', () => setTimezone(el.tzSelect.value));

    function setTimezone(tz) {
        if (!tz || tz === state.tz) {
            return;
        }
        state.tz = tz;
        // Keep the visible month, re-group the cached UTC slots by the new zone (no reload, no refetch).
        if (state.selectedSlot && state.slots.has(state.selectedSlot)) {
            state.selectedDate = dayKey(Date.parse(state.selectedSlot));
        } else if (state.selectedDate && !slotsByDay().has(state.selectedDate)) {
            // The day's times moved to neighbouring dates in this zone: follow them on wide layouts.
            state.selectedDate = null;
            state.selectedSlot = null;
        }
        const info = renderCalendar();
        if (!state.selectedDate && isWide() && info.firstAvail) {
            state.selectedDate = info.firstAvail;
        }
        renderAll();
        announce(`Times now shown in ${tzLabel(tz)}`);
    }

    // ------------------------------------------------------------------ 12h / 24h

    function setClock(hour12, persist = true) {
        state.hour12 = hour12;
        el.clockBtns.forEach((b) => b.setAttribute('aria-pressed', String((b.dataset.clock === '12') === hour12)));
        if (persist) {
            try {
                localStorage.setItem(CLOCK_KEY, hour12 ? '12' : '24');
            } catch { /* storage disabled */ }
        }
    }
    el.clockBtns.forEach((b) => b.addEventListener('click', () => {
        setClock(b.dataset.clock === '12');
        renderTimes();
        renderRace();
    }));

    // ------------------------------------------------------------------ slot loading

    async function fetchRange(startMs, endMs) {
        let cursor = Math.max(startMs, nowMs() - 60000);
        const end = Math.min(endMs, maxMs() + 86400000);
        while (cursor < end) {
            const chunkEnd = Math.min(end, cursor + MAX_RANGE_MS);
            const qs = new URLSearchParams({
                slug: meta.slug,
                start_utc: new Date(cursor).toISOString().replace(/\.\d{3}Z$/, 'Z'),
                end_utc: new Date(chunkEnd).toISOString().replace(/\.\d{3}Z$/, 'Z'),
            });
            const res = await fetch(`${API_SLOTS}?${qs}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            const body = await res.json().catch(() => null);
            if (!res.ok || !body || !body.success) {
                throw new Error((body && body.error) || 'Could not load times.');
            }
            const list = (body.data && body.data.slots) || [];
            let last = 0;
            for (const s of list) {
                state.slots.set(s.start_utc, { start_utc: s.start_utc, end_utc: s.end_utc });
                last = Math.max(last, Date.parse(s.start_utc));
            }
            // Server caps each response; continue just after the last slot when truncated.
            cursor = list.length >= SERVER_SLOT_CAP && last >= cursor ? last + 1000 : chunkEnd;
        }
    }

    function ensureMonth(v, force = false) {
        const key = monthKey(v);
        if (!force && state.loadedMonths.has(key)) {
            return Promise.resolve();
        }
        if (!force && state.pending.has(key)) {
            return state.pending.get(key);
        }
        const start = Date.UTC(v.y, v.m, 1) - TZ_MARGIN_MS;
        const end = Date.UTC(v.y, v.m + 1, 1) + TZ_MARGIN_MS;
        const p = fetchRange(start, end)
            .then(() => {
                state.loadedMonths.add(key);
                state.loadError = false;
            })
            .catch(() => {
                state.loadError = true;
            })
            .finally(() => state.pending.delete(key));
        state.pending.set(key, p);
        return p;
    }

    /** @return Map<'YYYY-MM-DD', number[]> sorted start ms per visitor-tz day */
    function slotsByDay() {
        const out = new Map();
        const floor = nowMs();
        for (const s of state.slots.values()) {
            const ms = Date.parse(s.start_utc);
            if (ms < floor) {
                continue;
            }
            const k = dayKey(ms);
            if (!out.has(k)) {
                out.set(k, []);
            }
            out.get(k).push(ms);
        }
        for (const list of out.values()) {
            list.sort((a, b) => a - b);
        }
        return out;
    }

    // ------------------------------------------------------------------ month grid

    const firstDow = (() => {
        try {
            const loc = new Intl.Locale(navigator.language || 'en-US');
            const info = typeof loc.getWeekInfo === 'function' ? loc.getWeekInfo() : loc.weekInfo;
            return info && info.firstDay ? info.firstDay % 7 : 0; // 0 = Sunday
        } catch {
            return 0;
        }
    })();

    function renderWeekdays() {
        const frag = document.createDocumentFragment();
        for (let i = 0; i < 7; i++) {
            const d = (firstDow + i) % 7;
            const span = document.createElement('span');
            // 2023-01-01 is a Sunday
            span.textContent = new Intl.DateTimeFormat(undefined, { weekday: 'short', timeZone: 'UTC' }).format(new Date(Date.UTC(2023, 0, 1 + d, 12)));
            frag.append(span);
        }
        el.weekdays.replaceChildren(frag);
    }

    function monthBounds() {
        const today = dayKey(nowMs());
        const last = dayKey(maxMs());
        return {
            today,
            last,
            min: { y: +today.slice(0, 4), m: +today.slice(5, 7) - 1 },
            max: { y: +last.slice(0, 4), m: +last.slice(5, 7) - 1 },
        };
    }
    const cmpMonth = (a, b) => (a.y - b.y) * 12 + (a.m - b.m);

    function renderCalendar() {
        const v = state.view;
        const b = monthBounds();
        const byDay = slotsByDay();
        const loading = state.pending.has(monthKey(v));
        el.monthLabel.textContent = new Intl.DateTimeFormat(undefined, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(Date.UTC(v.y, v.m, 15)));
        el.prev.disabled = cmpMonth(v, b.min) <= 0;
        el.next.disabled = cmpMonth(v, b.max) >= 0;
        el.grid.setAttribute('aria-busy', String(loading));

        const daysIn = new Date(Date.UTC(v.y, v.m + 1, 0)).getUTCDate();
        const lead = (new Date(Date.UTC(v.y, v.m, 1)).getUTCDay() - firstDow + 7) % 7;
        const frag = document.createDocumentFragment();
        for (let i = 0; i < lead; i++) {
            const pad0 = document.createElement('span');
            pad0.className = 'book-day book-day--pad';
            pad0.setAttribute('aria-hidden', 'true');
            frag.append(pad0);
        }
        let monthAvailable = 0;
        const keys = [];
        for (let d = 1; d <= daysIn; d++) {
            const key = makeKey(v.y, v.m, d);
            keys.push(key);
            const n = (byDay.get(key) || []).length;
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'book-day';
            btn.dataset.date = key;
            btn.textContent = String(d);
            btn.tabIndex = -1;
            const label = fmtDateKey(key, { weekday: 'long', month: 'long', day: 'numeric' });
            if (n > 0) {
                monthAvailable++;
                btn.classList.add('is-available');
                btn.setAttribute('aria-label', `${label}, ${n} ${n === 1 ? 'time' : 'times'} available`);
            } else {
                btn.setAttribute('aria-disabled', 'true');
                btn.setAttribute('aria-label', `${label}, no times available`);
            }
            if (key === b.today) {
                btn.classList.add('is-today');
                btn.setAttribute('aria-current', 'date');
            }
            if (key === state.selectedDate) {
                btn.classList.add('is-selected');
                btn.setAttribute('aria-pressed', 'true');
            }
            frag.append(btn);
        }
        el.grid.replaceChildren(frag);

        // Roving tabindex: selected → focus target → first available → today → first of month.
        const firstAvail = keys.find((k) => (byDay.get(k) || []).length);
        const tabKey = [state.selectedDate, state.focusDate, firstAvail, b.today, keys[0]].find((k) => k && keys.includes(k));
        const tabBtn = el.grid.querySelector(`[data-date="${tabKey}"]`);
        if (tabBtn) {
            tabBtn.tabIndex = 0;
        }

        if (loading) {
            el.calStatus.textContent = 'Loading available times…';
        } else if (state.loadError) {
            el.calStatus.textContent = 'Could not load available times. Use ‹ › to retry.';
        } else if (!monthAvailable) {
            el.calStatus.textContent = 'No open times this month.';
        } else {
            el.calStatus.textContent = '';
        }
        return { monthAvailable, firstAvail };
    }

    el.prev.addEventListener('click', () => goMonth(-1));
    el.next.addEventListener('click', () => goMonth(1));

    async function goMonth(delta, focusKey = null) {
        const m = state.view.m + delta;
        const v = { y: state.view.y + Math.floor(m / 12), m: ((m % 12) + 12) % 12 };
        const b = monthBounds();
        if (cmpMonth(v, b.min) < 0 || cmpMonth(v, b.max) > 0) {
            return;
        }
        state.view = v;
        state.focusDate = focusKey;
        renderCalendar();
        await ensureMonth(v, state.loadError);
        if (monthKey(state.view) === monthKey(v)) {
            renderCalendar();
            if (focusKey) {
                focusDay(focusKey);
            }
        }
    }

    function focusDay(key) {
        const btn = el.grid.querySelector(`[data-date="${key}"]`);
        if (btn) {
            el.grid.querySelectorAll('.book-day[tabindex="0"]').forEach((x) => { x.tabIndex = -1; });
            btn.tabIndex = 0;
            btn.focus();
        }
    }

    el.grid.addEventListener('click', (e) => {
        const btn = e.target.closest('.book-day[data-date]');
        if (!btn || btn.getAttribute('aria-disabled') === 'true') {
            return;
        }
        selectDate(btn.dataset.date, { fromUser: true });
    });

    el.grid.addEventListener('keydown', (e) => {
        const btn = e.target.closest('.book-day[data-date]');
        if (!btn) {
            return;
        }
        const key = btn.dataset.date;
        const base = keyToDate(key);
        const dow = (base.getUTCDay() - firstDow + 7) % 7;
        const daysIn = new Date(Date.UTC(base.getUTCFullYear(), base.getUTCMonth() + 1, 0)).getUTCDate();
        const shift = {
            ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7, Home: -dow, End: 6 - dow,
            PageUp: -daysIn, PageDown: daysIn,
        }[e.key];
        if (shift === undefined) {
            return;
        }
        e.preventDefault();
        const t = new Date(base.getTime() + shift * 86400000);
        const target = makeKey(t.getUTCFullYear(), t.getUTCMonth(), t.getUTCDate());
        const tv = { y: t.getUTCFullYear(), m: t.getUTCMonth() };
        const diff = cmpMonth(tv, state.view);
        if (diff === 0) {
            focusDay(target);
        } else {
            const b = monthBounds();
            if (cmpMonth(tv, b.min) >= 0 && cmpMonth(tv, b.max) <= 0) {
                goMonth(diff, target);
            }
        }
    });

    // ------------------------------------------------------------------ time list

    function renderTimes() {
        const byDay = slotsByDay();
        const key = state.selectedDate;
        const list = key ? byDay.get(key) || [] : [];
        el.timesHeading.textContent = key ? fmtDateKey(key, { weekday: 'short', month: 'short', day: 'numeric' }) : 'Pick a date';
        el.slots.replaceChildren();
        if (!key) {
            el.timesEmpty.textContent = 'Choose a day to see open times.';
            return;
        }
        if (!list.length) {
            el.timesEmpty.textContent = state.pending.size ? 'Loading times…' : 'No open times on this day.';
            return;
        }
        el.timesEmpty.textContent = '';
        const frag = document.createDocumentFragment();
        for (const ms of list) {
            const iso = toIso(ms);
            const li = document.createElement('li');
            li.className = 'book-slot-row';
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'book-slot';
            btn.dataset.start = iso;
            const dot = document.createElement('span');
            dot.className = 'book-slot__dot';
            dot.setAttribute('aria-hidden', 'true');
            const label = document.createElement('span');
            label.textContent = fmtTime(ms);
            btn.append(dot, label);
            li.append(btn);
            if (iso === state.selectedSlot) {
                li.classList.add('is-selected');
                btn.setAttribute('aria-pressed', 'true');
                const confirm = document.createElement('button');
                confirm.type = 'button';
                confirm.className = 'book-slot-confirm';
                confirm.dataset.confirm = iso;
                confirm.textContent = 'Confirm →';
                confirm.setAttribute('aria-label', `Confirm ${fmtTime(ms)}`);
                li.append(confirm);
            } else {
                btn.setAttribute('aria-pressed', 'false');
            }
            frag.append(li);
        }
        el.slots.append(frag);
    }

    const toIso = (ms) => new Date(ms).toISOString().replace(/\.\d{3}Z$/, 'Z');

    el.slots.addEventListener('click', (e) => {
        const confirm = e.target.closest('[data-confirm]');
        if (confirm) {
            goDetails();
            return;
        }
        const btn = e.target.closest('.book-slot');
        if (!btn) {
            return;
        }
        state.selectedSlot = state.selectedSlot === btn.dataset.start ? null : btn.dataset.start;
        renderTimes();
        const c = el.slots.querySelector('[data-confirm]');
        (c || el.slots.querySelector(`[data-start="${btn.dataset.start}"]`))?.focus();
    });

    async function selectDate(key, { fromUser = false, slot = null } = {}) {
        if (state.selectedDate !== key) {
            state.selectedSlot = null;
        }
        state.selectedDate = key;
        state.focusDate = key;
        if (slot) {
            state.selectedSlot = slot;
        }
        const v = { y: +key.slice(0, 4), m: +key.slice(5, 7) - 1 };
        if (cmpMonth(v, state.view) !== 0) {
            state.view = v;
        }
        renderCalendar();
        renderTimes();
        if (fromUser && !isWide()) {
            app.dataset.pane = 'time';
            el.timesHeading.focus();
            window.scrollTo({ top: 0 });
        }
        await ensureMonth(v);
        renderCalendar();
        renderTimes();
    }

    app.querySelector('[data-action="pane-back"]').addEventListener('click', () => {
        app.dataset.pane = 'date';
        renderCalendar();
        if (state.selectedDate) {
            focusDay(state.selectedDate);
        }
    });

    // ------------------------------------------------------------------ 409 recovery banner

    function renderRace() {
        if (!state.race) {
            el.race.hidden = true;
            el.race.replaceChildren();
            return;
        }
        const p = document.createElement('p');
        p.className = 'book-race__text';
        const nearest = (state.race.nearest || []).filter((s) => Date.parse(s.start_utc) > nowMs());
        p.textContent = nearest.length
            ? 'That time was just taken. Pick one of these nearest open times:'
            : 'That time was just taken. Please pick another time.';
        const ul = document.createElement('ul');
        ul.className = 'book-race__list';
        for (const s of nearest) {
            const ms = Date.parse(s.start_utc);
            const li = document.createElement('li');
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'book-race__btn';
            btn.dataset.nearest = s.start_utc;
            btn.textContent = `${fmtDateKey(dayKey(ms), { weekday: 'short', month: 'short', day: 'numeric' })} · ${fmtTime(ms)}`;
            li.append(btn);
            ul.append(li);
        }
        el.race.replaceChildren(p, ul);
        el.race.hidden = false;
    }

    el.race.addEventListener('click', (e) => {
        const btn = e.target.closest('[data-nearest]');
        if (!btn) {
            return;
        }
        const iso = btn.dataset.nearest;
        const s = (state.race.nearest || []).find((x) => x.start_utc === iso);
        if (s) {
            state.slots.set(s.start_utc, { start_utc: s.start_utc, end_utc: s.end_utc });
        }
        state.race = null;
        renderRace();
        selectDate(dayKey(Date.parse(iso)), { slot: iso }).then(() => {
            el.slots.querySelector('[data-confirm]')?.focus();
        });
        if (!isWide()) {
            app.dataset.pane = 'time';
        }
    });

    // ------------------------------------------------------------------ step 2: details

    function buildQuestions() {
        const qs = Array.isArray(meta.questions) ? meta.questions : [];
        const frag = document.createDocumentFragment();
        qs.forEach((q) => {
            if (!q || typeof q.id !== 'string') {
                return;
            }
            const id = `book-q-${q.id}`;
            const wrap = document.createElement('div');
            wrap.className = 'book-field';
            const label = document.createElement('label');
            label.className = 'book-label';
            label.htmlFor = id;
            label.textContent = String(q.label || q.id);
            if (q.required) {
                const star = document.createElement('span');
                star.className = 'book-req';
                star.setAttribute('aria-hidden', 'true');
                star.textContent = ' *';
                label.append(star);
            }
            let input;
            if (q.type === 'textarea') {
                input = document.createElement('textarea');
                input.rows = 3;
                input.maxLength = 2000;
            } else if (q.type === 'select') {
                input = document.createElement('select');
                const blank = document.createElement('option');
                blank.value = '';
                blank.textContent = 'Select…';
                input.append(blank);
                (Array.isArray(q.options) ? q.options : []).forEach((opt) => {
                    const o = document.createElement('option');
                    o.value = String(opt);
                    o.textContent = String(opt);
                    input.append(o);
                });
            } else {
                input = document.createElement('input');
                input.type = 'text';
                input.maxLength = 2000;
            }
            input.className = 'book-input';
            input.id = id;
            input.dataset.question = q.id;
            input.required = !!q.required;
            wrap.append(label, input);
            frag.append(wrap);
        });
        el.questions.replaceChildren(frag);
    }

    function slotRangeText(startIso, tz) {
        const s = Date.parse(startIso);
        const slot = state.slots.get(startIso);
        const e = slot ? Date.parse(slot.end_utc) : s + (Number(meta.duration_minutes) || 30) * 60000;
        const date = fmtIn(tz, { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' }).format(new Date(s));
        const t = fmtIn(tz, { hour: 'numeric', minute: '2-digit', hour12: state.hour12 });
        return { date, time: `${t.format(new Date(s))} – ${t.format(new Date(e))}` };
    }

    function setDd(dd, main, sub) {
        const small = document.createElement('small');
        small.textContent = sub;
        dd.replaceChildren(document.createTextNode(main), small);
    }

    function goDetails() {
        if (!state.selectedSlot) {
            return;
        }
        const r = slotRangeText(state.selectedSlot, state.tz);
        setDd(app.querySelector('[data-summary="when"]'), r.date, r.time);
        app.querySelector('[data-summary="tz"]').textContent = `${tzLabel(state.tz)} ${tzOffsetLabel(state.tz, Date.parse(state.selectedSlot))}`.trim();
        el.formError.hidden = true;
        app.dataset.step = 'details';
        el.details.hidden = false;
        el.done.hidden = true;
        window.scrollTo({ top: 0 });
        app.querySelector('#book-guest-name').focus();
    }

    function backToPick() {
        app.dataset.step = 'pick';
        el.details.hidden = true;
        renderAll();
        if (!isWide() && state.selectedDate) {
            app.dataset.pane = 'time';
        }
        const target = el.slots.querySelector('[data-confirm]') || el.timesHeading;
        target.focus();
    }
    app.querySelectorAll('[data-action="details-back"]').forEach((b) => b.addEventListener('click', backToPick));

    function fieldError(input, msg) {
        const wrap = input.closest('.book-field');
        let p = wrap.querySelector('.book-field__error');
        if (!msg) {
            input.removeAttribute('aria-invalid');
            input.removeAttribute('aria-describedby');
            p?.remove();
            return;
        }
        if (!p) {
            p = document.createElement('p');
            p.className = 'book-field__error';
            p.id = input.id + '-error';
            wrap.append(p);
        }
        p.textContent = msg;
        input.setAttribute('aria-invalid', 'true');
        input.setAttribute('aria-describedby', p.id);
    }

    function validateForm() {
        let first = null;
        const name = el.form.elements.guest_name;
        const email = el.form.elements.guest_email;
        const checks = [
            [name, name.value.trim() ? '' : 'Please enter your name.'],
            [email, /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim()) ? '' : 'Please enter a valid email address.'],
            ...[...el.questions.querySelectorAll('[data-question]')].map((i) => [i, i.required && !i.value.trim() ? 'This field is required.' : '']),
        ];
        for (const [input, msg] of checks) {
            fieldError(input, msg);
            if (msg && !first) {
                first = input;
            }
        }
        first?.focus();
        return !first;
    }

    function showFormError(msg) {
        el.formError.textContent = msg;
        el.formError.hidden = false;
    }

    el.form.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (state.submitting || !state.selectedSlot || !validateForm()) {
            return;
        }
        const answers = {};
        el.questions.querySelectorAll('[data-question]').forEach((i) => {
            if (i.value.trim()) {
                answers[i.dataset.question] = i.value.trim();
            }
        });
        const payload = {
            slug: meta.slug,
            start_utc: state.selectedSlot,
            guest_name: el.form.elements.guest_name.value.trim(),
            guest_email: el.form.elements.guest_email.value.trim(),
            notes: el.form.elements.notes.value.trim() || null,
            answers,
            website: el.form.elements.website.value,
        };
        if (serverZones.has(state.tz)) {
            payload.guest_timezone = state.tz;
        }
        state.submitting = true;
        el.submit.disabled = true;
        el.submit.textContent = 'Booking…';
        el.formError.hidden = true;
        let res;
        let body = null;
        try {
            res = await fetch(API_BOOK, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify(payload),
            });
            body = await res.json().catch(() => null);
        } catch {
            res = null;
        } finally {
            state.submitting = false;
            el.submit.disabled = false;
            el.submit.textContent = 'Confirm Booking';
        }
        if (!res) {
            showFormError('Network error. Check your connection and try again.');
            return;
        }
        if (res.status === 201 && body && body.success) {
            showDone(body.data || body);
            return;
        }
        const code = body && body.error_object ? body.error_object.code : '';
        if (res.status === 409 || code === 'booking.slot_taken') {
            await handleSlotTaken(body);
            return;
        }
        if (res.status === 429) {
            showFormError('Too many booking attempts. Please wait a few minutes and try again.');
            return;
        }
        showFormError((body && body.error) || 'Something went wrong. Please try again.');
    });

    async function handleSlotTaken(body) {
        const nearest = (body && (body.nearest_slots || (body.error_object && body.error_object.details && body.error_object.details.nearest_slots))) || [];
        const taken = state.selectedSlot;
        state.slots.delete(taken);
        state.selectedSlot = null;
        state.race = { nearest: Array.isArray(nearest) ? nearest : [] };
        // Refresh the visible month in place (drop cache so stale slots disappear).
        const v = state.view;
        state.loadedMonths.delete(monthKey(v));
        for (const [k, s] of state.slots) {
            const ms = Date.parse(s.start_utc);
            if (ms >= Date.UTC(v.y, v.m, 1) - TZ_MARGIN_MS && ms < Date.UTC(v.y, v.m + 1, 1) + TZ_MARGIN_MS) {
                state.slots.delete(k);
            }
        }
        for (const s of state.race.nearest) {
            state.slots.set(s.start_utc, { start_utc: s.start_utc, end_utc: s.end_utc });
        }
        backToPick();
        renderRace();
        el.race.querySelector('button')?.focus();
        await ensureMonth(v, true);
        for (const s of state.race ? state.race.nearest : []) {
            if (!state.slots.has(s.start_utc)) {
                state.slots.set(s.start_utc, { start_utc: s.start_utc, end_utc: s.end_utc });
            }
        }
        state.slots.delete(taken);
        renderCalendar();
        renderTimes();
    }

    // ------------------------------------------------------------------ step 3: confirmation

    function icsDownload() {
        const r = state.result;
        if (!r || !r.ics) {
            return;
        }
        const blob = new Blob([r.ics], { type: 'text/calendar;charset=utf-8' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = r.ics_filename || 'booking.ics';
        a.rel = 'noopener';
        a.style.display = 'none';
        document.body.append(a);
        a.click();
        a.remove();
        window.setTimeout(() => URL.revokeObjectURL(url), 10000);
    }
    app.querySelector('[data-action="ics"]').addEventListener('click', icsDownload);

    function gcalUrl(b) {
        const z = (iso) => iso.replace(/[-:]/g, '').replace(/\.\d{3}/, '');
        const details = [`Booked via ${b.title} with ${meta.host ? meta.host.display_name : ''}.`];
        if (b.status === 'pending_approval') {
            details.push('Pending host approval.');
        }
        const qs = new URLSearchParams({
            action: 'TEMPLATE',
            text: `${b.title} with ${meta.host ? meta.host.display_name : ''}`.trim(),
            dates: `${z(b.start_utc)}/${z(b.end_utc)}`,
            details: details.join('\n'),
            ctz: state.tz,
        });
        if (b.location_value) {
            qs.set('location', String(b.location_value));
        }
        return `https://calendar.google.com/calendar/render?${qs}`;
    }

    function showDone(data) {
        state.result = data;
        const b = data.booking || {};
        const pending = b.status === 'pending_approval' || !!b.requires_approval;
        state.slots.set(b.start_utc, { start_utc: b.start_utc, end_utc: b.end_utc });
        const g = slotRangeText(b.start_utc, state.tz);
        const hTz = (b.host_time && b.host_time.timezone) || hostTz;
        const h = slotRangeText(b.start_utc, hTz);
        el.done.dataset.pending = String(pending);
        el.done.querySelector('.book-done__icon').textContent = pending ? '…' : '✓';
        app.querySelector('#book-done-heading').textContent = pending ? 'Request sent — pending host approval' : 'This meeting is scheduled';
        el.done.querySelector('.book-done__lead').textContent = pending
            ? `${meta.host.display_name} will review your request. The time is held for you until then.`
            : `You're booked with ${meta.host.display_name}. A calendar file has been downloaded for you.`;
        app.querySelector('[data-done="what"]').textContent = b.title || meta.title;
        setDd(app.querySelector('[data-done="guest"]'), `${g.date}, ${g.time}`, tzLabel(state.tz));
        setDd(app.querySelector('[data-done="host"]'), `${h.date}, ${h.time}`, tzLabel(hTz));
        setDd(app.querySelector('[data-done="who"]'), String(b.guest_name || ''), String(b.guest_email || ''));
        app.querySelector('[data-done="gcal"]').href = gcalUrl(b);
        app.dataset.step = 'done';
        el.details.hidden = true;
        el.done.hidden = false;
        window.scrollTo({ top: 0 });
        app.querySelector('#book-done-heading').focus();
        if (!state.icsDownloaded) {
            state.icsDownloaded = true;
            icsDownload();
        }
    }

    // ------------------------------------------------------------------ description clamp toggle

    const descWrap = app.querySelector('.book-desc-wrap');
    if (descWrap) {
        const desc = descWrap.querySelector('.book-desc');
        const toggle = descWrap.querySelector('.book-desc-toggle');
        const sync = () => {
            if (descWrap.dataset.expanded === 'true') {
                return;
            }
            toggle.hidden = desc.scrollHeight <= desc.clientHeight + 1;
        };
        toggle.addEventListener('click', () => {
            const open = descWrap.dataset.expanded !== 'true';
            descWrap.dataset.expanded = String(open);
            toggle.setAttribute('aria-expanded', String(open));
            toggle.textContent = open ? 'Show less' : 'Show more';
        });
        sync();
        window.addEventListener('resize', sync, { passive: true });
    }

    // ------------------------------------------------------------------ boot

    function renderAll() {
        renderCalendar();
        renderTimes();
        renderRace();
    }

    async function boot() {
        renderTzOptions();
        setClock(state.hour12, false);
        renderWeekdays();
        buildQuestions();
        const today = dayKey(nowMs());
        state.view = { y: +today.slice(0, 4), m: +today.slice(5, 7) - 1 };
        renderAll();
        await ensureMonth(state.view);
        let info = renderCalendar();
        // Nothing left this month: jump ahead once (Cal.com behaviour).
        if (!info.monthAvailable && !state.loadError && !el.next.disabled) {
            await goMonth(1);
            info = renderCalendar();
        }
        if (isWide() && info.firstAvail && !state.selectedDate) {
            state.selectedDate = info.firstAvail;
            renderAll();
        } else {
            renderTimes();
        }
    }

    boot();
}

function pickInitialTz(hostTz) {
    let tz = '';
    try {
        tz = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
        new Intl.DateTimeFormat(undefined, { timeZone: tz }); // validate
    } catch {
        tz = '';
    }
    if (!tz) {
        return hostTz;
    }
    return tz;
}

function readClockPref() {
    try {
        const v = localStorage.getItem(CLOCK_KEY);
        if (v === '12' || v === '24') {
            return v === '12';
        }
    } catch { /* storage disabled */ }
    try {
        const hc = new Intl.DateTimeFormat(undefined, { hour: 'numeric' }).resolvedOptions().hourCycle;
        if (hc) {
            return hc === 'h11' || hc === 'h12';
        }
    } catch { /* ignore */ }
    return true;
}
