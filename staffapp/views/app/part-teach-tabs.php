<?php
/** The Teaching sub-menu. Expects $session, $tab, $plansUser. */
$teachItems = [['/teaching', 'My records', ($tab ?? '') === 'mine']];
if (!empty($plansUser)) {
    $teachItems[] = ['/teaching/review', 'To review' . (!empty($reviewCount) ? ' (' . (int) $reviewCount . ')' : ''), ($tab ?? '') === 'review'];
    $teachItems[] = ['/teaching/records', 'Records', ($tab ?? '') === 'records'];
    $teachItems[] = ['/teaching/weeks', 'Weekly summaries', ($tab ?? '') === 'weeks'];
    $teachItems[] = ['/teaching/schools', 'Term plans', ($tab ?? '') === 'schools'];
}
if (staff_can($session['roles'], 'curriculum.manage')) {
    $teachItems[] = ['/teaching/plans', 'Schemes of work', ($tab ?? '') === 'plans'];
}
if (count($teachItems) > 1) {
    echo '<div class="subnav-row">' . staff_subnav('Teaching', $teachItems) . '</div>';
}
