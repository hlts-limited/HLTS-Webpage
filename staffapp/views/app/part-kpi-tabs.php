<?php
/** The Staff KPI sub-menu. Expects $session and $tab. */
$kpiItems = [['/kpi', 'My KPI', ($tab ?? '') === 'mine']];
if (staff_can($session['roles'], 'curriculum.manage')) {
    $kpiItems[] = ['/kpi/staff', 'All staff', ($tab ?? '') === 'staff'];
    $kpiItems[] = ['/kpi/spot-checks', 'Spot checks', ($tab ?? '') === 'spot'];
    $kpiItems[] = ['/kpi/schools', 'School confirmations', ($tab ?? '') === 'schools'];
}
if (staff_can($session['roles'], 'settings.manage')) {
    $kpiItems[] = ['/kpi/settings', 'Settings', ($tab ?? '') === 'settings'];
}
if (count($kpiItems) > 1) {
    echo '<div class="subnav-row">' . staff_subnav('Staff KPI', $kpiItems) . '</div>';
}
