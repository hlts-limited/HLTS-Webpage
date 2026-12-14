-- Sign-in: accounts, sessions, 2-step codes and the move from the old app.
-- Ids are the current app's ids, copied as they are (Stage 10), so links between records survive.
-- Written to run on both MySQL (live) and SQLite (tests): no defaults on TEXT, booleans as 0/1.

CREATE TABLE users (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    name VARCHAR(191) NOT NULL,
    email VARCHAR(191) NOT NULL,
    -- Staff code used to sign in, lower case (e.g. "hlts-002"). NULL for accounts without one.
    username VARCHAR(64) NULL,
    display_username VARCHAR(64) NULL,
    -- argon2id hash in the standard format. NULL = invite not used yet (no password set).
    password_hash VARCHAR(255) NULL,
    role VARCHAR(32) NOT NULL,
    -- Extra roles on top of the main one, as a JSON list, e.g. ["community_leader"].
    extra_roles TEXT NULL,
    active INTEGER NOT NULL DEFAULT 1,
    must_change_password INTEGER NOT NULL DEFAULT 0,
    two_factor_enabled INTEGER NOT NULL DEFAULT 0,
    -- Only for school contacts: the one school they may see.
    school_id VARCHAR(64) NULL,
    last_login_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX users_email_uq ON users (email);
CREATE UNIQUE INDEX users_username_uq ON users (username);

-- Signed-in browsers. The cookie holds a random token; only its SHA-256 is stored here.
CREATE TABLE sessions (
    id CHAR(64) NOT NULL PRIMARY KEY,
    user_id VARCHAR(64) NOT NULL,
    created_at DATETIME NOT NULL,
    last_seen_at DATETIME NOT NULL,
    -- Ends after 30 idle minutes; activity pushes it forward.
    expires_at DATETIME NOT NULL,
    -- Last time the password or a 2-step code was checked (for sensitive actions).
    verified_at DATETIME NOT NULL,
    -- How this session started: password, handoff.
    method VARCHAR(16) NOT NULL,
    ip VARCHAR(64) NULL,
    user_agent VARCHAR(255) NULL
);
CREATE INDEX sessions_user_idx ON sessions (user_id);

-- Half-finished sign-ins: password accepted, 2-step code still to come; 2-step set-up.
CREATE TABLE auth_flows (
    id CHAR(64) NOT NULL PRIMARY KEY,
    kind VARCHAR(16) NOT NULL,
    user_id VARCHAR(64) NULL,
    challenge VARCHAR(128) NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    expires_at DATETIME NOT NULL
);

-- 2-step codes (authenticator app). The secret is encrypted; backup codes are stored hashed.
CREATE TABLE two_factor (
    user_id VARCHAR(64) NOT NULL PRIMARY KEY,
    secret_enc TEXT NOT NULL,
    backup_codes TEXT NOT NULL,
    -- The last 30-second step used, so a code can't be used twice.
    last_step INTEGER NULL,
    created_at DATETIME NOT NULL
);

-- Sessions from the old app, copied at cutover (token stored as SHA-256 only). The old address
-- swaps a still-valid one for a one-time pass, so staff arrive here already signed in.
CREATE TABLE legacy_sessions (
    token_hash CHAR(64) NOT NULL PRIMARY KEY,
    user_id VARCHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL
);

CREATE TABLE handoff_passes (
    pass_hash CHAR(64) NOT NULL PRIMARY KEY,
    user_id VARCHAR(64) NOT NULL,
    return_to VARCHAR(255) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL
);

-- Sign-in attempt counters (per person and per address), to slow down password guessing.
CREATE TABLE rate_limits (
    bucket CHAR(64) NOT NULL PRIMARY KEY,
    hits INTEGER NOT NULL,
    window_start INTEGER NOT NULL
);

CREATE TABLE audit_log (
    id INTEGER NOT NULL PRIMARY KEY AUTO_INCREMENT,
    at DATETIME NOT NULL,
    actor_id VARCHAR(64) NULL,
    action VARCHAR(64) NOT NULL,
    entity VARCHAR(32) NULL,
    entity_id VARCHAR(64) NULL,
    ip VARCHAR(64) NULL,
    detail TEXT NULL
);
CREATE INDEX audit_log_at_idx ON audit_log (at);
