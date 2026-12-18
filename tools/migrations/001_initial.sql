-- Sanctum Calendar v1 schema (idempotent). All timestamps are UTC ISO-8601.

CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL UNIQUE,
    email TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    role TEXT NOT NULL DEFAULT 'user' CHECK (role IN ('admin','user')),
    account_type TEXT NOT NULL DEFAULT 'human' CHECK (account_type IN ('human','agent')),
    timezone TEXT NOT NULL DEFAULT 'America/Chicago',
    skin_slug TEXT DEFAULT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    must_change_password INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS api_keys (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    key_prefix TEXT NOT NULL,
    key_hash TEXT NOT NULL UNIQUE,
    key_kind TEXT NOT NULL DEFAULT 'standard' CHECK (key_kind IN ('standard','amy_bridge')),
    key_ciphertext TEXT DEFAULT NULL,
    scopes_json TEXT NOT NULL DEFAULT '[]',
    expires_at TEXT DEFAULT NULL,
    revoked_at TEXT DEFAULT NULL,
    last_used_at TEXT DEFAULT NULL,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_api_keys_user ON api_keys(user_id);
CREATE INDEX IF NOT EXISTS idx_api_keys_prefix ON api_keys(key_prefix);

CREATE TABLE IF NOT EXISTS calendars (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    slug TEXT NOT NULL,
    color TEXT NOT NULL DEFAULT '#2563eb',
    timezone TEXT NOT NULL DEFAULT 'America/Chicago',
    is_default INTEGER NOT NULL DEFAULT 0,
    include_in_freebusy INTEGER NOT NULL DEFAULT 1,
    export_token_hash TEXT DEFAULT NULL,
    export_token_ciphertext TEXT DEFAULT NULL,
    export_mode TEXT NOT NULL DEFAULT 'full' CHECK (export_mode IN ('full','busy_only')),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (owner_user_id, slug)
);
CREATE INDEX IF NOT EXISTS idx_calendars_owner ON calendars(owner_user_id);
CREATE INDEX IF NOT EXISTS idx_calendars_export_token ON calendars(export_token_hash);

CREATE TABLE IF NOT EXISTS events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    uid TEXT NOT NULL UNIQUE,
    calendar_id INTEGER NOT NULL REFERENCES calendars(id) ON DELETE CASCADE,
    title TEXT NOT NULL,
    description TEXT DEFAULT NULL,
    location TEXT DEFAULT NULL,
    meeting_url TEXT DEFAULT NULL,
    starts_at TEXT NOT NULL,
    ends_at TEXT NOT NULL,
    all_day INTEGER NOT NULL DEFAULT 0,
    timezone TEXT NOT NULL DEFAULT 'America/Chicago',
    rrule TEXT DEFAULT NULL,
    exdates_json TEXT NOT NULL DEFAULT '[]',
    status TEXT NOT NULL DEFAULT 'confirmed' CHECK (status IN ('confirmed','tentative','cancelled')),
    transparency TEXT NOT NULL DEFAULT 'opaque' CHECK (transparency IN ('opaque','transparent')),
    source_type TEXT NOT NULL DEFAULT 'manual',
    source_ref TEXT DEFAULT NULL,
    source_url TEXT DEFAULT NULL,
    created_by_user_id INTEGER NOT NULL REFERENCES users(id),
    updated_by_user_id INTEGER NOT NULL REFERENCES users(id),
    version INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_events_calendar_start ON events(calendar_id, starts_at);
CREATE INDEX IF NOT EXISTS idx_events_range ON events(starts_at, ends_at);
CREATE INDEX IF NOT EXISTS idx_events_status ON events(status);

CREATE TABLE IF NOT EXISTS event_attendees (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    event_id INTEGER NOT NULL REFERENCES events(id) ON DELETE CASCADE,
    name TEXT DEFAULT NULL,
    email TEXT NOT NULL,
    role TEXT NOT NULL DEFAULT 'required' CHECK (role IN ('organizer','required','optional')),
    rsvp_status TEXT NOT NULL DEFAULT 'needs_action' CHECK (rsvp_status IN ('needs_action','accepted','declined','tentative')),
    crm_contact_ref TEXT DEFAULT NULL,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_event_attendees_event ON event_attendees(event_id);
CREATE INDEX IF NOT EXISTS idx_event_attendees_email ON event_attendees(email);

CREATE TABLE IF NOT EXISTS availability_schedules (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    timezone TEXT NOT NULL DEFAULT 'America/Chicago',
    rules_json TEXT NOT NULL DEFAULT '{}',
    overrides_json TEXT NOT NULL DEFAULT '[]',
    is_default INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_schedules_owner ON availability_schedules(owner_user_id);

CREATE TABLE IF NOT EXISTS agent_policies (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    agent_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    calendar_id INTEGER DEFAULT NULL REFERENCES calendars(id) ON DELETE CASCADE,
    permission_level TEXT NOT NULL CHECK (permission_level IN ('freebusy_only','read_details','propose_hold','book_within_rules','full_manage')),
    max_duration_minutes INTEGER NOT NULL DEFAULT 60,
    min_notice_minutes INTEGER NOT NULL DEFAULT 60,
    max_advance_days INTEGER NOT NULL DEFAULT 30,
    allowed_schedule_id INTEGER DEFAULT NULL REFERENCES availability_schedules(id) ON DELETE SET NULL,
    hold_ttl_minutes INTEGER NOT NULL DEFAULT 1440,
    allow_double_book INTEGER NOT NULL DEFAULT 0,
    auto_confirm_max_attendees INTEGER NOT NULL DEFAULT 5,
    allowed_source_types_json TEXT NOT NULL DEFAULT '[]',
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_agent_policies_agent ON agent_policies(agent_user_id);
CREATE INDEX IF NOT EXISTS idx_agent_policies_owner ON agent_policies(owner_user_id);

CREATE TABLE IF NOT EXISTS proposals (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    calendar_id INTEGER NOT NULL REFERENCES calendars(id) ON DELETE CASCADE,
    proposed_by_user_id INTEGER NOT NULL REFERENCES users(id),
    action TEXT NOT NULL CHECK (action IN ('create','reschedule','cancel')),
    target_event_id INTEGER DEFAULT NULL REFERENCES events(id) ON DELETE SET NULL,
    hold_event_id INTEGER DEFAULT NULL REFERENCES events(id) ON DELETE SET NULL,
    payload_json TEXT NOT NULL DEFAULT '{}',
    source_type TEXT NOT NULL DEFAULT 'agent',
    source_ref TEXT DEFAULT NULL,
    source_url TEXT DEFAULT NULL,
    status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected','expired','withdrawn')),
    expires_at TEXT DEFAULT NULL,
    decided_by_user_id INTEGER DEFAULT NULL REFERENCES users(id),
    decided_at TEXT DEFAULT NULL,
    decision_note TEXT DEFAULT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_proposals_status ON proposals(status, expires_at);
CREATE INDEX IF NOT EXISTS idx_proposals_calendar ON proposals(calendar_id);

CREATE TABLE IF NOT EXISTS booking_types (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    calendar_id INTEGER NOT NULL REFERENCES calendars(id) ON DELETE CASCADE,
    schedule_id INTEGER DEFAULT NULL REFERENCES availability_schedules(id) ON DELETE SET NULL,
    slug TEXT NOT NULL UNIQUE,
    title TEXT NOT NULL,
    description TEXT DEFAULT NULL,
    duration_minutes INTEGER NOT NULL DEFAULT 30,
    buffer_before_minutes INTEGER NOT NULL DEFAULT 0,
    buffer_after_minutes INTEGER NOT NULL DEFAULT 0,
    min_notice_minutes INTEGER NOT NULL DEFAULT 60,
    max_advance_days INTEGER NOT NULL DEFAULT 30,
    location_text TEXT DEFAULT NULL,
    meeting_url_template TEXT DEFAULT NULL,
    requires_approval INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_booking_types_owner ON booking_types(owner_user_id);

CREATE TABLE IF NOT EXISTS external_feeds (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    url_ciphertext TEXT NOT NULL,
    url_masked TEXT NOT NULL,
    include_in_freebusy INTEGER NOT NULL DEFAULT 1,
    show_titles_to_owner INTEGER NOT NULL DEFAULT 1,
    poll_interval_minutes INTEGER NOT NULL DEFAULT 15,
    etag TEXT DEFAULT NULL,
    last_modified TEXT DEFAULT NULL,
    last_synced_at TEXT DEFAULT NULL,
    last_status TEXT NOT NULL DEFAULT 'never',
    last_error TEXT DEFAULT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_external_feeds_owner ON external_feeds(owner_user_id);

CREATE TABLE IF NOT EXISTS external_busy_blocks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    feed_id INTEGER NOT NULL REFERENCES external_feeds(id) ON DELETE CASCADE,
    event_uid TEXT NOT NULL,
    starts_at TEXT NOT NULL,
    ends_at TEXT NOT NULL,
    summary TEXT DEFAULT NULL,
    transparency TEXT NOT NULL DEFAULT 'opaque',
    synced_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_busy_blocks_feed ON external_busy_blocks(feed_id);
CREATE INDEX IF NOT EXISTS idx_busy_blocks_range ON external_busy_blocks(starts_at, ends_at);

CREATE TABLE IF NOT EXISTS outbox_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    event_type TEXT NOT NULL,
    payload_json TEXT NOT NULL DEFAULT '{}',
    ics_payload TEXT DEFAULT NULL,
    status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','delivered','failed','acked')),
    attempts INTEGER NOT NULL DEFAULT 0,
    next_attempt_at TEXT DEFAULT NULL,
    acked_by_user_id INTEGER DEFAULT NULL REFERENCES users(id),
    acked_at TEXT DEFAULT NULL,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_outbox_status ON outbox_events(status, next_attempt_at);

CREATE TABLE IF NOT EXISTS webhooks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    url TEXT NOT NULL,
    secret_ciphertext TEXT NOT NULL,
    event_types_json TEXT NOT NULL DEFAULT '[]',
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_webhooks_owner ON webhooks(owner_user_id);

CREATE TABLE IF NOT EXISTS audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    actor_user_id INTEGER DEFAULT NULL REFERENCES users(id) ON DELETE SET NULL,
    action TEXT NOT NULL,
    entity_type TEXT NOT NULL,
    entity_id TEXT DEFAULT NULL,
    details_json TEXT NOT NULL DEFAULT '{}',
    ip_address TEXT DEFAULT NULL,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_audit_entity ON audit_logs(entity_type, entity_id);
CREATE INDEX IF NOT EXISTS idx_audit_created ON audit_logs(created_at);

CREATE TABLE IF NOT EXISTS app_settings (
    key TEXT PRIMARY KEY,
    value TEXT,
    updated_by_user_id INTEGER DEFAULT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS rate_limits (
    bucket_key TEXT PRIMARY KEY,
    window_start INTEGER NOT NULL,
    count INTEGER NOT NULL
);
