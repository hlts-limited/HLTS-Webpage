<?php
/**
 * Clients (CRM) pages: overview, leads, clients, contacts, the activity log, terms and contracts,
 * the price guide and what the website sent, plus the website's own endpoints.
 */

declare(strict_types=1);

function staff_crm_view(array $session, string $view, string $title, string $tab, array $vars = [], int $status = 200): void
{
    staff_app_view($session, $view, $vars + [
        'title' => $title, 'current' => '/clients', 'tab' => $tab, 'flash' => staff_take_flash($session),
    ], $status);
}

function staff_crm_missing(array $session): void
{
    staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
}

function staff_crm_denied(array $session): void
{
    staff_app_view($session, 'denied', ['title' => 'Not allowed'], 403);
}

/** Flash the outcome and go back. */
function staff_crm_back(array $session, string $to, ?string $error, string $ok): void
{
    staff_flash($session, $error ?? $ok);
    staff_redirect($to);
}

// ---- Overview -------------------------------------------------------------------------------------------

function staff_page_crm(array $session): void
{
    staff_daily_jobs();
    $everyone = staff_can($session['roles'], 'crm.write') && in_array('ceo', $session['roles'], true);
    staff_crm_view($session, 'crm', 'Clients', 'overview', [
        'pipeline' => staff_crm_pipeline(),
        'results' => staff_crm_results(substr(staff_fin_today(), 0, 4) . '-01-01'),
        'followUps' => staff_crm_follow_ups(staff_can($session['roles'], 'crm.write') && !$everyone ? $session['user_id'] : null),
        'newLeads' => array_slice(staff_crm_leads(['stage' => 'new']), 0, 8),
        'ending' => staff_crm_contracts(['ending' => true]),
        'webCounts' => staff_can($session['roles'], 'website.inbox') ? staff_web_counts($session['roles']) : [],
        'clientCount' => (int) staff_value('SELECT COUNT(*) FROM clients WHERE active = 1'),
        'term' => staff_crm_current_term(),
    ]);
}

// ---- Leads ----------------------------------------------------------------------------------------------

function staff_page_crm_leads(array $session): void
{
    $f = ['stage' => (string) ($_GET['stage'] ?? 'open'), 'owner' => (string) ($_GET['owner'] ?? ''), 'kind' => (string) ($_GET['kind'] ?? ''), 'q' => trim((string) ($_GET['q'] ?? ''))];
    staff_crm_view($session, 'crm-leads', 'Leads', 'leads', ['leads' => staff_crm_leads($f), 'f' => $f, 'owners' => staff_crm_owners(), 'pipeline' => staff_crm_pipeline()]);
}

function staff_page_crm_lead_new(array $session, array $vars = [], int $status = 200): void
{
    staff_crm_view($session, 'crm-lead-form', 'New lead', 'leads', $vars + ['input' => $vars['input'] ?? ['kind' => 'school', 'owner_id' => $session['user_id']], 'owners' => staff_crm_owners()], $status);
}

function staff_post_crm_lead_new(array $session): void
{
    $r = staff_crm_save_lead($session, null, $_POST);
    if (is_array($r)) {
        staff_page_crm_lead_new($session, ['error' => $r['error'], 'input' => $_POST], 422);
        return;
    }
    staff_crm_back($session, '/clients/leads/' . $r, null, 'Lead added.');
}

function staff_page_crm_lead(array $session, string $id, array $vars = [], int $status = 200): void
{
    $l = staff_crm_lead($id);
    if (!$l) {
        staff_crm_missing($session);
        return;
    }
    $quoteIn = $vars['quote'] ?? ($_GET['basis'] ?? null ? $_GET : null);
    staff_crm_view($session, 'crm-lead', $l['title'], 'leads', $vars + [
        'lead' => $l, 'activities' => staff_crm_activities('lead', $id), 'owners' => staff_crm_owners(),
        'matches' => in_array($l['stage'], STAFF_CRM_OPEN, true) ? staff_crm_matches($l) : [],
        'clients' => in_array($l['stage'], STAFF_CRM_OPEN, true) ? staff_all('SELECT id, name FROM clients ORDER BY name') : [],
        'prices' => staff_prices(), 'quoteIn' => $quoteIn, 'quote' => $quoteIn ? staff_price_quote($quoteIn) : null,
        'input' => $vars['input'] ?? $l,
    ], $status);
}

function staff_post_crm_lead(array $session, string $id): void
{
    $l = staff_crm_lead($id);
    if (!$l) {
        staff_crm_missing($session);
        return;
    }
    $r = staff_crm_save_lead($session, $l, $_POST);
    if (is_array($r)) {
        staff_page_crm_lead($session, $id, ['error' => $r['error'], 'input' => $_POST + $l, 'open' => 'edit'], 422);
        return;
    }
    staff_crm_back($session, '/clients/leads/' . $id, null, 'Lead saved.');
}

function staff_post_crm_lead_action(array $session, string $id, string $action): void
{
    if (!staff_crm_lead($id)) {
        staff_crm_missing($session);
        return;
    }
    $back = '/clients/leads/' . $id;
    switch ($action) {
        case 'stage':
            staff_crm_back($session, $back, staff_crm_move_lead($session, $id, (string) ($_POST['stage'] ?? '')), 'Moved.');
            return;
        case 'lost':
            staff_crm_back($session, $back, staff_crm_lose_lead($session, $id, (string) ($_POST['reason'] ?? '')), 'Marked lost.');
            return;
        case 'reopen':
            staff_crm_back($session, $back, staff_crm_reopen_lead($session, $id), 'Back in the pipeline.');
            return;
        case 'won':
            $r = staff_crm_win_lead($session, $id, $_POST);
            if (is_array($r)) {
                staff_crm_back($session, $back, $r['error'], '');
                return;
            }
            staff_crm_back($session, '/clients/' . $r, null, 'Won. ' . (staff_can($session['roles'], 'contracts.write') ? 'Add the contract below.' : 'Finance has been told.'));
            return;
        case 'value':
            if (($_POST['use'] ?? '') === 'quote') {
                $q = staff_price_quote($_POST);
                if ($q['total'] === null) {
                    staff_crm_back($session, $back, 'That needs a custom quote. Type the agreed amount instead.', '');
                    return;
                }
                $err = staff_crm_set_lead_value($session, $id, $q['total'], implode('; ', array_merge($q['lines'], $q['add_ons'])));
            } else {
                $typed = trim((string) ($_POST['value'] ?? ''));
                $k = $typed === '' ? null : staff_parse_naira($typed);
                if ($typed !== '' && $k === null) {
                    staff_crm_back($session, $back, 'Check the amount.', '');
                    return;
                }
                $err = staff_crm_set_lead_value($session, $id, $k, (string) ($_POST['note'] ?? ''));
            }
            staff_crm_back($session, $back, $err, 'Value saved.');
            return;
        case 'log':
            $err = staff_crm_log($session, 'lead', $id, $_POST);
            if ($err) {
                staff_page_crm_lead($session, $id, ['logError' => $err, 'logIn' => $_POST], 422);
                return;
            }
            staff_crm_back($session, $back, null, 'Saved to the log.');
            return;
    }
    staff_crm_missing($session);
}

// ---- Clients --------------------------------------------------------------------------------------------

function staff_page_crm_clients(array $session): void
{
    $f = ['q' => trim((string) ($_GET['q'] ?? '')), 'kind' => (string) ($_GET['kind'] ?? ''), 'status' => (string) ($_GET['status'] ?? 'active'), 'owner' => (string) ($_GET['owner'] ?? '')];
    staff_crm_view($session, 'crm-clients', 'All clients', 'clients', ['clients' => staff_crm_clients($f), 'f' => $f, 'owners' => staff_crm_owners()]);
}

function staff_page_crm_client_new(array $session, array $vars = [], int $status = 200): void
{
    if (!staff_crm_can_edit_client($session)) {
        staff_crm_denied($session);
        return;
    }
    staff_crm_view($session, 'crm-client-form', 'New client', 'clients', $vars + [
        'input' => $vars['input'] ?? ['kind' => (string) ($_GET['kind'] ?? 'school'), 'owner_id' => isset(staff_crm_owners()[$session['user_id']]) ? $session['user_id'] : ''],
        'owners' => staff_crm_owners(), 'teachers' => staff_crm_teachers(), 'thenInvoice' => !empty($_GET['invoice']) || !empty($vars['input']['then_invoice']),
    ], $status);
}

function staff_post_crm_client_new(array $session): void
{
    if (!staff_crm_can_edit_client($session)) {
        staff_crm_denied($session);
        return;
    }
    $r = staff_crm_save_client($session, null, $_POST);
    if (is_array($r)) {
        staff_page_crm_client_new($session, ['error' => $r['error'], 'input' => $_POST], 422);
        return;
    }
    staff_crm_back($session, !empty($_POST['then_invoice']) ? '/finance/invoices/new?client=' . $r : '/clients/' . $r, null, 'Client added.');
}

function staff_page_crm_client(array $session, string $id, array $vars = [], int $status = 200): void
{
    $c = staff_crm_client($id);
    if (!$c) {
        staff_crm_missing($session);
        return;
    }
    $finance = staff_can($session['roles'], 'finance.read');
    $invoices = $finance ? array_slice(staff_fin_invoices(['client' => $id], 500), 0, 12) : [];
    $owed = $finance ? (int) staff_value("SELECT COALESCE(SUM(total_kobo - paid_kobo), 0) FROM invoices WHERE client_id = ? AND status = 'issued'", [$id]) : 0;
    staff_crm_view($session, 'crm-client', $c['name'], 'clients', $vars + [
        'client' => $c, 'activities' => staff_crm_activities('client', $id), 'invoices' => $invoices, 'owed' => $owed,
        'lead' => $c['lead_id'] ? staff_crm_lead($c['lead_id']) : null,
        'owners' => staff_crm_owners(), 'teachers' => staff_crm_teachers(), 'input' => $vars['input'] ?? $c,
    ], $status);
}

function staff_post_crm_client(array $session, string $id): void
{
    $c = staff_crm_client($id);
    if (!$c) {
        staff_crm_missing($session);
        return;
    }
    if (!staff_crm_can_edit_client($session)) {
        staff_crm_denied($session);
        return;
    }
    $r = staff_crm_save_client($session, $c, $_POST);
    if (is_array($r)) {
        staff_page_crm_client($session, $id, ['error' => $r['error'], 'input' => $_POST + ['id' => $id], 'open' => 'edit'], 422);
        return;
    }
    staff_crm_back($session, '/clients/' . $id, null, 'Client saved.');
}

/** Log, contacts and contracts on a client. */
function staff_post_crm_client_action(array $session, string $id, string $action, ?string $sub = null): void
{
    $c = staff_crm_client($id);
    if (!$c) {
        staff_crm_missing($session);
        return;
    }
    $back = '/clients/' . $id;
    $can = fn (string $p) => staff_can($session['roles'], $p);
    switch ($action) {
        case 'log':
            if (!$can('crm.write')) {
                break;
            }
            $err = staff_crm_log($session, 'client', $id, $_POST);
            if ($err) {
                staff_page_crm_client($session, $id, ['logError' => $err, 'logIn' => $_POST], 422);
                return;
            }
            staff_crm_back($session, $back . '#log', null, 'Saved to the log.');
            return;
        case 'contact':
            if (!$can('crm.write')) {
                break;
            }
            $err = staff_crm_save_contact($session, $id, $sub, $_POST);
            if ($err) {
                staff_page_crm_client($session, $id, ['contactError' => $err, 'contactIn' => $_POST + ['id' => $sub]], 422);
                return;
            }
            staff_crm_back($session, $back . '#people', null, $sub ? 'Saved.' : 'Person added.');
            return;
        case 'contact-remove':
            if (!$can('crm.write') || $sub === null) {
                break;
            }
            staff_crm_back($session, $back . '#people', staff_crm_remove_contact($session, $id, $sub), 'Removed.');
            return;
        case 'contract':
            if (!$can('contracts.write')) {
                break;
            }
            $existing = $sub ? staff_crm_contract($sub) : null;
            if ($sub && (!$existing || $existing['client_id'] !== $id)) {
                staff_crm_missing($session);
                return;
            }
            $r = staff_crm_save_contract($session, $id, $existing, $_POST);
            if (is_array($r)) {
                staff_page_crm_client($session, $id, ['contractError' => $r['error'], 'contractIn' => $_POST + ['id' => $sub]], 422);
                return;
            }
            staff_crm_back($session, $back . '#contracts', null, 'Contract saved.');
            return;
        case 'contract-remove':
            if (!$can('contracts.write') || $sub === null) {
                break;
            }
            $k = staff_crm_contract($sub);
            staff_crm_back($session, $back . '#contracts', $k && $k['client_id'] === $id ? staff_crm_remove_contract($session, $sub) : 'That contract no longer exists.', 'Contract removed.');
            return;
    }
    staff_crm_denied($session);
}

function staff_post_crm_follow_up_done(array $session, string $activityId): void
{
    $a = staff_one('SELECT client_id, lead_id FROM crm_activities WHERE id = ?', [$activityId]);
    if (!$a) {
        staff_crm_missing($session);
        return;
    }
    $err = staff_crm_follow_up_done($session, $activityId);
    $to = (string) ($_POST['back'] ?? '');
    if (!preg_match('#^/clients(/[a-z0-9/-]*)?(\#[a-z]+)?$#', $to)) {
        $to = $a['client_id'] ? '/clients/' . $a['client_id'] : '/clients/leads/' . $a['lead_id'];
    }
    staff_crm_back($session, $to, $err, 'Follow-up done.');
}

// ---- Terms and contracts --------------------------------------------------------------------------------

function staff_crm_contracts_allowed(array $session): bool
{
    return staff_can($session['roles'], 'contracts.read') || staff_can($session['roles'], 'terms.manage');
}

function staff_page_crm_contracts(array $session, array $vars = [], int $status = 200): void
{
    if (!staff_crm_contracts_allowed($session)) {
        staff_crm_denied($session);
        return;
    }
    $terms = staff_crm_terms();
    $termId = (string) ($_GET['term'] ?? ($vars['termId'] ?? ''));
    $current = $termId !== '' ? staff_crm_term($termId) : staff_crm_current_term();
    $canSee = staff_can($session['roles'], 'contracts.read');
    staff_crm_view($session, 'crm-contracts', 'Terms and contracts', 'contracts', $vars + [
        'terms' => $terms, 'term' => $current,
        'billing' => $canSee && $current ? staff_crm_term_billing($current['id']) : null,
        'contracts' => $canSee ? staff_crm_contracts(['live' => true]) : [],
        'ending' => $canSee ? staff_crm_contracts(['ending' => true]) : [],
    ], $status);
}

function staff_post_crm_term(array $session, ?string $id = null): void
{
    $err = staff_crm_save_term($session, $id, $_POST);
    if ($err) {
        staff_page_crm_contracts($session, ['termError' => $err, 'termIn' => $_POST + ['id' => $id]], 422);
        return;
    }
    staff_crm_back($session, '/clients/contracts', null, 'Term saved.');
}

function staff_post_crm_term_invoices(array $session, string $termId): void
{
    $r = staff_crm_raise_term_invoices($session, $termId);
    if (isset($r['error'])) {
        staff_crm_back($session, '/clients/contracts', $r['error'], '');
        return;
    }
    $msg = $r['invoices'] ? $r['invoices'] . ' draft invoice' . ($r['invoices'] === 1 ? '' : 's') . ' made for ' . $r['raised'] . ' contract' . ($r['raised'] === 1 ? '' : 's') . '. Finance issues them.' : 'Nothing new to invoice.';
    if ($r['skipped']) {
        $msg .= ' ' . $r['skipped'] . ' already invoiced this term.';
    }
    staff_crm_back($session, '/clients/contracts?term=' . $termId, null, $msg);
}

// ---- Price guide ----------------------------------------------------------------------------------------

function staff_page_crm_prices(array $session): void
{
    $in = isset($_GET['basis']) ? $_GET : ['basis' => 'pupils', 'package' => 'professional', 'pupils' => '', 'teachers' => '1'];
    staff_crm_view($session, 'crm-prices', 'Price guide', 'prices', [
        'prices' => staff_prices(), 'in' => $in, 'quote' => isset($_GET['basis']) ? staff_price_quote($_GET) : null,
    ]);
}

function staff_page_crm_prices_edit(array $session, array $vars = [], int $status = 200): void
{
    staff_crm_view($session, 'crm-prices-edit', 'Change prices', 'prices', $vars + ['prices' => staff_prices()], $status);
}

function staff_post_crm_prices(array $session): void
{
    $err = staff_save_prices($session, $_POST);
    if ($err) {
        staff_page_crm_prices_edit($session, ['error' => $err], 422);
        return;
    }
    staff_crm_back($session, '/clients/prices', null, 'Prices saved. The website follows within the hour.');
}

// ---- Website forms --------------------------------------------------------------------------------------

function staff_page_crm_website(array $session): void
{
    $f = ['area' => (string) ($_GET['area'] ?? ''), 'status' => (string) ($_GET['status'] ?? 'new'), 'q' => trim((string) ($_GET['q'] ?? ''))];
    staff_crm_view($session, 'crm-website', 'Website forms', 'website', [
        'rows' => staff_web_list($session['roles'], $f), 'f' => $f, 'areas' => staff_web_areas_for($session['roles']), 'counts' => staff_web_counts($session['roles']),
        'payments' => staff_can($session['roles'], 'finance.read') ? staff_all('SELECT * FROM website_payments ORDER BY paid_at DESC LIMIT 20') : [],
    ]);
}

function staff_page_crm_website_one(array $session, string $id): void
{
    $s = staff_web_submission($session['roles'], $id);
    if (!$s) {
        staff_crm_missing($session);
        return;
    }
    staff_crm_view($session, 'crm-website-one', STAFF_WEB_FORMS[$s['form']] ?? 'Website form', 'website', ['s' => $s]);
}

function staff_post_crm_website_one(array $session, string $id): void
{
    staff_crm_back($session, '/clients/website/' . $id, staff_web_set_status($session, $id, (string) ($_POST['status'] ?? ''), (string) ($_POST['note'] ?? '')), 'Saved.');
}

function staff_get_crm_website_cv(array $session, string $id): void
{
    $s = staff_web_submission($session['roles'], $id);
    if (!$s || !$s['file_stored']) {
        staff_crm_missing($session);
        return;
    }
    staff_audit('website.cv_downloaded', $session['user_id'], 'website_submission', $id);
    staff_send_file($s['file_stored'], (string) $s['file_name'], (string) $s['file_type']);
}

// ---- The website's endpoints (signed; no staff sign-in) -------------------------------------------------

function staff_web_json(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function staff_api_website_delivery(): void
{
    if (staff_web_secret() === '') {
        staff_web_json(503, ['ok' => false, 'error' => 'Not configured']);
        return;
    }
    $payload = $_POST['payload'] ?? null;
    if (!is_string($payload) || strlen($payload) > 200000) {
        staff_web_json(400, ['ok' => false, 'error' => 'Missing payload']);
        return;
    }
    $file = isset($_FILES['file']) && ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE ? $_FILES['file'] : null;
    if ($file && ($file['error'] ?? 0) === UPLOAD_ERR_OK && (int) $file['size'] > STAFF_WEB_CV_MAX + 1024) {
        staff_web_json(413, ['ok' => false, 'error' => 'File too large']);
        return;
    }
    $path = $file && ($file['error'] ?? 0) === UPLOAD_ERR_OK ? (string) $file['tmp_name'] : null;
    if (!staff_web_verify((string) ($_SERVER['HTTP_X_HLTS_TIMESTAMP'] ?? ''), (string) ($_SERVER['HTTP_X_HLTS_SIGNATURE'] ?? ''), $payload, $path)) {
        staff_web_json(401, ['ok' => false, 'error' => 'Invalid signature']);
        return;
    }
    try {
        [$status, $body] = staff_web_receive($payload, $file);
    } catch (Throwable $e) {
        error_log('[website delivery] ' . $e->getMessage());
        [$status, $body] = [500, ['ok' => false, 'error' => 'Could not store the submission']];
    }
    staff_web_json($status, $body);
}

function staff_api_website_prices(): void
{
    if (staff_web_secret() === '') {
        staff_web_json(503, ['ok' => false, 'error' => 'Not configured']);
        return;
    }
    if (!staff_web_verify((string) ($_SERVER['HTTP_X_HLTS_TIMESTAMP'] ?? ''), (string) ($_SERVER['HTTP_X_HLTS_SIGNATURE'] ?? ''), 'prices', null)) {
        staff_web_json(401, ['ok' => false, 'error' => 'Invalid signature']);
        return;
    }
    staff_web_json(200, staff_prices_for_website());
}
