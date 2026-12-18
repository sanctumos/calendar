// Sanctum Calendar — shared admin shell (vanilla ES module, no build step).
// VISUAL-SPEC §2.2 overlay state, §5.1 undo toasts, §13 keyboard, CSRF-aware fetch.

const doc = document;
const body = doc.body;

// ---------------------------------------------------------------- overlay state (§2.2)
// body[data-cal-overlay="open"] while ANY offcanvas/modal is shown; reset on the final hidden.bs.*.
const openOverlays = new Set();

function syncOverlay() {
    body.dataset.calOverlay = openOverlays.size > 0 ? 'open' : 'closed';
}

for (const kind of ['offcanvas', 'modal']) {
    doc.addEventListener(`show.bs.${kind}`, (e) => {
        openOverlays.add(e.target);
        syncOverlay();
    });
    doc.addEventListener(`hidden.bs.${kind}`, (e) => {
        openOverlays.delete(e.target);
        syncOverlay();
    });
}
syncOverlay();

// ---------------------------------------------------------------- CSRF fetch helper
function csrfToken() {
    return doc.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}

/**
 * fetch() wrapper: same-origin cookies, JSON body encoding and X-CSRF-Token on writes.
 * Resolves to { ok, status, data } where data is the parsed JSON (or null).
 */
export async function calApiFetch(url, options = {}) {
    const method = (options.method ?? 'GET').toUpperCase();
    const headers = new Headers(options.headers ?? {});
    headers.set('Accept', 'application/json');
    let reqBody = options.body;
    if (reqBody !== undefined && !(reqBody instanceof FormData) && typeof reqBody !== 'string') {
        reqBody = JSON.stringify(reqBody);
        headers.set('Content-Type', 'application/json');
    }
    if (!['GET', 'HEAD', 'OPTIONS'].includes(method)) {
        headers.set('X-CSRF-Token', csrfToken());
    }
    const res = await fetch(url, { ...options, method, headers, body: reqBody, credentials: 'same-origin' });
    let data = null;
    try {
        data = await res.json();
    } catch {
        data = null;
    }
    return { ok: res.ok, status: res.status, data };
}

// ---------------------------------------------------------------- toasts (bottom-left, §5.1)
const TOAST_MS = 8000;

/**
 * Show a toast. opts: { tone: 'info'|'success'|'danger', undo: () => void, undoLabel, timeout }.
 * Returns a dismiss() function.
 */
export function calToast(message, opts = {}) {
    const stack = doc.getElementById('cal-toasts');
    if (!stack) {
        return () => {};
    }
    const el = doc.createElement('div');
    el.className = `cal-toast cal-toast--${opts.tone ?? 'info'}`;
    el.setAttribute('role', opts.tone === 'danger' ? 'alert' : 'status');
    const msg = doc.createElement('span');
    msg.className = 'cal-toast__msg';
    msg.textContent = message;
    el.append(msg);

    let timer = 0;
    const dismiss = () => {
        clearTimeout(timer);
        el.classList.add('is-leaving');
        const reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
        setTimeout(() => el.remove(), reduce ? 0 : 180);
    };
    if (typeof opts.undo === 'function') {
        const btn = doc.createElement('button');
        btn.type = 'button';
        btn.className = 'cal-toast__undo';
        btn.textContent = opts.undoLabel ?? 'Undo';
        btn.addEventListener('click', () => {
            dismiss();
            opts.undo();
        });
        el.append(btn);
    }
    const close = doc.createElement('button');
    close.type = 'button';
    close.className = 'btn-close btn-sm';
    close.setAttribute('aria-label', 'Dismiss');
    close.addEventListener('click', dismiss);
    el.append(close);

    stack.append(el);
    timer = setTimeout(dismiss, opts.timeout ?? TOAST_MS);
    return dismiss;
}

// ---------------------------------------------------------------- Amy context helper (§2.3)
export function calSetAmyContext(patch) {
    const main = doc.getElementById('cal-main');
    if (!main) {
        return;
    }
    let ctx = {};
    try {
        ctx = JSON.parse(main.dataset.amyContext || '{}');
    } catch {
        ctx = {};
    }
    for (const [k, v] of Object.entries(patch)) {
        if (k in ctx) {
            ctx[k] = v ?? null;
        }
    }
    main.dataset.amyContext = JSON.stringify(ctx);
}

// ---------------------------------------------------------------- keyboard (§13)
const shortcuts = new Map();

/** Register a single-key shortcut (case-insensitive). Pages add T, N, D/W/M/A, J/K etc. */
export function calRegisterShortcut(key, handler) {
    shortcuts.set(key.length === 1 ? key.toLowerCase() : key, handler);
}

function isTyping(target) {
    if (!(target instanceof Element)) {
        return false;
    }
    return target.isContentEditable || target.closest('input, textarea, select, [contenteditable=""], [contenteditable="true"]') !== null;
}

let pendingG = 0;

function showCheatSheet() {
    const el = doc.getElementById('cal-shortcuts');
    if (el && window.bootstrap?.Modal) {
        window.bootstrap.Modal.getOrCreateInstance(el).show();
    }
}

calRegisterShortcut('?', showCheatSheet);

doc.addEventListener('keydown', (e) => {
    if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey || isTyping(e.target)) {
        return;
    }
    const key = e.key.length === 1 ? e.key.toLowerCase() : e.key;
    if (pendingG && key === 'p') {
        pendingG = 0;
        e.preventDefault();
        window.location.assign('/admin/proposals.php');
        return;
    }
    if (key === 'g') {
        pendingG = window.setTimeout(() => { pendingG = 0; }, 1200);
        return;
    }
    pendingG = 0;
    const handler = shortcuts.get(key);
    if (handler) {
        e.preventDefault();
        handler(e);
    }
});

// ---------------------------------------------------------------- proposals badge poll (§2.4)
const badge = doc.querySelector('[data-proposals-badge]');

async function pollProposals() {
    if (!badge || doc.hidden) {
        return;
    }
    try {
        const { ok, data } = await calApiFetch(badge.dataset.pollUrl);
        if (!ok || !data) {
            return;
        }
        const counts = data.data ?? data;
        const pending = Number(counts.pending ?? counts.count ?? 0);
        const urgent = Number(counts.urgent ?? 0);
        badge.hidden = pending <= 0;
        badge.textContent = pending > 0 ? String(pending) : '';
        badge.classList.toggle('cal-nav-badge--urgent', urgent > 0);
        doc.querySelector('.cal-navbar-toggler')?.setAttribute('data-pending-dot', pending > 0 ? '1' : '0');
    } catch {
        // Network hiccup or endpoint not deployed yet: keep the server-rendered count.
    }
}

if (badge) {
    window.setInterval(pollProposals, 60000);
}

// ---------------------------------------------------------------- public surface
window.calApiFetch = calApiFetch;
window.calToast = calToast;
window.calSetAmyContext = calSetAmyContext;
window.calRegisterShortcut = calRegisterShortcut;
