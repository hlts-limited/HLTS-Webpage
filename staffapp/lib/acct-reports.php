<?php
/**
 * Accounting reports. Each returns plain arrays the pages show and the exports write out.
 * Income and expenses from earlier financial years are folded into retained earnings, so the
 * trial balance and balance sheet show this year's profit separately (no year-end journal needed).
 */
declare(strict_types=1);

/** First day of the financial year that $date falls in. */
function staff_acct_year_start(string $date): string
{
    $m = (int) staff_acct_settings()['year_start_month'];
    $y = (int) substr($date, 0, 4);
    if ((int) substr($date, 5, 2) < $m) {
        $y--;
    }
    return sprintf('%04d-%02d-01', $y, $m);
}

function staff_acct_day_before(string $date): string
{
    return (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
}

/** Signed balance in the account's normal direction from [debit, credit]. */
function staff_acct_signed(array $account, array $t): int
{
    return staff_acct_debit_normal($account['type']) ? $t[0] - $t[1] : $t[1] - $t[0];
}

/** Profit (income minus expenses) for posted entries in from..to. */
function staff_acct_profit(?string $from, ?string $to): int
{
    $totals = staff_acct_totals($from, $to);
    $profit = 0;
    foreach (staff_acct_accounts() as $id => $a) {
        $t = $totals[$id] ?? [0, 0];
        if ($a['type'] === 'income') {
            $profit += $t[1] - $t[0];
        } elseif ($a['type'] === 'expense') {
            $profit -= $t[0] - $t[1];
        }
    }
    return $profit;
}

/**
 * Trial balance as at a date: every account with a balance, in the debit or credit column.
 * Income and expenses are this financial year only; earlier years sit in retained earnings.
 */
function staff_acct_trial_balance(string $asOf): array
{
    $yearStart = staff_acct_year_start($asOf);
    $all = staff_acct_totals(null, $asOf);
    $thisYear = staff_acct_totals($yearStart, $asOf);
    $earlierProfit = staff_acct_profit(null, staff_acct_day_before($yearStart));
    $rows = [];
    $debits = 0;
    $credits = 0;
    foreach (staff_acct_accounts() as $id => $a) {
        $t = in_array($a['type'], ['income', 'expense'], true) ? ($thisYear[$id] ?? [0, 0]) : ($all[$id] ?? [0, 0]);
        $net = $t[0] - $t[1];
        if ($a['system_key'] === 'retained_earnings') {
            $net -= $earlierProfit; // a profit is a credit
        }
        if ($net === 0) {
            continue;
        }
        $rows[] = ['account' => $a, 'debit' => $net > 0 ? $net : 0, 'credit' => $net < 0 ? -$net : 0];
        $debits += max(0, $net);
        $credits += max(0, -$net);
    }
    return ['as_of' => $asOf, 'rows' => $rows, 'debits' => $debits, 'credits' => $credits];
}

/** Profit and loss for a period, grouped by kind of income and expense. */
function staff_acct_profit_and_loss(string $from, string $to): array
{
    $totals = staff_acct_totals($from, $to);
    $groups = ['income' => [], 'expense' => []];
    $sum = ['income' => 0, 'expense' => 0];
    foreach (staff_acct_accounts() as $id => $a) {
        if (!isset($groups[$a['type']])) {
            continue;
        }
        $amount = staff_acct_signed($a, $totals[$id] ?? [0, 0]);
        if ($amount === 0) {
            continue;
        }
        $label = STAFF_ACCT_SUBTYPES[$a['type']][$a['subtype']] ?? 'Other';
        $groups[$a['type']][$label][] = ['account' => $a, 'amount' => $amount];
        $sum[$a['type']] += $amount;
    }
    return ['from' => $from, 'to' => $to, 'income' => $groups['income'], 'expense' => $groups['expense'],
        'total_income' => $sum['income'], 'total_expense' => $sum['expense'], 'profit' => $sum['income'] - $sum['expense']];
}

/** Balance sheet as at a date. Balances when assets = liabilities + equity. */
function staff_acct_balance_sheet(string $asOf): array
{
    $yearStart = staff_acct_year_start($asOf);
    $totals = staff_acct_totals(null, $asOf);
    $earlierProfit = staff_acct_profit(null, staff_acct_day_before($yearStart));
    $yearProfit = staff_acct_profit($yearStart, $asOf);
    $out = ['as_of' => $asOf, 'asset' => [], 'liability' => [], 'equity' => [], 'total_asset' => 0, 'total_liability' => 0, 'total_equity' => 0];
    foreach (staff_acct_accounts() as $id => $a) {
        if (!in_array($a['type'], ['asset', 'liability', 'equity'], true)) {
            continue;
        }
        $amount = staff_acct_signed($a, $totals[$id] ?? [0, 0]);
        if ($a['system_key'] === 'retained_earnings') {
            $amount += $earlierProfit;
        }
        if ($amount === 0) {
            continue;
        }
        $label = STAFF_ACCT_SUBTYPES[$a['type']][$a['subtype']] ?? 'Other';
        $out[$a['type']][$label][] = ['account' => $a, 'amount' => $amount];
        $out['total_' . $a['type']] += $amount;
    }
    if ($yearProfit !== 0) {
        $out['equity']['This year'][] = ['account' => ['code' => '', 'name' => 'Profit this year (so far)', 'id' => ''], 'amount' => $yearProfit];
        $out['total_equity'] += $yearProfit;
    }
    $out['difference'] = $out['total_asset'] - $out['total_liability'] - $out['total_equity'];
    return $out;
}

/**
 * Cash flow for a period: money in and out of cash, bank and Paystack accounts, sorted by what
 * the other side of each entry was. Buying or selling fixed assets is investing; capital and
 * loans are financing; everything else is operating. Transfers between cash accounts cancel out.
 */
function staff_acct_cash_flow(string $from, string $to): array
{
    $accounts = staff_acct_accounts();
    $isCash = fn ($id) => isset($accounts[$id]) && in_array($accounts[$id]['subtype'], ['cash', 'bank'], true);
    $opening = 0;
    $closing = 0;
    $before = staff_acct_totals(null, staff_acct_day_before($from));
    $after = staff_acct_totals(null, $to);
    foreach ($accounts as $id => $a) {
        if ($isCash($id)) {
            $opening += ($before[$id] ?? [0, 0])[0] - ($before[$id] ?? [0, 0])[1];
            $closing += ($after[$id] ?? [0, 0])[0] - ($after[$id] ?? [0, 0])[1];
        }
    }
    $sections = ['operating' => [], 'investing' => [], 'financing' => []];
    $lines = staff_all("SELECT l.entry_id, l.account_id, l.debit_kobo, l.credit_kobo FROM acct_lines l JOIN acct_entries e ON e.id = l.entry_id
        WHERE e.status = 'posted' AND e.entry_date >= ? AND e.entry_date <= ? ORDER BY l.entry_id, l.line_no", [$from, $to]);
    $byEntry = [];
    foreach ($lines as $l) {
        $byEntry[(int) $l['entry_id']][] = $l;
    }
    foreach ($byEntry as $entryLines) {
        $cash = 0;
        $others = [];
        foreach ($entryLines as $l) {
            $net = (int) $l['debit_kobo'] - (int) $l['credit_kobo'];
            if ($isCash($l['account_id'])) {
                $cash += $net;
            } else {
                $others[] = [$l['account_id'], -$net]; // what this side contributed to cash
            }
        }
        if ($cash === 0 || !$others) {
            continue;
        }
        // Share the cash movement across the other side in proportion (one line is the usual case).
        $base = array_sum(array_map(fn ($o) => $o[1], $others));
        $given = 0;
        foreach ($others as $i => [$accountId, $part]) {
            $amount = $i === count($others) - 1 || $base === 0 ? $cash - $given : intdiv($cash * $part, $base);
            $given += $amount;
            $a = $accounts[$accountId];
            $section = in_array($a['subtype'], ['fixed_asset', 'accum_depr'], true) ? 'investing'
                : (($a['type'] === 'equity' || $a['subtype'] === 'loan') ? 'financing' : 'operating');
            $key = $a['code'] . ' ' . $a['name'];
            $sections[$section][$key] = ($sections[$section][$key] ?? 0) + $amount;
        }
    }
    $totals = [];
    foreach ($sections as $name => &$items) {
        $items = array_filter($items);
        ksort($items);
        $totals[$name] = array_sum($items);
    }
    $net = array_sum($totals);
    return ['from' => $from, 'to' => $to, 'sections' => $sections, 'totals' => $totals, 'net' => $net,
        'opening' => $opening, 'closing' => $closing, 'difference' => $opening + $net - $closing];
}

/** One account's entries for a period with a running balance. */
function staff_acct_general_ledger(string $accountId, string $from, string $to): ?array
{
    $a = staff_acct_account($accountId);
    if (!$a) {
        return null;
    }
    $opening = staff_acct_signed($a, staff_acct_totals(null, staff_acct_day_before($from))[$a['id']] ?? [0, 0]);
    $rows = staff_all("SELECT l.*, e.number, e.entry_date, e.memo, e.source, e.id AS entry_id FROM acct_lines l JOIN acct_entries e ON e.id = l.entry_id
        WHERE l.account_id = ? AND e.status = 'posted' AND e.entry_date >= ? AND e.entry_date <= ? ORDER BY e.entry_date, e.id, l.line_no", [$a['id'], $from, $to]);
    $balance = $opening;
    $debits = 0;
    $credits = 0;
    foreach ($rows as &$r) {
        $d = (int) $r['debit_kobo'];
        $c = (int) $r['credit_kobo'];
        $balance += staff_acct_debit_normal($a['type']) ? $d - $c : $c - $d;
        $r['balance'] = $balance;
        $debits += $d;
        $credits += $c;
    }
    return ['account' => $a, 'from' => $from, 'to' => $to, 'opening' => $opening, 'rows' => $rows, 'debits' => $debits, 'credits' => $credits, 'closing' => $balance];
}

// ---- Exports (rows for CSV / Excel) -----------------------------------------------------------------

/** Kobo as a plain number of naira for spreadsheets (e.g. 1234.5). */
function staff_acct_cell(int $kobo): float
{
    return round($kobo / 100, 2);
}

function staff_acct_export_rows(string $report, array $data): array
{
    switch ($report) {
        case 'trial-balance':
            $rows = [['Trial balance as at ' . $data['as_of']], [], ['Code', 'Account', 'Debit', 'Credit']];
            foreach ($data['rows'] as $r) {
                $rows[] = [$r['account']['code'], $r['account']['name'], $r['debit'] ? staff_acct_cell($r['debit']) : '', $r['credit'] ? staff_acct_cell($r['credit']) : ''];
            }
            $rows[] = ['', 'Total', staff_acct_cell($data['debits']), staff_acct_cell($data['credits'])];
            return $rows;
        case 'profit-loss':
            $rows = [['Profit and loss, ' . $data['from'] . ' to ' . $data['to']], []];
            foreach (['income' => 'Income', 'expense' => 'Expenses'] as $k => $title) {
                $rows[] = [$title];
                foreach ($data[$k] as $group => $items) {
                    foreach ($items as $i) {
                        $rows[] = [$i['account']['code'], $i['account']['name'], $group, staff_acct_cell($i['amount'])];
                    }
                }
                $rows[] = ['', 'Total ' . strtolower($title), '', staff_acct_cell($data['total_' . $k])];
                $rows[] = [];
            }
            $rows[] = ['', $data['profit'] >= 0 ? 'Profit' : 'Loss', '', staff_acct_cell($data['profit'])];
            return $rows;
        case 'balance-sheet':
            $rows = [['Balance sheet as at ' . $data['as_of']], []];
            foreach (['asset' => 'Assets', 'liability' => 'Liabilities', 'equity' => 'Equity'] as $k => $title) {
                $rows[] = [$title];
                foreach ($data[$k] as $group => $items) {
                    foreach ($items as $i) {
                        $rows[] = [$i['account']['code'], $i['account']['name'], $group, staff_acct_cell($i['amount'])];
                    }
                }
                $rows[] = ['', 'Total ' . strtolower($title), '', staff_acct_cell($data['total_' . $k])];
                $rows[] = [];
            }
            return $rows;
        case 'cash-flow':
            $rows = [['Cash flow, ' . $data['from'] . ' to ' . $data['to']], [], ['', 'Cash at the start', staff_acct_cell($data['opening'])], []];
            foreach (['operating' => 'Day-to-day running', 'investing' => 'Buying and selling assets', 'financing' => 'Capital and loans'] as $k => $title) {
                $rows[] = [$title];
                foreach ($data['sections'][$k] as $name => $amount) {
                    $rows[] = ['', $name, staff_acct_cell($amount)];
                }
                $rows[] = ['', 'Net ' . strtolower($title), staff_acct_cell($data['totals'][$k])];
                $rows[] = [];
            }
            $rows[] = ['', 'Cash at the end', staff_acct_cell($data['closing'])];
            return $rows;
        case 'ledger':
            $a = $data['account'];
            $rows = [['General ledger: ' . $a['code'] . ' ' . $a['name'] . ', ' . $data['from'] . ' to ' . $data['to']], [], ['Date', 'Entry', 'Details', 'Debit', 'Credit', 'Balance'], ['', '', 'Brought forward', '', '', staff_acct_cell($data['opening'])]];
            foreach ($data['rows'] as $r) {
                $rows[] = [$r['entry_date'], $r['number'], $r['description'] ?: $r['memo'], (int) $r['debit_kobo'] ? staff_acct_cell((int) $r['debit_kobo']) : '', (int) $r['credit_kobo'] ? staff_acct_cell((int) $r['credit_kobo']) : '', staff_acct_cell($r['balance'])];
            }
            $rows[] = ['', '', 'Total and closing balance', staff_acct_cell($data['debits']), staff_acct_cell($data['credits']), staff_acct_cell($data['closing'])];
            return $rows;
        case 'journals':
            $rows = [['Date', 'Entry', 'Status', 'Source', 'Memo', 'Code', 'Account', 'Debit', 'Credit', 'Line note']];
            foreach ($data as $e) {
                foreach ($e['lines'] as $l) {
                    $rows[] = [$e['entry_date'], $e['number'], $e['status'], $e['source'], $e['memo'], $l['code'], $l['account_name'],
                        (int) $l['debit_kobo'] ? staff_acct_cell((int) $l['debit_kobo']) : '', (int) $l['credit_kobo'] ? staff_acct_cell((int) $l['credit_kobo']) : '', (string) $l['description']];
                }
            }
            return $rows;
    }
    return [];
}
