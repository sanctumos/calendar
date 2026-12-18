// Sanctum Calendar — Settings → Feeds & Sync (VISUAL-SPEC §11). Vanilla ES module, no build step.
// Section 1: calendars + private /feed.php?token=… URLs, swatch picker (ev-1…6 only), rotate token, export,
// .ics import. Section 2: external read-only .ics busy overlays with Sync now.
// All dynamic text is set with textContent.

const doc = document;
const { calApiFetch, calToast } = window;

let boot = {};
try {
    boot = JSON.parse(doc.getElementById('cal-feeds-data')?.textContent || '{}');
} catch {
    boot = {};
}

const state = {
    calendars: Array.isArray(boot.calendars) ? boot.calendars : [],
    feeds: Array.isArray(boot.feeds) ? boot.feeds : [],
};

const calList = doc.getElementById('cal-calendars-list');
const calEmpty = doc.getElementById('cal-calendars-empty');
const feedList = doc.getElementById('cal-ext-feeds-list');
const feedEmpty = doc.getElementById('cal-ext-feeds-empty');
let uid = 0;

const STATUS = {
    ok: ['Synced', 'cal-pill--ok'],
    not_modified: ['Up to date', 'cal-pill--ok'],
    error: ['Sync error', 'cal-pill--danger'],
    never: ['Never synced', 'cal-pill--muted'],
};

// ------------------------------------------------------------------ helpers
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

function apiMessage(res, fallback = 'Something went wrong. Please try again.') {
    return res?.data?.error_object?.message || res?.data?.error || fallback;
}

function apiCode(res) {
    return res?.data?.error_object?.code || '';
}

async function post(url, body) {
    try {
        return await calApiFetch(url, { method: 'POST', body });
    } catch {
        return { ok: false, status: 0, data: null };
    }
}

function payload(res, key) {
    return res?.data?.data?.[key] ?? res?.data?.[key] ?? null;
}

function swatchSlot(color) {
    const m = /^ev-([1-6])$/.exec(String(color || ''));
    return m ? Number(m[1]) : 1; // any non ev-N value renders as ev-1 (§4.1)
}

function fmtWhen(iso) {
    const t = Date.parse(String(iso || ''));
    if (Number.isNaN(t)) return '';
    return new Date(t).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
}

function feedUrl(token) {
    return token ? new URL(`/feed.php?token=${encodeURIComponent(token)}`, window.location.origin).href : '';
}

async function copyText(text, input) {
    try {
        await navigator.clipboard.writeText(text);
        return true;
    } catch {
        input?.focus();
        input?.select();
        try {
            return doc.execCommand('copy');
        } catch {
            return false;
        }
    }
}

function switchControl(label, checked, onChange) {
    const wrap = el('div', 'form-check form-switch m-0');
    const i = el('input', 'form-check-input');
    i.type = 'checkbox';
    i.setAttribute('role', 'switch');
    i.id = `fs-${++uid}`;
    i.checked = !!checked;
    const l = el('label', 'form-check-label', label);
    l.htmlFor = i.id;
    wrap.append(i, l);
    i.addEventListener('change', () => onChange(i));
    return wrap;
}

// ------------------------------------------------------------------ section 1: calendars
async function updateCalendar(cal, patch, okMsg) {
    const res = await post('/api/update-calendar.php', { id: cal.id, ...patch });
    const updated = payload(res, 'calendar');
    if (!res.ok || !updated) {
        calToast(apiMessage(res), { tone: 'danger' });
        return null;
    }
    Object.assign(cal, updated);
    if (okMsg) calToast(okMsg, { tone: 'success', timeout: 3000 });
    return cal;
}

function renderCalendar(cal) {
    const li = el('li', 'cal-feed-row');
    li.dataset.calendarId = String(cal.id);

    const head = el('div', 'cal-feed-row__head');
    head.append(el('h3', 'cal-feed-row__name', cal.name));
    if (cal.is_default) {
        head.append(el('span', 'cal-pill cal-pill--accent', 'Default'));
    } else {
        head.append(button('Make default', 'btn btn-link btn-sm p-0', async () => {
            if (await updateCalendar(cal, { is_default: true }, `“${cal.name}” is now your default calendar.`)) {
                state.calendars.forEach((c) => { c.is_default = c.id === cal.id; });
                renderCalendars();
            }
        }));
    }
    const tools = el('span', 'ms-auto d-inline-flex gap-2');
    tools.append(button('Rename', 'btn btn-link btn-sm p-0', async () => {
        const name = window.prompt('Calendar name', cal.name);
        if (name === null || name.trim() === '' || name.trim() === cal.name) return;
        if (await updateCalendar(cal, { name: name.trim() }, 'Calendar renamed.')) renderCalendars();
    }));
    tools.append(button('Archive', 'btn btn-link btn-sm p-0 cal-conflict-bad', async () => {
        if (!window.confirm(`Archive “${cal.name}”? Its events and feed stop showing.`)) return;
        const res = await post('/api/delete-calendar.php', { id: cal.id });
        if (!res.ok) {
            calToast(apiMessage(res), { tone: 'danger' });
            return;
        }
        state.calendars = state.calendars.filter((c) => c.id !== cal.id);
        if (cal.is_default && state.calendars.length) {
            // The server promotes the oldest remaining calendar; reload to reflect it exactly.
            window.location.reload();
            return;
        }
        renderCalendars();
        calToast(`Archived “${cal.name}”.`, { tone: 'info' });
    }));
    head.append(tools);

    // Controls: swatch picker (exactly the 6 skin swatches), free/busy, export mode
    const controls = el('div', 'cal-feed-row__controls');
    const sw = el('span', 'cal-swatches');
    sw.setAttribute('role', 'radiogroup');
    sw.setAttribute('aria-label', `Colour for ${cal.name}`);
    const slot = swatchSlot(cal.color);
    const radioName = `cal-color-${cal.id}`;
    for (let i = 1; i <= 6; i++) {
        const label = el('label', `cal-swatch cal-swatch--${i}`);
        label.title = `Colour ${i}`;
        const r = el('input');
        r.type = 'radio';
        r.name = radioName;
        r.value = `ev-${i}`;
        r.checked = i === slot;
        r.setAttribute('aria-label', `Colour ${i}`);
        r.addEventListener('change', async () => {
            const prev = cal.color;
            if (!(await updateCalendar(cal, { color: r.value }))) {
                const back = sw.querySelector(`input[value="ev-${swatchSlot(prev)}"]`);
                if (back) back.checked = true;
            }
        });
        label.append(r);
        sw.append(label);
    }
    controls.append(sw);
    controls.append(switchControl('Counts as busy', cal.include_in_freebusy, async (i) => {
        if (!(await updateCalendar(cal, { include_in_freebusy: i.checked }))) i.checked = !i.checked;
    }));
    const modeId = `cal-mode-${cal.id}`;
    const modeWrap = el('div', 'd-flex align-items-center gap-2');
    const modeLabel = el('label', 'form-label m-0 small', 'Feed shows');
    modeLabel.htmlFor = modeId;
    const mode = el('select', 'form-select form-select-sm w-auto');
    mode.id = modeId;
    for (const [v, t] of [['full', 'Full details'], ['busy_only', 'Busy only']]) {
        const o = el('option', '', t);
        o.value = v;
        o.selected = cal.export_mode === v;
        mode.append(o);
    }
    mode.addEventListener('change', async () => {
        const prev = cal.export_mode;
        if (!(await updateCalendar(cal, { export_mode: mode.value }, mode.value === 'busy_only' ? 'Feed now shows busy times only.' : 'Feed now shows full details.'))) {
            mode.value = prev;
        }
    });
    modeWrap.append(modeLabel, mode);
    controls.append(modeWrap);

    // Private feed URL + Copy / Rotate / Export
    const copyRow = el('div', 'cal-copy-row flex-wrap');
    const urlInput = el('input', 'form-control form-control-sm flex-grow-1');
    urlInput.readOnly = true;
    urlInput.value = feedUrl(cal.feed_token);
    urlInput.placeholder = 'No feed token yet. Rotate to create one.';
    urlInput.setAttribute('aria-label', `Private feed URL for ${cal.name}`);
    urlInput.style.flexBasis = '16rem';
    const copy = button('Copy', 'btn btn-outline btn-sm', async () => {
        if (!urlInput.value) return;
        copy.textContent = (await copyText(urlInput.value, urlInput)) ? 'Copied ✓' : 'Press Ctrl+C';
        setTimeout(() => { copy.textContent = 'Copy'; }, 2000);
    });
    copy.dataset.action = 'copy-feed';
    const rotate = button('Rotate token', 'btn btn-outline btn-sm', async () => {
        if (!window.confirm('Rotate this feed token? The current URL stops working immediately, so every subscriber needs the new link.')) return;
        rotate.disabled = true;
        const ok = await updateCalendar(cal, { rotate_feed_token: true }, 'New feed URL issued. The old link no longer works.');
        rotate.disabled = false;
        if (ok) urlInput.value = feedUrl(cal.feed_token);
    });
    rotate.dataset.action = 'rotate-token';
    const exportLink = el('a', 'btn btn-link btn-sm', 'Export .ics');
    exportLink.href = `/api/export-ics.php?calendar_id=${encodeURIComponent(cal.id)}`;
    exportLink.setAttribute('download', '');
    copyRow.append(urlInput, copy, rotate, exportLink);

    li.append(head, controls, copyRow);
    return li;
}

function renderCalendars() {
    calList.replaceChildren(...state.calendars.map(renderCalendar));
    calEmpty.hidden = state.calendars.length > 0;
    const sel = doc.getElementById('imp-calendar');
    if (sel) {
        const keep = sel.value;
        sel.replaceChildren(...state.calendars.map((c) => {
            const o = el('option', '', c.name);
            o.value = String(c.id);
            o.selected = keep ? String(c.id) === keep : !!c.is_default;
            return o;
        }));
        sel.disabled = state.calendars.length === 0;
    }
}

function toggleForm(btn, form, focusSel) {
    btn?.addEventListener('click', () => {
        form.hidden = !form.hidden;
        btn.setAttribute('aria-expanded', form.hidden ? 'false' : 'true');
        if (!form.hidden) form.querySelector(focusSel)?.focus();
    });
}

function initNewCalendar() {
    const form = doc.getElementById('cal-new-calendar');
    if (!form) return;
    toggleForm(doc.querySelector('[data-action="new-calendar"]'), form, '#nc-name');
    const err = form.querySelector('[data-error]');
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        err.textContent = '';
        const name = form.querySelector('#nc-name').value.trim();
        if (!name) {
            err.textContent = 'Name is required.';
            return;
        }
        const color = form.querySelector('input[name="color"]:checked')?.value || 'ev-1';
        const res = await post('/api/create-calendar.php', { name, color });
        const cal = payload(res, 'calendar');
        if (!res.ok || !cal) {
            err.textContent = apiMessage(res);
            return;
        }
        if (cal.is_default) state.calendars.forEach((c) => { c.is_default = false; });
        state.calendars.push(cal);
        renderCalendars();
        form.reset();
        form.hidden = true;
        calToast(`Created “${cal.name}”.`, { tone: 'success' });
    });
}

function initImport() {
    const form = doc.getElementById('cal-import-ics');
    if (!form) return;
    const out = form.querySelector('[data-result]');
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        out.replaceChildren();
        const file = form.querySelector('#imp-file').files?.[0];
        const calId = form.querySelector('#imp-calendar').value;
        if (!calId) {
            out.append(el('span', 'cal-ops-error', 'Create a calendar first.'));
            return;
        }
        if (!file) {
            out.append(el('span', 'cal-ops-error', 'Choose an .ics file to import.'));
            return;
        }
        const fd = new FormData();
        fd.append('calendar_id', calId);
        fd.append('file', file);
        const submit = form.querySelector('button[type="submit"]');
        submit.disabled = true;
        let res;
        try {
            res = await calApiFetch('/api/import-ics.php', { method: 'POST', body: fd });
        } catch {
            res = { ok: false, status: 0, data: null };
        }
        submit.disabled = false;
        if (!res.ok) {
            out.append(el('span', 'cal-ops-error', apiMessage(res)));
            return;
        }
        const d = res.data?.data ?? res.data ?? {};
        const errors = Array.isArray(d.errors) ? d.errors.length : Number(d.errors || 0);
        const summary = `Imported ${d.created ?? 0} new, ${d.updated ?? 0} updated, ${d.skipped ?? 0} unchanged`
            + (errors ? `, ${errors} could not be read.` : '.');
        out.append(el('span', errors ? 'cal-ops-error' : 'cal-conflict-ok', summary));
        form.querySelector('#imp-file').value = '';
    });
}

// ------------------------------------------------------------------ section 2: external busy feeds
function hostOf(masked) {
    try {
        return new URL(String(masked).replace('…', '')).host;
    } catch {
        return '';
    }
}

async function updateFeed(feed, patch) {
    const res = await post('/api/update-external-feed.php', { id: feed.id, ...patch });
    const updated = payload(res, 'feed');
    if (!res.ok || !updated) {
        calToast(apiMessage(res), { tone: 'danger' });
        return null;
    }
    Object.assign(feed, updated);
    return feed;
}

function renderFeed(feed) {
    const li = el('li', 'cal-feed-row');
    li.dataset.feedId = String(feed.id);

    const head = el('div', 'cal-feed-row__head');
    head.append(el('h3', 'cal-feed-row__name', feed.name));
    const [label, cls] = STATUS[feed.last_status] || STATUS.never;
    const pill = el('span', `cal-pill ${cls}`, label);
    pill.dataset.syncStatus = feed.last_status || 'never';
    if (feed.last_error) pill.title = feed.last_error;
    head.append(pill);
    if (!feed.is_enabled) head.append(el('span', 'cal-pill cal-pill--muted', 'Paused'));

    const meta = el('div', 'cal-ops-note');
    const host = hostOf(feed.url_masked);
    meta.append(el('code', '', feed.url_masked || ''));
    meta.append(doc.createTextNode(`${host ? ` · ${host}` : ''} · ${feed.last_synced_at ? `Last synced ${fmtWhen(feed.last_synced_at)}` : 'Not synced yet'} · every ${feed.poll_interval_minutes} min`));
    if (feed.last_status === 'error' && feed.last_error) {
        meta.append(el('div', 'cal-ops-error', feed.last_error));
    }

    const controls = el('div', 'cal-feed-row__controls');
    controls.append(switchControl('Enabled', feed.is_enabled, async (i) => {
        if (await updateFeed(feed, { is_enabled: i.checked })) renderFeeds();
        else i.checked = !i.checked;
    }));
    controls.append(switchControl('Counts as busy', feed.include_in_freebusy, async (i) => {
        if (!(await updateFeed(feed, { include_in_freebusy: i.checked }))) i.checked = !i.checked;
    }));
    const sync = button('Sync now', 'btn btn-outline btn-sm', async () => {
        sync.disabled = true;
        sync.textContent = 'Syncing…';
        const res = await post('/api/sync-external-feed.php', { id: feed.id });
        sync.disabled = false;
        sync.textContent = 'Sync now';
        const updated = payload(res, 'feed');
        const result = payload(res, 'sync');
        if (!res.ok) {
            calToast(apiMessage(res), { tone: 'danger' });
            return;
        }
        if (updated) Object.assign(feed, updated);
        renderFeeds();
        if (result?.status === 'error') {
            calToast(`Sync failed: ${result.error || 'unknown error'}`, { tone: 'danger' });
        } else {
            calToast(result?.status === 'not_modified' ? 'Already up to date.' : `Synced ${result?.blocks ?? 0} busy blocks.`, { tone: 'success', timeout: 3000 });
        }
    });
    sync.dataset.action = 'sync-feed';
    const del = button('Delete', 'btn btn-link btn-sm cal-conflict-bad ms-auto', async () => {
        if (!window.confirm(`Delete “${feed.name}”? Its busy overlays are removed too.`)) return;
        const res = await post('/api/delete-external-feed.php', { id: feed.id });
        if (!res.ok) {
            calToast(apiMessage(res), { tone: 'danger' });
            return;
        }
        state.feeds = state.feeds.filter((f) => f.id !== feed.id);
        renderFeeds();
        calToast(`Deleted “${feed.name}”.`, { tone: 'info' });
    });
    del.dataset.action = 'delete-feed';
    controls.append(sync, del);

    li.append(head, meta, controls);
    return li;
}

function renderFeeds() {
    feedList.replaceChildren(...state.feeds.map(renderFeed));
    feedEmpty.hidden = state.feeds.length > 0;
}

function initNewFeed() {
    const form = doc.getElementById('cal-new-feed');
    if (!form) return;
    toggleForm(doc.querySelector('[data-action="new-feed"]'), form, '#nf-name');
    const err = form.querySelector('[data-error]');
    const urlInput = form.querySelector('#nf-url');
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        err.textContent = '';
        urlInput.classList.remove('is-invalid');
        const name = form.querySelector('#nf-name').value.trim();
        const url = urlInput.value.trim();
        if (!name || !url) {
            err.textContent = 'Name and address are both required.';
            return;
        }
        const submit = form.querySelector('button[type="submit"]');
        submit.disabled = true;
        const res = await post('/api/create-external-feed.php', {
            name,
            url,
            include_in_freebusy: form.querySelector('#nf-freebusy').checked,
            poll_interval_minutes: Number(form.querySelector('#nf-interval').value),
        });
        submit.disabled = false;
        const feed = payload(res, 'feed');
        if (!res.ok || !feed) {
            if (res.status === 422 || apiCode(res) === 'feed.url_blocked') {
                // SSRF guard: private/loopback hosts, non-http(s) schemes, credentials in URL, etc.
                err.textContent = `That address can't be used: ${apiMessage(res)}`;
                urlInput.classList.add('is-invalid');
                urlInput.focus();
            } else {
                err.textContent = apiMessage(res);
            }
            return;
        }
        state.feeds.push(feed);
        state.feeds.sort((a, b) => String(a.name).localeCompare(String(b.name), undefined, { sensitivity: 'base' }) || a.id - b.id);
        renderFeeds();
        form.reset();
        form.hidden = true;
        calToast(`Added “${feed.name}”. Use Sync now to pull it immediately.`, { tone: 'success' });
    });
}

// ------------------------------------------------------------------ boot
if (boot.error) calToast(boot.error, { tone: 'danger' });
renderCalendars();
renderFeeds();
initNewCalendar();
initImport();
initNewFeed();
