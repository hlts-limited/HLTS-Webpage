<?php
/** The Accounts sub-menu. Expects $session and $tab. */
$acctTabs = [
    'overview' => ['/accounts', 'Overview', 'accounts.read'],
    'journals' => ['/accounts/journals', 'Journals', 'accounts.read'],
    'ledger' => ['/accounts/ledger', 'Ledger', 'accounts.read'],
    'reports' => ['/accounts/reports/profit-loss', 'Reports', 'accounts.read'],
    'bank' => ['/accounts/bank', 'Bank', 'accounts.read'],
    'assets' => ['/accounts/assets', 'Assets', 'accounts.read'],
    'months' => ['/accounts/months', 'Months', 'accounts.read'],
    'chart' => ['/accounts/chart', 'Chart', 'accounts.read'],
    'settings' => ['/accounts/settings', 'Settings', 'accounts.manage'],
];
?>
<?php
$acctItems = [];
foreach ($acctTabs as $key => [$href, $label, $perm]) {
    if (staff_can($session['roles'], $perm)) {
        $acctItems[] = [$href, $label, ($tab ?? '') === $key];
    }
}
echo '<div class="subnav-row">' . staff_subnav('Accounts', $acctItems) . ($subTabs ?? '') . '</div>';
?>
<?php if (empty($settings['confirmed']) && staff_can($session['roles'], 'accounts.manage') && ($tab ?? '') !== 'settings'): ?>
<p class="alert">The tax rates, approval limit and start date are the suggested defaults. Ask your accountant to confirm them in <a href="/accounts/settings">Settings</a>.</p>
<?php endif; ?>
