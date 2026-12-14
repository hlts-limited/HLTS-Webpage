-- Double-entry accounting. Amounts are whole kobo. Entries are never deleted: mistakes are
-- corrected with a reversing entry. Other modules (payroll, invoices, expenses) post here too.

CREATE TABLE acct_accounts (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    code VARCHAR(16) NOT NULL,
    name VARCHAR(120) NOT NULL,
    type VARCHAR(16) NOT NULL,          -- asset, liability, equity, income, expense
    subtype VARCHAR(24) NOT NULL DEFAULT 'other',
    system_key VARCHAR(40) NULL,        -- fixed handle other modules post to (name/code can change)
    description VARCHAR(300) NULL,
    active INTEGER NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX acct_accounts_code_uq ON acct_accounts (code);
CREATE UNIQUE INDEX acct_accounts_key_uq ON acct_accounts (system_key);

CREATE TABLE acct_entries (
    id INTEGER NOT NULL PRIMARY KEY AUTO_INCREMENT,
    number VARCHAR(16) NOT NULL,
    entry_date DATE NOT NULL,
    memo VARCHAR(300) NOT NULL,
    source VARCHAR(24) NOT NULL DEFAULT 'manual',   -- manual, opening, reversal, depreciation, bank, payroll, invoice, ...
    source_ref VARCHAR(64) NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'posted',   -- pending (waiting for a second person), posted, rejected
    total_kobo BIGINT NOT NULL,
    created_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    approved_by VARCHAR(64) NULL,
    approved_at DATETIME NULL,
    rejected_reason VARCHAR(300) NULL,
    reverses_id INTEGER NULL,
    reversed_by_id INTEGER NULL
);
CREATE UNIQUE INDEX acct_entries_number_uq ON acct_entries (number);
CREATE INDEX acct_entries_date_idx ON acct_entries (entry_date, status);
CREATE INDEX acct_entries_source_idx ON acct_entries (source, source_ref);

CREATE TABLE acct_lines (
    id INTEGER NOT NULL PRIMARY KEY AUTO_INCREMENT,
    entry_id INTEGER NOT NULL,
    line_no INTEGER NOT NULL,
    account_id VARCHAR(64) NOT NULL,
    debit_kobo BIGINT NOT NULL DEFAULT 0,
    credit_kobo BIGINT NOT NULL DEFAULT 0,
    description VARCHAR(300) NULL
);
CREATE INDEX acct_lines_entry_idx ON acct_lines (entry_id);
CREATE INDEX acct_lines_account_idx ON acct_lines (account_id);

CREATE TABLE acct_attachments (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    entry_id INTEGER NOT NULL,
    original_name VARCHAR(191) NOT NULL,
    stored_name VARCHAR(100) NOT NULL,
    content_type VARCHAR(100) NOT NULL,
    size_bytes INTEGER NOT NULL,
    uploaded_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL
);
CREATE INDEX acct_attachments_entry_idx ON acct_attachments (entry_id);

-- Closed months: nothing can be posted dated inside one.
CREATE TABLE acct_periods (
    month CHAR(7) NOT NULL PRIMARY KEY,     -- 2027-01
    closed_at DATETIME NOT NULL,
    closed_by VARCHAR(64) NOT NULL
);

-- Bank statements brought in for reconciliation.
CREATE TABLE acct_bank_imports (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    account_id VARCHAR(64) NOT NULL,
    file_name VARCHAR(191) NOT NULL,
    rows_added INTEGER NOT NULL,
    rows_skipped INTEGER NOT NULL,
    imported_by VARCHAR(64) NOT NULL,
    created_at DATETIME NOT NULL
);
CREATE TABLE acct_bank_lines (
    id INTEGER NOT NULL PRIMARY KEY AUTO_INCREMENT,
    account_id VARCHAR(64) NOT NULL,
    import_id VARCHAR(64) NOT NULL,
    line_date DATE NOT NULL,
    description VARCHAR(300) NOT NULL,
    reference VARCHAR(100) NULL,
    amount_kobo BIGINT NOT NULL,            -- money in is positive, money out negative
    fingerprint CHAR(64) NOT NULL,          -- so the same statement line isn't imported twice
    matched_line_id INTEGER NULL,           -- the ledger line it matches
    matched_by VARCHAR(64) NULL,
    matched_at DATETIME NULL
);
CREATE UNIQUE INDEX acct_bank_lines_fp_uq ON acct_bank_lines (account_id, fingerprint);
CREATE INDEX acct_bank_lines_match_idx ON acct_bank_lines (account_id, matched_line_id);
CREATE UNIQUE INDEX acct_bank_lines_ledger_uq ON acct_bank_lines (matched_line_id);

-- Fixed assets, depreciated straight-line each month.
CREATE TABLE acct_assets (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    name VARCHAR(160) NOT NULL,
    account_id VARCHAR(64) NOT NULL,        -- the asset account (e.g. Computers and equipment)
    cost_kobo BIGINT NOT NULL,
    salvage_kobo BIGINT NOT NULL DEFAULT 0,
    opening_depreciation_kobo BIGINT NOT NULL DEFAULT 0,   -- charged before the books start
    bought_on DATE NOT NULL,
    life_months INTEGER NOT NULL,
    purchase_entry_id INTEGER NULL,
    disposed_on DATE NULL,
    notes VARCHAR(300) NULL,
    created_by VARCHAR(64) NOT NULL,
    created_at DATETIME NOT NULL
);
CREATE TABLE acct_depreciation (
    asset_id VARCHAR(64) NOT NULL,
    month CHAR(7) NOT NULL,
    amount_kobo BIGINT NOT NULL,
    entry_id INTEGER NOT NULL,
    PRIMARY KEY (asset_id, month)
);
