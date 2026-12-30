-- Tasks for office staff and teachers: set by a manager (or by yourself as a to-do), with a due date,
-- priority, progress and updates; repeating tasks made on a schedule; reminders the day before and
-- when overdue. Overdue tasks set by someone else can carry a payroll fine (Payroll → Rates).

CREATE TABLE tasks (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    legacy_id VARCHAR(64) NULL,                     -- the old app's id, for the data copy
    title VARCHAR(200) NOT NULL,
    description TEXT NULL,
    assignee_employee_id VARCHAR(64) NOT NULL,
    created_by VARCHAR(64) NULL,                    -- a user; NULL for repeating tasks made by the app
    personal INTEGER NOT NULL DEFAULT 0,            -- your own to-do: only you see it, never fined
    series_id VARCHAR(64) NULL,
    due_on DATE NULL,
    priority VARCHAR(8) NOT NULL DEFAULT 'medium',  -- low, medium, high
    status VARCHAR(12) NOT NULL DEFAULT 'todo',     -- todo, in_progress, blocked, done, cancelled
    progress INTEGER NOT NULL DEFAULT 0,
    link VARCHAR(255) NULL,                         -- a page in the app the task is about
    completed_at DATETIME NULL,
    excused INTEGER NOT NULL DEFAULT 0,             -- management excused the deadline: no fine
    excused_by VARCHAR(64) NULL,
    excuse_reason VARCHAR(300) NULL,
    reminded_at DATETIME NULL,                      -- "due tomorrow" sent
    overdue_noted_at DATETIME NULL,                 -- "overdue" sent
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE INDEX tasks_assignee_idx ON tasks (assignee_employee_id, status);
CREATE INDEX tasks_creator_idx ON tasks (created_by);
CREATE INDEX tasks_due_idx ON tasks (due_on);
CREATE UNIQUE INDEX tasks_legacy_uq ON tasks (legacy_id);

-- Progress notes, questions and the record of what changed.
CREATE TABLE task_updates (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    task_id VARCHAR(64) NOT NULL,
    seq INTEGER NOT NULL DEFAULT 0,                 -- order within the task (several can share a second)
    user_id VARCHAR(64) NULL,
    kind VARCHAR(12) NOT NULL DEFAULT 'note',       -- note, status, change
    body TEXT NOT NULL,
    created_at DATETIME NOT NULL
);
CREATE INDEX task_updates_task_idx ON task_updates (task_id, seq);

-- A repeating task: a fresh task is made a few days before each due date.
CREATE TABLE task_series (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    title VARCHAR(200) NOT NULL,
    description TEXT NULL,
    assignee_employee_id VARCHAR(64) NOT NULL,
    priority VARCHAR(8) NOT NULL DEFAULT 'medium',
    frequency VARCHAR(8) NOT NULL,                    -- day (weekdays), week, month, term
    weekday INTEGER NULL,                           -- 1 = Monday … 5 = Friday, for weekly
    month_day INTEGER NULL,                         -- 1–28, or 0 = last day, for monthly
    term_offset INTEGER NULL,                       -- days after a term starts, for termly
    lead_days INTEGER NOT NULL DEFAULT 3,           -- how many days ahead the task appears
    next_due DATE NULL,
    active INTEGER NOT NULL DEFAULT 1,
    created_by VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE INDEX task_series_next_idx ON task_series (active, next_due);
