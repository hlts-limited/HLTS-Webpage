<?php
/**
 * Bank reconciliation: bring in a statement (CSV or Excel), then match each statement line to
 * the entry in the books. Same amount and a close date are suggested; sure matches can be
 * matched in one go; anything only on the statement (bank charges, say) can be posted from it.
 */
declare(strict_types=1);

const STAFF_BANK_MAX_BYTES = 5000000;

/** Which column is which, by the header words Nigerian banks use. */
const STAFF_BANK_HEADERS = [
    'date' => ['transaction date', 'trans date', 'tran date', 'txn date', 'posting date', 'post date', 'date', 'value date'],
    'description' => ['narration', 'description', 'details', 'transaction details', 'remarks', 'particulars', 'narrative', 'memo'],
    'reference' => ['reference', 'ref', 'ref no', 'reference number', 'transaction reference', 'cheque no', 'chq no', 'document number'],
    'out' => ['debit', 'debits', 'withdrawal', 'withdrawals', 'money out', 'paid out', 'dr', 'debit amount'],
    'in' => ['credit', 'credits', 'deposit', 'deposits', 'lodgement', 'lodgements', 'money in', 'paid in', 'cr', 'credit amount'],
    'amount' => ['amount', 'transaction amount', 'amount (ngn)', 'amount(ngn)'],
];

function staff_bank_accounts(): array
{
    return array_values(array_filter(staff_acct_accounts(true), fn ($a) => in_array($a['subtype'], ['bank', 'cash'], true)));
}

/** Read the statement into [date, description, reference, amount kobo] rows, or ['error' => …]. */
function staff_bank_parse(string $bytes): array
{
    $rows = str_starts_with($bytes, "PK\x03\x04") ? staff_read_xlsx($bytes) : staff_read_csv($bytes);
    if ($rows === null) {
        return ['error' => 'That file couldn’t be read. Save the statement as CSV or Excel (.xlsx) and try again.'];
    }
    // Find the header row in the first 25 rows.
    $map = null;
    $headerAt = 0;
    foreach (array_slice($rows, 0, 25) as $i => $row) {
        $found = [];
        $rank = [];
        foreach ($row as $c => $cell) {
            $cell = strtolower(trim(preg_replace('/\s+/', ' ', (string) $cell), " .:"));
            foreach (STAFF_BANK_HEADERS as $field => $words) {
                $at = array_search($cell, $words, true);
                // Earlier words win (so the transaction date beats the value date).
                if ($at !== false && (!isset($rank[$field]) || $at < $rank[$field])) {
                    $found[$field] = $c;
                    $rank[$field] = $at;
                    break;
                }
            }
        }
        if (isset($found['date']) && (isset($found['amount']) || isset($found['in']) || isset($found['out']))) {
            $map = $found;
            $headerAt = $i;
            break;
        }
    }
    if (!$map) {
        return ['error' => 'The statement needs a header row with a date column and either an amount column or debit and credit columns.'];
    }
    $out = [];
    $skipped = 0;
    foreach (array_slice($rows, $headerAt + 1) as $row) {
        $date = staff_bank_date((string) ($row[$map['date']] ?? ''));
        if (!$date) {
            $skipped++; // totals, blank lines, "opening balance" rows
            continue;
        }
        if (isset($map['amount'])) {
            $amount = staff_bank_amount((string) ($row[$map['amount']] ?? ''));
        } else {
            $in = staff_bank_amount((string) ($row[$map['in']] ?? '')) ?? 0;
            $outAmount = staff_bank_amount((string) ($row[$map['out']] ?? '')) ?? 0;
            $amount = abs($in) - abs($outAmount);
        }
        if (!$amount) {
            $skipped++;
            continue;
        }
        $out[] = [
            'date' => $date,
            'description' => mb_substr(trim((string) ($row[$map['description'] ?? -1] ?? '')) ?: '(no description)', 0, 300),
            'reference' => mb_substr(trim((string) ($row[$map['reference'] ?? -1] ?? '')), 0, 100) ?: null,
            'amount' => $amount,
        ];
    }
    if (!$out) {
        return ['error' => 'No transactions were found under the header row.'];
    }
    return ['rows' => $out, 'skipped' => $skipped];
}

function staff_bank_date(string $text): ?string
{
    $text = trim($text);
    if ($text === '') {
        return null;
    }
    if (preg_match('/^\d{5}(\.\d+)?$/', $text)) { // Excel serial number
        $d = (new DateTimeImmutable('1899-12-30'))->modify('+' . (int) $text . ' days');
        return $d->format('Y-m-d');
    }
    $text = preg_replace('/\s+\d{1,2}:\d{2}(:\d{2})?(\s?[AP]M)?$/i', '', $text); // drop a time
    foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'd-M-Y', 'd M Y', 'd-M-y', 'd/m/y', 'j/n/Y', 'j-M-Y', 'd F Y', 'M d, Y', 'Y/m/d'] as $f) {
        $d = DateTimeImmutable::createFromFormat('!' . $f, $text);
        if ($d && $d->format($f) === $text && $d->format('Y') > '2000') {
            return $d->format('Y-m-d');
        }
    }
    return null;
}

/** "1,250.00", "(1,250.00)", "-1250", "1,250.00 DR" → kobo (signed); null if not a number. */
function staff_bank_amount(string $text): ?int
{
    $t = strtoupper(trim(str_replace(['₦', 'NGN', ',', ' '], '', $text)));
    if ($t === '' || $t === '-') {
        return null;
    }
    $negative = false;
    if (preg_match('/^\((.*)\)$/', $t, $m)) {
        [$t, $negative] = [$m[1], true];
    }
    if (str_ends_with($t, 'DR')) {
        [$t, $negative] = [substr($t, 0, -2), true];
    } elseif (str_ends_with($t, 'CR')) {
        $t = substr($t, 0, -2);
    }
    if (str_starts_with($t, '-')) {
        [$t, $negative] = [substr($t, 1), !$negative];
    }
    if (!preg_match('/^\d+(\.\d+)?$/', $t)) {
        return null;
    }
    $kobo = (int) round(((float) $t) * 100);
    return $negative ? -$kobo : $kobo;
}

/** Bring a statement in. The same line imported twice is skipped. Returns counts or ['error' => …]. */
function staff_bank_import(array $session, string $accountId, ?array $file): array
{
    $account = staff_acct_account($accountId);
    if (!$account || !in_array($account['subtype'], ['bank', 'cash'], true)) {
        return ['error' => 'Choose the bank account this statement is for.'];
    }
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file_or_test((string) $file['tmp_name'])) {
        return ['error' => 'Choose the statement file.'];
    }
    if ((int) $file['size'] > STAFF_BANK_MAX_BYTES) {
        return ['error' => 'That file is too big. The limit is 5 MB.'];
    }
    $parsed = staff_bank_parse((string) file_get_contents((string) $file['tmp_name']));
    if (isset($parsed['error'])) {
        return $parsed;
    }
    $importId = staff_uuid();
    $added = 0;
    $dupes = 0;
    $seen = [];
    $pdo = staff_db();
    $pdo->beginTransaction();
    foreach ($parsed['rows'] as $r) {
        // Two identical lines on one day (two transfer fees, say) stay two lines.
        $base = $r['date'] . '|' . $r['amount'] . '|' . mb_strtolower($r['description']) . '|' . $r['reference'];
        $seen[$base] = ($seen[$base] ?? 0) + 1;
        $fp = hash('sha256', $base . '|' . $seen[$base]);
        if (staff_value('SELECT 1 FROM acct_bank_lines WHERE account_id = ? AND fingerprint = ?', [$account['id'], $fp])) {
            $dupes++;
            continue;
        }
        staff_insert('acct_bank_lines', [
            'account_id' => $account['id'], 'import_id' => $importId, 'line_date' => $r['date'], 'description' => $r['description'],
            'reference' => $r['reference'], 'amount_kobo' => $r['amount'], 'fingerprint' => $fp,
            'matched_line_id' => null, 'matched_by' => null, 'matched_at' => null,
        ]);
        $added++;
    }
    staff_insert('acct_bank_imports', [
        'id' => $importId, 'account_id' => $account['id'], 'file_name' => staff_clean_filename((string) ($file['name'] ?? 'statement'), pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION) ?: 'csv'),
        'rows_added' => $added, 'rows_skipped' => $dupes + $parsed['skipped'], 'imported_by' => $session['user_id'], 'created_at' => staff_now(),
    ]);
    $pdo->commit();
    staff_audit('accounts.statement_imported', $session['user_id'], 'account', $account['id'], ['added' => $added, 'already_there' => $dupes]);
    return ['added' => $added, 'duplicates' => $dupes, 'skipped' => $parsed['skipped']];
}

/** Statement lines for an account: 'unmatched', 'matched' or 'all'. */
function staff_bank_lines(string $accountId, string $show = 'unmatched'): array
{
    $sql = 'SELECT b.*, l.entry_id, e.number AS entry_number FROM acct_bank_lines b LEFT JOIN acct_lines l ON l.id = b.matched_line_id LEFT JOIN acct_entries e ON e.id = l.entry_id WHERE b.account_id = ?';
    if ($show === 'unmatched') {
        $sql .= ' AND b.matched_line_id IS NULL';
    } elseif ($show === 'matched') {
        $sql .= ' AND b.matched_line_id IS NOT NULL';
    }
    return staff_all($sql . ' ORDER BY b.line_date DESC, b.id DESC LIMIT 500', [$accountId]);
}

/** Lines in the books on this account that no statement line is matched to yet. */
function staff_bank_unmatched_ledger(string $accountId, ?string $from = null): array
{
    $sql = "SELECT l.*, e.number, e.entry_date, e.memo FROM acct_lines l JOIN acct_entries e ON e.id = l.entry_id
        WHERE l.account_id = ? AND e.status = 'posted' AND NOT EXISTS (SELECT 1 FROM acct_bank_lines b WHERE b.matched_line_id = l.id)";
    $params = [$accountId];
    if ($from) {
        $sql .= ' AND e.entry_date >= ?';
        $params[] = $from;
    }
    return staff_all($sql . ' ORDER BY e.entry_date DESC, l.id DESC LIMIT 500', $params);
}

/** Entries in the books that could be this statement line: same amount, within 10 days, closest first. */
function staff_bank_suggestions(array $bankLine, int $days = 10): array
{
    $amount = (int) $bankLine['amount_kobo'];
    $from = (new DateTimeImmutable($bankLine['line_date']))->modify("-$days days")->format('Y-m-d');
    $to = (new DateTimeImmutable($bankLine['line_date']))->modify("+$days days")->format('Y-m-d');
    $rows = staff_all("SELECT l.*, e.number, e.entry_date, e.memo FROM acct_lines l JOIN acct_entries e ON e.id = l.entry_id
        WHERE l.account_id = ? AND e.status = 'posted' AND e.entry_date >= ? AND e.entry_date <= ?
        AND l.debit_kobo = ? AND l.credit_kobo = ? AND NOT EXISTS (SELECT 1 FROM acct_bank_lines b WHERE b.matched_line_id = l.id)",
        [$bankLine['account_id'], $from, $to, max(0, $amount), max(0, -$amount)]);
    $day = strtotime($bankLine['line_date']);
    usort($rows, fn ($a, $b) => abs(strtotime($a['entry_date']) - $day) <=> abs(strtotime($b['entry_date']) - $day));
    return $rows;
}

function staff_bank_match(array $session, int $bankLineId, int $ledgerLineId): ?string
{
    $b = staff_one('SELECT * FROM acct_bank_lines WHERE id = ?', [$bankLineId]);
    $l = staff_one("SELECT l.* FROM acct_lines l JOIN acct_entries e ON e.id = l.entry_id WHERE l.id = ? AND e.status = 'posted'", [$ledgerLineId]);
    if (!$b || !$l || $b['account_id'] !== $l['account_id']) {
        return 'Those two don’t belong to the same account.';
    }
    if ($b['matched_line_id']) {
        return 'That statement line is already matched.';
    }
    if (staff_value('SELECT 1 FROM acct_bank_lines WHERE matched_line_id = ?', [$ledgerLineId])) {
        return 'That entry is already matched to another statement line.';
    }
    if ((int) $l['debit_kobo'] - (int) $l['credit_kobo'] !== (int) $b['amount_kobo']) {
        return 'The amounts are different, so they can’t be matched.';
    }
    staff_run('UPDATE acct_bank_lines SET matched_line_id = ?, matched_by = ?, matched_at = ? WHERE id = ? AND matched_line_id IS NULL', [$ledgerLineId, $session['user_id'], staff_now(), $bankLineId]);
    return null;
}

function staff_bank_unmatch(array $session, int $bankLineId): void
{
    staff_run('UPDATE acct_bank_lines SET matched_line_id = NULL, matched_by = NULL, matched_at = NULL WHERE id = ?', [$bankLineId]);
    staff_audit('accounts.bank_unmatched', $session['user_id'], 'bank_line', (string) $bankLineId);
}

/**
 * Match the sure ones: a statement line with exactly one entry of the same amount within 3 days,
 * where that entry isn't also the only candidate for another line. Returns how many were matched.
 */
function staff_bank_auto_match(array $session, string $accountId): int
{
    $claims = [];
    foreach (staff_bank_lines($accountId) as $b) {
        $s = staff_bank_suggestions($b, 3);
        if (count($s) === 1) {
            $claims[(int) $s[0]['id']][] = (int) $b['id'];
        }
    }
    $n = 0;
    foreach ($claims as $ledgerId => $bankIds) {
        if (count($bankIds) === 1 && staff_bank_match($session, $bankIds[0], $ledgerId) === null) {
            $n++;
        }
    }
    if ($n) {
        staff_audit('accounts.bank_auto_matched', $session['user_id'], 'account', $accountId, ['count' => $n]);
    }
    return $n;
}

/** Post a statement line that isn't in the books yet (e.g. bank charges) and match it. */
function staff_bank_post_line(array $session, int $bankLineId, string $otherAccountId, string $memo)
{
    $b = staff_one('SELECT * FROM acct_bank_lines WHERE id = ?', [$bankLineId]);
    if (!$b || $b['matched_line_id']) {
        return ['error' => 'That statement line is already matched.'];
    }
    $other = staff_acct_account($otherAccountId);
    if (!$other || $other['id'] === $b['account_id']) {
        return ['error' => 'Choose the account for the other side (for bank charges, Bank charges).'];
    }
    $amount = (int) $b['amount_kobo'];
    $pdo = staff_db();
    $pdo->beginTransaction();
    $id = staff_acct_post(['date' => $b['line_date'], 'memo' => trim($memo) !== '' ? trim($memo) : $b['description'], 'source' => 'bank', 'source_ref' => (string) $bankLineId], [
        ['account' => $b['account_id'], 'debit' => max(0, $amount), 'credit' => max(0, -$amount), 'description' => $b['description']],
        ['account' => $other['id'], 'debit' => max(0, -$amount), 'credit' => max(0, $amount)],
    ], $session['user_id']);
    if (is_array($id)) {
        $pdo->rollBack();
        return $id;
    }
    $lineId = (int) staff_value('SELECT id FROM acct_lines WHERE entry_id = ? AND line_no = 1', [$id]);
    staff_run('UPDATE acct_bank_lines SET matched_line_id = ?, matched_by = ?, matched_at = ? WHERE id = ?', [$lineId, $session['user_id'], staff_now(), $bankLineId]);
    $pdo->commit();
    staff_audit('accounts.bank_line_posted', $session['user_id'], 'entry', (string) $id);
    return $id;
}

/** Totals for the reconciliation summary. */
function staff_bank_summary(string $accountId): array
{
    return [
        'balance' => staff_acct_balance_of($accountId),
        'statement_unmatched' => (int) staff_value('SELECT COUNT(*) FROM acct_bank_lines WHERE account_id = ? AND matched_line_id IS NULL', [$accountId]),
        'statement_unmatched_total' => (int) staff_value('SELECT COALESCE(SUM(amount_kobo), 0) FROM acct_bank_lines WHERE account_id = ? AND matched_line_id IS NULL', [$accountId]),
        'last_statement_date' => staff_value('SELECT MAX(line_date) FROM acct_bank_lines WHERE account_id = ?', [$accountId]),
        'imports' => staff_all('SELECT i.*, u.name AS by_name FROM acct_bank_imports i LEFT JOIN users u ON u.id = i.imported_by WHERE i.account_id = ? ORDER BY i.created_at DESC LIMIT 5', [$accountId]),
    ];
}
