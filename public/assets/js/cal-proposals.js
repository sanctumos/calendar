// Sanctum Calendar — Proposals inbox (VISUAL-SPEC §6). Vanilla ES module, no build step.
// Locked #1: decisions are strictly one-by-one. There is no bulk approve, no checkboxes, no select-all.
// All dynamic text is written with textContent; links only ever accept http(s) URLs.
// cal-shell.js (loaded first, same document order) exposes calApiFetch / calToast / calSetAmyContext /
// calRegisterShortcut on window; we use those instead of re-importing it under a second module URL.

const doc = document;
const { calApiFetch, calToast, calSetAmyContext, calRegisterShortcut } = window;

const bootEl = doc.getElementById('cal-proposals-data');
const listEl = doc.getElementById('cal-proposals-list');
const emptyEl = doc.getElementById('cal-proposals-empty');

let boot = {};
try {
    boot = JSON.parse(bootEl?.textContent || '{}');
} catch {
    boot = {};
}

const state = {
    status: boot.status || 'pending',
    tz: boot.tz || Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC',
    proposals: Array.isArray(boot.proposals) ? boot.proposals : [],
};

const RATIONALE_MAX = 140;
const PROVENANCE = { crm: 'CRM', tasks: 'Tasks', email: 'Email' };
const EMPTY_TEXT = {
    pending: 'Nothing waiting. Agents will put proposals here.',
    approved: 'No approved proposals yet.',
    rejected: 'No rejected proposals.',
    expired: 'No expired proposals.',
};

// ------------------------------------------------------------------ small DOM helpers
function el(tag, className = '', text = null) {
    const node = doc.createElement(tag);
    if (className) node.className = className;
    if (text !== null && text !== undefined) node.textContent = String(text);
    return node;
}

function button(label, className, onClick) {
    const b = el('button', className, label);
    b.type = 'button';
    if (onClick) b.addEventListener('click', onClick);
    return b;
}

function safeHttpUrl(url) {
    if (typeof url !== 'string' || url === '') return null;
    try {
        const u = new URL(url, window.location.origin);
        return u.protocol === 'http:' || u.protocol === 'https:' ? u.href : null;
    } catch {
        return null;
    }
}

function apiMessage(res, fallback = 'Something went wrong. Please try again.') {
    return res?.data?.error_object?.message || res?.data?.error || fallback;
}

function apiCode(res) {
    return res?.data?.error_object?.code || '';
}

// ------------------------------------------------------------------ time helpers (viewer timezone)
function fmt(opts) {
    try {
        return new Intl.DateTimeFormat('en-US', { timeZone: state.tz, ...opts });
    } catch {
        return new Intl.DateTimeFormat('en-US', { timeZone: 'UTC', ...opts });
    }
}

function parseUtc(iso) {
    if (!iso) return NaN;
    return Date.parse(String(iso));
}

function tzAbbrev(ts) {
    const part = fmt({ timeZoneName: 'short' }).formatToParts(new Date(ts)).find((p) => p.type === 'timeZoneName');
    return part ? part.value : '';
}

/** "Thu Dec 21 · 2:00 – 2:30 PM CST" in the viewer's timezone. */
function slotText(startIso, endIso) {
    const s = parseUtc(startIso);
    const e = parseUtc(endIso);
    if (Number.isNaN(s)) return 'Time to be confirmed';
    const day = fmt({ weekday: 'short', month: 'short', day: 'numeric' }).format(new Date(s));
    const time = fmt({ hour: 'numeric', minute: '2-digit' });
    let range = time.format(new Date(s));
    if (!Number.isNaN(e)) {
        const sameDay = day === fmt({ weekday: 'short', month: 'short', day: 'numeric' }).format(new Date(e));
        const endTxt = time.format(new Date(e));
        const sp = range.split(' ');
        const ep = endTxt.split(' ');
        // Drop the duplicated AM/PM ("2:00 – 2:30 PM") when both ends share it on the same day.
        if (sameDay && sp.length === 2 && ep.length === 2 && sp[1] === ep[1]) {
            range = `${sp[0]} – ${endTxt}`;
        } else {
            range = `${range} – ${sameDay ? endTxt : `${fmt({ month: 'short', day: 'numeric' }).format(new Date(e))} ${endTxt}`}`;
        }
    }
    return `${day} · ${range} ${tzAbbrev(s)}`.trim();
}

function shortTime(iso) {
    const t = parseUtc(iso);
    return Number.isNaN(t) ? '' : fmt({ hour: 'numeric', minute: '2-digit' }).format(new Date(t));
}

function shortDateTime(iso) {
    const t = parseUtc(iso);
    return Number.isNaN(t) ? '' : fmt({ month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }).format(new Date(t));
}

function durationText(startIso, endIso) {
    const mins = Math.round((parseUtc(endIso) - parseUtc(startIso)) / 60000);
    if (!Number.isFinite(mins) || mins <= 0) return '';
    if (mins < 60) return `${mins} min`;
    const h = Math.floor(mins / 60);
    const m = mins % 60;
    return m ? `${h}h ${m}m` : `${h}h`;
}

/** TTL chip state (§6.1 / §6.4): the UI never computes TTL, it only counts down to expires_at. */
function ttlInfo(p) {
    if (p.status !== 'pending') return null;
    if (p.urgent || p.is_imminent || !p.expires_at) {
        return { text: '⚡ Decide now', cls: 'cal-proposal__ttl--urgent', label: 'Imminent: decide now' };
    }
    const ms = parseUtc(p.expires_at) - Date.now();
    if (!Number.isFinite(ms)) return null;
    if (ms <= 0) return { text: '⏳ Expired', cls: 'cal-proposal__ttl--soon', label: 'Expired' };
    const totalMin = Math.max(1, Math.floor(ms / 60000));
    const h = Math.floor(totalMin / 60);
    const m = totalMin % 60;
    const d = Math.floor(h / 24);
    const text = d >= 2 ? `${d}d ${h % 24}h` : (h > 0 ? `${h}h ${m}m` : `${m}m`);
    return {
        text: `⏳ ${text}`,
        cls: ms < 3600000 ? 'cal-proposal__ttl--soon' : '',
        label: `Expires in ${text}`,
    };
}

// UTC <-> wall-clock in the viewer's timezone (for the Edit & Approve drawer).
function tzOffsetMs(ts, tz) {
    const parts = {};
    for (const p of new Intl.DateTimeFormat('en-US', {
        timeZone: tz, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit',
        hour: '2-digit', minute: '2-digit', second: '2-digit',
    }).formatToParts(new Date(ts))) {
        parts[p.type] = p.value;
    }
    const asUtc = Date.UTC(+parts.year, +parts.month - 1, +parts.day, (+parts.hour) % 24, +parts.minute, +parts.second);
    return asUtc - Math.floor(ts / 1000) * 1000;
}

function zonedToUtcIso(dateStr, timeStr, tz, addDays = 0) {
    const [y, mo, d] = dateStr.split('-').map(Number);
    const [h, mi] = timeStr.split(':').map(Number);
    if ([y, mo, d, h, mi].some((n) => !Number.isFinite(n))) return null;
    const guess = Date.UTC(y, mo - 1, d + addDays, h, mi);
    let ts = guess - tzOffsetMs(guess, tz);
    ts = guess - tzOffsetMs(ts, tz);
    return new Date(ts).toISOString().replace(/\.\d{3}Z$/, 'Z');
}

function utcToLocalParts(iso) {
    const t = parseUtc(iso);
    if (Number.isNaN(t)) return { date: '', time: '' };
    const parts = {};
    for (const p of fmt({ hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' })
        .formatToParts(new Date(t))) {
        parts[p.type] = p.value;
    }
    return { date: `${parts.year}-${parts.month}-${parts.day}`, time: `${parts.hour === '24' ? '00' : parts.hour}:${parts.minute}` };
}

// ------------------------------------------------------------------ proposal accessors
function eventOf(p) {
    return p.event || p.target_event || {};
}

function withWhom(p) {
    const list = (eventOf(p).attendees || []).filter((a) => a && a.role !== 'organizer');
    if (list.length === 0) return '';
    const first = list[0].name || list[0].email || '';
    return list.length > 1 ? `${first} +${list.length - 1}` : first;
}

function locationOf(p) {
    const ev = eventOf(p);
    if (ev.location) return ev.location;
    if (ev.meeting_url) return 'Video call';
    return '';
}

function sourceRefText(ref) {
    if (ref === null || ref === undefined || ref === '') return '';
    if (typeof ref === 'string' || typeof ref === 'number') return String(ref);
    if (typeof ref === 'object') {
        const v = ref.label ?? ref.title ?? ref.name ?? ref.ref ?? ref.id ?? '';
        return typeof v === 'object' ? '' : String(v);
    }
    return '';
}

function conflictText(conflicts) {
    if (!Array.isArray(conflicts) || conflicts.length === 0) return null;
    const c = conflicts[0];
    const what = c.title ? `“${c.title}”` : (c.source === 'event' ? 'an event' : 'busy time');
    const more = conflicts.length > 1 ? ` +${conflicts.length - 1} more` : '';
    return `▲ Overlaps ${what} ${shortTime(c.start_utc)}${more}`.replace(/\s+/g, ' ').trim();
}

// ------------------------------------------------------------------ rendering
function renderConflict(span, p) {
    const text = conflictText(p.conflicts);
    span.className = text ? 'cal-conflict-bad' : 'cal-conflict-ok';
    span.textContent = text || '● No conflicts';
    span.title = text ? (p.conflicts || []).map((c) => `${c.title || 'Busy'} ${shortTime(c.start_utc)}–${shortTime(c.end_utc)}`).join('\n') : '';
}

function renderTtl(span, p) {
    const info = ttlInfo(p);
    span.hidden = !info;
    if (!info) return;
    span.className = `cal-proposal__ttl ${info.cls}`.trim();
    span.textContent = info.text;
    span.setAttribute('aria-label', info.label);
    span.title = p.expires_at ? `Expires ${shortDateTime(p.expires_at)}` : 'No expiry: the slot is too close. Decide now.';
}

function renderProvenance(p) {
    const wrap = el('span', 'cal-proposal__prov d-inline-flex align-items-center gap-2');
    const type = String(p.source_type || 'agent');
    const label = PROVENANCE[type] || 'Agent';
    const ref = sourceRefText(p.source_ref);
    const url = safeHttpUrl(p.source_url);
    const chip = el(url ? 'a' : 'span', 'cal-prov', ref ? `${label} · ${ref}` : label);
    chip.dataset.source = PROVENANCE[type] ? type : 'agent';
    if (url) {
        chip.href = url;
        chip.target = '_blank';
        chip.rel = 'noopener noreferrer';
        chip.append(doc.createTextNode(' ↗'));
    }
    wrap.append(chip);
    if (!PROVENANCE[type]) {
        wrap.append(el('span', 'cal-prov-muted', 'Agent-initiated'));
    }
    return wrap;
}

function slotLine(p) {
    const slot = slotText(p.start_utc, p.end_utc);
    const title = p.title || 'Untitled';
    if (p.action === 'reschedule') return `Move “${title}” → ${slot}`;
    if (p.action === 'cancel') return `Cancel “${title}” · ${slot}`;
    return slot;
}

function renderCard(p) {
    const card = el('article', 'cal-proposal');
    card.tabIndex = 0;
    card.dataset.proposalId = String(p.id);
    card.dataset.version = String(eventOf(p).version ?? '');
    card.dataset.urgent = p.status === 'pending' && (p.urgent || p.is_imminent) ? '1' : '0';
    card.dataset.status = p.status;
    card.setAttribute('aria-label', `Proposal from ${p.proposed_by || 'agent'}: ${p.title || 'Untitled'}`);

    // Header: agent · title · for whom ............ TTL
    const head = el('div', 'cal-proposal__head');
    const agent = el('span', 'cal-proposal__agent');
    const name = String(p.proposed_by || 'Agent');
    agent.append(el('span', 'cal-proposal__avatar', name.charAt(0).toUpperCase()));
    agent.lastChild.setAttribute('aria-hidden', 'true');
    const who = withWhom(p);
    agent.append(el('span', 'text-truncate', [name, p.title ? `“${p.title}”` : null, who ? `for ${who}` : null].filter(Boolean).join('  ·  ')));
    const ttl = el('span', 'cal-proposal__ttl');
    ttl.dataset.ttl = '1';
    renderTtl(ttl, p);
    head.append(agent, ttl);

    // Slot line (largest text) + duration + location
    const slot = el('div', 'cal-proposal__slot', slotLine(p));
    const extras = [durationText(p.start_utc, p.end_utc), locationOf(p)].filter(Boolean);
    if (extras.length) {
        slot.append(doc.createTextNode(' '), el('span', 'cal-proposal__slot-meta', `(${extras.join(', ')})`));
    }

    // Rationale: one line, max 140 chars, full text in title
    const full = String(p.rationale || '').trim();
    const why = el('p', 'cal-proposal__why', full
        ? `“${full.length > RATIONALE_MAX ? `${full.slice(0, RATIONALE_MAX - 1).trimEnd()}…` : full}”`
        : 'No reason given.');
    if (full) why.title = full;
    else why.classList.add('cal-muted');

    const meta = el('div', 'cal-proposal__meta');
    if (p.status === 'pending') {
        const conflict = el('span');
        conflict.dataset.conflict = '1';
        renderConflict(conflict, p);
        meta.append(conflict);
    } else {
        const parts = [p.status.charAt(0).toUpperCase() + p.status.slice(1)];
        if (p.decided_at) parts.push(shortDateTime(p.decided_at));
        const decided = el('span', 'cal-proposal__decided', parts.join(' · '));
        if (p.decision_note) {
            decided.append(doc.createTextNode(' — '), el('q', '', p.decision_note));
        }
        meta.append(decided);
    }
    meta.append(renderProvenance(p));

    card.append(head, slot, why, meta);

    if (p.status === 'pending') {
        const banner = el('div', 'cal-proposal__conflict-banner');
        banner.dataset.conflictBanner = '1';
        banner.hidden = true;
        banner.setAttribute('role', 'alert');
        const actions = el('div', 'cal-proposal__actions');
        actions.append(
            button('Approve', 'btn btn-primary', () => approveFromCard(card, false)),
            button('Edit & Approve', 'btn btn-outline', () => openEditDrawer(card)),
            button('Reject', 'btn btn-link px-1', () => openReject(card)),
        );
        actions.children[0].dataset.action = 'approve';
        actions.children[1].dataset.action = 'edit';
        actions.children[2].dataset.action = 'reject';
        card.append(banner, actions);
    }
    return card;
}

function byId(id) {
    return state.proposals.find((p) => String(p.id) === String(id)) || null;
}

function renderAll() {
    listEl.replaceChildren(...state.proposals.map(renderCard));
    syncEmpty();
}

function syncEmpty() {
    const empty = listEl.children.length === 0;
    emptyEl.hidden = !empty;
    const t = emptyEl.querySelector('[data-empty-text]');
    if (t) t.textContent = EMPTY_TEXT[state.status] || EMPTY_TEXT.pending;
}

function syncNavBadge() {
    if (state.status !== 'pending') return;
    const badge = doc.querySelector('[data-proposals-badge]');
    if (!badge) return;
    const pending = state.proposals.length;
    const urgent = state.proposals.filter((p) => p.urgent || p.is_imminent).length;
    badge.hidden = pending <= 0;
    badge.textContent = pending > 0 ? String(pending) : '';
    badge.classList.toggle('cal-nav-badge--urgent', urgent > 0);
    if (pending > 0) badge.setAttribute('aria-label', `${pending} pending`);
    doc.querySelector('.cal-navbar-toggler')?.setAttribute('data-pending-dot', pending > 0 ? '1' : '0');
}

function removeCard(card) {
    const id = card.dataset.proposalId;
    state.proposals = state.proposals.filter((p) => String(p.id) !== id);
    const next = card.nextElementSibling || card.previousElementSibling;
    const reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    card.classList.add('is-leaving');
    setTimeout(() => {
        card.remove();
        syncEmpty();
        if (next instanceof HTMLElement && next.isConnected) focusCard(next);
    }, reduce ? 0 : 180);
    syncNavBadge();
}

// ------------------------------------------------------------------ decisions (one at a time)
function setBusy(card, busy) {
    card.dataset.busy = busy ? '1' : '0';
    card.querySelectorAll('button').forEach((b) => { b.disabled = busy; });
}

async function approveRequest(id, { force = false, edits = null } = {}) {
    const body = { id: Number(id) };
    if (force) body.force_conflicts = true;
    if (edits) body.edits = edits;
    try {
        return await calApiFetch('/api/approve-proposal.php', { method: 'POST', body });
    } catch {
        return { ok: false, status: 0, data: null };
    }
}

function conflictsFrom(res) {
    const d = res?.data || {};
    return d.conflicts || d.error_object?.details?.conflicts || [];
}

function showConflictBanner(container, conflicts, onOverride) {
    const banner = container.querySelector('[data-conflict-banner]');
    if (!banner) return;
    const text = conflictText(conflicts) || '▲ This slot now overlaps another event.';
    const msg = el('span', '', `${text}. Approving will double-book you.`);
    const override = button('Approve anyway (override conflict)', 'btn btn-sm btn-outline ms-2', onOverride);
    override.dataset.action = 'force-approve';
    banner.replaceChildren(msg, override);
    banner.hidden = false;
}

function afterApproved(card, p) {
    removeCard(card);
    calToast(`Approved “${p?.title || 'proposal'}”.`, { tone: 'success' });
}

async function approveFromCard(card, force) {
    if (card.dataset.busy === '1') return;
    const p = byId(card.dataset.proposalId);
    setBusy(card, true);
    const res = await approveRequest(card.dataset.proposalId, { force });
    setBusy(card, false);
    if (res.ok) {
        afterApproved(card, p);
        return;
    }
    if (res.status === 409 && apiCode(res) === 'proposal.conflict_detected') {
        const conflicts = conflictsFrom(res);
        if (p) p.conflicts = conflicts;
        const badge = card.querySelector('[data-conflict]');
        if (badge && p) renderConflict(badge, p);
        showConflictBanner(card, conflicts, () => approveFromCard(card, true));
        card.querySelector('[data-action="force-approve"]')?.focus();
        return;
    }
    calToast(apiMessage(res), { tone: 'danger' });
    if (res.status === 409 || res.status === 404) refresh();
}

function openReject(card) {
    if (card.querySelector('[data-reject-form]')) {
        card.querySelector('[data-reject-form] input')?.focus();
        return;
    }
    const form = el('form', 'cal-proposal__reject');
    form.dataset.rejectForm = '1';
    const label = el('label', 'visually-hidden', 'Tell Amy why (optional)');
    const input = el('input', 'form-control form-control-sm');
    input.type = 'text';
    input.maxLength = 500;
    input.placeholder = 'Tell Amy why (optional)';
    input.id = `reject-reason-${card.dataset.proposalId}`;
    label.htmlFor = input.id;
    const submit = el('button', 'btn btn-sm cal-btn-danger', 'Reject');
    submit.type = 'submit';
    const cancel = button('Cancel', 'btn btn-sm btn-link', () => form.remove());
    form.append(label, input, submit, cancel);
    form.addEventListener('submit', (e) => {
        e.preventDefault();
        rejectCard(card, input.value.trim());
    });
    input.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            e.preventDefault();
            form.remove();
            card.focus();
        }
    });
    card.querySelector('.cal-proposal__actions')?.append(form);
    input.focus();
}

async function rejectCard(card, reason) {
    if (card.dataset.busy === '1') return;
    const p = byId(card.dataset.proposalId);
    setBusy(card, true);
    let res;
    try {
        const body = { id: Number(card.dataset.proposalId) };
        if (reason) body.reason = reason;
        res = await calApiFetch('/api/reject-proposal.php', { method: 'POST', body });
    } catch {
        res = { ok: false, status: 0, data: null };
    }
    setBusy(card, false);
    if (res.ok) {
        removeCard(card);
        calToast(`Rejected “${p?.title || 'proposal'}”.`, { tone: 'info' });
        return;
    }
    calToast(apiMessage(res), { tone: 'danger' });
    if (res.status === 409 || res.status === 404) refresh();
}

// ------------------------------------------------------------------ Edit & Approve (shared drawer)
function field(labelText, input, id) {
    const wrap = el('div');
    const label = el('label', 'form-label', labelText);
    input.id = id;
    label.htmlFor = id;
    wrap.append(label, input);
    return wrap;
}

function input(type, value, attrs = {}) {
    const i = el(type === 'textarea' ? 'textarea' : 'input', 'form-control');
    if (type !== 'textarea') i.type = type;
    i.value = value ?? '';
    for (const [k, v] of Object.entries(attrs)) i.setAttribute(k, v);
    return i;
}

function openEditDrawer(card) {
    const p = byId(card.dataset.proposalId);
    const drawer = doc.getElementById('cal-drawer');
    const titleEl = doc.getElementById('cal-drawer-title');
    const body = doc.getElementById('cal-drawer-body');
    if (!p || !drawer || !titleEl || !body) return;

    drawer.dataset.drawerMode = 'event';
    titleEl.textContent = 'Edit & Approve';
    const expand = drawer.querySelector('[data-amy-expand-header]');
    if (expand) expand.hidden = true;

    const ev = eventOf(p);
    const s = utcToLocalParts(p.start_utc);
    const e = utcToLocalParts(p.end_utc);
    const form = el('form', 'cal-drawer-form');
    form.noValidate = true;
    form.dataset.proposalId = String(p.id);

    const fTitle = input('text', p.title || '', { required: '', maxlength: '300', autocomplete: 'off' });
    const fDate = input('date', s.date, { required: '' });
    const fStart = input('time', s.time, { required: '', step: '300' });
    const fEnd = input('time', e.time, { required: '', step: '300' });
    const fLoc = input('text', ev.location || '', { maxlength: '500' });
    const fNotes = input('textarea', ev.description || '', { rows: '4', maxlength: '10000' });

    const when = el('div', 'row g-2');
    for (const [lbl, inp, id] of [['Date', fDate, 'pe-date'], ['Start', fStart, 'pe-start'], ['End', fEnd, 'pe-end']]) {
        const col = el('div', 'col-4');
        col.append(field(lbl, inp, id));
        when.append(col);
    }
    const tzNote = el('div', 'form-text', `Times are in ${state.tz.replace(/_/g, ' ')}.`);

    const banner = el('div', 'cal-proposal__conflict-banner');
    banner.dataset.conflictBanner = '1';
    banner.hidden = true;
    banner.setAttribute('role', 'alert');
    const err = el('div', 'cal-ops-error');
    err.setAttribute('role', 'alert');
    err.hidden = true;

    const footer = el('div', 'cal-drawer__footer');
    const cancel = button('Cancel', 'btn btn-outline', () => window.bootstrap?.Offcanvas.getOrCreateInstance(drawer).hide());
    const save = el('button', 'btn btn-primary', 'Save & Approve');
    save.type = 'submit';
    save.dataset.action = 'save-approve';
    const right = el('div', 'd-flex gap-2 ms-auto');
    right.append(cancel, save);
    footer.append(right);

    form.append(banner, field('Title', fTitle, 'pe-title'), when, tzNote, field('Location', fLoc, 'pe-location'),
        field('Notes', fNotes, 'pe-notes'), err, footer);

    const submit = async (force) => {
        err.hidden = true;
        const title = fTitle.value.trim();
        if (!title) {
            err.textContent = 'Title is required.';
            err.hidden = false;
            fTitle.focus();
            return;
        }
        if (!fDate.value || !fStart.value || !fEnd.value) {
            err.textContent = 'Date, start and end are required.';
            err.hidden = false;
            return;
        }
        const startUtc = zonedToUtcIso(fDate.value, fStart.value, state.tz);
        // An end at or before the start is read as "past midnight".
        const endUtc = zonedToUtcIso(fDate.value, fEnd.value, state.tz, fEnd.value <= fStart.value ? 1 : 0);
        if (!startUtc || !endUtc) {
            err.textContent = 'Please enter a valid date and time.';
            err.hidden = false;
            return;
        }
        const edits = { title, start_utc: startUtc, end_utc: endUtc, location: fLoc.value.trim(), description: fNotes.value };
        save.disabled = true;
        const res = await approveRequest(p.id, { force, edits });
        save.disabled = false;
        if (res.ok) {
            window.bootstrap?.Offcanvas.getOrCreateInstance(drawer).hide();
            afterApproved(card, { ...p, title });
            return;
        }
        if (res.status === 409 && apiCode(res) === 'proposal.conflict_detected') {
            showConflictBanner(form, conflictsFrom(res), () => submit(true));
            return;
        }
        err.textContent = apiMessage(res);
        err.hidden = false;
    };
    form.addEventListener('submit', (ev2) => {
        ev2.preventDefault();
        submit(false);
    });

    body.replaceChildren(form);
    window.bootstrap?.Offcanvas.getOrCreateInstance(drawer).show();
    setTimeout(() => fTitle.focus(), 50);
}

// ------------------------------------------------------------------ focus + keyboard (§6.2, §13)
function cards() {
    return [...listEl.querySelectorAll('.cal-proposal')];
}

function focusedCard() {
    const active = doc.activeElement instanceof Element ? doc.activeElement.closest('.cal-proposal') : null;
    return active || listEl.querySelector('.cal-proposal.is-focused');
}

function focusCard(card) {
    if (!card) return;
    card.focus();
    card.scrollIntoView({ block: 'nearest' });
}

listEl.addEventListener('focusin', (e) => {
    const card = e.target instanceof Element ? e.target.closest('.cal-proposal') : null;
    if (!card) return;
    cards().forEach((c) => c.classList.toggle('is-focused', c === card));
    calSetAmyContext?.({ focused_proposal_id: Number(card.dataset.proposalId) });
});

function move(delta) {
    const all = cards();
    if (all.length === 0) return;
    const i = all.indexOf(focusedCard());
    const next = i < 0 ? (delta > 0 ? 0 : all.length - 1) : Math.min(all.length - 1, Math.max(0, i + delta));
    focusCard(all[next]);
}

function actOnFocused(fn) {
    const card = focusedCard();
    if (card && card.dataset.status === 'pending' && card.dataset.busy !== '1') fn(card);
}

if (typeof calRegisterShortcut === 'function') {
    calRegisterShortcut('j', () => move(1));
    calRegisterShortcut('k', () => move(-1));
    calRegisterShortcut('a', () => actOnFocused((c) => approveFromCard(c, false)));
    calRegisterShortcut('e', () => actOnFocused(openEditDrawer));
    calRegisterShortcut('r', () => actOnFocused(openReject));
}

// ------------------------------------------------------------------ live refresh (focus + 60s)
let refreshSeq = 0;

async function refresh() {
    if (doc.hidden) return;
    const mySeq = ++refreshSeq;
    const status = state.status;
    try {
        const res = await calApiFetch(`/api/list-proposals.php?status=${encodeURIComponent(status)}`);
        // A newer request (e.g. a filter switch) supersedes this one.
        if (mySeq !== refreshSeq || status !== state.status) return;
        const list = res.ok ? (res.data?.data?.proposals ?? res.data?.proposals) : null;
        if (!Array.isArray(list)) return;
        const sameIds = list.map((p) => p.id).join(',') === state.proposals.map((p) => p.id).join(',');
        const interacting = listEl.querySelector('[data-reject-form], .cal-proposal[data-busy="1"]')
            || doc.body.dataset.calOverlay === 'open';
        state.proposals = list;
        if (sameIds || (interacting && listEl.children.length > 0)) {
            // Update live bits in place so focus and half-typed reasons survive.
            for (const card of cards()) {
                const p = byId(card.dataset.proposalId);
                if (!p) continue;
                const c = card.querySelector('[data-conflict]');
                if (c) renderConflict(c, p);
                const t = card.querySelector('[data-ttl]');
                if (t) renderTtl(t, p);
            }
        } else {
            const keep = focusedCard()?.dataset.proposalId;
            renderAll();
            if (keep) listEl.querySelector(`.cal-proposal[data-proposal-id="${CSS.escape(keep)}"]`)?.classList.add('is-focused');
        }
        syncNavBadge();
    } catch {
        // keep what we have
    }
}

function tickTtl() {
    for (const card of cards()) {
        const p = byId(card.dataset.proposalId);
        const t = card.querySelector('[data-ttl]');
        if (p && t) renderTtl(t, p);
    }
}

// ------------------------------------------------------------------ status filter pills
doc.querySelectorAll('[data-status-filter]').forEach((pill) => {
    pill.addEventListener('click', (e) => {
        e.preventDefault();
        const status = pill.dataset.statusFilter;
        if (!status || status === state.status) return;
        state.status = status;
        doc.querySelectorAll('[data-status-filter]').forEach((p) => p.setAttribute('aria-pressed', p === pill ? 'true' : 'false'));
        listEl.dataset.status = status;
        const url = new URL(window.location.href);
        url.searchParams.set('status', status);
        window.history.replaceState(null, '', url);
        state.proposals = [];
        renderAll();
        refresh();
    });
});

// ------------------------------------------------------------------ boot
if (boot.error) {
    calToast?.(boot.error, { tone: 'danger' });
}
renderAll();
window.addEventListener('focus', refresh);
doc.addEventListener('visibilitychange', () => { if (!doc.hidden) refresh(); });
window.setInterval(refresh, 60000);
window.setInterval(tickTtl, 30000);
