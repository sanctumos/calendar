// Sanctum Calendar — Booking Types (VISUAL-SPEC §8). Vanilla ES module, no build step.
// Card grid + create/edit in the shared #cal-drawer (data-drawer-mode="booking-type").
// All dynamic text is set with textContent; preview links are built with encodeURIComponent.

const doc = document;
const { calApiFetch, calToast } = window;

let boot = {};
try {
    boot = JSON.parse(doc.getElementById('cal-bt-data')?.textContent || '{}');
} catch {
    boot = {};
}

const state = {
    types: Array.isArray(boot.booking_types) ? boot.booking_types : [],
    calendars: Array.isArray(boot.calendars) ? boot.calendars : [],
    schedules: Array.isArray(boot.schedules) ? boot.schedules : [],
};

const LOCATION_LABELS = { video: 'Video call', in_person: 'In person', phone: 'Phone', custom: 'Custom' };
const LOCATION_VALUE_LABELS = {
    video: 'Meeting URL template', in_person: 'Address', phone: 'Phone number', custom: 'Location details',
};
const LOCATION_TYPES = Array.isArray(boot.location_types) && boot.location_types.length ? boot.location_types : Object.keys(LOCATION_LABELS);
const DURATIONS = [15, 30, 45, 60];
const SLUG_RE = /^[a-z0-9][a-z0-9-]{1,63}$/;

const gridEl = doc.getElementById('cal-bt-grid');
const emptyEl = doc.getElementById('cal-bt-empty');
let uid = 0;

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

export function slugify(text) {
    return String(text || '')
        .normalize('NFKD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 64)
        .replace(/-+$/g, '');
}

function bookPath(slug) {
    return `/book.php?slug=${encodeURIComponent(slug)}`;
}

function durationText(mins) {
    const m = Number(mins) || 0;
    if (m < 60) return `${m} min`;
    return m % 60 ? `${Math.floor(m / 60)}h ${m % 60}m` : `${m / 60}h`;
}

async function copyText(text, fallbackInput) {
    try {
        await navigator.clipboard.writeText(text);
        return true;
    } catch {
        if (fallbackInput) {
            fallbackInput.hidden = false;
            fallbackInput.focus();
            fallbackInput.select();
            try {
                return doc.execCommand('copy');
            } catch {
                return false;
            }
        }
        return false;
    }
}

// ------------------------------------------------------------------ cards
function renderCard(bt) {
    const card = el('article', 'cal-card cal-bt');
    card.dataset.bookingTypeId = String(bt.id);
    card.dataset.active = bt.is_active ? '1' : '0';
    const body = el('div', 'cal-card__body cal-bt');

    const head = el('div', 'cal-bt__head');
    head.append(el('h2', 'cal-bt__title', bt.title));
    const sw = el('div', 'form-check form-switch m-0');
    const toggle = el('input', 'form-check-input');
    toggle.type = 'checkbox';
    toggle.setAttribute('role', 'switch');
    toggle.id = `bt-active-${bt.id}`;
    toggle.checked = !!bt.is_active;
    toggle.dataset.action = 'toggle-active';
    const tl = el('label', 'form-check-label small', 'Active');
    tl.htmlFor = toggle.id;
    sw.append(toggle, tl);
    toggle.addEventListener('change', async () => {
        const want = toggle.checked;
        toggle.disabled = true;
        const res = await post('/api/update-booking-type.php', { id: bt.id, is_active: want });
        toggle.disabled = false;
        if (!res.ok) {
            toggle.checked = !want;
            calToast(apiMessage(res), { tone: 'danger' });
            return;
        }
        bt.is_active = want;
        card.dataset.active = want ? '1' : '0';
        calToast(want ? `“${bt.title}” is live.` : `“${bt.title}” is paused.`, { tone: 'info', timeout: 3000 });
    });
    head.append(sw);

    const meta = el('div', 'cal-bt__meta');
    meta.append(el('span', 'cal-pill cal-pill--accent', `⏱ ${durationText(bt.duration_minutes)}`));
    meta.append(el('span', 'cal-pill', LOCATION_LABELS[bt.location_type] || bt.location_type));
    if (bt.requires_approval) {
        const badge = el('span', 'cal-pill cal-pill--danger', 'Requires approval');
        badge.title = 'Bookings wait in Proposals until you approve them.';
        meta.append(badge);
    }

    const slug = el('div', 'cal-bt__slug', bookPath(bt.slug));

    const url = new URL(bookPath(bt.slug), window.location.origin).href;
    const fallback = el('input', 'form-control form-control-sm cal-bt__fallback');
    fallback.readOnly = true;
    fallback.value = url;
    fallback.hidden = true;
    fallback.setAttribute('aria-label', 'Booking link');

    const actions = el('div', 'cal-bt__actions');
    const copy = button('Copy link', 'btn btn-outline btn-sm', async () => {
        const ok = await copyText(url, fallback);
        copy.textContent = ok ? 'Copied ✓' : 'Press Ctrl+C';
        setTimeout(() => { copy.textContent = 'Copy link'; }, 2000);
    });
    copy.dataset.action = 'copy-link';
    const preview = el('a', 'btn btn-link btn-sm', '↗ Preview');
    preview.href = bookPath(bt.slug);
    preview.target = '_blank';
    preview.rel = 'noopener';
    const edit = button('Edit', 'btn btn-link btn-sm ms-auto', () => openDrawer(bt));
    edit.dataset.action = 'edit';
    actions.append(copy, preview, edit, fallback);

    body.append(head, meta, slug, actions);
    card.append(body);
    return card;
}

function renderAll() {
    gridEl.replaceChildren(...state.types.map(renderCard));
    emptyEl.hidden = state.types.length > 0;
}

// ------------------------------------------------------------------ drawer form
function labelled(text, control, help = null) {
    const wrap = el('div');
    const id = control.id || `bt-f-${++uid}`;
    control.id = id;
    const label = el('label', 'form-label', text);
    label.htmlFor = id;
    wrap.append(label, control);
    if (help) wrap.append(el('div', 'form-text', help));
    return wrap;
}

function textInput(name, value, attrs = {}) {
    const i = el('input', 'form-control');
    i.type = attrs.type || 'text';
    i.name = name;
    i.value = value ?? '';
    for (const [k, v] of Object.entries(attrs)) if (k !== 'type') i.setAttribute(k, v);
    return i;
}

function select(name, options, value) {
    const s = el('select', 'form-select');
    s.name = name;
    for (const [v, text] of options) {
        const o = el('option', '', text);
        o.value = String(v);
        o.selected = String(v) === String(value ?? '');
        s.append(o);
    }
    return s;
}

function switchControl(name, label, checked, help) {
    const wrap = el('div', 'form-check form-switch');
    const i = el('input', 'form-check-input');
    i.type = 'checkbox';
    i.setAttribute('role', 'switch');
    i.name = name;
    i.id = `bt-${name}-${++uid}`;
    i.checked = !!checked;
    const l = el('label', 'form-check-label', label);
    l.htmlFor = i.id;
    wrap.append(i, l);
    if (help) wrap.append(el('div', 'form-text', help));
    return wrap;
}

function openDrawer(bt = null) {
    const drawer = doc.getElementById('cal-drawer');
    const titleEl = doc.getElementById('cal-drawer-title');
    const body = doc.getElementById('cal-drawer-body');
    if (!drawer || !titleEl || !body) return;
    const isNew = !bt;
    const defaultCal = state.calendars.find((c) => c.is_default) || state.calendars[0];
    const cur = bt || {
        title: '', slug: '', duration_minutes: 30, calendar_id: defaultCal?.id ?? '', availability_schedule_id: null,
        location_type: 'video', location_value: '', buffer_before_minutes: 0, buffer_after_minutes: 0,
        min_notice_minutes: 60, max_advance_days: 30, requires_approval: false, is_active: true,
    };

    drawer.dataset.drawerMode = 'booking-type';
    titleEl.textContent = isNew ? 'New booking type' : 'Edit booking type';
    const expand = drawer.querySelector('[data-amy-expand-header]');
    if (expand) expand.hidden = true;

    const form = el('form', 'cal-drawer-form');
    form.noValidate = true;

    // Title + auto-derived, editable slug (uniqueness checked inline, then by the server).
    const fTitle = textInput('title', cur.title, { required: '', maxlength: '120', autocomplete: 'off' });
    const fSlug = textInput('slug', cur.slug, { required: '', maxlength: '64', autocomplete: 'off', spellcheck: 'false', pattern: '[a-z0-9][a-z0-9-]{1,63}' });
    const slugErr = el('div', 'cal-ops-error');
    slugErr.setAttribute('aria-live', 'polite');
    const slugHelp = el('div', 'form-text', '');
    let slugEdited = !isNew;
    const checkSlug = () => {
        const s = fSlug.value.trim();
        slugHelp.textContent = s ? `Link: ${bookPath(s)}` : '';
        let msg = '';
        if (s && !SLUG_RE.test(s)) msg = 'Use 2–64 lowercase letters, digits and dashes.';
        else if (s && state.types.some((t) => t.slug === s && t.id !== bt?.id)) msg = 'That slug is already in use.';
        slugErr.textContent = msg;
        fSlug.classList.toggle('is-invalid', msg !== '');
        return msg === '';
    };
    fTitle.addEventListener('input', () => {
        if (!slugEdited) {
            fSlug.value = slugify(fTitle.value);
            checkSlug();
        }
    });
    fSlug.addEventListener('input', () => {
        slugEdited = true;
        checkSlug();
    });
    const slugWrap = labelled('Slug', fSlug);
    slugWrap.append(slugHelp, slugErr);
    checkSlug();

    // Duration chips 15 · 30 · 45 · 60 · Custom
    const durWrap = el('div');
    const durLabel = el('div', 'form-label', 'Duration');
    durLabel.id = `bt-dur-${++uid}`;
    const chips = el('div', 'cal-chips');
    chips.setAttribute('role', 'group');
    chips.setAttribute('aria-labelledby', durLabel.id);
    const fCustom = textInput('duration_custom', cur.duration_minutes, { type: 'number', min: '5', max: '480', step: '5', 'aria-label': 'Custom duration in minutes' });
    fCustom.classList.add('mt-2');
    fCustom.style.maxWidth = '10rem';
    let duration = Number(cur.duration_minutes) || 30;
    let custom = !DURATIONS.includes(duration);
    const syncChips = () => {
        chips.querySelectorAll('button').forEach((b) => {
            const on = b.dataset.minutes === 'custom' ? custom : (!custom && Number(b.dataset.minutes) === duration);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        fCustom.hidden = !custom;
    };
    for (const m of [...DURATIONS, 'custom']) {
        const chip = button(m === 'custom' ? 'Custom' : String(m), 'cal-chip', () => {
            custom = m === 'custom';
            if (!custom) duration = m;
            else fCustom.focus();
            syncChips();
        });
        chip.dataset.minutes = String(m);
        chips.append(chip);
    }
    durWrap.append(durLabel, chips, fCustom);
    syncChips();

    const fCal = select('calendar_id', state.calendars.map((c) => [c.id, c.name]), cur.calendar_id);
    const fSched = select('availability_schedule_id', [['', 'Default schedule'], ...state.schedules.map((s) => [s.id, s.name])], cur.availability_schedule_id ?? '');
    const fLocType = select('location_type', LOCATION_TYPES.map((t) => [t, LOCATION_LABELS[t] || t]), cur.location_type);
    const fLocVal = textInput('location_value', cur.location_value, { maxlength: '500' });
    const locValWrap = labelled(LOCATION_VALUE_LABELS[cur.location_type] || 'Location', fLocVal);
    fLocType.addEventListener('change', () => {
        locValWrap.querySelector('label').textContent = LOCATION_VALUE_LABELS[fLocType.value] || 'Location';
    });

    const num = (name, value, min, max) => textInput(name, value, { type: 'number', min: String(min), max: String(max), step: '1', inputmode: 'numeric' });
    const row = (...cols) => {
        const r = el('div', 'row g-2');
        for (const c of cols) {
            const col = el('div', 'col-6');
            col.append(c);
            r.append(col);
        }
        return r;
    };

    const err = el('div', 'cal-ops-error');
    err.setAttribute('role', 'alert');

    const footer = el('div', 'cal-drawer__footer');
    const left = el('div');
    if (!isNew) {
        const del = button('Delete', 'btn btn-link text-decoration-none cal-conflict-bad px-0', async () => {
            if (!window.confirm(`Delete “${cur.title}”? Its public link stops working immediately.`)) return;
            const res = await post('/api/delete-booking-type.php', { id: cur.id });
            if (!res.ok) {
                err.textContent = apiMessage(res);
                return;
            }
            state.types = state.types.filter((t) => t.id !== cur.id);
            renderAll();
            window.bootstrap?.Offcanvas.getOrCreateInstance(drawer).hide();
            calToast(`Deleted “${cur.title}”.`, { tone: 'info' });
        });
        del.dataset.action = 'delete';
        left.append(del);
    }
    const right = el('div', 'd-flex gap-2 ms-auto');
    const save = el('button', 'btn btn-primary', 'Save');
    save.type = 'submit';
    right.append(button('Cancel', 'btn btn-outline', () => window.bootstrap?.Offcanvas.getOrCreateInstance(drawer).hide()), save);
    footer.append(left, right);

    form.append(
        labelled('Title', fTitle),
        slugWrap,
        durWrap,
        labelled('Calendar', fCal, 'Bookings are added to this calendar.'),
        labelled('Availability schedule', fSched),
        row(labelled('Location type', fLocType), locValWrap),
        row(labelled('Buffer before (min)', num('buffer_before_minutes', cur.buffer_before_minutes, 0, 240)),
            labelled('Buffer after (min)', num('buffer_after_minutes', cur.buffer_after_minutes, 0, 240))),
        row(labelled('Minimum notice (min)', num('min_notice_minutes', cur.min_notice_minutes, 0, 525600)),
            labelled('Max days ahead', num('max_advance_days', cur.max_advance_days, 1, 365))),
        switchControl('requires_approval', 'Requires approval', cur.requires_approval, 'Bookings land in Proposals for you to approve.'),
        switchControl('is_active', 'Active', cur.is_active),
        err,
        footer,
    );

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        err.textContent = '';
        const title = fTitle.value.trim();
        if (!title) {
            err.textContent = 'Title is required.';
            fTitle.focus();
            return;
        }
        if (!fSlug.value.trim()) fSlug.value = slugify(title);
        if (!checkSlug()) {
            fSlug.focus();
            return;
        }
        const minutes = custom ? Number(fCustom.value) : duration;
        if (!Number.isInteger(minutes) || minutes < 5 || minutes > 480) {
            err.textContent = 'Duration must be a whole number of minutes between 5 and 480.';
            return;
        }
        const fd = new FormData(form);
        const data = {
            title,
            slug: fSlug.value.trim(),
            duration_minutes: minutes,
            calendar_id: Number(fd.get('calendar_id')),
            availability_schedule_id: fd.get('availability_schedule_id') || null,
            location_type: fd.get('location_type'),
            location_value: String(fd.get('location_value') || '').trim(),
            buffer_before_minutes: fd.get('buffer_before_minutes'),
            buffer_after_minutes: fd.get('buffer_after_minutes'),
            min_notice_minutes: fd.get('min_notice_minutes'),
            max_advance_days: fd.get('max_advance_days'),
            requires_approval: form.querySelector('[name="requires_approval"]').checked,
            is_active: form.querySelector('[name="is_active"]').checked,
        };
        if (!isNew) data.id = cur.id;
        save.disabled = true;
        const res = await post(isNew ? '/api/create-booking-type.php' : '/api/update-booking-type.php', data);
        save.disabled = false;
        if (!res.ok) {
            if (apiCode(res) === 'booking.slug_taken') {
                slugErr.textContent = apiMessage(res);
                fSlug.classList.add('is-invalid');
                fSlug.focus();
                return;
            }
            err.textContent = apiMessage(res);
            return;
        }
        const savedBt = payload(res, 'booking_type');
        if (savedBt) {
            state.types = state.types.filter((t) => t.id !== savedBt.id).concat([savedBt])
                .sort((a, b) => a.title.localeCompare(b.title, undefined, { sensitivity: 'base' }) || a.id - b.id);
        }
        renderAll();
        window.bootstrap?.Offcanvas.getOrCreateInstance(drawer).hide();
        calToast(isNew ? `Created “${title}”.` : `Saved “${title}”.`, { tone: 'success' });
    });

    body.replaceChildren(form);
    window.bootstrap?.Offcanvas.getOrCreateInstance(drawer).show();
    setTimeout(() => fTitle.focus(), 50);
}

// ------------------------------------------------------------------ boot
if (boot.error) calToast(boot.error, { tone: 'danger' });
doc.querySelector('[data-action="new-booking-type"]')?.addEventListener('click', () => openDrawer(null));
renderAll();
