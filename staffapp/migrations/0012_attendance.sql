-- Attendance (Stage 9a): postings of staff to schools, clock-in and clock-out (with an optional
-- location check at the school or office), the daily register, leave requests and public holidays.
-- Late and absent days for payroll now come from here instead of being typed in.

-- Where a school is, for the clock-in check, and the supervisor who looks after it.
ALTER TABLE clients ADD COLUMN latitude DOUBLE NULL;
ALTER TABLE clients ADD COLUMN longitude DOUBLE NULL;
ALTER TABLE clients ADD COLUMN radius_meters INTEGER NOT NULL DEFAULT 150;
ALTER TABLE clients ADD COLUMN supervisor_user_id VARCHAR(64) NULL;

-- Extra places a school works from (e.g. a second campus). Staff posted there can clock in at any.
CREATE TABLE client_locations (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    client_id VARCHAR(64) NOT NULL,
    name VARCHAR(120) NOT NULL,
    latitude DOUBLE NOT NULL,
    longitude DOUBLE NOT NULL,
    radius_meters INTEGER NOT NULL DEFAULT 150,
    created_at DATETIME NOT NULL
);
CREATE INDEX client_locations_client_idx ON client_locations (client_id);

-- A staff member's posting to a school. Ended, never overwritten, so the history stays.
CREATE TABLE postings (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    legacy_id VARCHAR(64) NULL,
    employee_id VARCHAR(64) NOT NULL,
    client_id VARCHAR(64) NOT NULL,
    role VARCHAR(24) NOT NULL DEFAULT 'ict_teacher',    -- ict_teacher, technician, lab_assistant, supervisor, other
    days VARCHAR(40) NOT NULL DEFAULT 'mon,tue,wed,thu,fri',
    start_date DATE NOT NULL,
    end_date DATE NULL,
    note VARCHAR(300) NULL,
    end_reason VARCHAR(300) NULL,
    created_by VARCHAR(64) NULL,
    ended_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE INDEX postings_employee_idx ON postings (employee_id);
CREATE INDEX postings_client_idx ON postings (client_id);

-- One row per person per working day.
CREATE TABLE attendance (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    legacy_id VARCHAR(64) NULL,
    employee_id VARCHAR(64) NOT NULL,
    work_date DATE NOT NULL,
    clock_in DATETIME NULL,                     -- UTC
    clock_out DATETIME NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'present',  -- present, late, absent, leave, excused, holiday
    latitude DOUBLE NULL,
    longitude DOUBLE NULL,
    accuracy_meters INTEGER NULL,
    distance_meters INTEGER NULL,
    site_name VARCHAR(200) NULL,
    geo_flag VARCHAR(300) NULL,                 -- why the location looks suspicious
    ip_address VARCHAR(64) NULL,
    note VARCHAR(300) NULL,
    recorded_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX attendance_employee_date_uq ON attendance (employee_id, work_date);
CREATE INDEX attendance_date_idx ON attendance (work_date);

-- Clock-ins refused by the location check, with where the phone said it was.
CREATE TABLE clock_attempts (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    employee_id VARCHAR(64) NOT NULL,
    at DATETIME NOT NULL,
    latitude DOUBLE NULL,
    longitude DOUBLE NULL,
    accuracy_meters INTEGER NULL,
    site_name VARCHAR(200) NULL,
    distance_meters INTEGER NULL,
    reason VARCHAR(300) NOT NULL
);
CREATE INDEX clock_attempts_at_idx ON clock_attempts (at);

CREATE TABLE holidays (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    holiday_date DATE NOT NULL,
    name VARCHAR(120) NOT NULL,
    created_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX holidays_date_uq ON holidays (holiday_date);

CREATE TABLE leave_types (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    name VARCHAR(80) NOT NULL,
    days_a_year INTEGER NOT NULL DEFAULT 0,     -- 0 = no yearly limit
    paid INTEGER NOT NULL DEFAULT 1,
    needs_document INTEGER NOT NULL DEFAULT 0,  -- e.g. a sick note
    active INTEGER NOT NULL DEFAULT 1,
    sort INTEGER NOT NULL DEFAULT 0
);
CREATE UNIQUE INDEX leave_types_name_uq ON leave_types (name);
INSERT INTO leave_types (id, name, days_a_year, paid, needs_document, active, sort) VALUES ('annual', 'Annual leave', 20, 1, 0, 1, 1);
INSERT INTO leave_types (id, name, days_a_year, paid, needs_document, active, sort) VALUES ('sick', 'Sick leave', 12, 1, 1, 1, 2);
INSERT INTO leave_types (id, name, days_a_year, paid, needs_document, active, sort) VALUES ('compassionate', 'Compassionate leave', 5, 1, 0, 1, 3);
INSERT INTO leave_types (id, name, days_a_year, paid, needs_document, active, sort) VALUES ('maternity', 'Maternity leave', 84, 1, 1, 1, 4);
INSERT INTO leave_types (id, name, days_a_year, paid, needs_document, active, sort) VALUES ('paternity', 'Paternity leave', 10, 1, 0, 1, 5);
INSERT INTO leave_types (id, name, days_a_year, paid, needs_document, active, sort) VALUES ('unpaid', 'Unpaid leave', 0, 0, 0, 1, 6);

CREATE TABLE leave_requests (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    legacy_id VARCHAR(64) NULL,
    employee_id VARCHAR(64) NOT NULL,
    leave_type_id VARCHAR(64) NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    days INTEGER NOT NULL,                      -- working days (weekdays, not holidays)
    reason VARCHAR(600) NULL,
    document_stored VARCHAR(80) NULL,           -- a sick note or similar (photo or PDF)
    document_name VARCHAR(160) NULL,
    document_type VARCHAR(80) NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'pending',  -- pending, approved, declined, cancelled
    decided_by VARCHAR(64) NULL,
    decided_at DATETIME NULL,
    decision_note VARCHAR(300) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE INDEX leave_requests_employee_idx ON leave_requests (employee_id, status);
CREATE INDEX leave_requests_dates_idx ON leave_requests (start_date, end_date);
