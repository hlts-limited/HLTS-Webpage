<?php
/**
 * Clients (CRM): schools, organisations and individuals in one list (the same records Finance
 * invoices), the people we deal with at each, the leads pipeline, the log of calls, visits and
 * messages with follow-up reminders, school terms, and contracts that raise each term's invoices.
 *
 * Pipeline: new → contacted → proposal → negotiation → won (becomes or joins a client) or lost.
 * Website enquiries arrive as new leads (lib/website-intake.php).
 */

declare(strict_types=1);

const STAFF_CRM_STAGES = [
    'new' => 'New', 'contacted' => 'Contacted', 'proposal' => 'Proposal sent', 'negotiation' => 'Negotiating',
    'won' => 'Won', 'lost' => 'Lost',
];
const STAFF_CRM_OPEN = ['new', 'contacted', 'proposal', 'negotiation'];
const STAFF_CRM_ACTIVITY = [
    'call' => 'Phone call', 'visit' => 'Visit', 'meeting' => 'Meeting', 'email' => 'Email', 'whatsapp' => 'WhatsApp', 'note' => 'Note',
];
/** Days before a contract ends that the CEO and Ops are told. */
const STAFF_CRM_RENEWAL_DAYS = 30;
const STAFF_CRM_MAX_INSTALMENTS = 3;

// ---- Who's who ------------------------------------------------------------------------------------------

/** People who can own a client or a lead: [user id => name]. */
function staff_crm_owners(): array
{
    $ids = staff_users_with_roles(['ceo', 'ops_manager']);
    if (!$ids) {
        return [];
    }
    $marks = implode(',', array_fill(0, count($ids), '?'));
    return array_column(staff_all("SELECT id, name FROM users WHERE id IN ($marks) ORDER BY name", $ids), 'name', 'id');
}

/** Active staff who can be a private client's teacher: [employee id => name]. */
function staff_crm_teachers(): array
{
    return array_column(staff_all('SELECT id, full_name FROM employees WHERE active = 1 AND deleted_at IS NULL ORDER BY full_name'), 'full_name', 'id');
}

/** Client details can be changed by the CRM team, and by Finance (who add clients to invoice them). */
function staff_crm_can_edit_client(array $session): bool
{
    return staff_can($session['roles'], 'crm.write') || staff_can($session['roles'], 'invoices.write');
}

function staff_crm_clean(?string $text, int $max): ?string
{
    $text = trim((string) $text);
    return $text === '' ? null : mb_substr($text, 0, $max);
}

// ---- Clients --------------------------------------------------------------------------------------------

/** One client with owner, teacher, contacts and contracts. */
function staff_crm_client(string $id): ?array
{
    $c = staff_one('SELECT c.*, u.name AS owner_name, e.full_name AS teacher_name
        FROM clients c LEFT JOIN users u ON u.id = c.owner_id LEFT JOIN employees e ON e.id = c.teacher_id WHERE c.id = ?', [$id]);
    if (!$c) {
        return null;
    }
    $c['contacts'] = staff_all('SELECT * FROM client_contacts WHERE client_id = ? ORDER BY name', [$id]);
    $c['contracts'] = staff_crm_contracts(['client' => $id]);
    return $c;
}

/** The client list: filters q, kind, status (active|inactive|all), owner. */
function staff_crm_clients(array $f = []): array
{
    $where = ['1 = 1'];
    $params = [staff_fin_today()];
    $q = trim((string) ($f['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(c.name LIKE ? OR c.contact_person LIKE ? OR c.email LIKE ? OR c.code LIKE ? OR c.phone LIKE ?)';
        array_push($params, "%$q%", "%$q%", "%$q%", "%$q%", "%$q%");
    }
    if (isset(STAFF_FIN_KINDS[$f['kind'] ?? ''])) {
        $where[] = 'c.kind = ?';
        $params[] = $f['kind'];
    }
    $status = $f['status'] ?? 'active';
    if ($status === 'active' || $status === 'inactive') {
        $where[] = 'c.active = ?';
        $params[] = $status === 'active' ? 1 : 0;
    }
    if (($f['owner'] ?? '') !== '') {
        $where[] = 'c.owner_id = ?';
        $params[] = $f['owner'];
    }
    return staff_all("SELECT c.*, u.name AS owner_name,
            COALESCE((SELECT SUM(i.total_kobo - i.paid_kobo) FROM invoices i WHERE i.client_id = c.id AND i.status = 'issued'), 0) AS owed_kobo,
            (SELECT MAX(k.end_date) FROM client_contracts k WHERE k.client_id = c.id AND k.deleted_at IS NULL AND k.start_date <= ?) AS contract_end,
            (SELECT MIN(a.follow_up_on) FROM crm_activities a WHERE a.client_id = c.id AND a.follow_up_on IS NOT NULL AND a.follow_up_done_at IS NULL) AS next_follow_up,
            (SELECT MAX(a.happened_on) FROM crm_activities a WHERE a.client_id = c.id) AS last_contact
        FROM clients c LEFT JOIN users u ON u.id = c.owner_id
        WHERE " . implode(' AND ', $where) . ' ORDER BY c.active DESC, c.name LIMIT 1000', $params);
}

/**
 * Create ($existing null) or update a client: Finance's fields (lib/finance.php) plus the CRM's.
 * Returns the id or ['error' => …].
 */
function staff_crm_save_client(array $session, ?array $existing, array $in)
{
    $owner = (string) ($in['owner_id'] ?? '');
    if ($owner !== '' && !isset(staff_crm_owners()[$owner])) {
        return ['error' => 'Choose who looks after this client.'];
    }
    $teacher = (string) ($in['teacher_id'] ?? '');
    if ($teacher !== '' && !isset(staff_crm_teachers()[$teacher]) && $teacher !== ($existing['teacher_id'] ?? null)) {
        return ['error' => 'Choose the teacher from the list.'];
    }
    $code = strtoupper((string) staff_crm_clean($in['code'] ?? null, 20));
    if ($code !== '' && !preg_match('/^[A-Z0-9-]{2,20}$/', $code)) {
        return ['error' => 'A short code uses letters, numbers and dashes only (e.g. NAZ).'];
    }
    if ($code !== '' && staff_value('SELECT id FROM clients WHERE UPPER(code) = ? AND id <> ?', [$code, $existing['id'] ?? ''])) {
        return ['error' => 'Another client already uses the code ' . $code . '.'];
    }
    $id = staff_fin_save_client($session, $existing, $in);
    if (is_array($id)) {
        return $id;
    }
    $individual = ($in['kind'] ?? '') === 'individual';
    $extra = [
        'code' => $code ?: null,
        'owner_id' => $owner ?: null,
        'learners' => $individual ? staff_crm_clean($in['learners'] ?? null, 300) : null,
        'service' => staff_crm_clean($in['service'] ?? null, 160),
        'schedule' => $individual ? staff_crm_clean($in['schedule'] ?? null, 160) : null,
        'teacher_id' => $individual ? ($teacher ?: null) : null,
    ];
    if (array_key_exists('lead_id', $in)) {
        $extra['lead_id'] = $in['lead_id'];
    }
    $sets = implode(', ', array_map(fn ($k) => "$k = ?", array_keys($extra)));
    staff_run("UPDATE clients SET $sets WHERE id = ?", array_merge(array_values($extra), [$id]));
    return $id;
}

// ---- Contacts -------------------------------------------------------------------------------------------

/** Add ($contactId null) or change a person at a client. Returns null or the problem. */
function staff_crm_save_contact(array $session, string $clientId, ?string $contactId, array $in): ?string
{
    $name = trim((string) ($in['name'] ?? ''));
    $email = trim((string) ($in['email'] ?? ''));
    $phone = trim((string) ($in['phone'] ?? ''));
    if (mb_strlen($name) < 2) {
        return 'Give the person’s name.';
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return 'That email address doesn’t look right.';
    }
    if ($email === '' && $phone === '') {
        return 'Give a phone number or an email address.';
    }
    $row = ['name' => mb_substr($name, 0, 120), 'role_title' => staff_crm_clean($in['role_title'] ?? null, 80), 'phone' => staff_crm_clean($phone, 40),
        'email' => $email ?: null, 'notes' => staff_crm_clean($in['notes'] ?? null, 300), 'updated_at' => staff_now()];
    if ($contactId !== null) {
        if (!staff_value('SELECT 1 FROM client_contacts WHERE id = ? AND client_id = ?', [$contactId, $clientId])) {
            return 'That person is no longer on the list.';
        }
        $sets = implode(', ', array_map(fn ($k) => "$k = ?", array_keys($row)));
        staff_run("UPDATE client_contacts SET $sets WHERE id = ?", array_merge(array_values($row), [$contactId]));
        staff_audit('crm.contact_changed', $session['user_id'], 'client', $clientId, ['contact' => $contactId]);
        return null;
    }
    $id = staff_uuid();
    staff_insert('client_contacts', ['id' => $id, 'client_id' => $clientId, 'created_by' => $session['user_id'], 'created_at' => staff_now()] + $row);
    staff_audit('crm.contact_added', $session['user_id'], 'client', $clientId, ['contact' => $id]);
    return null;
}

function staff_crm_remove_contact(array $session, string $clientId, string $contactId): ?string
{
    $n = staff_run('DELETE FROM client_contacts WHERE id = ? AND client_id = ?', [$contactId, $clientId]);
    if (!$n) {
        return 'That person is no longer on the list.';
    }
    staff_audit('crm.contact_removed', $session['user_id'], 'client', $clientId, ['contact' => $contactId]);
    return null;
}

// ---- Leads ----------------------------------------------------------------------------------------------

function staff_crm_lead(string $id): ?array
{
    $l = staff_one('SELECT l.*, u.name AS owner_name, c.name AS client_name FROM crm_leads l
        LEFT JOIN users u ON u.id = l.owner_id LEFT JOIN clients c ON c.id = l.client_id WHERE l.id = ?', [$id]);
    if ($l) {
        $l['details_list'] = json_decode((string) $l['details'], true) ?: [];
        $l['title'] = staff_crm_lead_title($l);
    }
    return $l;
}

function staff_crm_lead_title(array $l): string
{
    return (string) ($l['organisation'] ?: $l['name'] ?: $l['email'] ?: 'Enquiry');
}

/** Leads: filters stage (open|won|lost|all or one stage), owner (id or 'none'), q, kind. Open ones first by next follow-up. */
function staff_crm_leads(array $f = []): array
{
    $where = ['1 = 1'];
    $params = [];
    $stage = $f['stage'] ?? 'open';
    if ($stage === 'open') {
        $where[] = "l.stage IN ('" . implode("','", STAFF_CRM_OPEN) . "')";
    } elseif (isset(STAFF_CRM_STAGES[$stage])) {
        $where[] = 'l.stage = ?';
        $params[] = $stage;
    }
    if (($f['owner'] ?? '') === 'none') {
        $where[] = 'l.owner_id IS NULL';
    } elseif (($f['owner'] ?? '') !== '') {
        $where[] = 'l.owner_id = ?';
        $params[] = $f['owner'];
    }
    if (isset(STAFF_FIN_KINDS[$f['kind'] ?? ''])) {
        $where[] = 'l.kind = ?';
        $params[] = $f['kind'];
    }
    $q = trim((string) ($f['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(l.name LIKE ? OR l.organisation LIKE ? OR l.email LIKE ? OR l.phone LIKE ?)';
        array_push($params, "%$q%", "%$q%", "%$q%", "%$q%");
    }
    $rows = staff_all('SELECT l.*, u.name AS owner_name,
            (SELECT MIN(a.follow_up_on) FROM crm_activities a WHERE a.lead_id = l.id AND a.follow_up_on IS NOT NULL AND a.follow_up_done_at IS NULL) AS next_follow_up,
            (SELECT MAX(a.happened_on) FROM crm_activities a WHERE a.lead_id = l.id) AS last_contact
        FROM crm_leads l LEFT JOIN users u ON u.id = l.owner_id
        WHERE ' . implode(' AND ', $where) . ' ORDER BY l.updated_at DESC LIMIT 1000', $params);
    foreach ($rows as &$r) {
        $r['title'] = staff_crm_lead_title($r);
    }
    unset($r);
    if ($stage === 'open') {
        // Overdue and soonest follow-ups first, then those with none, newest first.
        usort($rows, fn ($a, $b) => [$a['next_follow_up'] === null, $a['next_follow_up']] <=> [$b['next_follow_up'] === null, $b['next_follow_up']]);
    }
    return $rows;
}

/** Counts and value of open leads per stage, for the pipeline strip. */
function staff_crm_pipeline(): array
{
    $out = [];
    foreach (STAFF_CRM_OPEN as $s) {
        $out[$s] = ['count' => 0, 'value' => 0];
    }
    foreach (staff_all("SELECT stage, COUNT(*) AS n, COALESCE(SUM(value_kobo), 0) AS v FROM crm_leads WHERE stage IN ('" . implode("','", STAFF_CRM_OPEN) . "') GROUP BY stage") as $r) {
        $out[$r['stage']] = ['count' => (int) $r['n'], 'value' => (int) $r['v']];
    }
    return $out;
}

/** Leads won and lost since a date, for the win rate. */
function staff_crm_results(string $since): array
{
    $row = staff_one("SELECT SUM(CASE WHEN stage = 'won' THEN 1 ELSE 0 END) AS won, SUM(CASE WHEN stage = 'lost' THEN 1 ELSE 0 END) AS lost,
            COALESCE(SUM(CASE WHEN stage = 'won' THEN value_kobo ELSE 0 END), 0) AS won_value
        FROM crm_leads WHERE closed_at >= ?", [$since . ' 00:00:00']);
    return ['won' => (int) ($row['won'] ?? 0), 'lost' => (int) ($row['lost'] ?? 0), 'won_value' => (int) ($row['won_value'] ?? 0)];
}

/** Add ($existing null) or change a lead's details. Returns the id or ['error' => …]. */
function staff_crm_save_lead(array $session, ?array $existing, array $in)
{
    $name = staff_crm_clean($in['name'] ?? null, 160);
    $org = staff_crm_clean($in['organisation'] ?? null, 160);
    $email = trim((string) ($in['email'] ?? ''));
    $phone = staff_crm_clean($in['phone'] ?? null, 40);
    $kind = (string) ($in['kind'] ?? 'school');
    if ($name === null && $org === null) {
        return ['error' => 'Give the person’s name or the school / organisation.'];
    }
    if (!isset(STAFF_FIN_KINDS[$kind])) {
        return ['error' => 'Choose the type of client.'];
    }
    if ($kind !== 'individual' && $org === null) {
        return ['error' => 'Give the name of the school or organisation.'];
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['error' => 'That email address doesn’t look right.'];
    }
    if ($email === '' && $phone === null && !$existing) {
        return ['error' => 'Give a phone number or an email address, so we can reach them.'];
    }
    $owner = (string) ($in['owner_id'] ?? '');
    if ($owner !== '' && !isset(staff_crm_owners()[$owner])) {
        return ['error' => 'Choose who is following this up.'];
    }
    $value = null;
    if (trim((string) ($in['value'] ?? '')) !== '') {
        $value = staff_parse_naira((string) $in['value']);
        if ($value === null) {
            return ['error' => 'Check the value per term.'];
        }
    }
    $row = ['kind' => $kind, 'name' => $name, 'organisation' => $org, 'email' => $email ? strtolower($email) : null, 'phone' => $phone,
        'whatsapp' => staff_crm_clean($in['whatsapp'] ?? null, 40), 'summary' => staff_crm_clean($in['summary'] ?? null, 300),
        'owner_id' => $owner ?: null, 'value_kobo' => $value, 'updated_at' => staff_now()];
    if ($existing) {
        $sets = implode(', ', array_map(fn ($k) => "$k = ?", array_keys($row)));
        staff_run("UPDATE crm_leads SET $sets WHERE id = ?", array_merge(array_values($row), [$existing['id']]));
        staff_audit('crm.lead_changed', $session['user_id'], 'lead', $existing['id']);
        if ($owner !== '' && $owner !== ($existing['owner_id'] ?? '') && $owner !== $session['user_id']) {
            staff_notify([$owner], 'Lead for you: ' . staff_crm_lead_title($row), 'From ' . $session['user']['name'] . '.', '/clients/leads/' . $existing['id']);
        }
        return $existing['id'];
    }
    $id = staff_uuid();
    staff_insert('crm_leads', ['id' => $id, 'source' => 'manual', 'stage' => 'new', 'created_by' => $session['user_id'],
        'stage_changed_at' => staff_now(), 'created_at' => staff_now()] + $row);
    staff_audit('crm.lead_added', $session['user_id'], 'lead', $id, ['kind' => $kind]);
    if ($owner !== '' && $owner !== $session['user_id']) {
        staff_notify([$owner], 'Lead for you: ' . staff_crm_lead_title($row), 'From ' . $session['user']['name'] . '.', '/clients/leads/' . $id);
    }
    return $id;
}

/** Possible existing clients for a lead (same name, email or phone), so nobody is entered twice. */
function staff_crm_matches(array $lead): array
{
    $conds = [];
    $params = [];
    foreach (['organisation' => 'name', 'name' => 'name'] as $from => $col) {
        if (!empty($lead[$from])) {
            $conds[] = "LOWER(TRIM(c.$col)) = ?";
            $params[] = mb_strtolower(trim((string) $lead[$from]));
        }
    }
    if (!empty($lead['email'])) {
        $conds[] = 'LOWER(c.email) = ?';
        $params[] = strtolower((string) $lead['email']);
        $conds[] = 'c.id IN (SELECT client_id FROM client_contacts WHERE LOWER(email) = ?)';
        $params[] = strtolower((string) $lead['email']);
    }
    $digits = preg_replace('/\D/', '', (string) ($lead['phone'] ?? ''));
    if (strlen($digits) >= 7) {
        $conds[] = "REPLACE(REPLACE(REPLACE(c.phone, ' ', ''), '-', ''), '+', '') LIKE ?";
        $params[] = '%' . substr($digits, -10);
    }
    return $conds ? staff_all('SELECT c.id, c.name, c.kind, c.active FROM clients c WHERE ' . implode(' OR ', $conds) . ' ORDER BY c.name LIMIT 5', $params) : [];
}

/** Move an open lead along the pipeline (not to won or lost: those have their own steps). */
function staff_crm_move_lead(array $session, string $id, string $stage): ?string
{
    $l = staff_crm_lead($id);
    if (!$l || !in_array($l['stage'], STAFF_CRM_OPEN, true)) {
        return 'Only an open lead can be moved.';
    }
    if (!in_array($stage, STAFF_CRM_OPEN, true)) {
        return 'Choose a stage.';
    }
    if ($stage === $l['stage']) {
        return null;
    }
    staff_run('UPDATE crm_leads SET stage = ?, stage_changed_at = ?, updated_at = ? WHERE id = ?', [$stage, staff_now(), staff_now(), $id]);
    staff_audit('crm.lead_moved', $session['user_id'], 'lead', $id, ['from' => $l['stage'], 'to' => $stage]);
    return null;
}

/** Lost: why, for learning. */
function staff_crm_lose_lead(array $session, string $id, string $reason): ?string
{
    $l = staff_crm_lead($id);
    if (!$l || !in_array($l['stage'], STAFF_CRM_OPEN, true)) {
        return 'Only an open lead can be marked lost.';
    }
    $reason = trim($reason);
    if (mb_strlen($reason) < 3) {
        return 'Say why it was lost (e.g. price, chose another provider, no reply).';
    }
    staff_run("UPDATE crm_leads SET stage = 'lost', lost_reason = ?, closed_at = ?, stage_changed_at = ?, updated_at = ? WHERE id = ?",
        [mb_substr($reason, 0, 300), staff_now(), staff_now(), staff_now(), $id]);
    staff_run('UPDATE crm_activities SET follow_up_done_at = ? WHERE lead_id = ? AND follow_up_on IS NOT NULL AND follow_up_done_at IS NULL', [staff_now(), $id]);
    staff_audit('crm.lead_lost', $session['user_id'], 'lead', $id, ['reason' => mb_substr($reason, 0, 120)]);
    return null;
}

/** A lost or won-by-mistake lead back into the pipeline. Won leads keep their client. */
function staff_crm_reopen_lead(array $session, string $id): ?string
{
    $l = staff_crm_lead($id);
    if (!$l || $l['stage'] !== 'lost') {
        return 'Only a lost lead can be reopened.';
    }
    staff_run("UPDATE crm_leads SET stage = 'contacted', lost_reason = NULL, closed_at = NULL, stage_changed_at = ?, updated_at = ? WHERE id = ?", [staff_now(), staff_now(), $id]);
    staff_audit('crm.lead_reopened', $session['user_id'], 'lead', $id);
    return null;
}

/**
 * Won: the lead becomes a new client (from its details) or joins an existing one ($in['client_id']).
 * Its activity log moves to the client. Returns the client id or ['error' => …].
 */
function staff_crm_win_lead(array $session, string $id, array $in)
{
    $l = staff_crm_lead($id);
    if (!$l || !in_array($l['stage'], STAFF_CRM_OPEN, true)) {
        return ['error' => 'Only an open lead can be won.'];
    }
    return staff_fin_tx(function () use ($session, $l, $in) {
        $clientId = (string) ($in['client_id'] ?? '');
        if ($clientId !== '') {
            $client = staff_fin_client($clientId);
            if (!$client) {
                return ['error' => 'Choose the client from the list.'];
            }
            if (!(int) $client['active']) {
                staff_run('UPDATE clients SET active = 1, updated_at = ? WHERE id = ?', [staff_now(), $clientId]);
            }
        } else {
            $individual = $l['kind'] === 'individual';
            $r = staff_crm_save_client($session, null, [
                'name' => $individual ? ($l['name'] ?: $l['organisation']) : $l['organisation'],
                'kind' => $l['kind'], 'contact_person' => $individual ? null : $l['name'], 'email' => $l['email'], 'phone' => $l['phone'] ?: $l['whatsapp'],
                'owner_id' => $l['owner_id'] ?: (isset(staff_crm_owners()[$session['user_id']]) ? $session['user_id'] : ''),
                'service' => $l['summary'] ? mb_substr((string) $l['summary'], 0, 160) : null, 'lead_id' => $l['id'],
            ]);
            if (is_array($r)) {
                return $r;
            }
            $clientId = $r;
        }
        staff_run("UPDATE crm_leads SET stage = 'won', client_id = ?, closed_at = ?, stage_changed_at = ?, updated_at = ? WHERE id = ?",
            [$clientId, staff_now(), staff_now(), staff_now(), $l['id']]);
        staff_run('UPDATE crm_activities SET client_id = ? WHERE lead_id = ? AND client_id IS NULL', [$clientId, $l['id']]);
        staff_audit('crm.lead_won', $session['user_id'], 'lead', $l['id'], ['client' => $clientId]);
        $tell = array_diff(array_merge(staff_users_with_roles(['ceo']), staff_users_with_roles(['finance_officer'])), [$session['user_id']]);
        staff_notify($tell, 'Won: ' . $l['title'], ($l['value_kobo'] ? staff_naira((int) $l['value_kobo']) . ' a term. ' : '') . 'Add the contract so the term invoices can be raised.', '/clients/' . $clientId);
        return $clientId;
    });
}

/** Save a price worked out with the price guide (or typed) as the lead's value. */
function staff_crm_set_lead_value(array $session, string $id, ?int $kobo, string $note): ?string
{
    $l = staff_crm_lead($id);
    if (!$l || !in_array($l['stage'], STAFF_CRM_OPEN, true)) {
        return 'Only an open lead can be priced.';
    }
    staff_run('UPDATE crm_leads SET value_kobo = ?, quote_note = ?, updated_at = ? WHERE id = ?', [$kobo, staff_crm_clean($note, 500), staff_now(), $id]);
    staff_audit('crm.lead_priced', $session['user_id'], 'lead', $id, ['value_kobo' => $kobo]);
    return null;
}

// ---- Activity log and follow-ups ------------------------------------------------------------------------

/**
 * Log a call, visit, meeting, email, WhatsApp or note on a client or lead, optionally with a date to
 * follow up. Logging contact with a new lead moves it to "contacted".
 */
function staff_crm_log(array $session, string $target, string $targetId, array $in): ?string
{
    $kind = (string) ($in['kind'] ?? '');
    $summary = trim((string) ($in['summary'] ?? ''));
    $on = staff_parse_date($in['happened_on'] ?? '') ?? null;
    $follow = trim((string) ($in['follow_up_on'] ?? '')) === '' ? null : staff_parse_date($in['follow_up_on']);
    $today = staff_fin_today();
    if (!isset(STAFF_CRM_ACTIVITY[$kind])) {
        return 'Choose what kind of contact it was.';
    }
    if (mb_strlen($summary) < 3) {
        return 'Write what was said or agreed.';
    }
    if ($on === null || $on > $today) {
        return 'Give the date it happened (not in the future).';
    }
    if (trim((string) ($in['follow_up_on'] ?? '')) !== '' && ($follow === null || $follow < $today)) {
        return 'The follow-up date must be today or later.';
    }
    if ($target === 'lead') {
        $lead = staff_crm_lead($targetId);
        if (!$lead) {
            return 'That lead no longer exists.';
        }
        if ($follow && !in_array($lead['stage'], STAFF_CRM_OPEN, true)) {
            return 'This lead is closed. Log follow-ups on the client instead.';
        }
    } elseif (!staff_fin_client($targetId)) {
        return 'That client no longer exists.';
    }
    staff_insert('crm_activities', [
        'id' => staff_uuid(), 'client_id' => $target === 'client' ? $targetId : null, 'lead_id' => $target === 'lead' ? $targetId : null,
        'kind' => $kind, 'happened_on' => $on, 'summary' => mb_substr($summary, 0, 1000), 'follow_up_on' => $follow,
        'created_by' => $session['user_id'], 'created_at' => staff_now(),
    ]);
    if ($target === 'lead') {
        $moveTo = ($lead['stage'] === 'new' && $kind !== 'note') ? 'contacted' : $lead['stage'];
        staff_run('UPDATE crm_leads SET stage = ?, stage_changed_at = CASE WHEN stage = ? THEN stage_changed_at ELSE ? END, updated_at = ?, owner_id = COALESCE(owner_id, ?) WHERE id = ?',
            [$moveTo, $moveTo, staff_now(), staff_now(), isset(staff_crm_owners()[$session['user_id']]) ? $session['user_id'] : null, $targetId]);
    }
    staff_audit('crm.logged', $session['user_id'], $target, $targetId, ['kind' => $kind, 'follow_up' => $follow]);
    return null;
}

/** The log for a client (including its lead's history) or a lead, newest first. */
function staff_crm_activities(string $target, string $id): array
{
    $col = $target === 'lead' ? 'a.lead_id' : 'a.client_id';
    return staff_all("SELECT a.*, u.name AS by_name FROM crm_activities a LEFT JOIN users u ON u.id = a.created_by
        WHERE $col = ? ORDER BY a.happened_on DESC, a.created_at DESC LIMIT 300", [$id]);
}

/** Tick off a follow-up. */
function staff_crm_follow_up_done(array $session, string $activityId): ?string
{
    $n = staff_run('UPDATE crm_activities SET follow_up_done_at = ? WHERE id = ? AND follow_up_on IS NOT NULL AND follow_up_done_at IS NULL', [staff_now(), $activityId]);
    if (!$n) {
        return 'That follow-up is already done.';
    }
    staff_audit('crm.follow_up_done', $session['user_id'], 'crm_activity', $activityId);
    return null;
}

/** Open follow-ups up to $until (default: a week ahead), mine ($userId) or everyone's. */
function staff_crm_follow_ups(?string $userId = null, ?string $until = null): array
{
    $until = $until ?? date('Y-m-d', strtotime(staff_fin_today() . ' +7 days'));
    $params = [$until];
    $mine = '';
    if ($userId !== null) {
        $mine = ' AND (a.created_by = ? OR l.owner_id = ? OR c.owner_id = ?)';
        array_push($params, $userId, $userId, $userId);
    }
    $rows = staff_all("SELECT a.*, u.name AS by_name, l.organisation AS lead_org, l.name AS lead_name, l.email AS lead_email, l.stage AS lead_stage, c.name AS client_name
        FROM crm_activities a LEFT JOIN users u ON u.id = a.created_by LEFT JOIN crm_leads l ON l.id = a.lead_id LEFT JOIN clients c ON c.id = a.client_id
        WHERE a.follow_up_on IS NOT NULL AND a.follow_up_done_at IS NULL AND a.follow_up_on <= ?$mine
        ORDER BY a.follow_up_on, a.created_at LIMIT 200", $params);
    foreach ($rows as &$r) {
        $r['target_title'] = $r['client_name'] ?: staff_crm_lead_title(['organisation' => $r['lead_org'], 'name' => $r['lead_name'], 'email' => $r['lead_email']]);
        $r['href'] = $r['client_id'] ? '/clients/' . $r['client_id'] : '/clients/leads/' . $r['lead_id'];
    }
    return $rows;
}

// ---- Terms and contracts --------------------------------------------------------------------------------

function staff_crm_terms(): array
{
    return staff_all('SELECT * FROM academic_terms ORDER BY start_date DESC');
}

function staff_crm_term(string $id): ?array
{
    return staff_one('SELECT * FROM academic_terms WHERE id = ?', [$id]);
}

/** The term running on a date (default today), or the next one. */
function staff_crm_current_term(?string $on = null): ?array
{
    $on = $on ?? staff_fin_today();
    return staff_one('SELECT * FROM academic_terms WHERE end_date >= ? ORDER BY start_date LIMIT 1', [$on]);
}

function staff_crm_save_term(array $session, ?string $id, array $in): ?string
{
    $name = trim((string) ($in['name'] ?? ''));
    $start = staff_parse_date($in['start_date'] ?? '');
    $end = staff_parse_date($in['end_date'] ?? '');
    if (mb_strlen($name) < 3 || mb_strlen($name) > 60) {
        return 'Name the term (e.g. 2026/27 Second term).';
    }
    if (!$start || !$end) {
        return 'Give the first and last day of the term.';
    }
    if ($end <= $start) {
        return 'The term must end after it starts.';
    }
    if (staff_value('SELECT id FROM academic_terms WHERE LOWER(name) = LOWER(?) AND id <> ?', [$name, $id ?? ''])) {
        return 'There is already a term called ' . $name . '.';
    }
    $clash = staff_one('SELECT name FROM academic_terms WHERE start_date <= ? AND end_date >= ? AND id <> ?', [$end, $start, $id ?? '']);
    if ($clash) {
        return 'Those dates overlap ' . $clash['name'] . '.';
    }
    if ($id !== null) {
        if (!staff_run('UPDATE academic_terms SET name = ?, start_date = ?, end_date = ? WHERE id = ?', [$name, $start, $end, $id])) {
            return 'That term no longer exists.';
        }
    } else {
        $id = staff_uuid();
        staff_insert('academic_terms', ['id' => $id, 'name' => $name, 'start_date' => $start, 'end_date' => $end, 'created_by' => $session['user_id'], 'created_at' => staff_now()]);
    }
    staff_audit('crm.term_saved', $session['user_id'], 'academic_term', $id, ['name' => $name, 'start' => $start, 'end' => $end]);
    return null;
}

/** Contracts: filters client, live (running today), ending (within the renewal window). */
function staff_crm_contracts(array $f = []): array
{
    $where = ['k.deleted_at IS NULL'];
    $params = [];
    if (($f['client'] ?? '') !== '') {
        $where[] = 'k.client_id = ?';
        $params[] = $f['client'];
    }
    $today = staff_fin_today();
    if (!empty($f['live'])) {
        $where[] = 'k.start_date <= ? AND k.end_date >= ?';
        array_push($params, $today, $today);
    }
    if (!empty($f['ending'])) {
        $where[] = 'k.end_date >= ? AND k.end_date <= ?';
        array_push($params, $today, date('Y-m-d', strtotime($today . ' +' . STAFF_CRM_RENEWAL_DAYS . ' days')));
    }
    return staff_all('SELECT k.*, c.name AS client_name, c.kind AS client_kind,
            (SELECT COUNT(*) FROM invoices i WHERE i.contract_term_key LIKE ' . staff_crm_concat("k.id", "':%'") . ' AND i.deleted_at IS NULL) AS invoice_count
        FROM client_contracts k JOIN clients c ON c.id = k.client_id
        WHERE ' . implode(' AND ', $where) . ' ORDER BY k.end_date DESC, c.name', $params);
}

/** String concatenation that works on MySQL and SQLite. */
function staff_crm_concat(string ...$parts): string
{
    return staff_db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'CONCAT(' . implode(', ', $parts) . ')' : implode(' || ', $parts);
}

function staff_crm_contract(string $id): ?array
{
    return staff_one('SELECT k.*, c.name AS client_name FROM client_contracts k JOIN clients c ON c.id = k.client_id WHERE k.id = ? AND k.deleted_at IS NULL', [$id]);
}

/** Add ($existing null) or change a contract. Returns the id or ['error' => …]. */
function staff_crm_save_contract(array $session, string $clientId, ?array $existing, array $in)
{
    $client = staff_fin_client($clientId);
    if (!$client) {
        return ['error' => 'That client no longer exists.'];
    }
    $start = staff_parse_date($in['start_date'] ?? '');
    $end = staff_parse_date($in['end_date'] ?? '');
    $fee = staff_parse_naira((string) ($in['fee'] ?? ''));
    $staff = (int) ($in['staff_count'] ?? -1);
    $parts = (int) ($in['instalments'] ?? 1);
    if (!$start || !$end) {
        return ['error' => 'Give the start and end dates.'];
    }
    if ($end <= $start) {
        return ['error' => 'The contract must end after it starts.'];
    }
    if (!$fee) {
        return ['error' => 'Enter the fee per term.'];
    }
    if ($staff < 0 || $staff > 200 || trim((string) ($in['staff_count'] ?? '')) === '') {
        return ['error' => 'Give the number of our staff at the school (0 if none).'];
    }
    if ($parts < 1 || $parts > STAFF_CRM_MAX_INSTALMENTS) {
        return ['error' => 'Each term is paid in 1 to ' . STAFF_CRM_MAX_INSTALMENTS . ' instalments.'];
    }
    $clash = staff_value('SELECT id FROM client_contracts WHERE client_id = ? AND deleted_at IS NULL AND start_date <= ? AND end_date >= ? AND id <> ?', [$clientId, $end, $start, $existing['id'] ?? '']);
    if ($clash) {
        return ['error' => 'This client already has a contract for some of those dates. Change that one, or start this one after it ends.'];
    }
    $row = ['start_date' => $start, 'end_date' => $end, 'staff_count' => $staff, 'fee_per_term_kobo' => $fee, 'instalments' => $parts,
        'services' => staff_crm_clean($in['services'] ?? null, 500), 'notes' => staff_crm_clean($in['notes'] ?? null, 1000), 'updated_at' => staff_now()];
    if ($existing) {
        if ($existing['end_date'] !== $end) {
            $row['renewal_noted_at'] = null;
        }
        $sets = implode(', ', array_map(fn ($k) => "$k = ?", array_keys($row)));
        staff_run("UPDATE client_contracts SET $sets WHERE id = ?", array_merge(array_values($row), [$existing['id']]));
        $changed = array_filter(['start_date', 'end_date', 'staff_count', 'fee_per_term_kobo', 'instalments'], fn ($k) => (string) $existing[$k] !== (string) $row[$k]);
        staff_audit('crm.contract_changed', $session['user_id'], 'client_contract', $existing['id'],
            array_combine($changed, array_map(fn ($k) => ['from' => $existing[$k], 'to' => $row[$k]], $changed)) ?: []);
        return $existing['id'];
    }
    $id = staff_uuid();
    staff_insert('client_contracts', ['id' => $id, 'client_id' => $clientId, 'created_by' => $session['user_id'], 'created_at' => staff_now()] + $row);
    staff_audit('crm.contract_added', $session['user_id'], 'client_contract', $id, ['client' => $clientId, 'fee_per_term_kobo' => $fee]);
    return $id;
}

/** A contract with no invoices raised can be removed (entered in error). Otherwise change its end date. */
function staff_crm_remove_contract(array $session, string $id): ?string
{
    $k = staff_crm_contract($id);
    if (!$k) {
        return 'That contract no longer exists.';
    }
    if (staff_value('SELECT 1 FROM invoices WHERE contract_term_key LIKE ? AND deleted_at IS NULL', [$id . ':%'])) {
        return 'Invoices have been raised from this contract, so it stays on record. To stop it, change its end date.';
    }
    staff_run('UPDATE client_contracts SET deleted_at = ? WHERE id = ?', [staff_now(), $id]);
    staff_audit('crm.contract_removed', $session['user_id'], 'client_contract', $id, ['client' => $k['client_id']]);
    return null;
}

/**
 * Split a term's fee into instalments. Whole naira each (the last takes the remainder). Paid in full:
 * due 30 days after the term starts. In instalments: the first 14 days in, the rest spread evenly
 * to 14 days before the term ends.
 */
function staff_crm_split(int $totalKobo, int $count, string $termStart, string $termEnd): array
{
    $n = min(STAFF_CRM_MAX_INSTALMENTS, max(1, $count));
    $add = fn (string $d, int $days) => date('Y-m-d', strtotime("$d +$days days"));
    if ($n === 1) {
        return [['amount' => $totalKobo, 'due' => $add($termStart, 30), 'label' => '']];
    }
    $each = intdiv(intdiv($totalKobo, $n), 100) * 100;
    $length = (int) ((strtotime($termEnd) - strtotime($termStart)) / 86400) + 1;
    $span = max($n, $length - 28);
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        $out[] = [
            'amount' => $i === $n - 1 ? $totalKobo - $each * ($n - 1) : $each,
            'due' => $add($termStart, 14 + (int) round($i * $span / ($n - 1))),
            'label' => 'instalment ' . ($i + 1) . ' of ' . $n,
        ];
    }
    return $out;
}

/** The contracts running during a term, with whether this term's invoices are already raised. */
function staff_crm_term_billing(string $termId): array
{
    $term = staff_crm_term($termId);
    if (!$term) {
        return [];
    }
    $rows = staff_all('SELECT k.*, c.name AS client_name, c.kind AS client_kind, c.active AS client_active FROM client_contracts k JOIN clients c ON c.id = k.client_id
        WHERE k.deleted_at IS NULL AND k.start_date <= ? AND k.end_date >= ? ORDER BY c.name', [$term['end_date'], $term['start_date']]);
    foreach ($rows as &$r) {
        $key = $r['id'] . ':' . $term['id'];
        $r['raised'] = staff_all('SELECT id, number, status, total_kobo FROM invoices WHERE (contract_term_key = ? OR contract_term_key LIKE ?) AND deleted_at IS NULL ORDER BY contract_term_key', [$key, $key . ':%']);
    }
    unset($r);
    return ['term' => $term, 'contracts' => $rows];
}

/**
 * Raise this term's invoices as drafts for Finance to check and issue: one per contract (or one
 * per instalment). Keyed by contract + term, so running it twice never bills a client twice.
 * Returns ['raised' => contracts billed, 'invoices' => drafts made, 'skipped' => already billed] or ['error' => …].
 */
function staff_crm_raise_term_invoices(array $session, string $termId): array
{
    $billing = staff_crm_term_billing($termId);
    if (!$billing) {
        return ['error' => 'That term no longer exists.'];
    }
    $term = $billing['term'];
    $raised = $made = $skipped = 0;
    foreach ($billing['contracts'] as $k) {
        if ($k['raised']) {
            $skipped++;
            continue;
        }
        $key = $k['id'] . ':' . $term['id'];
        $parts = staff_crm_split((int) $k['fee_per_term_kobo'], (int) $k['instalments'], $term['start_date'], $term['end_date']);
        $account = staff_acct_account($k['client_kind'] === 'individual' ? 'income_individuals' : 'income_schools');
        $r = staff_fin_tx(function () use ($session, $k, $term, $key, $parts, $account) {
            foreach ($parts as $i => $part) {
                $id = staff_uuid();
                $what = $term['name'] . ': ' . ($k['client_kind'] === 'individual' ? 'lessons' : 'ICT services')
                    . ($k['services'] ? ' (' . mb_substr((string) $k['services'], 0, 120) . ')' : '')
                    . ((int) $k['staff_count'] ? ', ' . (int) $k['staff_count'] . ' staff' : '') . ($part['label'] ? ' – ' . $part['label'] : '');
                try {
                    staff_insert('invoices', [
                        'id' => $id, 'number' => null, 'client_id' => $k['client_id'], 'client_name' => $k['client_name'], 'status' => 'draft',
                        'issue_date' => $term['start_date'],
                        'due_date' => $part['due'], 'vat_bp' => 0, 'subtotal_kobo' => $part['amount'], 'vat_kobo' => 0, 'total_kobo' => $part['amount'], 'paid_kobo' => 0,
                        'notes' => $term['name'] . ($part['label'] ? ', ' . $part['label'] : ''),
                        'contract_term_key' => count($parts) > 1 ? $key . ':' . ($i + 1) : $key,
                        'created_by' => $session['user_id'], 'created_at' => staff_now(), 'updated_at' => staff_now(),
                    ]);
                } catch (PDOException $e) {
                    if (stripos($e->getMessage(), 'unique') !== false || stripos($e->getMessage(), 'duplicate') !== false) {
                        return ['error' => 'already'];
                    }
                    throw $e;
                }
                staff_insert('invoice_lines', ['invoice_id' => $id, 'line_no' => 1, 'description' => mb_substr($what, 0, 200), 'quantity' => 1,
                    'unit_kobo' => $part['amount'], 'amount_kobo' => $part['amount'], 'account_id' => $account['id'] ?? null]);
            }
            return count($parts);
        });
        if (is_array($r)) {
            $skipped++;
            continue;
        }
        $raised++;
        $made += $r;
    }
    staff_audit('crm.term_invoices_raised', $session['user_id'], 'academic_term', $term['id'], ['raised' => $raised, 'invoices' => $made, 'skipped' => $skipped]);
    if ($made) {
        $tell = array_diff(staff_users_with_roles(['finance_officer', 'ceo']), [$session['user_id']]);
        staff_notify($tell, $made . ' draft invoice' . ($made === 1 ? '' : 's') . ' for ' . $term['name'], 'Raised from contracts. Check and issue them.', '/finance/invoices?state=draft');
    }
    return ['raised' => $raised, 'invoices' => $made, 'skipped' => $skipped];
}

// ---- Daily: follow-up reminders and contract renewals ---------------------------------------------------

function staff_crm_daily(?string $today = null): array
{
    $today = $today ?? staff_fin_today();
    $reminded = 0;
    foreach (staff_crm_follow_ups(null, $today) as $a) {
        if ($a['follow_up_reminded_at']) {
            continue;
        }
        $owner = $a['client_id'] ? staff_value('SELECT owner_id FROM clients WHERE id = ?', [$a['client_id']]) : staff_value('SELECT owner_id FROM crm_leads WHERE id = ?', [$a['lead_id']]);
        $to = array_values(array_unique(array_filter([$a['created_by'], $owner])));
        if (!staff_run('UPDATE crm_activities SET follow_up_reminded_at = ? WHERE id = ? AND follow_up_reminded_at IS NULL', [staff_now(), $a['id']])) {
            continue;
        }
        staff_notify($to, 'Follow up today: ' . $a['target_title'], mb_substr((string) $a['summary'], 0, 140), $a['href']);
        $reminded++;
    }
    $renewals = 0;
    $until = date('Y-m-d', strtotime($today . ' +' . STAFF_CRM_RENEWAL_DAYS . ' days'));
    foreach (staff_all('SELECT k.*, c.name AS client_name FROM client_contracts k JOIN clients c ON c.id = k.client_id
            WHERE k.deleted_at IS NULL AND k.renewal_noted_at IS NULL AND k.end_date >= ? AND k.end_date <= ?', [$today, $until]) as $k) {
        // Already renewed: a later contract for the same client.
        if (staff_value('SELECT 1 FROM client_contracts WHERE client_id = ? AND deleted_at IS NULL AND start_date > ?', [$k['client_id'], $k['end_date']])) {
            staff_run('UPDATE client_contracts SET renewal_noted_at = ? WHERE id = ?', [staff_now(), $k['id']]);
            continue;
        }
        if (!staff_run('UPDATE client_contracts SET renewal_noted_at = ? WHERE id = ? AND renewal_noted_at IS NULL', [staff_now(), $k['id']])) {
            continue;
        }
        $owner = staff_value('SELECT owner_id FROM clients WHERE id = ?', [$k['client_id']]);
        $to = array_values(array_unique(array_filter(array_merge(staff_users_with_roles(['ceo', 'ops_manager']), [$owner]))));
        staff_notify($to, $k['client_name'] . '’s contract ends ' . date('j M Y', strtotime($k['end_date'])), 'Time to talk about renewing.', '/clients/' . $k['client_id']);
        $renewals++;
    }
    return ['follow_ups' => $reminded, 'renewals' => $renewals];
}
