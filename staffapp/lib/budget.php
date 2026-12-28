<?php
/**
 * Monthly budgets, one amount per expense account (same flow as the current app): Finance drafts
 * and submits, the CEO approves (or sends back), approved top-ups are the only change after that,
 * alerts at 80% (Finance) and 100% (CEO and Finance) once each, Finance writes a month-end review
 * and the CEO closes the month. Spending is read straight from the books.
 */

declare(strict_types=1);

const STAFF_BUDGET_WARN = 80;
const STAFF_BUDGET_STATUS = ['draft' => 'Draft', 'submitted' => 'Waiting for the CEO', 'approved' => 'Approved'];
/** Payroll costs are a fixed bill planned in full: they only alert if they go over. */
const STAFF_BUDGET_FIXED = ['salaries', 'employer_pension', 'nsitf_expense', 'itf_expense'];

function staff_budget_period_ok(string $p): bool
{
    return (bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $p);
}

function staff_budget_label(string $p): string
{
    return date('F Y', strtotime($p . '-01'));
}

/** Expense accounts that can carry a budget. */
function staff_budget_accounts(): array
{
    return array_values(array_filter(staff_acct_accounts(true), fn ($a) => $a['type'] === 'expense'));
}

function staff_budget_plan(string $period): ?array
{
    return staff_one('SELECT * FROM budget_plans WHERE period = ?', [$period]);
}

/** [account id => spent kobo] for a month, from posted entries (expenses net of refunds). */
function staff_budget_spent(string $period): array
{
    $out = [];
    $last = date('Y-m-t', strtotime($period . '-01'));
    foreach (staff_acct_totals($period . '-01', $last) as $id => [$d, $c]) {
        $a = staff_acct_account($id);
        if ($a && $a['type'] === 'expense' && $d - $c !== 0) {
            $out[$id] = $d - $c;
        }
    }
    return $out;
}

/** Everything the budget page shows for one month. */
function staff_budget_month(string $period): array
{
    $plan = staff_budget_plan($period);
    $spent = staff_budget_spent($period);
    $amounts = [];
    $lines = [];
    if ($plan) {
        foreach (staff_all('SELECT * FROM budget_lines WHERE plan_id = ?', [$plan['id']]) as $l) {
            $amounts[$l['account_id']] = $l;
        }
    }
    $today = staff_fin_today();
    $day = substr($today, 0, 7) === $period ? (int) date('j') : ($period < substr($today, 0, 7) ? (int) date('t', strtotime($period . '-01')) : 0);
    $days = (int) date('t', strtotime($period . '-01'));
    $totals = ['budget' => 0, 'spent' => 0, 'forecast' => 0];
    foreach (staff_budget_accounts() as $a) {
        $budget = (int) ($amounts[$a['id']]['amount_kobo'] ?? 0);
        $s = $spent[$a['id']] ?? 0;
        if (!$budget && !$s && !isset($amounts[$a['id']])) {
            continue;
        }
        $fixed = in_array($a['system_key'], STAFF_BUDGET_FIXED, true);
        $forecast = $day <= 0 ? 0 : ($fixed ? max($s, $budget) : (int) round($s / max(1, $day) * $days));
        $lines[] = ['account' => $a, 'budget' => $budget, 'spent' => $s, 'left' => $budget - $s, 'forecast' => $forecast,
            'pct' => $budget > 0 ? (int) round($s * 100 / $budget) : null, 'fixed' => $fixed, 'line' => $amounts[$a['id']] ?? null];
        $totals['budget'] += $budget;
        $totals['spent'] += $s;
        $totals['forecast'] += $forecast;
    }
    // Spending in accounts that have since been switched off still counts.
    foreach ($spent as $id => $s) {
        if (!in_array($id, array_map(fn ($l) => $l['account']['id'], $lines), true)) {
            $a = staff_acct_account($id);
            $lines[] = ['account' => $a, 'budget' => 0, 'spent' => $s, 'left' => -$s, 'forecast' => $s, 'pct' => null, 'fixed' => false, 'line' => null];
            $totals['spent'] += $s;
            $totals['forecast'] += $s;
        }
    }
    usort($lines, fn ($x, $y) => strcmp($x['account']['code'], $y['account']['code']));
    $topups = $plan ? staff_all('SELECT t.*, a.name AS account_name, u.name AS requested_by_name, d.name AS decided_by_name FROM budget_topups t
        JOIN acct_accounts a ON a.id = t.account_id LEFT JOIN users u ON u.id = t.requested_by LEFT JOIN users d ON d.id = t.decided_by
        WHERE t.plan_id = ? ORDER BY t.created_at DESC', [$plan['id']]) : [];
    return ['period' => $period, 'plan' => $plan, 'lines' => $lines, 'totals' => $totals, 'topups' => $topups, 'day' => $day, 'days' => $days];
}

/** Suggested amount: spending plus the buffer, rounded up to the next ₦1,000. */
function staff_budget_suggest(int $basis, int $bufferPct): int
{
    return (int) (ceil($basis * (100 + $bufferPct) / 100 / 100000) * 100000);
}

/** Start a month: blank, copied from the latest earlier budget, or suggested from last month's spending. */
function staff_budget_start(array $session, string $period, string $source): ?string
{
    if (!staff_budget_period_ok($period)) {
        return 'Choose a month.';
    }
    if ($period < date('Y-m')) {
        return 'A budget can only be started for this month or a later one.';
    }
    if (staff_budget_plan($period)) {
        return staff_budget_label($period) . ' already has a budget.';
    }
    $amounts = [];
    if ($source === 'copy') {
        $earlier = staff_one('SELECT * FROM budget_plans WHERE period < ? ORDER BY period DESC LIMIT 1', [$period]);
        if (!$earlier) {
            return 'There’s no earlier budget to copy.';
        }
        foreach (staff_all('SELECT account_id, amount_kobo FROM budget_lines WHERE plan_id = ?', [$earlier['id']]) as $l) {
            $amounts[$l['account_id']] = (int) $l['amount_kobo'];
        }
    } elseif ($source === 'suggest') {
        $prev = date('Y-m', strtotime($period . '-01 -1 month'));
        $spent = staff_budget_spent($prev);
        if (!$spent) {
            return 'There’s no spending in ' . staff_budget_label($prev) . ' to suggest from.';
        }
        $buffer = (int) staff_fin_settings()['budget_buffer'];
        foreach ($spent as $id => $s) {
            $amounts[$id] = $s > 0 ? staff_budget_suggest($s, $buffer) : 0;
        }
    }
    $id = staff_uuid();
    try {
        staff_fin_tx(function () use ($session, $period, $id, $amounts) {
            staff_insert('budget_plans', ['id' => $id, 'period' => $period, 'status' => 'draft', 'created_by' => $session['user_id'], 'created_at' => staff_now()]);
            foreach (staff_budget_accounts() as $a) {
                staff_insert('budget_lines', ['plan_id' => $id, 'account_id' => $a['id'], 'amount_kobo' => $amounts[$a['id']] ?? 0, 'warned_at' => null, 'over_at' => null]);
            }
            return $id;
        });
    } catch (PDOException $e) {
        return staff_budget_label($period) . ' already has a budget.';
    }
    staff_audit('budget.started', $session['user_id'], 'budget', $period, ['source' => $source]);
    return null;
}

/** Save a draft's amounts: [account id => naira text]. */
function staff_budget_save(array $session, string $period, array $amounts): ?string
{
    $plan = staff_budget_plan($period);
    if (!$plan || $plan['status'] !== 'draft') {
        return 'Only a draft budget can be changed.';
    }
    $valid = array_column(staff_budget_accounts(), null, 'id');
    $clean = [];
    foreach ($amounts as $accountId => $text) {
        if (!isset($valid[$accountId])) {
            continue;
        }
        $text = trim((string) $text);
        $k = $text === '' ? 0 : staff_parse_naira($text);
        if ($k === null || $k < 0) {
            return 'Check the amount for ' . $valid[$accountId]['name'] . '.';
        }
        $clean[$accountId] = $k;
    }
    staff_fin_tx(function () use ($plan, $clean) {
        foreach ($clean as $accountId => $k) {
            if (!staff_run('UPDATE budget_lines SET amount_kobo = ? WHERE plan_id = ? AND account_id = ?', [$k, $plan['id'], $accountId])) {
                staff_insert('budget_lines', ['plan_id' => $plan['id'], 'account_id' => $accountId, 'amount_kobo' => $k, 'warned_at' => null, 'over_at' => null]);
            }
        }
        return true;
    });
    staff_audit('budget.saved', $session['user_id'], 'budget', $period, ['total' => array_sum($clean)]);
    return null;
}

function staff_budget_submit(array $session, string $period): ?string
{
    $plan = staff_budget_plan($period);
    if (!$plan || $plan['status'] !== 'draft') {
        return 'Only a draft can be sent for approval.';
    }
    if (!(int) staff_value('SELECT COALESCE(SUM(amount_kobo), 0) FROM budget_lines WHERE plan_id = ?', [$plan['id']])) {
        return 'Enter at least one amount first.';
    }
    staff_run("UPDATE budget_plans SET status = 'submitted', submitted_by = ?, submitted_at = ?, comment = NULL WHERE id = ?", [$session['user_id'], staff_now(), $plan['id']]);
    staff_notify(array_diff(staff_users_with_roles(['ceo']), [$session['user_id']]), staff_budget_label($period) . ' budget ready for approval', null, '/finance/budget?period=' . $period);
    staff_audit('budget.submitted', $session['user_id'], 'budget', $period);
    return null;
}

function staff_budget_approve(array $session, string $period): ?string
{
    $plan = staff_budget_plan($period);
    if (!$plan || $plan['status'] !== 'submitted') {
        return 'Only a budget waiting for approval can be approved.';
    }
    staff_run("UPDATE budget_plans SET status = 'approved', approved_by = ?, approved_at = ? WHERE id = ? AND status = 'submitted'", [$session['user_id'], staff_now(), $plan['id']]);
    staff_notify(array_diff(staff_users_with_roles(['finance_officer']), [$session['user_id']]), staff_budget_label($period) . ' budget approved', null, '/finance/budget?period=' . $period);
    staff_audit('budget.approved', $session['user_id'], 'budget', $period);
    staff_budget_alerts($period);
    return null;
}

function staff_budget_send_back(array $session, string $period, string $comment): ?string
{
    $comment = trim($comment);
    if (mb_strlen($comment) < 3) {
        return 'Say what needs changing.';
    }
    $plan = staff_budget_plan($period);
    if (!$plan || $plan['status'] !== 'submitted') {
        return 'Only a budget waiting for approval can be sent back.';
    }
    staff_run("UPDATE budget_plans SET status = 'draft', comment = ? WHERE id = ?", [mb_substr($comment, 0, 500), $plan['id']]);
    staff_notify(array_filter([$plan['submitted_by']]), staff_budget_label($period) . ' budget sent back', $comment, '/finance/budget?period=' . $period);
    staff_audit('budget.sent_back', $session['user_id'], 'budget', $period, ['comment' => $comment]);
    return null;
}

function staff_budget_request_topup(array $session, string $period, array $in): ?string
{
    $plan = staff_budget_plan($period);
    if (!$plan || $plan['status'] !== 'approved' || $plan['closed_at']) {
        return 'Top-ups are only for an approved month that isn’t closed.';
    }
    $valid = array_column(staff_budget_accounts(), null, 'id');
    $account = $valid[(string) ($in['account_id'] ?? '')] ?? null;
    $amount = staff_parse_naira((string) ($in['amount'] ?? ''));
    $reason = trim((string) ($in['reason'] ?? ''));
    if (!$account) {
        return 'Choose the account.';
    }
    if ($amount === null || $amount <= 0) {
        return 'Enter the extra amount.';
    }
    if (mb_strlen($reason) < 5) {
        return 'Give a reason.';
    }
    $id = staff_uuid();
    staff_insert('budget_topups', ['id' => $id, 'plan_id' => $plan['id'], 'account_id' => $account['id'], 'amount_kobo' => $amount, 'reason' => mb_substr($reason, 0, 500),
        'status' => 'pending', 'requested_by' => $session['user_id'], 'decided_by' => null, 'decided_at' => null, 'decision_note' => null, 'created_at' => staff_now()]);
    staff_notify(array_diff(staff_users_with_roles(['ceo']), [$session['user_id']]), 'Budget top-up requested: ' . $account['name'], $reason, '/finance/budget?period=' . $period);
    staff_audit('budget.topup_requested', $session['user_id'], 'budget', $id, ['period' => $period, 'account' => $account['code'], 'amount' => $amount]);
    return null;
}

function staff_budget_decide_topup(array $session, string $id, bool $approve, string $note): ?string
{
    $t = staff_one('SELECT t.*, p.period, p.closed_at, a.name AS account_name FROM budget_topups t JOIN budget_plans p ON p.id = t.plan_id
        JOIN acct_accounts a ON a.id = t.account_id WHERE t.id = ?', [$id]);
    if (!$t || $t['status'] !== 'pending') {
        return 'That request has already been decided.';
    }
    if ($t['requested_by'] === $session['user_id']) {
        return 'Someone else has to decide your own request.';
    }
    $r = staff_fin_tx(function () use ($session, $t, $approve, $note) {
        $done = staff_run("UPDATE budget_topups SET status = ?, decided_by = ?, decided_at = ?, decision_note = ? WHERE id = ? AND status = 'pending'",
            [$approve ? 'approved' : 'declined', $session['user_id'], staff_now(), mb_substr(trim($note), 0, 500) ?: null, $t['id']]);
        if (!$done) {
            return ['error' => 'That request has already been decided.'];
        }
        if ($approve) {
            // More room in the account: its alerts can go out again if it fills up.
            if (!staff_run('UPDATE budget_lines SET amount_kobo = amount_kobo + ?, warned_at = NULL, over_at = NULL WHERE plan_id = ? AND account_id = ?', [$t['amount_kobo'], $t['plan_id'], $t['account_id']])) {
                staff_insert('budget_lines', ['plan_id' => $t['plan_id'], 'account_id' => $t['account_id'], 'amount_kobo' => $t['amount_kobo'], 'warned_at' => null, 'over_at' => null]);
            }
        }
        return true;
    });
    if (is_array($r)) {
        return $r['error'];
    }
    staff_notify([$t['requested_by']], 'Top-up ' . ($approve ? 'approved' : 'turned down') . ': ' . $t['account_name'], trim($note) ?: staff_naira((int) $t['amount_kobo']), '/finance/budget?period=' . $t['period']);
    staff_audit($approve ? 'budget.topup_approved' : 'budget.topup_declined', $session['user_id'], 'budget', $id);
    staff_budget_alerts($t['period']);
    return null;
}

/** Finance's month-end note on the biggest differences, once the month is over. */
function staff_budget_review(array $session, string $period, string $note): ?string
{
    $plan = staff_budget_plan($period);
    $note = trim($note);
    if (!$plan || $plan['status'] !== 'approved' || $plan['closed_at']) {
        return 'Only an approved month that isn’t closed can be reviewed.';
    }
    if ($period >= date('Y-m')) {
        return 'The review is written once the month is over.';
    }
    if (mb_strlen($note) < 5) {
        return 'Write a short review.';
    }
    staff_run('UPDATE budget_plans SET review_note = ?, reviewed_by = ? WHERE id = ?', [mb_substr($note, 0, 2000), $session['user_id'], $plan['id']]);
    staff_notify(array_diff(staff_users_with_roles(['ceo']), [$session['user_id']]), staff_budget_label($period) . ' budget review ready', null, '/finance/budget?period=' . $period);
    staff_audit('budget.reviewed', $session['user_id'], 'budget', $period);
    return null;
}

function staff_budget_close(array $session, string $period): ?string
{
    $plan = staff_budget_plan($period);
    if (!$plan || $plan['status'] !== 'approved') {
        return 'Only an approved budget can be closed.';
    }
    if ($plan['closed_at']) {
        return 'That month is already closed.';
    }
    if (!$plan['review_note']) {
        return 'Finance needs to write the month-end review first.';
    }
    staff_run('UPDATE budget_plans SET closed_by = ?, closed_at = ? WHERE id = ?', [$session['user_id'], staff_now(), $plan['id']]);
    staff_audit('budget.closed', $session['user_id'], 'budget', $period);
    return null;
}

/**
 * 80% (to Finance) and 100% (to the CEO and Finance) alerts for an approved, open month, once
 * each per account. Amounts stay out of the message: it can show on a locked screen.
 */
function staff_budget_alerts(string $period): int
{
    $plan = staff_budget_plan($period);
    if (!$plan || $plan['status'] !== 'approved' || $plan['closed_at']) {
        return 0;
    }
    $spent = staff_budget_spent($period);
    $sent = 0;
    $href = '/finance/budget?period=' . $period;
    foreach (staff_all('SELECT l.*, a.name, a.system_key FROM budget_lines l JOIN acct_accounts a ON a.id = l.account_id WHERE l.plan_id = ?', [$plan['id']]) as $l) {
        $budget = (int) $l['amount_kobo'];
        $s = $spent[$l['account_id']] ?? 0;
        if ($budget <= 0) {
            continue;
        }
        $pct = (int) floor($s * 100 / $budget);
        $fixed = in_array($l['system_key'], STAFF_BUDGET_FIXED, true);
        if (($fixed ? $s > $budget : $pct >= 100) && !$l['over_at']) {
            staff_run('UPDATE budget_lines SET over_at = ?, warned_at = COALESCE(warned_at, ?) WHERE id = ?', [staff_now(), staff_now(), $l['id']]);
            staff_notify(staff_users_with_roles(['ceo', 'finance_officer']), $l['name'] . ' budget ' . ($s > $budget ? 'exceeded' : 'fully used'),
                $pct . '% of the ' . staff_budget_label($period) . ' budget is used. Finance can request a top-up.', $href);
            $sent++;
        } elseif (!$fixed && $pct >= STAFF_BUDGET_WARN && $pct < 100 && !$l['warned_at']) {
            staff_run('UPDATE budget_lines SET warned_at = ? WHERE id = ?', [staff_now(), $l['id']]);
            staff_notify(staff_users_with_roles(['finance_officer']), $l['name'] . ' budget ' . $pct . '% used', 'For ' . staff_budget_label($period) . '.', $href);
            $sent++;
        }
    }
    return $sent;
}
