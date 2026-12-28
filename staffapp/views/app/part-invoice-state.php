<?php
/** A status chip for an invoice state. Expects $state. */
$stateChip = [
    'draft' => '<span class="chip">Draft</span>',
    'open' => '<span class="chip">Unpaid</span>',
    'part_paid' => '<span class="chip warn">Part paid</span>',
    'overdue' => '<span class="chip bad">Overdue</span>',
    'paid' => '<span class="muted small">Paid</span>',
    'void' => '<span class="muted small">Void</span>',
][$state] ?? staff_e($state);
echo $stateChip;
