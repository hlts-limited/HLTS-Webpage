<?php
/** The Clients (CRM) sub-menu. Expects $session and $tab. */
$crmItems = [];
foreach ([
    'overview' => ['/clients', 'Overview', fn ($r) => staff_can($r, 'crm.read')],
    'leads' => ['/clients/leads', 'Leads', fn ($r) => staff_can($r, 'crm.read')],
    'clients' => ['/clients/list', 'All clients', fn ($r) => staff_can($r, 'crm.read')],
    'contracts' => ['/clients/contracts', 'Terms and contracts', fn ($r) => staff_can($r, 'contracts.read') || staff_can($r, 'terms.manage')],
    'prices' => ['/clients/prices', 'Price guide', fn ($r) => staff_can($r, 'sales.guide')],
    'website' => ['/clients/website', 'Website forms', fn ($r) => staff_can($r, 'website.inbox')],
] as $key => [$href, $label, $allowed]) {
    if ($allowed($session['roles'])) {
        $crmItems[] = [$href, $label, ($tab ?? '') === $key];
    }
}
echo '<div class="subnav-row">' . staff_subnav('Clients', $crmItems) . '</div>';
