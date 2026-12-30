<?php
/**
 * Who may do what. Copied from the current app (hr-v2 lib/permissions.ts) so every role keeps
 * exactly the access it has today; new modules add their own entries at the end.
 *
 * Every page and form checks staff_can(). Hiding a menu item is only cosmetic.
 */

declare(strict_types=1);

const STAFF_ROLE_LABELS = [
    'ceo' => 'Chief Executive Officer',
    'finance_officer' => 'Finance Officer',
    'ops_manager' => 'Operations Manager',
    'welfare_hr' => 'Welfare / HR',
    'supervisor' => 'Academic Supervisor',
    'developer' => 'Developer',
    'community_leader' => 'Community Leader',
    'staff' => 'Staff',
    'school_contact' => 'School contact',
];

/** Roles that must use 2-step codes. */
const STAFF_TWO_FACTOR_ROLES = ['ceo', 'finance_officer', 'welfare_hr'];

const STAFF_ALL_STAFF = ['ceo', 'finance_officer', 'ops_manager', 'welfare_hr', 'supervisor', 'developer', 'community_leader', 'staff'];

function staff_permissions(): array
{
    static $p = null;
    if ($p !== null) {
        return $p;
    }
    $all = STAFF_ALL_STAFF;
    $p = [
        // ---- From the current app, unchanged ----
        'dashboard.executive' => ['ceo', 'ops_manager'],
        'command.center' => ['ceo'],
        'announcements.post' => ['ceo'],
        'sales.guide' => ['ceo', 'ops_manager'],
        'employees.read' => ['ceo', 'ops_manager', 'welfare_hr', 'finance_officer'],
        'employees.write' => ['ceo', 'ops_manager', 'welfare_hr'],
        'employees.salary.read' => ['ceo', 'finance_officer', 'welfare_hr'],
        'employees.salary.write' => ['ceo', 'finance_officer'],
        'users.invite' => ['ceo', 'welfare_hr', 'ops_manager'],
        'users.resetPassword' => ['ceo', 'welfare_hr'],
        'users.changeRole' => ['ceo'],
        'users.viewAs' => ['ceo'],
        'users.deactivate' => ['ceo', 'welfare_hr'],
        'schools.read' => ['ceo', 'ops_manager', 'finance_officer', 'supervisor'],
        'schools.write' => ['ceo', 'ops_manager'],
        'supervisorReports.write' => ['supervisor', 'ops_manager', 'ceo'],
        'supervisorReports.readAll' => ['ceo', 'ops_manager'],
        'curriculum.read' => ['ceo', 'ops_manager', 'supervisor'],
        'curriculum.manage' => ['ceo', 'ops_manager'],
        'timetable.write' => ['supervisor', 'ops_manager', 'ceo'],
        'timetable.approve' => ['ceo', 'ops_manager'],
        'clientReports.generate' => ['ceo', 'ops_manager', 'supervisor'],
        'clientReports.release' => ['ceo', 'ops_manager'],
        'departmentReports.write' => ['developer', 'welfare_hr', 'supervisor', 'ops_manager'],
        'departmentReports.readAll' => ['ceo', 'ops_manager'],
        'performance.read' => $all,
        'performance.rate' => ['welfare_hr', 'ceo'],
        'performance.manage' => ['ceo'],
        'attendance.self' => $all,
        'attendance.readAll' => ['ceo', 'ops_manager', 'welfare_hr', 'supervisor'],
        'attendance.edit' => ['ceo', 'ops_manager', 'welfare_hr'],
        'attendance.clockFor' => ['ceo', 'ops_manager'],
        'leave.request' => $all,
        'leave.decide' => ['ceo', 'welfare_hr', 'ops_manager'],
        'tasks.assign' => ['ceo', 'ops_manager', 'supervisor', 'welfare_hr'],
        'tasks.readAll' => ['ceo', 'ops_manager'],
        'issues.manage' => ['ceo', 'ops_manager'],
        'finance.read' => ['ceo', 'finance_officer'],
        'finance.write' => ['ceo', 'finance_officer'],
        // Accounting (stage 3). Approving a journal is always someone other than its writer.
        'accounts.read' => ['ceo', 'finance_officer'],
        'accounts.post' => ['ceo', 'finance_officer'],
        'accounts.approve' => ['ceo', 'finance_officer'],
        'accounts.manage' => ['ceo', 'finance_officer'],
        'accounts.reopen' => ['ceo'],
        'invoices.write' => ['ceo', 'finance_officer'],
        'budget.read' => ['ceo', 'finance_officer'],
        'budget.write' => ['ceo', 'finance_officer'],
        'budget.approve' => ['ceo'],
        'payroll.read' => ['ceo', 'finance_officer', 'welfare_hr'],
        'payroll.prepare' => ['finance_officer', 'welfare_hr', 'ceo'],
        'payroll.approve' => ['ceo', 'finance_officer'],
        'payroll.rules' => ['ceo'],
        'payroll.disburse' => ['ceo'],
        'audit.read' => ['ceo'],
        'backups.manage' => ['ceo'],
        'settings.manage' => ['ceo'],
        'deployments.read' => ['ceo', 'ops_manager', 'welfare_hr', 'supervisor'],
        'deployments.write' => ['ceo', 'ops_manager'],
        'inventory.read' => ['ceo', 'ops_manager', 'supervisor', 'finance_officer'],
        'inventory.write' => ['ceo', 'ops_manager', 'supervisor'],
        'visits.write' => ['ceo', 'ops_manager', 'supervisor'],
        'visits.readAll' => ['ceo', 'ops_manager'],
        'tickets.readAll' => ['ceo', 'ops_manager', 'supervisor'],
        'tickets.manage' => ['ceo', 'ops_manager', 'supervisor'],
        'activity.log' => ['staff', 'supervisor', 'developer', 'ops_manager'],
        'activity.readAll' => ['ceo', 'ops_manager', 'supervisor'],
        'terms.manage' => ['ceo', 'ops_manager'],
        'contracts.read' => ['ceo', 'finance_officer'],
        'contracts.write' => ['ceo', 'finance_officer'],
        'schoolContacts.manage' => ['ceo', 'ops_manager'],
        'documents.readAll' => ['ceo', 'welfare_hr', 'ops_manager'],
        'documents.review' => ['ceo', 'welfare_hr'],
        'bank.approve' => ['ceo', 'finance_officer'],
        'dataHealth.read' => ['ceo', 'welfare_hr', 'ops_manager'],
        'idcards.issue' => ['ceo', 'welfare_hr'],
        'offboarding.run' => ['ceo', 'welfare_hr'],
        'training.manage' => ['ceo', 'welfare_hr', 'ops_manager'],
        'website.inbox' => ['ceo', 'ops_manager', 'welfare_hr', 'community_leader'],
        'website.recruitment' => ['ceo', 'welfare_hr'],
        'website.enquiries' => ['ceo', 'ops_manager'],
        'website.community' => ['ceo', 'community_leader'],
        'portal.school' => ['school_contact'],

        // ---- New in the rebuild ----
        'messages.use' => $all,
        // Opening someone else's chat during a formal investigation (logged, the chat is told).
        'messages.investigate' => ['ceo'],
        'tasks.self' => $all,
        // Expense claims (stage 5): anyone asks; someone else approves; Finance pays.
        'expenses.request' => $all,
        'expenses.approve' => ['ceo', 'finance_officer'],
        'expenses.pay' => ['ceo', 'finance_officer'],
        // Clients (CRM): the same people who handle school enquiries and contracts today.
        'crm.read' => ['ceo', 'ops_manager', 'finance_officer'],
        'crm.write' => ['ceo', 'ops_manager'],
        // The price list is the CEO's; the sales team (sales.guide) uses it.
        'prices.manage' => ['ceo'],
        // Recruitment (stage 7): HR and the CEO, as in the old app. Anyone can sit on an interview panel.
        'recruitment.read' => ['ceo', 'welfare_hr'],
        'recruitment.write' => ['ceo', 'welfare_hr'],
    ];
    return $p;
}

/** True when any of the person's roles grants the permission. Unknown permissions grant nothing. */
function staff_can(array $roles, string $permission): bool
{
    $allowed = staff_permissions()[$permission] ?? [];
    return (bool) array_intersect($roles, $allowed);
}

/** A person's main role followed by their extra roles, without duplicates or unknown roles. */
function staff_roles(string $main, ?string $extraJson): array
{
    $extra = json_decode((string) $extraJson, true);
    $roles = array_merge([$main], is_array($extra) ? $extra : []);
    return array_values(array_unique(array_filter($roles, fn ($r) => is_string($r) && isset(STAFF_ROLE_LABELS[$r]))));
}

function staff_needs_two_factor(array $roles): bool
{
    return (bool) array_intersect($roles, STAFF_TWO_FACTOR_ROLES);
}

/**
 * Who may reset whose password: the CEO anyone but themselves; Welfare/HR anyone except the CEO,
 * finance and other welfare accounts.
 */
function staff_can_reset_password_of(array $actor, array $target, bool $sameUser): bool
{
    if ($sameUser) {
        return false;
    }
    if (in_array('ceo', $actor, true)) {
        return true;
    }
    if (in_array('welfare_hr', $actor, true)) {
        return !array_intersect($target, ['ceo', 'finance_officer', 'welfare_hr']);
    }
    return false;
}

/**
 * The side menu, in the order of the approved design. `stage` is the build stage that brings the
 * page; until then it opens a "coming soon" page. `ready` marks a page live before its whole stage is.
 */
function staff_nav(): array
{
    return [
        ['path' => '/', 'label' => 'Home', 'icon' => 'home', 'permission' => null, 'stage' => 1],
        ['path' => '/payroll', 'label' => 'Payroll', 'icon' => 'pay', 'permission' => 'payroll.read', 'stage' => 4],
        ['path' => '/finance', 'label' => 'Finance', 'icon' => 'fin', 'permission' => 'finance.read', 'stage' => 5],
        ['path' => '/accounts', 'label' => 'Accounts', 'icon' => 'book', 'permission' => 'accounts.read', 'stage' => 3],
        ['path' => '/hr', 'label' => 'HR', 'icon' => 'hr', 'permission' => 'employees.read', 'stage' => 2],
        ['path' => '/recruitment', 'label' => 'Recruitment', 'icon' => 'rec', 'permission' => 'recruitment.read', 'stage' => 7],
        ['path' => '/clients', 'label' => 'Clients', 'icon' => 'crm', 'permission' => 'crm.read', 'stage' => 6],
        ['path' => '/tasks', 'label' => 'Tasks', 'icon' => 'task', 'permission' => 'tasks.self', 'stage' => 8],
        ['path' => '/attendance', 'label' => 'Attendance', 'icon' => 'clock', 'permission' => 'attendance.self', 'stage' => 9, 'ready' => true],
        ['path' => '/kpi', 'label' => 'Staff KPI', 'icon' => 'kpi', 'permission' => 'performance.read', 'stage' => 9],
        ['path' => '/teaching', 'label' => 'Teaching', 'icon' => 'teach', 'permission' => 'attendance.self', 'stage' => 9, 'ready' => true],
        ['path' => '/messages', 'label' => 'Messages', 'icon' => 'chat', 'permission' => 'messages.use', 'stage' => 2],
    ];
}

/** The highest build stage that's live: menu items from later stages show "coming soon". */
const STAFF_BUILT_STAGE = 8;

/** The menu entries these roles may open. */
function staff_nav_for(array $roles): array
{
    return array_values(array_filter(staff_nav(), fn ($item) => $item['permission'] === null || staff_can($roles, $item['permission'])));
}
