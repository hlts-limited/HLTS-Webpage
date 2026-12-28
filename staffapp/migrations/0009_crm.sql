-- Clients (CRM): schools, organisations and individuals in one list, the people we deal with at
-- each, a leads pipeline (website enquiries arrive in it), a log of calls, visits and messages with
-- follow-up reminders, school terms, contracts that raise each term's invoices, and what the
-- website sends (forms and course payments).

-- More about each client. The billing contact stays in contact_person / email / phone.
ALTER TABLE clients ADD COLUMN code VARCHAR(20) NULL;
ALTER TABLE clients ADD COLUMN owner_id VARCHAR(64) NULL;
ALTER TABLE clients ADD COLUMN learners VARCHAR(300) NULL;
ALTER TABLE clients ADD COLUMN service VARCHAR(160) NULL;
ALTER TABLE clients ADD COLUMN schedule VARCHAR(160) NULL;
ALTER TABLE clients ADD COLUMN teacher_id VARCHAR(64) NULL;
ALTER TABLE clients ADD COLUMN lead_id VARCHAR(64) NULL;
ALTER TABLE clients ADD COLUMN legacy_id VARCHAR(64) NULL;

-- Other people at a client (the bursar, the proprietor, an ICT coordinator …).
CREATE TABLE client_contacts (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    client_id VARCHAR(64) NOT NULL,
    name VARCHAR(120) NOT NULL,
    role_title VARCHAR(80) NULL,
    phone VARCHAR(40) NULL,
    email VARCHAR(191) NULL,
    notes VARCHAR(300) NULL,
    created_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE INDEX client_contacts_client_idx ON client_contacts (client_id);

-- The pipeline: new, contacted, proposal, negotiation, then won (becomes a client) or lost.
CREATE TABLE crm_leads (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    source VARCHAR(16) NOT NULL DEFAULT 'manual',  -- manual, website
    source_ref VARCHAR(64) NULL,                   -- the website's own reference, so a resend is ignored
    form VARCHAR(20) NULL,                         -- which website form
    kind VARCHAR(16) NOT NULL DEFAULT 'school',    -- school, organisation, individual
    name VARCHAR(160) NULL,                        -- the person
    organisation VARCHAR(160) NULL,
    email VARCHAR(191) NULL,
    phone VARCHAR(40) NULL,
    whatsapp VARCHAR(40) NULL,
    summary VARCHAR(300) NULL,
    details TEXT NULL,                             -- the website form's answers (JSON)
    stage VARCHAR(16) NOT NULL DEFAULT 'new',
    owner_id VARCHAR(64) NULL,
    value_kobo BIGINT NULL,                        -- what it's worth per term (from the price guide or typed)
    quote_note VARCHAR(500) NULL,
    lost_reason VARCHAR(300) NULL,
    client_id VARCHAR(64) NULL,                    -- set when won
    created_by VARCHAR(64) NULL,
    stage_changed_at DATETIME NOT NULL,
    closed_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX crm_leads_source_uq ON crm_leads (source_ref);
CREATE INDEX crm_leads_stage_idx ON crm_leads (stage, updated_at);

-- Calls, visits, meetings, emails, WhatsApp and notes, on a client or a lead.
CREATE TABLE crm_activities (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    client_id VARCHAR(64) NULL,
    lead_id VARCHAR(64) NULL,
    kind VARCHAR(16) NOT NULL,
    happened_on DATE NOT NULL,
    summary VARCHAR(1000) NOT NULL,
    follow_up_on DATE NULL,
    follow_up_done_at DATETIME NULL,
    follow_up_reminded_at DATETIME NULL,
    created_by VARCHAR(64) NOT NULL,
    created_at DATETIME NOT NULL
);
CREATE INDEX crm_activities_client_idx ON crm_activities (client_id, happened_on);
CREATE INDEX crm_activities_lead_idx ON crm_activities (lead_id, happened_on);
CREATE INDEX crm_activities_follow_idx ON crm_activities (follow_up_on, follow_up_done_at);

-- School terms (one calendar for all schools).
CREATE TABLE academic_terms (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    name VARCHAR(60) NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    created_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX academic_terms_name_uq ON academic_terms (name);

-- What a client pays per term, and how it's split.
CREATE TABLE client_contracts (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    client_id VARCHAR(64) NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    staff_count INTEGER NOT NULL DEFAULT 1,
    fee_per_term_kobo BIGINT NOT NULL,
    instalments INTEGER NOT NULL DEFAULT 1,
    services VARCHAR(500) NULL,
    notes VARCHAR(1000) NULL,
    renewal_noted_at DATETIME NULL,                -- CEO and Ops were told it ends soon
    created_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    deleted_at DATETIME NULL
);
CREATE INDEX client_contracts_client_idx ON client_contracts (client_id, end_date);

-- One term's invoice per contract (or one per instalment): never billed twice.
ALTER TABLE invoices ADD COLUMN contract_term_key VARCHAR(140) NULL;
CREATE UNIQUE INDEX invoices_contract_term_uq ON invoices (contract_term_key);

-- Every form the website sends. Enquiries also become leads; job applications wait for Recruitment.
CREATE TABLE website_submissions (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    source_ref VARCHAR(64) NOT NULL,
    form VARCHAR(20) NOT NULL,
    area VARCHAR(20) NOT NULL,                     -- enquiries, recruitment, support, community, general
    status VARCHAR(16) NOT NULL DEFAULT 'new',     -- new, done, spam
    name VARCHAR(160) NULL,
    email VARCHAR(191) NULL,
    phone VARCHAR(40) NULL,
    whatsapp VARCHAR(40) NULL,
    organisation VARCHAR(160) NULL,
    summary VARCHAR(300) NULL,
    fields TEXT NOT NULL,                          -- [{key, label, value}] as the website showed them (JSON)
    data TEXT NOT NULL,                            -- the raw answers (JSON)
    consent_at DATETIME NULL,
    consent_version VARCHAR(40) NULL,
    submitted_at DATETIME NOT NULL,
    file_name VARCHAR(191) NULL,
    file_stored VARCHAR(100) NULL,
    file_type VARCHAR(100) NULL,
    file_size INTEGER NULL,
    lead_id VARCHAR(64) NULL,
    notes VARCHAR(500) NULL,
    handled_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE UNIQUE INDEX website_submissions_source_uq ON website_submissions (source_ref);
CREATE INDEX website_submissions_area_idx ON website_submissions (area, status, submitted_at);

-- Course fees paid on the website through Paystack: income in the books.
CREATE TABLE website_payments (
    reference VARCHAR(100) NOT NULL PRIMARY KEY,
    amount_kobo BIGINT NOT NULL,
    paid_at DATETIME NOT NULL,
    name VARCHAR(160) NULL,
    email VARCHAR(191) NULL,
    course VARCHAR(160) NULL,
    plan VARCHAR(80) NULL,
    channel VARCHAR(40) NULL,
    entry_id INTEGER NULL,
    note VARCHAR(200) NULL,
    created_at DATETIME NOT NULL
);
