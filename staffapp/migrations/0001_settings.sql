-- App-wide switches and values set from the admin screens (payroll rates, attendance rules, ...).
-- Values are JSON text. Later migrations add the HR, payroll and finance tables.
CREATE TABLE settings (
    name VARCHAR(100) NOT NULL PRIMARY KEY,
    value TEXT NOT NULL,
    updated_at DATETIME NOT NULL
);
