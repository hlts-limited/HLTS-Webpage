-- Teaching (Stage 9b): master schemes of work, each school's classes, term dates and timetable
-- (entered by the supervisor, approved by Ops), a class's own copy of the scheme for a term, and
-- teachers' daily records (one per school per day, with a line for each class).

CREATE TABLE scheme_templates (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    legacy_id VARCHAR(64) NULL,
    title VARCHAR(120) NOT NULL,
    level VARCHAR(40) NOT NULL,                 -- e.g. JSS1, Primary 4
    subject VARCHAR(60) NOT NULL DEFAULT 'ICT',
    active INTEGER NOT NULL DEFAULT 1,
    created_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);

-- One topic in a week. Several rows can share a week (sort orders them).
CREATE TABLE scheme_items (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    template_id VARCHAR(64) NOT NULL,
    week INTEGER NOT NULL,
    sort INTEGER NOT NULL DEFAULT 0,
    topic VARCHAR(200) NOT NULL,
    subtopics TEXT NULL,                        -- one per line
    practical VARCHAR(500) NULL,
    project VARCHAR(500) NULL
);
CREATE INDEX scheme_items_template_idx ON scheme_items (template_id, week);

-- A class at a school (e.g. JSS1 Gold). level matches a scheme's level.
CREATE TABLE school_classes (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    legacy_id VARCHAR(64) NULL,
    client_id VARCHAR(64) NOT NULL,
    name VARCHAR(60) NOT NULL,
    level VARCHAR(40) NOT NULL,
    active INTEGER NOT NULL DEFAULT 1,
    created_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX school_classes_name_uq ON school_classes (client_id, name);

-- When week 1 starts at a school in a term, and the weeks it is closed (Mondays, comma-separated).
CREATE TABLE school_terms (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    client_id VARCHAR(64) NOT NULL,
    term_id VARCHAR(64) NOT NULL,
    resumes_on DATE NOT NULL,
    break_weeks VARCHAR(200) NULL,
    updated_by VARCHAR(64) NULL,
    updated_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX school_terms_uq ON school_terms (client_id, term_id);

-- A class's own copy of a scheme for one term, adjustable without touching the master.
CREATE TABLE class_plans (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    class_id VARCHAR(64) NOT NULL,
    term_id VARCHAR(64) NOT NULL,
    source_template_id VARCHAR(64) NULL,
    created_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX class_plans_uq ON class_plans (class_id, term_id);

CREATE TABLE class_plan_items (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    plan_id VARCHAR(64) NOT NULL,
    week INTEGER NOT NULL,
    sort INTEGER NOT NULL DEFAULT 0,
    topic VARCHAR(200) NOT NULL,
    subtopics TEXT NULL,
    practical VARCHAR(500) NULL,
    project VARCHAR(500) NULL
);
CREATE INDEX class_plan_items_idx ON class_plan_items (plan_id, week);

-- Who teaches which class on which weekday at a school.
CREATE TABLE timetable_slots (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    client_id VARCHAR(64) NOT NULL,
    class_id VARCHAR(64) NOT NULL,
    employee_id VARCHAR(64) NOT NULL,
    weekday VARCHAR(3) NOT NULL,                -- mon .. fri
    period VARCHAR(40) NULL,                    -- free text, e.g. Period 3 or 10:00
    created_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL
);
CREATE INDEX timetable_slots_client_idx ON timetable_slots (client_id);
CREATE INDEX timetable_slots_employee_idx ON timetable_slots (employee_id, weekday);

-- A school's timetable: draft while the supervisor edits, then submitted, approved or returned.
CREATE TABLE timetable_reviews (
    client_id VARCHAR(64) NOT NULL PRIMARY KEY,
    status VARCHAR(10) NOT NULL DEFAULT 'draft',
    note VARCHAR(1000) NULL,
    submitted_by VARCHAR(64) NULL,
    submitted_at DATETIME NULL,
    reviewed_by VARCHAR(64) NULL,
    reviewed_at DATETIME NULL,
    records_from DATE NULL,                     -- daily records are due from the first approval
    updated_at DATETIME NOT NULL
);

-- A teacher's daily record for one school and day.
CREATE TABLE teaching_records (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    legacy_id VARCHAR(64) NULL,
    employee_id VARCHAR(64) NOT NULL,
    client_id VARCHAR(64) NOT NULL,
    work_date DATE NOT NULL,
    late INTEGER NOT NULL DEFAULT 0,            -- filed after the day itself
    note VARCHAR(1000) NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'submitted',  -- submitted, approved, returned
    review_note VARCHAR(1000) NULL,
    reviewed_by VARCHAR(64) NULL,
    reviewed_at DATETIME NULL,
    filed_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX teaching_records_uq ON teaching_records (employee_id, client_id, work_date);
CREATE INDEX teaching_records_client_date_idx ON teaching_records (client_id, work_date);

-- One class in a daily record: taught or why not, the topics covered and the weekly items done.
CREATE TABLE teaching_lessons (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    record_id VARCHAR(64) NOT NULL,
    class_id VARCHAR(64) NOT NULL,
    scheduled INTEGER NOT NULL DEFAULT 1,       -- on the timetable, or an extra lesson
    period VARCHAR(40) NULL,
    taught INTEGER NOT NULL,
    reason VARCHAR(500) NULL,
    topics TEXT NULL,                           -- JSON list
    done VARCHAR(60) NULL,                      -- comma list: assignment, notes, practical, project
    reasons TEXT NULL                           -- JSON: item => why it isn't done yet
);
CREATE INDEX teaching_lessons_record_idx ON teaching_lessons (record_id);
CREATE INDEX teaching_lessons_class_idx ON teaching_lessons (class_id);
