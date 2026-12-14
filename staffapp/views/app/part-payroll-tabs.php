<?php
/** The Payroll sub-menu. Expects $session, $tab and $rates. */
$payItems = [];
foreach ([
    'months' => ['/payroll', 'Months'],
    'staff' => ['/payroll/staff', 'Staff'],
    'loans' => ['/payroll/loans', 'Loans'],
    'year' => ['/payroll/tax-year', 'Tax year'],
    'settings' => ['/payroll/settings', 'Rates'],
] as $key => [$href, $label]) {
    $payItems[] = [$href, $label, ($tab ?? '') === $key];
}
echo '<div class="subnav-row">' . staff_subnav('Payroll', $payItems) . ($subTabs ?? '') . '</div>';
?>
<?php if (empty($rates['confirmed']) && staff_can($session['roles'], 'payroll.rules') && ($tab ?? '') !== 'settings'): ?>
<p class="alert">The tax bands, statutory rates and penalty rules are the suggested defaults. Ask your accountant (and HR adviser for the penalty cap) to confirm them in <a href="/payroll/settings">Rates</a> before the first live month.</p>
<?php endif; ?>
