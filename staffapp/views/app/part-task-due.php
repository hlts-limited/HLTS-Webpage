<?php
/** The due-date chip for $t: amber when due today or overdue, grey otherwise. */
if (!$t['open']): ?><span class="muted small"><?= $t['status'] === 'done' ? 'Done ' . staff_e(staff_when($t['completed_at'], 'j M')) . ($t['late'] ? ' · late' : '') : 'Cancelled' ?></span><?php
elseif ($t['overdue']): ?><span class="chip warn">Overdue · <?= staff_e($t['due_label']) ?></span><?php
elseif ($t['due_soon']): ?><span class="chip warn"><?= staff_e($t['due_label']) ?></span><?php
else: ?><span class="chip"><?= staff_e($t['due_label']) ?></span><?php endif;
