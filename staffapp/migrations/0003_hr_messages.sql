-- HR (staff records, documents, salary accounts), notifications and Messages.
-- Ids are text so the current app's ids can be copied as they are (Stage 10).

CREATE TABLE departments (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    code VARCHAR(20) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX departments_name_uq ON departments (name);

-- Offices and their clock-in areas; screens come with attendance (Stage 9).
CREATE TABLE offices (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    latitude DOUBLE NULL,
    longitude DOUBLE NULL,
    radius_meters INTEGER NOT NULL DEFAULT 100,
    allowed_ips VARCHAR(255) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);

CREATE TABLE employees (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    -- Staff code shown to people, e.g. HLTS-002.
    employee_code VARCHAR(32) NOT NULL,
    user_id VARCHAR(64) NULL,
    full_name VARCHAR(191) NOT NULL,
    email VARCHAR(191) NULL,
    phone VARCHAR(40) NULL,
    department VARCHAR(120) NULL,
    position VARCHAR(120) NULL,
    office_role VARCHAR(32) NOT NULL DEFAULT 'staff',
    office_id VARCHAR(64) NULL,
    -- Monthly gross in kobo.
    salary_kobo BIGINT NOT NULL DEFAULT 0,
    -- Salary account, encrypted. Only changed by Finance approving a request.
    bank_name_enc TEXT NULL,
    bank_account_enc TEXT NULL,
    bank_account_name_enc TEXT NULL,
    bank_code VARCHAR(10) NULL,
    bank_last4 CHAR(4) NULL,
    bank_verified_at DATETIME NULL,
    paystack_recipient_code VARCHAR(64) NULL,
    paystack_recipient_for VARCHAR(128) NULL,
    hire_date DATE NULL,
    exit_date DATE NULL,
    -- resigned_notice | resigned_no_notice | dismissed
    exit_type VARCHAR(32) NULL,
    active INTEGER NOT NULL DEFAULT 1,
    notes TEXT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    deleted_at DATETIME NULL
);
CREATE UNIQUE INDEX employees_code_uq ON employees (employee_code);
CREATE INDEX employees_user_idx ON employees (user_id);

-- Files live in storage/staff-files (never served directly); only the stored name is kept here.
CREATE TABLE employee_documents (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    employee_id VARCHAR(64) NOT NULL,
    title VARCHAR(191) NOT NULL,
    -- cv | valid_id | guarantor_form | contact_form | certificate | contract | other
    kind VARCHAR(32) NOT NULL,
    stored_name VARCHAR(100) NOT NULL,
    content_type VARCHAR(100) NULL,
    size_bytes INTEGER NULL,
    expires_on DATE NULL,
    -- pending | approved | rejected
    status VARCHAR(16) NOT NULL DEFAULT 'pending',
    review_note VARCHAR(300) NULL,
    reviewed_by VARCHAR(64) NULL,
    reviewed_at DATETIME NULL,
    uploaded_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    deleted_at DATETIME NULL
);
CREATE INDEX employee_documents_emp_idx ON employee_documents (employee_id);

-- A staff member's new salary account waits here until Finance verifies it (never their own).
CREATE TABLE bank_change_requests (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    employee_id VARCHAR(64) NOT NULL,
    bank_code VARCHAR(10) NULL,
    bank_name_enc TEXT NOT NULL,
    account_number_enc TEXT NOT NULL,
    account_name_enc TEXT NOT NULL,
    last4 CHAR(4) NOT NULL,
    check_digit_ok INTEGER NULL,
    name_matches INTEGER NULL,
    -- pending | approved | rejected | cancelled
    status VARCHAR(16) NOT NULL DEFAULT 'pending',
    requested_by VARCHAR(64) NULL,
    reviewed_by VARCHAR(64) NULL,
    reviewed_at DATETIME NULL,
    review_note VARCHAR(300) NULL,
    created_at DATETIME NOT NULL
);
CREATE INDEX bank_change_emp_idx ON bank_change_requests (employee_id, status);

CREATE TABLE notifications (
    id INTEGER NOT NULL PRIMARY KEY AUTO_INCREMENT,
    user_id VARCHAR(64) NOT NULL,
    title VARCHAR(191) NOT NULL,
    body VARCHAR(500) NULL,
    href VARCHAR(255) NULL,
    read_at DATETIME NULL,
    created_at DATETIME NOT NULL
);
CREATE INDEX notifications_user_idx ON notifications (user_id, read_at);

-- A message shown once after a redirect ("Saved.").
ALTER TABLE sessions ADD COLUMN flash VARCHAR(300) NULL;

-- ---- Messages ----------------------------------------------------------------------------------

CREATE TABLE conversations (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    -- direct (two people) | group
    kind VARCHAR(10) NOT NULL,
    name VARCHAR(120) NULL,
    -- For direct chats: the two user ids sorted and joined, so each pair has one chat.
    direct_pair VARCHAR(140) NULL,
    created_by VARCHAR(64) NOT NULL,
    created_at DATETIME NOT NULL,
    last_message_at DATETIME NULL
);
CREATE UNIQUE INDEX conversations_pair_uq ON conversations (direct_pair);

CREATE TABLE conversation_members (
    conversation_id VARCHAR(64) NOT NULL,
    user_id VARCHAR(64) NOT NULL,
    is_admin INTEGER NOT NULL DEFAULT 0,
    joined_at DATETIME NOT NULL,
    -- New group members see messages from when they joined: ids above this.
    first_visible_id INTEGER NOT NULL DEFAULT 0,
    last_read_id INTEGER NOT NULL DEFAULT 0,
    left_at DATETIME NULL,
    PRIMARY KEY (conversation_id, user_id)
);
CREATE INDEX conversation_members_user_idx ON conversation_members (user_id, left_at);

CREATE TABLE messages (
    id INTEGER NOT NULL PRIMARY KEY AUTO_INCREMENT,
    conversation_id VARCHAR(64) NOT NULL,
    -- NULL for notices written by the app ("Amina added Tunde").
    sender_id VARCHAR(64) NULL,
    body TEXT NULL,
    created_at DATETIME NOT NULL,
    deleted_at DATETIME NULL
);
CREATE INDEX messages_conv_idx ON messages (conversation_id, id);

CREATE TABLE message_files (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    message_id INTEGER NOT NULL,
    original_name VARCHAR(191) NOT NULL,
    stored_name VARCHAR(100) NOT NULL,
    content_type VARCHAR(100) NOT NULL,
    size_bytes INTEGER NOT NULL,
    sha256 CHAR(64) NOT NULL
);
CREATE INDEX message_files_msg_idx ON message_files (message_id);

-- The CEO opening a chat during a formal investigation: reason kept, the chat is told.
CREATE TABLE investigation_access (
    id INTEGER NOT NULL PRIMARY KEY AUTO_INCREMENT,
    conversation_id VARCHAR(64) NOT NULL,
    user_id VARCHAR(64) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    opened_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL
);
CREATE INDEX investigation_access_idx ON investigation_access (conversation_id, user_id);
