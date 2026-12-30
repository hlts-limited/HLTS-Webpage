-- Recruitment: job openings (shown on hltsltd.com/careers), applicants from the website, referrals
-- and job boards, interviews and demo lessons scored by a panel, offers, onboarding into HR, and the
-- talent pool. Unsuccessful applicants and their CVs are deleted 30 days after the decision.

-- A role we're hiring for. Teaching roles can be tied to the client the teacher will be placed with.
CREATE TABLE rec_jobs (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    title VARCHAR(160) NOT NULL,
    slug VARCHAR(180) NOT NULL,
    team VARCHAR(16) NOT NULL DEFAULT 'teaching',   -- teaching, office
    job_type VARCHAR(40) NOT NULL DEFAULT 'Full-time',
    location VARCHAR(160) NOT NULL,
    client_id VARCHAR(64) NULL,                     -- the school or family the teacher goes to
    starts_on DATE NULL,
    start_note VARCHAR(80) NULL,                    -- "ASAP", "If the contract is won"
    closes_on DATE NULL,
    openings INTEGER NOT NULL DEFAULT 1,
    summary VARCHAR(300) NOT NULL,
    body TEXT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'draft',    -- draft, open, paused, closed
    on_website INTEGER NOT NULL DEFAULT 1,
    owner_id VARCHAR(64) NULL,
    created_by VARCHAR(64) NULL,
    opened_at DATETIME NULL,
    closed_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX rec_jobs_slug_uq ON rec_jobs (slug);
CREATE INDEX rec_jobs_status_idx ON rec_jobs (status);

-- A person applying for a job, or in the talent pool (no job yet).
CREATE TABLE rec_applicants (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    job_id VARCHAR(64) NULL,
    job_title VARCHAR(160) NULL,                    -- what they applied for, as the website named it
    submission_id VARCHAR(64) NULL,
    source VARCHAR(16) NOT NULL DEFAULT 'website',  -- website, referral, job_board, walk_in, other
    source_note VARCHAR(120) NULL,                  -- who referred them, which job board
    name VARCHAR(160) NOT NULL,
    email VARCHAR(191) NULL,
    phone VARCHAR(40) NULL,
    whatsapp VARCHAR(40) NULL,
    location VARCHAR(160) NULL,
    roles_wanted VARCHAR(300) NULL,
    summary VARCHAR(300) NULL,
    details TEXT NULL,                              -- what they wrote on the website [{label, value}] (JSON)
    cv_name VARCHAR(191) NULL,
    cv_stored VARCHAR(100) NULL,
    cv_type VARCHAR(100) NULL,
    cv_size INTEGER NULL,
    stage VARCHAR(16) NOT NULL DEFAULT 'applied',   -- applied, screened, interview, demo, offer, hired, not_taken, withdrawn
    stage_changed_at DATETIME NOT NULL,
    furthest VARCHAR(16) NOT NULL DEFAULT 'applied', -- the furthest stage reached, for the hiring funnel
    owner_id VARCHAR(64) NULL,
    reason VARCHAR(300) NULL,                       -- why not taken / withdrew
    decided_at DATETIME NULL,                       -- not taken or withdrew: deletion counts from here
    employee_id VARCHAR(64) NULL,
    hired_at DATETIME NULL,
    onboarded_at DATETIME NULL,
    consent_at DATETIME NULL,
    created_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE INDEX rec_applicants_job_idx ON rec_applicants (job_id, stage);
CREATE INDEX rec_applicants_stage_idx ON rec_applicants (stage, stage_changed_at);
CREATE INDEX rec_applicants_email_idx ON rec_applicants (email);

-- A phone screen, interview or demo lesson.
CREATE TABLE rec_interviews (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    applicant_id VARCHAR(64) NOT NULL,
    kind VARCHAR(16) NOT NULL,                      -- phone, interview, demo
    starts_at DATETIME NOT NULL,                    -- UTC
    minutes INTEGER NOT NULL DEFAULT 45,
    place VARCHAR(200) NULL,                        -- "Video call", "Head office", "Greenfield College, JSS 2"
    topic VARCHAR(200) NULL,                        -- demo lesson subject and class
    status VARCHAR(16) NOT NULL DEFAULT 'booked',   -- booked, done, missed, cancelled
    note VARCHAR(500) NULL,
    reminded_at DATETIME NULL,                      -- the panel was reminded on the day
    created_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE INDEX rec_interviews_applicant_idx ON rec_interviews (applicant_id);
CREATE INDEX rec_interviews_when_idx ON rec_interviews (starts_at);

-- Who sits on each interview, and the mark each gives (1 to 5) with a short comment.
CREATE TABLE rec_panel (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    interview_id VARCHAR(64) NOT NULL,
    user_id VARCHAR(64) NOT NULL,
    score DECIMAL(3,1) NULL,
    comment VARCHAR(1000) NULL,
    scored_at DATETIME NULL,
    created_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX rec_panel_uq ON rec_panel (interview_id, user_id);
CREATE INDEX rec_panel_user_idx ON rec_panel (user_id);

-- A job offer. One applicant can have more than one (e.g. a revised offer).
CREATE TABLE rec_offers (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    applicant_id VARCHAR(64) NOT NULL,
    position VARCHAR(120) NOT NULL,
    department VARCHAR(120) NULL,
    salary_kobo BIGINT NULL,                        -- monthly gross
    start_date DATE NULL,
    expires_on DATE NOT NULL,
    terms VARCHAR(1000) NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'sent',     -- sent, accepted, declined, expired, withdrawn
    expiry_noted_at DATETIME NULL,
    created_by VARCHAR(64) NULL,
    decided_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE INDEX rec_offers_applicant_idx ON rec_offers (applicant_id);
CREATE INDEX rec_offers_status_idx ON rec_offers (status, expires_on);

-- The onboarding checklist items ticked by hand (the rest are read from the staff record).
CREATE TABLE rec_onboarding (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    applicant_id VARCHAR(64) NOT NULL,
    item VARCHAR(20) NOT NULL,
    done_by VARCHAR(64) NULL,
    done_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX rec_onboarding_uq ON rec_onboarding (applicant_id, item);

-- Notes, calls and stage changes on an applicant.
CREATE TABLE rec_notes (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    applicant_id VARCHAR(64) NOT NULL,
    kind VARCHAR(16) NOT NULL DEFAULT 'note',       -- note, call, email, whatsapp, stage
    body VARCHAR(1000) NOT NULL,
    created_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL
);
CREATE INDEX rec_notes_applicant_idx ON rec_notes (applicant_id, created_at);

ALTER TABLE website_submissions ADD COLUMN applicant_id VARCHAR(64) NULL;
