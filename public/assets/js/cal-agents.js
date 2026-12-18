// Sanctum Calendar — Agents & Policies (VISUAL-SPEC §7). Vanilla ES module, no build step.
// The 5-segment control writes exactly the backend permission_level enum values. Saving is explicit
// ([Save policy]); there is no autosave. All dynamic text is set with textContent.

const doc = document;
const { calApiFetch, calToast } = window;

let boot = {};
try {
    boot = JSON.parse(doc.getElementById('cal-agents-data')?.textContent || '{}');
} catch {
    boot = {};
}

const LEVELS = Array.isArray(boot.levels) ? boot.levels : [];
const SOURCE_TYPES = Array.isArray(boot.source_types) ? boot.source_types : ['crm', 'tasks', 'email', 'agent'];
const SOURCE_LABELS = { crm: 'CRM', tasks: 'Tasks', email: 'Email', agent: 'Agent' };
const AUTO_BOOK_RANK = 4; // book_within_rules and above create confirmed events without asking
const DEFAULTS = {
    permission_level: 'propose_hold', calendar_id: null, max_duration_minutes: 60, min_notice_minutes: 60,
    max_advance_days: 30, allowed_schedule_id: null, hold_ttl_minutes: 1440, allow_double_book: false,
    auto_confirm_max_attendees: 5, allowed_source_types: [], is_active: true,
};

const state = {
    agents: Array.isArray(boot.agents) ? boot.agents : [],
    policies: Array.isArray(boot.policies) ? boot.policies : [],
    calendars: Array.isArray(boot.calendars) ? boot.calendars : [],
    schedules: Array.isArray(boot.schedules) ? boot.schedules : [],
    isAdmin: !!boot.is_admin,
};

const listEl = doc.getElementById('cal-agents-list');
const emptyEl = doc.getElementById('cal-agents-empty');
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

async function api(url, body) {
    try {
        return await calApiFetch(url, body === undefined ? {} : { method: 'POST', body });
    } catch {
        return { ok: false, status: 0, data: null };
    }
}

function payload(res, key) {
    return res?.data?.data?.[key] ?? res?.data?.[key] ?? null;
}

function rank(level) {
    return LEVELS.findIndex((l) => l.value === level) + 1;
}

function levelDef(level) {
    return LEVELS.find((l) => l.value === level) || LEVELS[2] || { value: level, label: level, sentence: '' };
}

function fmtDate(iso) {
    const t = Date.parse(String(iso || ''));
    return Number.isNaN(t) ? '' : new Date(t).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
}

export async function copyText(text, inputForFallback = null) {
    try {
        await navigator.clipboard.writeText(text);
        return true;
    } catch {
        if (inputForFallback) {
            inputForFallback.focus();
            inputForFallback.select();
            try {
                return doc.execCommand('copy');
            } catch {
                return false;
            }
        }
        return false;
    }
}

/** Promise<boolean> confirm using the page's Bootstrap modal (§7 upgrade prompt). */
function confirmModal(message, okLabel = 'Allow') {
    const modalEl = doc.getElementById('cal-ops-confirm');
    if (!modalEl || !window.bootstrap?.Modal) {
        return Promise.resolve(window.confirm(message));
    }
    modalEl.querySelector('[data-confirm-text]').textContent = message;
    const ok = modalEl.querySelector('[data-confirm-ok]');
    ok.textContent = okLabel;
    const modal = window.bootstrap.Modal.getOrCreateInstance(modalEl);
    return new Promise((resolve) => {
        let result = false;
        const onOk = () => {
            result = true;
            modal.hide();
        };
        ok.addEventListener('click', onOk, { once: true });
        modalEl.addEventListener('hidden.bs.modal', () => {
            ok.removeEventListener('click', onOk);
            resolve(result);
        }, { once: true });
        modal.show();
    });
}

function numberField(labelText, name, value, { min, max, step = 1, suffix = '' } = {}) {
    const id = `pf-${name}-${++uid}`;
    const wrap = el('div');
    const label = el('label', 'form-label', labelText);
    label.htmlFor = id;
    const group = el('div', 'input-group input-group-sm');
    const input = el('input', 'form-control');
    input.type = 'number';
    input.id = id;
    input.name = name;
    input.value = String(value);
    input.inputMode = 'numeric';
    if (min !== undefined) input.min = String(min);
    if (max !== undefined) input.max = String(max);
    input.step = String(step);
    group.append(input);
    if (suffix) group.append(el('span', 'input-group-text', suffix));
    wrap.append(label, group);
    return wrap;
}

function selectField(labelText, name, options, value, disabled = false) {
    const id = `pf-${name}-${++uid}`;
    const wrap = el('div');
    const label = el('label', 'form-label', labelText);
    label.htmlFor = id;
    const select = el('select', 'form-select form-select-sm');
    select.id = id;
    select.name = name;
    select.disabled = disabled;
    for (const [v, text] of options) {
        const o = el('option', '', text);
        o.value = v;
        o.selected = String(v) === String(value ?? '');
        select.append(o);
    }
    wrap.append(label, select);
    return wrap;
}

function switchField(labelText, name, checked) {
    const id = `pf-${name}-${++uid}`;
    const wrap = el('div', 'form-check form-switch');
    const input = el('input', 'form-check-input');
    input.type = 'checkbox';
    input.setAttribute('role', 'switch');
    input.id = id;
    input.name = name;
    input.checked = !!checked;
    const label = el('label', 'form-check-label', labelText);
    label.htmlFor = id;
    wrap.append(input, label);
    return wrap;
}

// ------------------------------------------------------------------ policy editor
function calendarName(id) {
    if (id === null || id === undefined) return 'All calendars';
    return state.calendars.find((c) => c.id === id)?.name || `Calendar #${id}`;
}

function renderPolicy(agent, policy, container) {
    const isDraft = !policy.id;
    const p = { ...DEFAULTS, ...policy };
    let savedLevel = isDraft ? 'propose_hold' : p.permission_level;
    let confirmedUpgrade = false;

    const form = el('form', 'cal-policy');
    form.noValidate = true;
    form.dataset.policyId = isDraft ? '' : String(p.id);
    form.dataset.agentId = String(agent.id);

    const scope = el('div', 'cal-policy__scope d-flex flex-wrap align-items-center gap-2');
    scope.append(el('span', '', `Scope: ${calendarName(p.calendar_id)}`));
    if (isDraft) scope.append(el('span', 'cal-pill cal-pill--muted', 'Not saved yet'));
    const active = switchField('Active', 'is_active', p.is_active);
    active.classList.add('ms-auto', 'mb-0');
    scope.append(active);

    // 5-segment control (btn-group of radios), 1:1 with permission_level.
    const group = el('div', 'btn-group cal-level');
    group.setAttribute('role', 'radiogroup');
    group.setAttribute('aria-label', `Permission level for ${agent.username}`);
    const radioName = `level-${++uid}`;
    for (const lvl of LEVELS) {
        const id = `${radioName}-${lvl.value}`;
        const r = el('input', 'btn-check');
        r.type = 'radio';
        r.name = radioName;
        r.id = id;
        r.value = lvl.value;
        r.autocomplete = 'off';
        r.checked = lvl.value === p.permission_level;
        r.dataset.level = lvl.value;
        const l = el('label', 'btn btn-outline', lvl.label);
        l.htmlFor = id;
        group.append(r, l);
    }
    const sentence = el('p', 'cal-level__sentence', levelDef(p.permission_level).sentence);
    sentence.setAttribute('aria-live', 'polite');

    let lastLevel = p.permission_level;
    group.addEventListener('change', async (e) => {
        const r = e.target;
        if (!(r instanceof HTMLInputElement) || r.type !== 'radio') return;
        const next = r.value;
        if (rank(next) >= AUTO_BOOK_RANK && rank(savedLevel) < AUTO_BOOK_RANK && !confirmedUpgrade) {
            const ok = await confirmModal('This agent will create confirmed events without asking.');
            if (!ok) {
                const prev = group.querySelector(`input[value="${CSS.escape(lastLevel)}"]`);
                if (prev) prev.checked = true;
                sentence.textContent = levelDef(lastLevel).sentence;
                return;
            }
            confirmedUpgrade = true;
        }
        lastLevel = next;
        sentence.textContent = levelDef(next).sentence;
        status.textContent = '';
    });

    // Guardrails (1:1 with agent_policies columns)
    const details = el('details', 'cal-guardrails');
    details.append(el('summary', '', 'Guardrails ▾'));
    const grid = el('div', 'cal-guardrails__grid');
    const calOptions = [['', 'All calendars'], ...state.calendars.map((c) => [String(c.id), c.name])];
    const scopeField = selectField('Scope calendar', 'calendar_id', calOptions, p.calendar_id ?? '', !isDraft);
    if (!isDraft) {
        scopeField.append(el('div', 'form-text', 'Scope is fixed once saved. Add a calendar-specific policy instead.'));
    }
    const schedOptions = [['', 'Any time (no schedule)'], ...state.schedules.map((s) => [String(s.id), s.name])];
    const hours = Math.round((Number(p.hold_ttl_minutes) / 60) * 100) / 100;
    grid.append(
        scopeField,
        numberField('Hold expires after', 'hold_ttl_hours', hours, { min: 0.25, max: 168, step: 0.25, suffix: 'hours' }),
        numberField('Max meeting length', 'max_duration_minutes', p.max_duration_minutes, { min: 1, max: 1440, suffix: 'min' }),
        numberField('Minimum notice', 'min_notice_minutes', p.min_notice_minutes, { min: 0, max: 525600, suffix: 'min' }),
        numberField('Book up to', 'max_advance_days', p.max_advance_days, { min: 0, max: 3650, suffix: 'days ahead' }),
        selectField('Availability schedule', 'allowed_schedule_id', schedOptions, p.allowed_schedule_id ?? ''),
        numberField('Auto-confirm up to', 'auto_confirm_max_attendees', p.auto_confirm_max_attendees, { min: 0, max: 500, suffix: 'attendees' }),
        switchField('Allow double-booking', 'allow_double_book', p.allow_double_book),
    );
    const sources = el('fieldset', '');
    sources.append(el('legend', 'form-label fs-6', 'Allowed sources'));
    const chosen = new Set(p.allowed_source_types || []);
    for (const s of SOURCE_TYPES) {
        const id = `pf-src-${s}-${++uid}`;
        const w = el('div', 'form-check form-check-inline');
        const c = el('input', 'form-check-input');
        c.type = 'checkbox';
        c.id = id;
        c.name = 'allowed_source_types';
        c.value = s;
        c.checked = chosen.has(s);
        const l = el('label', 'form-check-label', SOURCE_LABELS[s] || s);
        l.htmlFor = id;
        w.append(c, l);
        sources.append(w);
    }
    sources.append(el('div', 'form-text', 'None checked means any source.'));
    grid.append(sources);
    details.append(grid);

    const actions = el('div', 'cal-policy__actions');
    const save = el('button', 'btn btn-primary btn-sm', 'Save policy');
    save.type = 'submit';
    save.dataset.action = 'save-policy';
    const status = el('span', 'cal-ops-note');
    status.setAttribute('role', 'status');
    const err = el('span', 'cal-ops-error');
    err.setAttribute('role', 'alert');
    actions.append(save);
    if (!isDraft) {
        actions.append(button('Delete policy', 'btn btn-link btn-sm', async () => {
            const ok = await confirmModal(`Delete this policy? ${agent.username} loses this access immediately.`, 'Delete');
            if (!ok) return;
            const res = await api('/api/delete-agent-policy.php', { id: p.id });
            if (!res.ok) {
                err.textContent = apiMessage(res);
                return;
            }
            state.policies = state.policies.filter((x) => x.id !== p.id);
            calToast('Policy deleted.', { tone: 'info' });
            renderAll();
        }));
    } else if (container.querySelectorAll('.cal-policy').length > 0) {
        actions.append(button('Discard', 'btn btn-link btn-sm', () => form.remove()));
    }
    actions.append(status, err);

    form.append(scope, group, sentence, details, actions);

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        err.textContent = '';
        status.textContent = '';
        const fd = new FormData(form);
        const level = form.querySelector('.cal-level input:checked')?.value || 'propose_hold';
        const ttlHours = Number(fd.get('hold_ttl_hours'));
        if (!Number.isFinite(ttlHours) || ttlHours < 0.25 || ttlHours > 168) {
            err.textContent = 'Hold expiry must be between 0.25 and 168 hours.';
            return;
        }
        const body = {
            agent_user_id: agent.id,
            permission_level: level,
            hold_ttl_minutes: Math.round(ttlHours * 60),
            max_duration_minutes: fd.get('max_duration_minutes'),
            min_notice_minutes: fd.get('min_notice_minutes'),
            max_advance_days: fd.get('max_advance_days'),
            allowed_schedule_id: fd.get('allowed_schedule_id') || null,
            auto_confirm_max_attendees: fd.get('auto_confirm_max_attendees'),
            allow_double_book: form.querySelector('[name="allow_double_book"]').checked,
            allowed_source_types: fd.getAll('allowed_source_types'),
            is_active: form.querySelector('[name="is_active"]').checked,
        };
        if (isDraft) {
            body.calendar_id = fd.get('calendar_id') || null;
        } else {
            body.id = p.id;
        }
        save.disabled = true;
        const res = await api('/api/upsert-agent-policy.php', body);
        save.disabled = false;
        if (!res.ok) {
            err.textContent = apiMessage(res);
            return;
        }
        const saved = payload(res, 'policy');
        if (saved) {
            state.policies = state.policies.filter((x) => x.id !== saved.id).concat([saved]);
            savedLevel = saved.permission_level;
            confirmedUpgrade = false;
        }
        calToast(`Policy saved for ${agent.username}.`, { tone: 'success' });
        if (isDraft) {
            renderAll();
        } else {
            status.textContent = 'Saved ✓';
        }
    });

    return form;
}

// ------------------------------------------------------------------ API keys (admin)
function renderKeys(agent) {
    const wrap = el('div', 'cal-keys');
    wrap.append(el('div', 'fw-semibold mb-1', 'API keys'));
    const list = el('ul', 'list-unstyled mb-2');
    const keys = agent.api_keys || [];
    if (keys.length === 0) list.append(el('li', 'cal-muted', 'No keys yet.'));
    for (const k of keys) {
        const li = el('li');
        li.dataset.keyId = String(k.id);
        li.append(el('code', '', `${k.key_prefix}…`), el('span', '', k.name));
        if (k.revoked_at) {
            li.append(el('span', 'cal-pill cal-pill--muted', 'Revoked'));
        } else {
            li.append(el('span', 'cal-ops-note', k.last_used_at ? `Last used ${fmtDate(k.last_used_at)}` : 'Never used'));
            li.append(button('Revoke', 'btn btn-link btn-sm p-0', async () => {
                const ok = await confirmModal(`Revoke key ${k.key_prefix}…? Anything using it stops working immediately.`, 'Revoke');
                if (!ok) return;
                const res = await api('/api/revoke-api-key.php', { key_id: k.id });
                if (!res.ok) {
                    calToast(apiMessage(res), { tone: 'danger' });
                    return;
                }
                k.revoked_at = new Date().toISOString();
                wrap.replaceWith(renderKeys(agent));
            }));
        }
        list.append(li);
    }
    const secret = el('div', 'cal-secret mb-2');
    secret.hidden = true;
    const mint = button('Mint API key', 'btn btn-outline btn-sm', async () => {
        mint.disabled = true;
        const res = await api('/api/create-api-key.php', { user_id: agent.id, name: `${agent.username} key` });
        mint.disabled = false;
        const key = payload(res, 'api_key');
        if (!res.ok || !key) {
            calToast(apiMessage(res), { tone: 'danger' });
            return;
        }
        agent.api_keys = [...keys, { ...key, api_key: undefined }];
        const input = el('input', 'form-control form-control-sm');
        input.readOnly = true;
        input.value = key.api_key;
        input.setAttribute('aria-label', 'New API key (shown once)');
        const copy = button('Copy', 'btn btn-outline btn-sm', async () => {
            copy.textContent = (await copyText(input.value, input)) ? 'Copied ✓' : 'Select & copy';
            setTimeout(() => { copy.textContent = 'Copy'; }, 2000);
        });
        secret.replaceChildren(input, copy);
        secret.hidden = false;
        const note = el('div', 'cal-ops-note mb-2', 'Store this key now; it cannot be shown again.');
        secret.after(note);
        input.select();
    });
    wrap.append(list, secret, mint);
    return wrap;
}

// ------------------------------------------------------------------ agent cards
function renderAgent(agent) {
    const card = el('section', 'cal-card cal-agent');
    card.dataset.agentId = String(agent.id);
    const body = el('div', 'cal-card__body');
    const head = el('div', 'cal-agent__head');
    const title = el('div', 'd-flex align-items-center gap-2');
    title.append(el('h2', 'cal-agent__name', agent.username));
    title.append(el('span', `cal-pill ${agent.is_active ? 'cal-pill--ok' : 'cal-pill--muted'}`, agent.is_active ? 'Account active' : 'Account disabled'));
    head.append(title);
    if (agent.email) head.append(el('span', 'cal-ops-note', agent.email));
    body.append(head);

    const policies = el('div');
    const mine = state.policies.filter((p) => p.agent_user_id === agent.id);
    if (mine.length === 0) {
        body.append(el('p', 'cal-ops-note mb-0', 'No access yet. Save a policy to let this agent work on your calendars.'));
        policies.append(renderPolicy(agent, { ...DEFAULTS }, policies));
    } else {
        for (const p of mine) policies.append(renderPolicy(agent, p, policies));
    }
    body.append(policies);

    if (state.calendars.length > 0) {
        body.append(button('+ Add calendar-specific policy', 'btn btn-link btn-sm px-0', () => {
            const draft = renderPolicy(agent, { ...DEFAULTS, calendar_id: state.calendars[0].id }, policies);
            policies.append(draft);
            draft.querySelector('details').open = true;
            draft.querySelector('[name="calendar_id"]')?.focus();
        }));
    }
    if (state.isAdmin) body.append(renderKeys(agent));
    card.append(body);
    return card;
}

function renderAll() {
    listEl.replaceChildren(...state.agents.map(renderAgent));
    emptyEl.hidden = state.agents.length > 0;
}

// ------------------------------------------------------------------ + New Agent (admin)
function initNewAgent() {
    const modalEl = doc.getElementById('cal-new-agent');
    const form = doc.getElementById('cal-new-agent-form');
    if (!modalEl || !form) return;
    const err = form.querySelector('[data-error]');
    const username = form.querySelector('#na-username');
    const email = form.querySelector('#na-email');
    let created = false;
    let emailTouched = false;

    const step = (name) => form.querySelectorAll('[data-step]').forEach((n) => { n.hidden = n.dataset.step !== name; });
    email.addEventListener('input', () => { emailTouched = true; });
    username.addEventListener('input', () => {
        if (!emailTouched) {
            const local = username.value.trim().toLowerCase().replace(/[^a-z0-9._-]/g, '');
            email.value = local ? `${local}@agents.invalid` : '';
        }
    });
    form.querySelector('[data-copy-target]')?.addEventListener('click', async (e) => {
        const b = e.currentTarget;
        const input = form.querySelector(b.dataset.copyTarget);
        b.textContent = (await copyText(input.value, input)) ? 'Copied ✓' : 'Select & copy';
        setTimeout(() => { b.textContent = 'Copy'; }, 2000);
    });
    modalEl.addEventListener('shown.bs.modal', () => username.focus());
    modalEl.addEventListener('hidden.bs.modal', () => {
        if (created) window.location.reload();
    });

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        err.hidden = true;
        const name = username.value.trim();
        if (!/^[A-Za-z0-9][A-Za-z0-9_.-]{1,63}$/.test(name)) {
            err.textContent = 'Agent name must be 2–64 characters: letters, digits, _ . -';
            err.hidden = false;
            username.focus();
            return;
        }
        const submit = form.querySelector('button[type="submit"]');
        submit.disabled = true;
        const res = await api('/api/create-user.php', { username: name, email: email.value.trim(), account_type: 'agent', role: 'user' });
        const newUser = payload(res, 'user');
        if (!res.ok || !newUser) {
            submit.disabled = false;
            err.textContent = apiMessage(res);
            err.hidden = false;
            return;
        }
        created = true;
        // Default policy for every new agent is propose_hold (locked #2).
        const pol = await api('/api/upsert-agent-policy.php', { agent_user_id: newUser.id, permission_level: 'propose_hold' });
        if (!pol.ok) calToast(`Agent created, but its policy was not saved: ${apiMessage(pol)}`, { tone: 'danger' });
        if (form.querySelector('#na-mint').checked) {
            const key = await api('/api/create-api-key.php', { user_id: newUser.id, name: `${name} key` });
            const k = payload(key, 'api_key');
            if (key.ok && k?.api_key) {
                form.querySelector('#na-key').value = k.api_key;
                step('key');
                form.querySelector('#na-key').select();
                submit.disabled = false;
                return;
            }
            calToast(`Agent created, but no key was minted: ${apiMessage(key)}`, { tone: 'danger' });
        }
        calToast(`Agent ${name} created.`, { tone: 'success' });
        window.bootstrap?.Modal.getOrCreateInstance(modalEl).hide();
    });
}

// ------------------------------------------------------------------ boot
if (boot.error) calToast(boot.error, { tone: 'danger' });
renderAll();
initNewAgent();
