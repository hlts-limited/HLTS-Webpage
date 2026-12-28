<?php
/** Status chip for an expense claim. Expects $st. */
echo [
    'pending' => '<span class="chip warn">Waiting for approval</span>',
    'approved' => '<span class="chip warn">Approved, to pay</span>',
    'declined' => '<span class="muted small">Turned down</span>',
    'paid' => '<span class="muted small">Paid</span>',
    'cancelled' => '<span class="muted small">Cancelled</span>',
][$st] ?? staff_e($st);
