<?php
/** The Recruitment sub-menu. Expects $session and $tab. Panel members without Recruitment see none. */
if (staff_can($session['roles'], 'recruitment.read')) {
    $recItems = [];
    foreach ([
        'overview' => ['/recruitment', 'Overview'],
        'jobs' => ['/recruitment/jobs', 'Job openings'],
        'applicants' => ['/recruitment/applicants', 'Applicants'],
        'interviews' => ['/recruitment/interviews', 'Interviews'],
        'offers' => ['/recruitment/offers', 'Offers'],
        'onboarding' => ['/recruitment/onboarding', 'Onboarding'],
        'pool' => ['/recruitment/pool', 'Talent pool'],
    ] as $key => [$href, $label]) {
        $recItems[] = [$href, $label, ($tab ?? '') === $key];
    }
    echo '<div class="subnav-row">' . staff_subnav('Recruitment', $recItems) . '</div>';
}
