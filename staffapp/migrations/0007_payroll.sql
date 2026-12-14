-- Stage 4: payroll. Money is in kobo. Rates live in settings ('payroll') and are copied onto each run.

-- Per-person payroll details (salary itself stays on employees.salary_kobo).
CREATE TABLE payroll_profiles (
    employee_id VARCHAR(64) NOT NULL PRIMARY KEY,
    on_payroll INTEGER NOT NULL DEFAULT 1,
    tin VARCHAR(32) NULL,
    rsa_pin VARCHAR(32) NULL,
    pfa VARCHAR(120) NULL,
    annual_rent_kobo BIGINT NOT NULL DEFAULT 0,
    -- JSON {component key: monthly kobo}; used only when it adds up to the salary.
    components TEXT NULL,
    -- JSON {pension|nhf|nhis|paye: reason} for items switched off for this person.
    switched_off TEXT NULL,
    updated_by VARCHAR(64) NULL,
    updated_at DATETIME NOT NULL
);

CREATE TABLE payroll_runs (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    period CHAR(7) NOT NULL,
    -- draft, statutory_reviewed, tax_reviewed, defaults_reviewed, approved, paid, locked
    status VARCHAR(24) NOT NULL DEFAULT 'draft',
    rates TEXT NULL,
    preparer_ids TEXT NULL,
    statutory_calc_at DATETIME NULL,
    statutory_by VARCHAR(64) NULL,
    statutory_at DATETIME NULL,
    tax_calc_at DATETIME NULL,
    tax_by VARCHAR(64) NULL,
    tax_at DATETIME NULL,
    defaults_calc_at DATETIME NULL,
    defaults_by VARCHAR(64) NULL,
    defaults_at DATETIME NULL,
    approved_by VARCHAR(64) NULL,
    approved_at DATETIME NULL,
    sent_back_note VARCHAR(400) NULL,
    paid_at DATETIME NULL,
    locked_at DATETIME NULL,
    journal_id INTEGER NULL,
    journal_note VARCHAR(300) NULL,
    created_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX payroll_runs_period_uq ON payroll_runs (period);

CREATE TABLE payroll_items (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    run_id VARCHAR(64) NOT NULL,
    employee_id VARCHAR(64) NOT NULL,
    gross_kobo BIGINT NOT NULL DEFAULT 0,
    pension_kobo BIGINT NOT NULL DEFAULT 0,
    nhf_kobo BIGINT NOT NULL DEFAULT 0,
    nhis_kobo BIGINT NOT NULL DEFAULT 0,
    employer_pension_kobo BIGINT NOT NULL DEFAULT 0,
    nsitf_kobo BIGINT NOT NULL DEFAULT 0,
    itf_kobo BIGINT NOT NULL DEFAULT 0,
    tax_kobo BIGINT NOT NULL DEFAULT 0,
    penalties_kobo BIGINT NOT NULL DEFAULT 0,
    carry_forward_kobo BIGINT NOT NULL DEFAULT 0,
    loans_kobo BIGINT NOT NULL DEFAULT 0,
    bonus_kobo BIGINT NOT NULL DEFAULT 0,
    net_kobo BIGINT NOT NULL DEFAULT 0,
    held INTEGER NOT NULL DEFAULT 0,
    held_reason VARCHAR(120) NULL,
    -- JSON: component split, statutory working, penalties, bonuses and loans line by line.
    detail TEXT NULL
);
CREATE UNIQUE INDEX payroll_items_uq ON payroll_items (run_id, employee_id);
CREATE INDEX payroll_items_emp_idx ON payroll_items (employee_id);

-- Late and absent days per person per month. Typed in until attendance (Stage 9) fills them.
CREATE TABLE payroll_days (
    period CHAR(7) NOT NULL,
    employee_id VARCHAR(64) NOT NULL,
    late_days INTEGER NOT NULL DEFAULT 0,
    absent_days INTEGER NOT NULL DEFAULT 0,
    updated_by VARCHAR(64) NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (period, employee_id)
);

-- Penalties, waivers and bonuses entered for a month.
CREATE TABLE payroll_adjustments (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    period CHAR(7) NOT NULL,
    employee_id VARCHAR(64) NOT NULL,
    -- penalty, waiver, bonus
    kind VARCHAR(16) NOT NULL,
    category VARCHAR(60) NULL,
    amount_kobo BIGINT NOT NULL,
    reason VARCHAR(300) NOT NULL,
    by_id VARCHAR(64) NULL,
    created_at DATETIME NOT NULL
);
CREATE INDEX payroll_adjustments_period_idx ON payroll_adjustments (period, employee_id);

-- Staff loans and salary advances, repaid through payroll.
CREATE TABLE staff_loans (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    employee_id VARCHAR(64) NOT NULL,
    -- loan, advance
    kind VARCHAR(16) NOT NULL,
    principal_kobo BIGINT NOT NULL,
    instalment_kobo BIGINT NOT NULL,
    start_period CHAR(7) NOT NULL,
    reason VARCHAR(300) NOT NULL,
    -- pending, active, cleared, rejected, cancelled
    status VARCHAR(16) NOT NULL DEFAULT 'pending',
    paid_from VARCHAR(64) NULL,
    journal_id INTEGER NULL,
    created_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    decided_by VARCHAR(64) NULL,
    decided_at DATETIME NULL,
    decision_note VARCHAR(300) NULL
);
CREATE INDEX staff_loans_emp_idx ON staff_loans (employee_id, status);

-- What each run takes off each loan (rewritten whenever stage 3 is calculated).
CREATE TABLE payroll_loan_repayments (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    loan_id VARCHAR(64) NOT NULL,
    run_id VARCHAR(64) NOT NULL,
    item_id VARCHAR(64) NOT NULL,
    amount_kobo BIGINT NOT NULL
);
CREATE INDEX payroll_loan_rep_loan_idx ON payroll_loan_repayments (loan_id);
CREATE INDEX payroll_loan_rep_run_idx ON payroll_loan_repayments (run_id);

-- Salary payments: Paystack transfers, or paid outside the app and recorded.
CREATE TABLE salary_payments (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    item_id VARCHAR(64) NOT NULL,
    attempt INTEGER NOT NULL,
    reference VARCHAR(80) NOT NULL,
    amount_kobo BIGINT NOT NULL,
    fee_kobo BIGINT NOT NULL DEFAULT 0,
    -- pending, success, failed
    status VARCHAR(16) NOT NULL,
    -- paystack, outside
    method VARCHAR(16) NOT NULL DEFAULT 'paystack',
    mode VARCHAR(8) NULL,
    transfer_code VARCHAR(64) NULL,
    bank_reference VARCHAR(80) NULL,
    paid_from VARCHAR(64) NULL,
    fail_reason VARCHAR(300) NULL,
    journal_id INTEGER NULL,
    recorded_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX salary_payments_attempt_uq ON salary_payments (item_id, attempt);
CREATE UNIQUE INDEX salary_payments_ref_uq ON salary_payments (reference);

-- PAYE, pension, NHF, NSITF and ITF paid over for a month.
CREATE TABLE payroll_remittances (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    period CHAR(7) NOT NULL,
    kind VARCHAR(16) NOT NULL,
    amount_kobo BIGINT NOT NULL,
    paid_on DATE NOT NULL,
    paid_from VARCHAR(64) NOT NULL,
    reference VARCHAR(80) NULL,
    journal_id INTEGER NULL,
    by_id VARCHAR(64) NULL,
    created_at DATETIME NOT NULL
);
CREATE INDEX payroll_remit_period_idx ON payroll_remittances (period, kind);
