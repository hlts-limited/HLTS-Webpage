<?php
/** The Attendance sub-menu. Expects $session, $tab and $pendingLeave. */
$r = $session['roles'];
$attItems = [['/attendance', 'My attendance', ($tab ?? '') === 'mine']];
$attItems[] = ['/attendance/leave', 'Leave' . (!empty($pendingLeave) ? ' (' . (int) $pendingLeave . ')' : ''), ($tab ?? '') === 'leave'];
if (staff_can($r, 'attendance.readAll')) {
    $attItems[] = ['/attendance/register', 'Register', ($tab ?? '') === 'register'];
}
if (staff_can($r, 'deployments.read')) {
    $attItems[] = ['/attendance/postings', 'Postings', ($tab ?? '') === 'postings'];
}
if (staff_can($r, 'deployments.write')) {
    $attItems[] = ['/attendance/places', 'Places', ($tab ?? '') === 'places'];
}
if (staff_can($r, 'attendance.edit')) {
    $attItems[] = ['/attendance/holidays', 'Holidays', ($tab ?? '') === 'holidays'];
}
echo '<div class="subnav-row">' . staff_subnav('Attendance', $attItems) . '</div>';
