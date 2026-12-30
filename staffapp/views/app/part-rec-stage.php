<?php
/** A stage chip. Expects $stageKey. Amber for new applicants and accepted offers waiting; grey otherwise. */
$stageClass = match ($stageKey) {
    'applied' => ' warn',
    'not_taken', 'withdrawn' => ' muted-chip',
    default => '',
};
echo '<span class="chip' . $stageClass . '">' . staff_e(STAFF_REC_STAGES[$stageKey] ?? $stageKey) . '</span>';
