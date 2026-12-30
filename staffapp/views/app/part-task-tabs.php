<?php
/** The Tasks sub-menu. Expects $session and $tab. */
$taskItems = [['/tasks', 'My tasks', ($tab ?? '') === 'mine']];
if (staff_can($session['roles'], 'tasks.assign')) {
    $taskItems[] = ['/tasks/set', 'Tasks I set', ($tab ?? '') === 'set'];
}
if (staff_can($session['roles'], 'tasks.readAll')) {
    $taskItems[] = ['/tasks/all', 'Everyone', ($tab ?? '') === 'all'];
}
if (staff_can($session['roles'], 'tasks.assign')) {
    $taskItems[] = ['/tasks/repeating', 'Repeating', ($tab ?? '') === 'repeat'];
}
if (count($taskItems) > 1) {
    echo '<div class="subnav-row">' . staff_subnav('Tasks', $taskItems) . '</div>';
}
