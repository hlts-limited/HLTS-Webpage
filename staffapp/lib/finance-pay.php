<?php
/**
 * Clients paying invoices online from the invoice's pay link (no sign-in). A payment is only
 * recorded after Paystack itself confirms it, once, whether the confirmation arrives from the
 * client's browser coming back or from Paystack's webhook (whichever comes second does nothing).
 *
 * Mock mode (a computer without a Paystack key) pretends the payment went through, so the whole
 * flow can be tried locally. On the server without a key, online payment is simply not offered.
 */

declare(strict_types=1);

function staff_fin_invoice_by_token(string $token): ?array
{
    if (!preg_match('/^[A-Za-z0-9_-]{20,40}$/', $token)) {
        return null;
    }
    $id = staff_value('SELECT id FROM invoices WHERE pay_token = ? AND deleted_at IS NULL', [$token]);
    return $id ? staff_fin_invoice((string) $id) : null;
}

/** Start an online payment of the whole balance. Returns ['url' => Paystack checkout] or ['error' => …]. */
function staff_fin_checkout(array $inv, string $email): array
{
    $mode = staff_paystack_mode();
    if ($mode === 'off') {
        return ['error' => 'Online payment isn’t available at the moment. Please pay by bank transfer.'];
    }
    if ($inv['status'] !== 'issued' || staff_fin_balance($inv) <= 0) {
        return ['error' => 'There is nothing left to pay on this invoice.'];
    }
    $email = trim($email);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['error' => 'Enter an email address for your Paystack receipt.'];
    }
    $amount = staff_fin_balance($inv);
    $reference = 'hlts_inv_' . bin2hex(random_bytes(10));
    staff_insert('invoice_checkouts', ['reference' => $reference, 'invoice_id' => $inv['id'], 'amount_kobo' => $amount, 'email' => mb_substr($email, 0, 191), 'created_at' => staff_now()]);
    $back = staff_fin_base_url() . '/pay/' . $inv['pay_token'] . '/done';
    if ($mode === 'mock') {
        return ['url' => '/pay/' . $inv['pay_token'] . '/done?reference=' . $reference];
    }
    $r = staff_paystack_call('POST', '/transaction/initialize', [
        'email' => $email, 'amount' => $amount, 'currency' => 'NGN', 'reference' => $reference, 'callback_url' => $back,
        'metadata' => ['invoice_id' => $inv['id'], 'invoice_number' => $inv['number'], 'client' => $inv['client_name']],
    ]);
    if (isset($r['error'])) {
        error_log('[finance checkout] ' . $r['error']);
        return ['error' => 'Paystack couldn’t start the payment just now. Please try again in a few minutes, or pay by bank transfer.'];
    }
    $url = (string) ($r['data']['authorization_url'] ?? '');
    return str_starts_with($url, 'https://') ? ['url' => $url] : ['error' => 'Paystack couldn’t start the payment. Please try again.'];
}

/** Paystack's answer for a charge: ['status', 'amount', 'fees', 'paid_at', 'channel', 'currency'] or ['error']. */
function staff_fin_verify_charge(string $reference, array $checkout): array
{
    if (staff_paystack_mode() === 'mock') {
        $fee = min(200000, (int) round($checkout['amount_kobo'] * 0.015) + ($checkout['amount_kobo'] >= 250000 ? 10000 : 0));
        return ['status' => 'success', 'amount' => (int) $checkout['amount_kobo'], 'fees' => $fee, 'paid_at' => gmdate('c'), 'channel' => 'card', 'currency' => 'NGN'];
    }
    $r = staff_paystack_call('GET', '/transaction/verify/' . rawurlencode($reference));
    if (isset($r['error'])) {
        return ['error' => $r['error']];
    }
    $d = (array) $r['data'];
    return ['status' => (string) ($d['status'] ?? ''), 'amount' => (int) ($d['amount'] ?? 0), 'fees' => (int) ($d['fees'] ?? 0),
        'paid_at' => $d['paid_at'] ?? null, 'channel' => $d['channel'] ?? null, 'currency' => (string) ($d['currency'] ?? '')];
}

/**
 * Confirm a charge with Paystack and record it against its invoice, once.
 * Returns ['ok' => true, 'amount' => kobo, 'already' => bool] or ['ok' => false, 'reason' => text].
 */
function staff_fin_apply_charge(string $reference): array
{
    if (!str_starts_with($reference, 'hlts_inv_')) {
        return ['ok' => false, 'reason' => 'Not an invoice payment.'];
    }
    $done = staff_one('SELECT amount_kobo FROM invoice_payments WHERE paystack_reference = ?', [$reference]);
    if ($done) {
        return ['ok' => true, 'amount' => (int) $done['amount_kobo'], 'already' => true];
    }
    $checkout = staff_one('SELECT * FROM invoice_checkouts WHERE reference = ?', [$reference]);
    if (!$checkout) {
        return ['ok' => false, 'reason' => 'That payment wasn’t started from one of our invoices.'];
    }
    $charge = staff_fin_verify_charge($reference, $checkout);
    if (isset($charge['error'])) {
        return ['ok' => false, 'reason' => 'We couldn’t confirm the payment with Paystack yet. If money left your account, it will show here shortly.'];
    }
    if ($charge['status'] !== 'success') {
        return ['ok' => false, 'reason' => $charge['status'] === 'abandoned' ? 'The payment wasn’t completed.' : 'Payment status: ' . $charge['status'] . '.'];
    }
    if ($charge['currency'] !== 'NGN' || $charge['amount'] <= 0) {
        return ['ok' => false, 'reason' => 'Unexpected payment details. Finance has been told.'];
    }
    $inv = staff_one('SELECT i.*, c.kind FROM invoices i JOIN clients c ON c.id = i.client_id WHERE i.id = ?', [$checkout['invoice_id']]);
    if (!$inv) {
        return ['ok' => false, 'reason' => 'The invoice for this payment wasn’t found.'];
    }
    $paid = $charge['amount'];
    // A voided invoice owes nothing: the money is held as fees paid in advance and Finance sorts it out.
    $balance = $inv['status'] === 'issued' ? staff_fin_balance($inv) : 0;
    $excess = max(0, $paid - $balance);
    $date = $charge['paid_at'] ? date('Y-m-d', strtotime((string) $charge['paid_at'])) : staff_fin_today();
    if (staff_acct_date_problem($date)) {
        $date = staff_fin_today(); // e.g. the month was closed before the payment arrived
    }
    if ($problem = staff_acct_date_problem($date)) {
        error_log('[finance paystack] cannot post ' . $reference . ': ' . $problem);
        staff_notify(staff_users_with_roles(['ceo', 'finance_officer']), 'An online payment couldn’t be recorded', $inv['client_name'] . ' paid ' . staff_naira($paid) . ' (' . $reference . '). ' . $problem, '/finance');
        return ['ok' => false, 'reason' => 'Your payment was received. Our finance team will confirm it shortly.'];
    }
    $paystack = staff_acct_account('paystack');
    $r = staff_fin_apply_payment($inv, [
        'paid_on' => $date, 'amount_kobo' => $paid, 'wht_kobo' => 0, 'fee_kobo' => min($paid, max(0, $charge['fees'])), 'excess_kobo' => $excess,
        'method' => 'paystack', 'account_id' => $paystack['id'], 'reference' => $charge['channel'] ? 'Paystack ' . $charge['channel'] : 'Paystack', 'paystack_reference' => $reference,
    ], null);
    if (is_array($r)) {
        if (!empty($r['already'])) {
            return ['ok' => true, 'amount' => $paid, 'already' => true];
        }
        error_log('[finance paystack] ' . $reference . ': ' . $r['error']);
        staff_notify(staff_users_with_roles(['ceo', 'finance_officer']), 'An online payment needs checking', $inv['client_name'] . ' paid ' . staff_naira($paid) . ' (' . $reference . '): ' . $r['error'], '/finance');
        return ['ok' => false, 'reason' => 'Your payment was received. Our finance team will confirm it shortly.'];
    }
    $title = $inv['client_name'] . ' paid ' . staff_naira($paid) . ' online';
    $body = ($inv['number'] ?? 'Invoice') . ($excess ? '. ' . staff_naira($excess) . ' of it is more than was owed and is held as fees paid in advance: check it.' : '.');
    staff_notify(staff_users_with_roles(['ceo', 'finance_officer']), $title, $body, '/finance/invoices/' . $inv['id']);
    return ['ok' => true, 'amount' => $paid, 'already' => false];
}

/** Paystack's webhook: signed with the secret key (HMAC SHA-512 of the raw body). */
function staff_fin_webhook(string $raw, string $signature): int
{
    $key = trim((string) config('paystack.secret_key', ''));
    if ($key === '' || $signature === '' || !hash_equals(hash_hmac('sha512', $raw, $key), $signature)) {
        return 401;
    }
    $event = json_decode($raw, true);
    if (!is_array($event)) {
        return 400;
    }
    $reference = (string) ($event['data']['reference'] ?? '');
    if (($event['event'] ?? '') === 'charge.success' && str_starts_with($reference, 'hlts_inv_')) {
        staff_fin_apply_charge($reference);
    }
    return 200; // other events (transfers are checked from the payroll page) are acknowledged
}
