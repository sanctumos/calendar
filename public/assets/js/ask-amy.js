// Sanctum Calendar - Ask Amy client (vanilla ES module). Powers the drawer (bubble) and /admin/companion.php.
// All text is inserted with textContent (never innerHTML): replies cannot inject markup.

const doc = document;
const POLL_FAST = 2000;
const POLL_SLOW = 5000;
const POLL_IDLE = 60000;
const FAST_POLLS = 15;
const SEEN_KEY = 'calAmySeenId';
const STARTERS = ['Find 30m with someone this week', 'Review my pending proposals', 'Summarize tomorrow'];

function csrf() {
    return doc.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}

async function api(url, options = {}) {
    const headers = { Accept: 'application/json' };
    if (options.body !== undefined) {
        headers['Content-Type'] = 'application/json';
        headers['X-CSRF-Token'] = csrf();
    }
    const res = await fetch(url, {
        method: options.method ?? 'GET',
        headers,
        body: options.body === undefined ? undefined : JSON.stringify(options.body),
        credentials: 'same-origin',
    });
    let data = null;
    try {
        data = await res.json();
    } catch {
        data = null;
    }
    return { ok: res.ok, status: res.status, data };
}

function readContext(extra = {}) {
    let ctx = {};
    try {
        ctx = JSON.parse(doc.getElementById('cal-main')?.dataset.amyContext || '{}');
    } catch {
        ctx = {};
    }
    return { ...ctx, ...extra };
}

function el(tag, cls, text) {
    const n = doc.createElement(tag);
    if (cls) n.className = cls;
    if (text !== undefined) n.textContent = text;
    return n;
}

function injectStyles() {
    if (doc.getElementById('cal-amy-styles')) return;
    const s = el('style');
    s.id = 'cal-amy-styles';
    s.textContent = `
.cal-amy-chat{display:flex;flex-direction:column;height:100%;min-height:320px}
.cal-amy-companion .cal-amy-chat{min-height:60vh;max-width:760px;margin:0 auto}
.cal-amy-log{flex:1;overflow-y:auto;display:flex;flex-direction:column;gap:.6rem;padding:.25rem 0 .75rem}
.cal-amy-msg{max-width:88%;padding:.55rem .75rem;border:1px solid var(--cal-border-subtle);border-radius:var(--cal-radius);white-space:pre-wrap;overflow-wrap:anywhere;background:var(--cal-bg-surface)}
.cal-amy-msg--in{align-self:flex-end;background:var(--cal-accent);color:var(--cal-on-accent);border-color:var(--cal-accent)}
.cal-amy-msg--error{border-color:var(--cal-danger)}
.cal-amy-chips{display:flex;flex-wrap:wrap;gap:.35rem;margin-top:.4rem}
.cal-amy-empty{margin:auto 0;text-align:center}
.cal-amy-empty .btn{display:block;width:100%;margin-top:.4rem}
.cal-amy-form{display:flex;gap:.5rem;border-top:1px solid var(--cal-border-subtle);padding-top:.6rem}
.cal-amy-form textarea{flex:1;resize:none}
.cal-amy-tools{display:flex;justify-content:space-between;font-size:.8rem;margin-top:.4rem}
`;
    doc.head.append(s);
}

class AmyChat {
    constructor(root, { base, enabled, getContext }) {
        this.root = root;
        this.base = base;
        this.enabled = enabled;
        this.getContext = getContext;
        this.threadId = null;
        this.lastId = 0;
        this.polls = 0;
        this.timer = 0;
        this.open = false;
        this.messages = [];
        this.onUnseen = () => {};
        this.build();
    }

    build() {
        injectStyles();
        this.root.replaceChildren();
        const chat = el('div', 'cal-amy-chat');
        this.log = el('div', 'cal-amy-log');
        this.log.setAttribute('role', 'log');
        this.log.setAttribute('aria-live', 'polite');
        chat.append(this.log);
        if (!this.enabled) {
            this.log.append(el('p', 'cal-amy-empty text-muted', 'Ask Amy is not configured yet. An administrator needs to set the bridge secret.'));
            this.root.append(chat);
            return;
        }
        this.form = el('form', 'cal-amy-form');
        this.input = el('textarea', 'form-control');
        this.input.rows = 2;
        this.input.maxLength = 4000;
        this.input.placeholder = 'Ask Amy…';
        this.input.setAttribute('aria-label', 'Message to Amy');
        this.send = el('button', 'btn btn-primary', 'Send');
        this.send.type = 'submit';
        this.form.append(this.input, this.send);
        this.status = el('div', 'text-danger small');
        this.status.setAttribute('role', 'alert');
        const tools = el('div', 'cal-amy-tools');
        this.clearBtn = el('button', 'btn btn-link btn-sm p-0', 'Clear conversation');
        this.clearBtn.type = 'button';
        tools.append(this.clearBtn);
        chat.append(this.status, this.form, tools);
        this.root.append(chat);

        this.form.addEventListener('submit', (e) => {
            e.preventDefault();
            this.submit(this.input.value);
        });
        this.input.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
                e.preventDefault();
                this.submit(this.input.value);
            }
        });
        this.clearBtn.addEventListener('click', () => this.clear());
        this.renderLog();
    }

    renderLog() {
        this.log.replaceChildren();
        if (this.messages.length === 0) {
            const empty = el('div', 'cal-amy-empty');
            empty.append(el('p', 'text-muted', 'Hi, I’m Amy. Ask me about your calendar.'));
            if (this.enabled) {
                for (const text of STARTERS) {
                    const b = el('button', 'btn btn-outline-secondary btn-sm', text);
                    b.type = 'button';
                    b.dataset.starter = '1';
                    b.addEventListener('click', () => this.submit(text));
                    empty.append(b);
                }
            }
            if (!doc.getElementById('amy-companion')) {
                const a = el('a', 'small d-block mt-3', 'Open fullscreen companion');
                a.href = '/admin/companion.php?ctx=' + encodeURIComponent(JSON.stringify(this.getContext()));
                a.dataset.amyExpand = '1';
                empty.append(a);
            }
            this.log.append(empty);
            return;
        }
        for (const m of this.messages) {
            this.log.append(this.renderMessage(m));
        }
        this.log.scrollTop = this.log.scrollHeight;
    }

    renderMessage(m) {
        const box = el('div', `cal-amy-msg cal-amy-msg--${m.direction}`);
        if (m.status === 'error') box.classList.add('cal-amy-msg--error');
        box.dataset.messageId = String(m.id);
        box.append(el('div', '', m.body));
        const chips = el('div', 'cal-amy-chips');
        const meta = m.meta && typeof m.meta === 'object' ? m.meta : {};
        const pid = Number.parseInt(meta.proposal_id, 10);
        if (Number.isInteger(pid) && pid > 0) {
            const a = el('a', 'btn btn-outline-secondary btn-sm', `Review proposal #${pid}`);
            a.href = `/admin/proposals.php?focus=${pid}`;
            chips.append(a);
        }
        if (meta.draft_event && typeof meta.draft_event === 'object') {
            const b = el('button', 'btn btn-outline-secondary btn-sm', 'Review draft event');
            b.type = 'button';
            b.addEventListener('click', () => {
                doc.dispatchEvent(new CustomEvent('cal:amy-draft-event', { detail: meta.draft_event }));
            });
            chips.append(b);
        }
        if (chips.childElementCount) box.append(chips);
        return box;
    }

    setStatus(text) {
        if (this.status) this.status.textContent = text;
    }

    async submit(text) {
        const body = String(text ?? '').trim();
        if (!this.enabled || body === '' || this.send.disabled) return;
        this.send.disabled = true;
        this.setStatus('');
        try {
            const { ok, data } = await api(`${this.base}/send.php`, {
                method: 'POST',
                body: { body, context: this.getContext(), thread_id: this.threadId },
            });
            if (!ok || !data?.success) {
                this.setStatus(data?.error ?? 'Could not send your message.');
                return;
            }
            this.input.value = '';
            this.threadId = data.data.thread_id;
            this.merge([data.data.message]);
            this.polls = 0;
            this.schedule();
        } catch {
            this.setStatus('Network error. Please try again.');
        } finally {
            this.send.disabled = false;
            this.input.focus();
        }
    }

    merge(list) {
        let added = false;
        for (const m of list) {
            if (m.id > this.lastId) {
                this.messages.push(m);
                this.lastId = m.id;
                added = true;
            }
        }
        if (added) this.renderLog();
    }

    async fetchNew() {
        const q = new URLSearchParams({ after_id: String(this.lastId) });
        if (this.threadId) q.set('thread_id', this.threadId);
        try {
            const { ok, data } = await api(`${this.base}/messages.php?${q}`);
            if (!ok || !data?.success) return;
            this.threadId = data.data.thread_id ?? this.threadId;
            const fresh = data.data.messages.filter((m) => m.id > this.lastId);
            this.merge(fresh);
            const lastOut = [...fresh].reverse().find((m) => m.direction === 'out');
            if (lastOut) this.onUnseen(lastOut.id);
        } catch {
            // transient; the next tick retries
        }
    }

    async clear() {
        if (!this.threadId) return;
        const { ok } = await api(`${this.base}/clear.php`, { method: 'POST', body: { thread_id: this.threadId } });
        if (ok) {
            this.threadId = null;
            this.lastId = 0;
            this.messages = [];
            this.renderLog();
        }
    }

    setOpen(open) {
        this.open = open;
        this.polls = 0;
        clearTimeout(this.timer);
        if (open) this.input?.focus();
        this.schedule(open ? 0 : POLL_IDLE);
    }

    schedule(delay) {
        clearTimeout(this.timer);
        if (!this.enabled) return;
        const wait = delay ?? (this.open ? (this.polls < FAST_POLLS ? POLL_FAST : POLL_SLOW) : POLL_IDLE);
        this.timer = window.setTimeout(async () => {
            if (!doc.hidden) await this.fetchNew();
            this.polls += 1;
            this.schedule();
        }, wait);
    }
}

function initDrawer(bubble) {
    const drawer = doc.getElementById('cal-drawer');
    if (!drawer) return;
    const enabled = bubble.dataset.amyEnabled === '1';
    const base = bubble.dataset.amyBase || '/amy-bridge';
    const holder = el('div', 'h-100');
    holder.dataset.amyRoot = '1';
    const chat = new AmyChat(holder, { base, enabled, getContext: () => readContext() });

    const seenId = () => Number.parseInt(localStorage.getItem(SEEN_KEY) ?? '0', 10) || 0;
    chat.onUnseen = (id) => {
        if (chat.open) {
            localStorage.setItem(SEEN_KEY, String(id));
        } else if (id > seenId()) {
            bubble.dataset.attention = '1';
        }
    };

    const open = () => {
        const title = doc.getElementById('cal-drawer-title');
        const body = doc.getElementById('cal-drawer-body');
        if (!title || !body) return;
        drawer.dataset.drawerMode = 'amy';
        title.textContent = 'Ask Amy';
        let expand = drawer.querySelector('[data-amy-expand-header]');
        if (!expand) {
            expand = el('a', 'small ms-auto me-2', '⤢ Expand');
            expand.dataset.amyExpandHeader = '1';
            title.after(expand);
        }
        expand.href = '/admin/companion.php?ctx=' + encodeURIComponent(JSON.stringify(readContext()));
        expand.hidden = false;
        body.replaceChildren(holder);
        bubble.dataset.attention = '0';
        window.bootstrap?.Offcanvas.getOrCreateInstance(drawer).show();
        chat.setOpen(true);
        localStorage.setItem(SEEN_KEY, String(chat.lastId));
    };

    bubble.addEventListener('click', open);
    drawer.addEventListener('hidden.bs.offcanvas', () => {
        const expand = drawer.querySelector('[data-amy-expand-header]');
        if (drawer.dataset.drawerMode !== 'amy') {
            if (expand) expand.hidden = true;
        }
        if (chat.open) {
            chat.setOpen(false);
            if (drawer.dataset.drawerMode !== 'amy') holder.remove();
        }
    });
    drawer.addEventListener('shown.bs.offcanvas', () => {
        if (drawer.dataset.drawerMode !== 'amy') chat.setOpen(false);
    });
    doc.addEventListener('keydown', (e) => {
        if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey || e.defaultPrevented) return;
        const t = e.target;
        if (t instanceof Element && (t.isContentEditable || t.closest('input, textarea, select'))) return;
        if (doc.body.dataset.calOverlay === 'open') return;
        e.preventDefault();
        open();
    });
    if (enabled) {
        chat.fetchNew().then(() => chat.schedule(POLL_IDLE));
    }
    window.calOpenAmy = open;
}

function initCompanion(root) {
    let extra = {};
    try {
        extra = JSON.parse(root.dataset.amyCtx || '{}');
    } catch {
        extra = {};
    }
    const chat = new AmyChat(root, {
        base: root.dataset.amyBase || '/amy-bridge',
        enabled: root.dataset.amyEnabled === '1',
        getContext: () => {
            const cleaned = Object.fromEntries(Object.entries(extra).filter(([, v]) => v !== null));
            return readContext(cleaned);
        },
    });
    chat.fetchNew().then(() => chat.setOpen(true));
}

const bubble = doc.querySelector('.cal-amy-bubble');
const companion = doc.getElementById('amy-companion');
if (companion) {
    initCompanion(companion);
} else if (bubble) {
    initDrawer(bubble);
}
