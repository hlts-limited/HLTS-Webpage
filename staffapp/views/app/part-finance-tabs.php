<?php
/** The Finance sub-menu. Expects $session and $tab. */
$finItems = [];
foreach ([
    'overview' => ['/finance', 'Overview', 'finance.read'],
    'invoices' => ['/finance/invoices', 'Invoices', 'finance.read'],
    'clients' => ['/finance/clients', 'Clients', 'finance.read'],
    'owed' => ['/finance/owed', 'Money owed', 'finance.read'],
    'expenses' => ['/finance/expenses', 'Expenses', 'finance.read'],
    'budget' => ['/finance/budget', 'Budget', 'budget.read'],
    'settings' => ['/finance/settings', 'Settings', 'finance.read'],
] as $key => [$href, $label, $perm]) {
    if (staff_can($session['roles'], $perm)) {
        $finItems[] = [$href, $label, ($tab ?? '') === $key];
    }
}
echo '<div class="subnav-row">' . staff_subnav('Finance', $finItems) . '</div>';
