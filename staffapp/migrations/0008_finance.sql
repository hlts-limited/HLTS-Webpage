-- Finance on top of the books: clients, invoices and their payments (receipts), the public
-- pay link, expense claims, and monthly budgets. Amounts are whole kobo. Every money step posts
-- a journal (acct_entries); nothing is deleted, mistakes are voided with a reversing entry.

-- Who we invoice: schools and individual clients. The Clients (CRM) stage builds on this table.
CREATE TABLE clients (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    kind VARCHAR(16) NOT NULL DEFAULT 'school',    -- school, individual
    name VARCHAR(160) NOT NULL,
    contact_person VARCHAR(120) NULL,
    email VARCHAR(191) NULL,
    phone VARCHAR(40) NULL,
    address VARCHAR(300) NULL,
    notes VARCHAR(500) NULL,
    active INTEGER NOT NULL DEFAULT 1,
    created_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE INDEX clients_name_idx ON clients (name);

-- A draft has no number and isn't in the books. Issuing gives it the next number and posts it.
CREATE TABLE invoices (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    number VARCHAR(20) NULL,
    client_id VARCHAR(64) NOT NULL,
    client_name VARCHAR(160) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'draft',   -- draft, issued, void
    issue_date DATE NOT NULL,
    due_date DATE NOT NULL,
    vat_bp INTEGER NOT NULL DEFAULT 0,             -- VAT in hundredths of a per cent (750 = 7.5%)
    subtotal_kobo BIGINT NOT NULL DEFAULT 0,
    vat_kobo BIGINT NOT NULL DEFAULT 0,
    total_kobo BIGINT NOT NULL DEFAULT 0,
    paid_kobo BIGINT NOT NULL DEFAULT 0,           -- settled so far (money received plus tax withheld)
    notes VARCHAR(500) NULL,
    pay_token VARCHAR(40) NULL,
    sent_at DATETIME NULL,
    entry_id INTEGER NULL,
    void_entry_id INTEGER NULL,
    void_reason VARCHAR(300) NULL,
    voided_by VARCHAR(64) NULL,
    voided_at DATETIME NULL,
    settled_at DATETIME NULL,                      -- paid in full or voided (pay link stops 90 days later)
    overdue_noted_at DATETIME NULL,                -- Finance and the CEO were told it's overdue
    reminded_soon_at DATETIME NULL,                -- "due in a week" email to the client
    reminded_late_at DATETIME NULL,                -- "overdue" email to the client
    created_by VARCHAR(64) NULL,
    issued_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    deleted_at DATETIME NULL                       -- only drafts are ever removed
);
CREATE UNIQUE INDEX invoices_number_uq ON invoices (number);
CREATE UNIQUE INDEX invoices_token_uq ON invoices (pay_token);
CREATE INDEX invoices_client_idx ON invoices (client_id, status);
CREATE INDEX invoices_due_idx ON invoices (status, due_date);

CREATE TABLE invoice_lines (
    id INTEGER NOT NULL PRIMARY KEY AUTO_INCREMENT,
    invoice_id VARCHAR(64) NOT NULL,
    line_no INTEGER NOT NULL,
    description VARCHAR(200) NOT NULL,
    quantity INTEGER NOT NULL DEFAULT 1,
    unit_kobo BIGINT NOT NULL,
    amount_kobo BIGINT NOT NULL,
    account_id VARCHAR(64) NOT NULL                -- the income account it's earned in
);
CREATE INDEX invoice_lines_invoice_idx ON invoice_lines (invoice_id);

-- Money received against an invoice. Each one has a receipt number and its own journal.
CREATE TABLE invoice_payments (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    number VARCHAR(20) NOT NULL,
    invoice_id VARCHAR(64) NOT NULL,
    paid_on DATE NOT NULL,
    amount_kobo BIGINT NOT NULL,                   -- money that arrived (before Paystack's fee)
    wht_kobo BIGINT NOT NULL DEFAULT 0,            -- tax the client withheld and paid to FIRS for us
    fee_kobo BIGINT NOT NULL DEFAULT 0,            -- Paystack's fee
    excess_kobo BIGINT NOT NULL DEFAULT 0,         -- paid above the balance (held as fees paid in advance)
    method VARCHAR(24) NOT NULL,                   -- transfer, cash, cheque, pos, paystack
    account_id VARCHAR(64) NOT NULL,               -- where the money went
    reference VARCHAR(100) NULL,
    paystack_reference VARCHAR(100) NULL,
    entry_id INTEGER NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'posted',  -- posted, void
    void_reason VARCHAR(300) NULL,
    void_entry_id INTEGER NULL,
    voided_by VARCHAR(64) NULL,
    voided_at DATETIME NULL,
    created_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX invoice_payments_number_uq ON invoice_payments (number);
CREATE UNIQUE INDEX invoice_payments_paystack_uq ON invoice_payments (paystack_reference);
CREATE INDEX invoice_payments_invoice_idx ON invoice_payments (invoice_id);

-- Online payments started from a pay link, so a Paystack reference always maps back to its
-- invoice and the amount asked for (Paystack's own answer is still what gets recorded).
CREATE TABLE invoice_checkouts (
    reference VARCHAR(100) NOT NULL PRIMARY KEY,
    invoice_id VARCHAR(64) NOT NULL,
    amount_kobo BIGINT NOT NULL,
    email VARCHAR(191) NOT NULL,
    created_at DATETIME NOT NULL
);
CREATE INDEX invoice_checkouts_invoice_idx ON invoice_checkouts (invoice_id);

-- Spending requests (expense vouchers). Anyone asks; someone else approves; Finance pays.
CREATE TABLE expense_claims (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    number VARCHAR(20) NOT NULL,
    requested_by VARCHAR(64) NOT NULL,
    title VARCHAR(160) NOT NULL,
    details VARCHAR(1000) NULL,
    account_id VARCHAR(64) NOT NULL,               -- the expense account it's charged to
    amount_kobo BIGINT NOT NULL,
    payee VARCHAR(160) NULL,                       -- who gets the money (blank: the person asking)
    spent_on DATE NULL,                            -- already spent on this date (a refund), or blank
    status VARCHAR(16) NOT NULL DEFAULT 'pending', -- pending, approved, declined, paid, cancelled
    needs_ceo INTEGER NOT NULL DEFAULT 0,
    decided_by VARCHAR(64) NULL,
    decided_at DATETIME NULL,
    decision_note VARCHAR(300) NULL,
    paid_from VARCHAR(64) NULL,
    paid_on DATE NULL,
    paid_reference VARCHAR(100) NULL,
    paid_by VARCHAR(64) NULL,
    entry_id INTEGER NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX expense_claims_number_uq ON expense_claims (number);
CREATE INDEX expense_claims_status_idx ON expense_claims (status, created_at);
CREATE INDEX expense_claims_user_idx ON expense_claims (requested_by);

CREATE TABLE expense_files (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    claim_id VARCHAR(64) NOT NULL,
    original_name VARCHAR(191) NOT NULL,
    stored_name VARCHAR(100) NOT NULL,
    content_type VARCHAR(100) NOT NULL,
    size_bytes INTEGER NOT NULL,
    uploaded_by VARCHAR(64) NOT NULL,
    created_at DATETIME NOT NULL
);
CREATE INDEX expense_files_claim_idx ON expense_files (claim_id);

-- One month's budget: an amount per expense account. Draft, then submitted, then approved by
-- the CEO. Approved top-ups are the only way an approved budget changes.
CREATE TABLE budget_plans (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    period CHAR(7) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'draft',   -- draft, submitted, approved
    comment VARCHAR(500) NULL,                     -- why the CEO sent it back
    submitted_by VARCHAR(64) NULL,
    submitted_at DATETIME NULL,
    approved_by VARCHAR(64) NULL,
    approved_at DATETIME NULL,
    review_note VARCHAR(2000) NULL,
    reviewed_by VARCHAR(64) NULL,
    closed_by VARCHAR(64) NULL,
    closed_at DATETIME NULL,
    created_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX budget_plans_period_uq ON budget_plans (period);

CREATE TABLE budget_lines (
    id INTEGER NOT NULL PRIMARY KEY AUTO_INCREMENT,
    plan_id VARCHAR(64) NOT NULL,
    account_id VARCHAR(64) NOT NULL,
    amount_kobo BIGINT NOT NULL DEFAULT 0,
    warned_at DATETIME NULL,                       -- the 80% alert went out
    over_at DATETIME NULL                          -- the 100% alert went out
);
CREATE UNIQUE INDEX budget_lines_uq ON budget_lines (plan_id, account_id);

CREATE TABLE budget_topups (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    plan_id VARCHAR(64) NOT NULL,
    account_id VARCHAR(64) NOT NULL,
    amount_kobo BIGINT NOT NULL,
    reason VARCHAR(500) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'pending', -- pending, approved, declined
    requested_by VARCHAR(64) NOT NULL,
    decided_by VARCHAR(64) NULL,
    decided_at DATETIME NULL,
    decision_note VARCHAR(500) NULL,
    created_at DATETIME NOT NULL
);
CREATE INDEX budget_topups_plan_idx ON budget_topups (plan_id, status);
