-- Stage 9c: reviews of teaching records, weekly school summaries, spot checks,
-- head-teacher confirmations and monthly KPI scores.

-- Record review chain: supervisor within 2 working days, then Ops within 3.
-- status: submitted (with the supervisor), checked (with Ops), approved, returned (back to the
-- teacher), escalated (with the CEO), failed (the CEO upheld a problem).
ALTER TABLE teaching_records ADD COLUMN sup_due DATE NULL;
ALTER TABLE teaching_records ADD COLUMN sup_by VARCHAR(64) NULL;
ALTER TABLE teaching_records ADD COLUMN sup_at DATETIME NULL;
ALTER TABLE teaching_records ADD COLUMN sup_reminded INTEGER NOT NULL DEFAULT 0;
ALTER TABLE teaching_records ADD COLUMN ops_due DATE NULL;
ALTER TABLE teaching_records ADD COLUMN ops_by VARCHAR(64) NULL;
ALTER TABLE teaching_records ADD COLUMN ops_at DATETIME NULL;
ALTER TABLE teaching_records ADD COLUMN returns INTEGER NOT NULL DEFAULT 0;
ALTER TABLE teaching_records ADD COLUMN escalation_note VARCHAR(1000) NULL;
CREATE INDEX teaching_records_status_idx ON teaching_records (status);

-- A supervisor's weekly summary of a school: built from the records, plus their concerns.
CREATE TABLE school_weeks (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    client_id VARCHAR(64) NOT NULL,
    week_start DATE NOT NULL,
    concerns TEXT NULL,
    late INTEGER NOT NULL DEFAULT 0,
    filed_by VARCHAR(64) NOT NULL,
    filed_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX school_weeks_uq ON school_weeks (client_id, week_start);

-- One unannounced Ops visit a month, to a school the app picks (riskier schools more likely).
CREATE TABLE spot_checks (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    period CHAR(7) NOT NULL,
    client_id VARCHAR(64) NOT NULL,
    chosen_at DATETIME NOT NULL,
    chosen_note VARCHAR(300) NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'open',   -- open, done
    visit_date DATE NULL,
    note TEXT NULL,
    done_by VARCHAR(64) NULL,
    done_at DATETIME NULL
);
CREATE UNIQUE INDEX spot_checks_period_uq ON spot_checks (period);

-- What Ops found for each teacher at the visit.
CREATE TABLE spot_check_people (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    check_id VARCHAR(64) NOT NULL,
    employee_id VARCHAR(64) NOT NULL,
    ok INTEGER NOT NULL,
    note VARCHAR(500) NULL
);
CREATE INDEX spot_check_people_check_idx ON spot_check_people (check_id);

-- The head teacher's monthly yes/no, answered through a link (no sign-in).
CREATE TABLE school_confirmations (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    client_id VARCHAR(64) NOT NULL,
    period CHAR(7) NOT NULL,
    token VARCHAR(40) NOT NULL,
    created_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    answer VARCHAR(3) NULL,                       -- yes, no
    answered_name VARCHAR(120) NULL,
    comment VARCHAR(1000) NULL,
    answered_at DATETIME NULL,
    answered_ip VARCHAR(45) NULL
);
CREATE UNIQUE INDEX school_confirmations_uq ON school_confirmations (client_id, period);
CREATE UNIQUE INDEX school_confirmations_token_uq ON school_confirmations (token);

-- A month's KPI once it closes (on the 8th of the next month); payroll uses these.
CREATE TABLE kpi_scores (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    employee_id VARCHAR(64) NOT NULL,
    period CHAR(7) NOT NULL,
    kind VARCHAR(12) NOT NULL,                    -- teacher, supervisor
    score_x10 INTEGER NOT NULL,                   -- 87.5% is 875
    parts TEXT NOT NULL,                          -- JSON breakdown
    fine_kobo INTEGER NOT NULL DEFAULT 0,
    bonus_eligible INTEGER NOT NULL DEFAULT 0,
    closed_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX kpi_scores_uq ON kpi_scores (employee_id, period);
CREATE INDEX kpi_scores_period_idx ON kpi_scores (period);
