<?php
/**
 * Every address of the staff app and what handles it. staff/index.php calls staff_dispatch().
 */

declare(strict_types=1);

function staff_dispatch(string $method, string $path): void
{
    // Public: no sign-in needed.
    $public = [
        'GET /health' => 'staff_page_health',
        'GET /sign-in' => 'staff_page_sign_in',
        'POST /sign-in' => 'staff_post_sign_in',
        'GET /sign-in/code' => 'staff_page_sign_in_code',
        'POST /sign-in/code' => 'staff_post_sign_in_code',
        'GET /handoff' => 'staff_page_handoff',
        'POST /handoff/issue' => 'staff_api_handoff_issue',
    ];
    // Signed in, even before a required password change or 2-step set-up.
    $setup = [
        'POST /sign-out' => 'staff_post_sign_out',
        'GET /account/password' => 'staff_page_password',
        'POST /account/password' => 'staff_post_password',
        'GET /account/security' => 'staff_page_security',
        'POST /account/security/two-factor' => 'staff_post_two_factor',
        'GET /account/confirm' => 'staff_page_confirm',
        'POST /account/confirm' => 'staff_post_confirm',
    ];

    $key = $method . ' ' . $path;

    if (!staff_sign_in_open() && $key !== 'GET /health') {
        staff_view('holding', [], $path === '/' ? 200 : 404);
        return;
    }

    // The client's pay link and Paystack's webhook: public, found by an unguessable token or a signature.
    $token = '([A-Za-z0-9_-]{20,40})';
    if ($key === 'POST /webhooks/paystack') {
        staff_api_paystack_webhook();
        return;
    }
    // hltsltd.com: form deliveries and the price list, signed with the shared key (same paths as the old app).
    if ($key === 'POST /api/webhooks/website') {
        staff_api_website_delivery();
        return;
    }
    if ($key === 'GET /api/webhooks/website/prices') {
        staff_api_website_prices();
        return;
    }
    if ($key === 'GET /api/webhooks/website/jobs') {
        staff_api_website_jobs();
        return;
    }
    foreach ([
        ['GET', "#^/confirm/$token$#", 'staff_page_school_confirm'],
        ['POST', "#^/confirm/$token$#", 'staff_post_school_confirm'],
        ['GET', "#^/pay/$token$#", 'staff_page_pay'],
        ['GET', "#^/pay/$token/pdf$#", 'staff_get_pay_pdf'],
        ['POST', "#^/pay/$token/checkout$#", 'staff_post_pay_checkout'],
        ['GET', "#^/pay/$token/done$#", 'staff_page_pay_done'],
    ] as [$payMethod, $pattern, $handler]) {
        if ($payMethod === $method && preg_match($pattern, $path, $m)) {
            if ($method === 'POST' && !staff_same_origin()) {
                staff_view('message', ['title' => 'Refused', 'heading' => 'This form came from another site', 'text' => 'Go back and try again.'], 403);
                return;
            }
            $handler($m[1]);
            return;
        }
    }

    if ($method === 'POST' && $key !== 'POST /handoff/issue' && !staff_same_origin()) {
        staff_view('message', ['title' => 'Refused', 'heading' => 'This form came from another site', 'text' => 'For your safety it was ignored. Go back and try again.'], 403);
        return;
    }

    if (isset($public[$key])) {
        $public[$key]();
        return;
    }

    $session = staff_current_session();
    if (!$session) {
        if ($method === 'GET') {
            staff_redirect('/sign-in' . ($path !== '/' ? '?next=' . rawurlencode(staff_request_uri()) : ''));
        } else {
            staff_redirect('/sign-in');
        }
        return;
    }
    if ($method === 'POST' && $_POST === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        // PHP drops the whole form when an upload is over the server's limit.
        staff_view('message', ['title' => 'Too big', 'heading' => 'That file is too big', 'text' => 'Go back and choose a smaller file.'], 413);
        return;
    }
    if ($method === 'POST' && !staff_csrf_valid($session, $_POST['_csrf'] ?? null)) {
        staff_view('message', ['title' => 'Expired', 'heading' => 'This page had expired', 'text' => 'Go back, reload the page and try again.'], 400);
        return;
    }

    if (isset($setup[$key])) {
        $setup[$key]($session);
        return;
    }

    $pending = staff_pending_requirement($session);
    if ($pending === 'password') {
        staff_redirect('/account/password');
        return;
    }
    if ($pending === 'two_factor') {
        staff_redirect('/account/security?required=1');
        return;
    }

    staff_daily_jobs();
    if ($key === 'GET /') {
        staff_page_home($session);
        return;
    }
    foreach (staff_app_routes() as [$routeMethod, $pattern, $handler, $permission]) {
        if ($routeMethod !== $method || !preg_match($pattern, $path, $m)) {
            continue;
        }
        if ($permission !== null && !staff_can($session['roles'], $permission)) {
            staff_app_view($session, 'denied', ['title' => 'No access'], 403);
            return;
        }
        $handler($session, ...array_slice($m, 1));
        return;
    }
    foreach (staff_nav() as $item) {
        if ($method === 'GET' && $item['path'] === $path) {
            if ($item['permission'] !== null && !staff_can($session['roles'], $item['permission'])) {
                staff_app_view($session, 'denied', ['title' => 'No access'], 403);
                return;
            }
            staff_app_view($session, 'coming', ['title' => $item['label'], 'item' => $item]);
            return;
        }
    }
    staff_app_view($session, 'missing', ['title' => 'Not found'], 404);
}

/**
 * Signed-in pages: [method, address pattern, handler, permission needed]. Pages that need more
 * than one permission, or that depend on whose record it is, check again inside the handler.
 */
function staff_app_routes(): array
{
    $id = '([0-9a-f-]{36})';
    return [
        ['GET', '#^/me$#', 'staff_page_me', null],
        ['POST', '#^/me/photo$#', 'staff_post_my_photo', null],
        ['GET', "#^/photos/$id$#", 'staff_page_photo', null],
        ['POST', '#^/me/documents$#', 'staff_post_my_document', null],
        ['POST', '#^/me/bank$#', 'staff_post_my_bank', null],
        ['POST', '#^/me/bank/cancel$#', 'staff_post_my_bank_cancel', null],
        ['GET', '#^/notifications/(\d+)$#', 'staff_page_notification', null],
        ['POST', '#^/notifications/read$#', 'staff_post_notifications_read', null],

        ['GET', '#^/hr$#', 'staff_page_hr', 'employees.read'],
        ['GET', '#^/hr/new$#', 'staff_page_hr_new', 'employees.write'],
        ['POST', '#^/hr/new$#', 'staff_post_hr_new', 'employees.write'],
        ['GET', "#^/hr/$id$#", 'staff_page_hr_profile', 'employees.read'],
        ['GET', "#^/hr/$id/edit$#", 'staff_page_hr_edit', 'employees.write'],
        ['POST', "#^/hr/$id/edit$#", 'staff_post_hr_edit', 'employees.write'],
        ['POST', "#^/hr/$id/exit$#", 'staff_post_hr_exit', 'employees.write'],
        ['POST', "#^/hr/$id/account$#", 'staff_post_hr_account', 'users.invite'],
        ['POST', "#^/hr/$id/role$#", 'staff_post_hr_role', 'users.changeRole'],
        ['POST', "#^/hr/$id/reset$#", 'staff_post_hr_reset', 'users.resetPassword'],
        ['POST', "#^/hr/$id/active$#", 'staff_post_hr_active', 'users.deactivate'],
        ['POST', "#^/hr/$id/documents$#", 'staff_post_hr_document', 'employees.write'],
        ['POST', "#^/hr/$id/photo$#", 'staff_post_hr_photo', 'employees.write'],
        ['GET', '#^/hr/documents$#', 'staff_page_hr_documents', 'documents.review'],
        ['POST', "#^/documents/$id/review$#", 'staff_post_document_review', 'documents.review'],
        ['POST', "#^/documents/$id/remove$#", 'staff_post_document_remove', null],
        ['GET', "#^/documents/$id$#", 'staff_get_document', null],
        ['GET', '#^/hr/bank$#', 'staff_page_hr_bank', 'bank.approve'],
        ['POST', "#^/hr/bank/$id$#", 'staff_post_hr_bank', 'bank.approve'],

        ['GET', '#^/me/payslips$#', 'staff_page_my_payslips', null],
        ['GET', "#^/payslips/$id$#", 'staff_get_payslip', null],
        ['GET', '#^/payroll$#', 'staff_page_payroll', 'payroll.read'],
        ['POST', '#^/payroll/start$#', 'staff_post_payroll_start', 'payroll.prepare'],
        ['GET', '#^/payroll/staff$#', 'staff_page_payroll_staff', 'payroll.read'],
        ['GET', "#^/payroll/staff/$id$#", 'staff_page_payroll_person', 'employees.salary.write'],
        ['POST', "#^/payroll/staff/$id$#", 'staff_post_payroll_person', 'employees.salary.write'],
        ['GET', '#^/payroll/loans$#', 'staff_page_payroll_loans', 'payroll.read'],
        ['POST', '#^/payroll/loans$#', 'staff_post_payroll_loans', 'payroll.prepare'],
        ['POST', "#^/payroll/loans/$id/decide$#", 'staff_post_payroll_loan_decide', 'payroll.approve'],
        ['POST', "#^/payroll/loans/$id/stop$#", 'staff_post_payroll_loan_stop', 'payroll.approve'],
        ['GET', '#^/payroll/tax-year$#', 'staff_page_payroll_tax_year', 'payroll.read'],
        ['GET', '#^/payroll/settings$#', 'staff_page_payroll_settings', 'payroll.read'],
        ['POST', '#^/payroll/settings$#', 'staff_post_payroll_settings', 'payroll.rules'],
        ['POST', "#^/payroll/adjustments/$id/remove$#", 'staff_post_payroll_adjustment_remove', 'payroll.prepare'],
        ['POST', "#^/payroll/items/$id/outside$#", 'staff_post_payroll_outside', 'payroll.disburse'],
        ['GET', '#^/payroll/(\d{4}-\d{2})$#', 'staff_page_payroll_run', 'payroll.read'],
        ['GET', '#^/payroll/(\d{4}-\d{2})/export$#', 'staff_get_payroll_export', 'payroll.read'],
        ['POST', '#^/payroll/(\d{4}-\d{2})/calculate$#', 'staff_post_payroll_calculate', 'payroll.prepare'],
        ['POST', '#^/payroll/(\d{4}-\d{2})/review$#', 'staff_post_payroll_review', 'payroll.prepare'],
        ['POST', '#^/payroll/(\d{4}-\d{2})/days$#', 'staff_post_payroll_days', 'payroll.prepare'],
        ['POST', '#^/payroll/(\d{4}-\d{2})/adjustments$#', 'staff_post_payroll_adjustment', 'payroll.prepare'],
        ['POST', '#^/payroll/(\d{4}-\d{2})/approve$#', 'staff_post_payroll_approve', 'payroll.approve'],
        ['POST', '#^/payroll/(\d{4}-\d{2})/send-back$#', 'staff_post_payroll_send_back', 'payroll.approve'],
        ['POST', '#^/payroll/(\d{4}-\d{2})/pay$#', 'staff_post_payroll_pay', 'payroll.disburse'],
        ['POST', '#^/payroll/(\d{4}-\d{2})/refresh$#', 'staff_post_payroll_refresh', 'payroll.disburse'],
        ['GET', '#^/payroll/(\d{4}-\d{2})/remittances$#', 'staff_page_payroll_remittances', 'payroll.read'],
        ['POST', '#^/payroll/(\d{4}-\d{2})/remittances$#', 'staff_post_payroll_remittance', 'payroll.approve'],

        ['GET', '#^/accounts$#', 'staff_page_accounts', 'accounts.read'],
        ['GET', '#^/accounts/journals$#', 'staff_page_accounts_journals', 'accounts.read'],
        ['GET', '#^/accounts/journals/new$#', 'staff_page_accounts_journal_new', 'accounts.post'],
        ['POST', '#^/accounts/journals/new$#', 'staff_post_accounts_journal_new', 'accounts.post'],
        ['GET', '#^/accounts/journals/(\d+)$#', 'staff_page_accounts_journal', 'accounts.read'],
        ['POST', '#^/accounts/journals/(\d+)/decide$#', 'staff_post_accounts_journal_decide', 'accounts.approve'],
        ['POST', '#^/accounts/journals/(\d+)/reverse$#', 'staff_post_accounts_journal_reverse', 'accounts.post'],
        ['GET', "#^/accounts/attachments/$id$#", 'staff_get_accounts_attachment', 'accounts.read'],
        ['GET', '#^/accounts/ledger$#', 'staff_page_accounts_ledger', 'accounts.read'],
        ['GET', '#^/accounts/reports$#', 'staff_page_accounts_reports', 'accounts.read'],
        ['GET', '#^/accounts/reports/(trial-balance|profit-loss|balance-sheet|cash-flow)$#', 'staff_page_accounts_report', 'accounts.read'],
        ['GET', '#^/accounts/bank$#', 'staff_page_accounts_bank', 'accounts.read'],
        ['POST', '#^/accounts/bank/import$#', 'staff_post_accounts_bank_import', 'accounts.post'],
        ['POST', '#^/accounts/bank/match$#', 'staff_post_accounts_bank_match', 'accounts.post'],
        ['POST', '#^/accounts/bank/unmatch$#', 'staff_post_accounts_bank_unmatch', 'accounts.post'],
        ['POST', '#^/accounts/bank/auto$#', 'staff_post_accounts_bank_auto', 'accounts.post'],
        ['POST', '#^/accounts/bank/post-line$#', 'staff_post_accounts_bank_post_line', 'accounts.post'],
        ['GET', '#^/accounts/assets$#', 'staff_page_accounts_assets', 'accounts.read'],
        ['POST', '#^/accounts/assets$#', 'staff_post_accounts_assets', 'accounts.post'],
        ['POST', '#^/accounts/assets/depreciate$#', 'staff_post_accounts_depreciate', 'accounts.post'],
        ['POST', "#^/accounts/assets/$id/dispose$#", 'staff_post_accounts_asset_dispose', 'accounts.post'],
        ['GET', '#^/accounts/months$#', 'staff_page_accounts_months', 'accounts.read'],
        ['POST', '#^/accounts/months/close$#', 'staff_post_accounts_month_close', 'accounts.manage'],
        ['POST', '#^/accounts/months/reopen$#', 'staff_post_accounts_month_reopen', 'accounts.reopen'],
        ['GET', '#^/finance$#', 'staff_page_finance', 'finance.read'],
        ['GET', '#^/finance/invoices$#', 'staff_page_fin_invoices', 'finance.read'],
        ['GET', '#^/finance/invoices/new$#', 'staff_page_fin_invoice_new', 'invoices.write'],
        ['POST', '#^/finance/invoices/new$#', 'staff_post_fin_invoice_new', 'invoices.write'],
        ['GET', "#^/finance/invoices/$id$#", 'staff_page_fin_invoice', 'finance.read'],
        ['GET', "#^/finance/invoices/$id/edit$#", 'staff_page_fin_invoice_edit', 'invoices.write'],
        ['POST', "#^/finance/invoices/$id/edit$#", 'staff_post_fin_invoice_edit', 'invoices.write'],
        ['POST', "#^/finance/invoices/$id/issue$#", 'staff_post_fin_invoice_issue', 'invoices.write'],
        ['POST', "#^/finance/invoices/$id/delete$#", 'staff_post_fin_invoice_delete', 'invoices.write'],
        ['POST', "#^/finance/invoices/$id/void$#", 'staff_post_fin_invoice_void', 'invoices.write'],
        ['POST', "#^/finance/invoices/$id/payments$#", 'staff_post_fin_invoice_payment', 'invoices.write'],
        ['POST', "#^/finance/invoices/$id/send$#", 'staff_post_fin_invoice_send', 'invoices.write'],
        ['POST', "#^/finance/invoices/$id/link$#", 'staff_post_fin_invoice_link', 'invoices.write'],
        ['GET', "#^/finance/invoices/$id/pdf$#", 'staff_get_fin_invoice_pdf', 'finance.read'],
        ['POST', "#^/finance/payments/$id/void$#", 'staff_post_fin_payment_void', 'invoices.write'],
        ['GET', "#^/finance/payments/$id/receipt$#", 'staff_get_fin_receipt', 'finance.read'],
        // Finance's client pages moved into Clients (CRM).
        ['GET', '#^/finance/clients(?:/(new|[0-9a-f-]{36}))?$#', 'staff_page_fin_clients_moved', null],
        ['GET', '#^/finance/owed$#', 'staff_page_fin_owed', 'finance.read'],
        ['GET', '#^/finance/expenses$#', 'staff_page_fin_expenses', 'finance.read'],
        ['GET', '#^/finance/budget$#', 'staff_page_fin_budget', 'budget.read'],
        ['POST', '#^/finance/budget/(start|save|submit|approve|send-back|topup|review|close)$#', 'staff_post_fin_budget', 'budget.read'],
        ['POST', "#^/finance/budget/topups/$id$#", 'staff_post_fin_budget_topup', 'budget.approve'],
        ['GET', '#^/finance/settings$#', 'staff_page_fin_settings', 'finance.read'],
        ['POST', '#^/finance/settings$#', 'staff_post_fin_settings', 'settings.manage'],
        ['GET', '#^/expenses$#', 'staff_page_my_expenses', 'expenses.request'],
        ['POST', '#^/expenses$#', 'staff_post_my_expenses', 'expenses.request'],
        ['GET', "#^/expenses/$id$#", 'staff_page_expense', null],
        ['POST', "#^/expenses/$id/decide$#", 'staff_post_expense_decide', 'expenses.approve'],
        ['POST', "#^/expenses/$id/pay$#", 'staff_post_expense_pay', 'expenses.pay'],
        ['POST', "#^/expenses/$id/cancel$#", 'staff_post_expense_cancel', 'expenses.request'],
        ['POST', "#^/expenses/$id/files$#", 'staff_post_expense_file', 'expenses.request'],
        ['GET', "#^/expenses/files/$id$#", 'staff_get_expense_file', null],
        ['GET', '#^/accounts/opening$#', 'staff_page_accounts_opening', 'accounts.manage'],
        ['POST', '#^/accounts/opening$#', 'staff_post_accounts_opening', 'accounts.manage'],
        ['GET', '#^/accounts/chart$#', 'staff_page_accounts_chart', 'accounts.read'],
        ['GET', '#^/accounts/chart/new$#', 'staff_page_accounts_account_new', 'accounts.manage'],
        ['POST', '#^/accounts/chart/new$#', 'staff_post_accounts_account_new', 'accounts.manage'],
        ['GET', "#^/accounts/chart/$id$#", 'staff_page_accounts_account_edit', 'accounts.manage'],
        ['POST', "#^/accounts/chart/$id$#", 'staff_post_accounts_account', 'accounts.manage'],
        ['GET', '#^/accounts/settings$#', 'staff_page_accounts_settings', 'accounts.manage'],
        ['POST', '#^/accounts/settings$#', 'staff_post_accounts_settings', 'accounts.manage'],

        ['GET', '#^/clients$#', 'staff_page_crm', 'crm.read'],
        ['GET', '#^/clients/leads$#', 'staff_page_crm_leads', 'crm.read'],
        ['GET', '#^/clients/leads/new$#', 'staff_page_crm_lead_new', 'crm.write'],
        ['POST', '#^/clients/leads/new$#', 'staff_post_crm_lead_new', 'crm.write'],
        ['GET', "#^/clients/leads/$id$#", 'staff_page_crm_lead', 'crm.read'],
        ['POST', "#^/clients/leads/$id$#", 'staff_post_crm_lead', 'crm.write'],
        ['POST', "#^/clients/leads/$id/(stage|lost|reopen|won|value|log)$#", 'staff_post_crm_lead_action', 'crm.write'],
        ['GET', '#^/clients/list$#', 'staff_page_crm_clients', 'crm.read'],
        ['GET', '#^/clients/new$#', 'staff_page_crm_client_new', 'crm.read'],
        ['POST', '#^/clients/new$#', 'staff_post_crm_client_new', 'crm.read'],
        ['GET', '#^/clients/contracts$#', 'staff_page_crm_contracts', 'crm.read'],
        ['POST', '#^/clients/terms$#', 'staff_post_crm_term', 'terms.manage'],
        ['POST', "#^/clients/terms/$id$#", 'staff_post_crm_term', 'terms.manage'],
        ['POST', "#^/clients/terms/$id/invoices$#", 'staff_post_crm_term_invoices', 'contracts.write'],
        ['GET', '#^/clients/prices$#', 'staff_page_crm_prices', 'sales.guide'],
        ['GET', '#^/clients/prices/edit$#', 'staff_page_crm_prices_edit', 'prices.manage'],
        ['POST', '#^/clients/prices/edit$#', 'staff_post_crm_prices', 'prices.manage'],
        ['GET', '#^/clients/website$#', 'staff_page_crm_website', 'website.inbox'],
        ['GET', "#^/clients/website/$id$#", 'staff_page_crm_website_one', 'website.inbox'],
        ['POST', "#^/clients/website/$id$#", 'staff_post_crm_website_one', 'website.inbox'],
        ['GET', "#^/clients/website/$id/cv$#", 'staff_get_crm_website_cv', 'website.inbox'],
        ['POST', "#^/clients/follow-ups/$id/done$#", 'staff_post_crm_follow_up_done', 'crm.write'],
        ['GET', "#^/clients/$id$#", 'staff_page_crm_client', 'crm.read'],
        ['POST', "#^/clients/$id$#", 'staff_post_crm_client', 'crm.read'],
        ['POST', "#^/clients/$id/(log|contact|contract)$#", 'staff_post_crm_client_action', 'crm.read'],
        ['POST', "#^/clients/$id/(contact|contract|contact-remove|contract-remove)/$id$#", 'staff_post_crm_client_action', 'crm.read'],

        ['GET', '#^/recruitment$#', 'staff_page_rec', 'recruitment.read'],
        ['GET', '#^/recruitment/jobs$#', 'staff_page_rec_jobs', 'recruitment.read'],
        ['GET', '#^/recruitment/jobs/new$#', 'staff_page_rec_job_new', 'recruitment.write'],
        ['POST', '#^/recruitment/jobs/new$#', 'staff_post_rec_job_new', 'recruitment.write'],
        ['GET', "#^/recruitment/jobs/$id$#", 'staff_page_rec_job', 'recruitment.read'],
        ['POST', "#^/recruitment/jobs/$id$#", 'staff_post_rec_job', 'recruitment.write'],
        ['POST', "#^/recruitment/jobs/$id/status$#", 'staff_post_rec_job_status', 'recruitment.write'],
        ['GET', '#^/recruitment/applicants$#', 'staff_page_rec_applicants', 'recruitment.read'],
        ['GET', '#^/recruitment/applicants/new$#', 'staff_page_rec_applicant_new', 'recruitment.write'],
        ['POST', '#^/recruitment/applicants/new$#', 'staff_post_rec_applicant_new', 'recruitment.write'],
        ['GET', "#^/recruitment/applicants/$id$#", 'staff_page_rec_applicant', 'recruitment.read'],
        ['POST', "#^/recruitment/applicants/$id$#", 'staff_post_rec_applicant', 'recruitment.write'],
        ['POST', "#^/recruitment/applicants/$id/(stage|reject|withdraw|reopen|assign|owner|note|book|offer|hire|onboarding|delete)$#", 'staff_post_rec_applicant_action', 'recruitment.write'],
        ['GET', "#^/recruitment/applicants/$id/cv$#", 'staff_get_rec_cv', 'recruitment.read'],
        ['GET', '#^/recruitment/pool$#', 'staff_page_rec_pool', 'recruitment.read'],
        ['GET', '#^/recruitment/offers$#', 'staff_page_rec_offers', 'recruitment.read'],
        ['POST', "#^/recruitment/offers/$id$#", 'staff_post_rec_offer_answer', 'recruitment.write'],
        ['GET', '#^/recruitment/onboarding$#', 'staff_page_rec_onboarding', 'recruitment.read'],
        ['GET', '#^/recruitment/interviews$#', 'staff_page_rec_interviews', 'recruitment.read'],
        // Panel members (any staff) open, and mark, the interviews they sit on.
        ['GET', "#^/recruitment/interviews/$id$#", 'staff_page_rec_interview', null],
        ['GET', "#^/recruitment/interviews/$id/cv$#", 'staff_get_rec_interview_cv', null],
        ['POST', "#^/recruitment/interviews/$id/score$#", 'staff_post_rec_interview_score', null],
        ['POST', "#^/recruitment/interviews/$id/status$#", 'staff_post_rec_interview_status', 'recruitment.write'],
        // Staff KPI (Stage 9c)
        ['GET', '#^/kpi$#', 'staff_page_kpi', 'performance.read'],
        ['GET', '#^/kpi/staff$#', 'staff_page_kpi_staff', 'curriculum.manage'],
        ['GET', "#^/kpi/people/$id$#", 'staff_page_kpi_person', 'curriculum.manage'],
        ['GET', '#^/kpi/settings$#', 'staff_page_kpi_settings', 'settings.manage'],
        ['POST', '#^/kpi/settings$#', 'staff_post_kpi_settings', 'settings.manage'],
        ['GET', '#^/kpi/spot-checks$#', 'staff_page_kpi_spot', 'curriculum.manage'],
        ['POST', '#^/kpi/spot-checks/(record|repick)$#', 'staff_post_kpi_spot', 'curriculum.manage'],
        ['GET', '#^/kpi/schools$#', 'staff_page_kpi_schools', 'curriculum.manage'],
        ['POST', "#^/kpi/schools/$id/link$#", 'staff_post_kpi_school_link', 'curriculum.manage'],
        ['GET', '#^/teaching/review$#', 'staff_page_teaching_review', 'timetable.write'],
        ['POST', "#^/teaching/records/$id/(approve|return|escalate|uphold)$#", 'staff_post_teaching_review', 'attendance.self'],
        ['GET', '#^/teaching/weeks$#', 'staff_page_teaching_weeks', 'timetable.write'],
        ['POST', "#^/teaching/weeks/$id$#", 'staff_post_teaching_week', 'timetable.write'],

        // Teaching (Stage 9)
        ['GET', '#^/teaching$#', 'staff_page_teaching', 'attendance.self'],
        ['POST', '#^/teaching/file$#', 'staff_post_teaching_file', 'attendance.self'],
        ['GET', '#^/teaching/records$#', 'staff_page_teaching_records', 'timetable.write'],
        ['GET', "#^/teaching/records/$id$#", 'staff_page_teaching_record', 'attendance.self'],
        ['GET', '#^/teaching/schools$#', 'staff_page_teaching_schools', 'timetable.write'],
        ['GET', "#^/teaching/schools/$id$#", 'staff_page_teaching_school', 'timetable.write'],
        ['POST', "#^/teaching/schools/$id/(term|class|slot|submit|review|plan)$#", 'staff_post_teaching_school', 'timetable.write'],
        ['POST', "#^/teaching/schools/$id/(class-remove|slot-remove)/$id$#", 'staff_post_teaching_school', 'timetable.write'],
        ['GET', '#^/teaching/plans$#', 'staff_page_teaching_plans', 'curriculum.manage'],
        ['POST', '#^/teaching/plans/new$#', 'staff_post_teaching_plan_new', 'curriculum.manage'],
        ['GET', "#^/teaching/plans/$id$#", 'staff_page_teaching_plan', 'curriculum.manage'],
        ['POST', "#^/teaching/plans/$id$#", 'staff_post_teaching_plan', 'curriculum.manage'],
        ['POST', "#^/teaching/plans/$id/(archive|copy)$#", 'staff_post_teaching_plan', 'curriculum.manage'],
        ['GET', "#^/teaching/class-plans/$id$#", 'staff_page_teaching_class_plan', 'timetable.write'],
        ['POST', "#^/teaching/class-plans/$id$#", 'staff_post_teaching_class_plan', 'curriculum.manage'],

        // Attendance (Stage 9)
        ['GET', '#^/attendance$#', 'staff_page_attendance', 'attendance.self'],
        ['POST', '#^/attendance/clock$#', 'staff_post_attendance_clock', 'attendance.self'],
        ['GET', '#^/attendance/register$#', 'staff_page_attendance_register', 'attendance.readAll'],
        ['POST', '#^/attendance/register/correct$#', 'staff_post_attendance_correct', 'attendance.edit'],
        ['POST', '#^/attendance/register/clock-for$#', 'staff_post_attendance_clock_for', 'attendance.clockFor'],
        ['POST', '#^/attendance/register/close$#', 'staff_post_attendance_close', 'attendance.edit'],
        ['GET', "#^/attendance/people/$id$#", 'staff_page_attendance_person', 'attendance.readAll'],
        ['GET', '#^/attendance/leave$#', 'staff_page_leave', 'leave.request'],
        ['GET', '#^/attendance/leave/new$#', 'staff_page_leave_new', 'leave.request'],
        ['POST', '#^/attendance/leave/new$#', 'staff_post_leave_new', 'leave.request'],
        ['GET', "#^/attendance/leave/$id$#", 'staff_page_leave_one', 'leave.request'],
        ['GET', "#^/attendance/leave/$id/document$#", 'staff_page_leave_document', 'leave.request'],
        ['POST', "#^/attendance/leave/$id/(approve|decline|cancel)$#", 'staff_post_leave_action', 'leave.request'],
        ['GET', '#^/attendance/postings$#', 'staff_page_postings', 'deployments.read'],
        ['POST', '#^/attendance/postings/new$#', 'staff_post_posting_new', 'deployments.write'],
        ['POST', "#^/attendance/postings/$id/(days|end)$#", 'staff_post_posting_action', 'deployments.write'],
        ['GET', '#^/attendance/places$#', 'staff_page_att_places', 'deployments.write'],
        ['POST', '#^/attendance/places/position$#', 'staff_post_att_position', 'deployments.write'],
        ['POST', '#^/attendance/places/branch$#', 'staff_post_att_branch', 'deployments.write'],
        ['POST', "#^/attendance/places/branch/$id/remove$#", 'staff_post_att_branch_remove', 'deployments.write'],
        ['POST', '#^/attendance/places/rule$#', 'staff_post_att_location_rule', 'settings.manage'],
        ['GET', '#^/attendance/holidays$#', 'staff_page_att_holidays', 'attendance.edit'],
        ['POST', '#^/attendance/holidays$#', 'staff_post_att_holiday', 'attendance.edit'],
        ['POST', '#^/attendance/holidays/fixed$#', 'staff_post_att_holiday_fixed', 'attendance.edit'],
        ['POST', "#^/attendance/holidays/$id/remove$#", 'staff_post_att_holiday_remove', 'attendance.edit'],


        ['GET', '#^/messages$#', 'staff_page_messages', 'messages.use'],
        ['GET', '#^/messages/new$#', 'staff_page_messages_new', 'messages.use'],
        ['POST', '#^/messages/new$#', 'staff_post_messages_new', 'messages.use'],
        ['GET', "#^/messages/$id$#", 'staff_page_thread', 'messages.use'],
        ['POST', "#^/messages/$id$#", 'staff_post_thread', 'messages.use'],
        ['GET', "#^/messages/$id/poll$#", 'staff_api_thread_poll', 'messages.use'],
        ['POST', "#^/messages/$id/members$#", 'staff_post_thread_members', 'messages.use'],
        ['POST', "#^/messages/$id/leave$#", 'staff_post_thread_leave', 'messages.use'],
        ['POST', '#^/messages/delete/(\d+)$#', 'staff_post_message_delete', 'messages.use'],
        ['POST', '#^/messages/delete$#', 'staff_post_delete_many', 'messages.use'],
        ['POST', '#^/messages/forward$#', 'staff_post_forward', 'messages.use'],
        ['GET', "#^/messages/file/$id$#", 'staff_get_chat_file', 'messages.use'],
        ['GET', '#^/messages/unread$#', 'staff_api_unread', 'messages.use'],
        ['GET', '#^/messages/investigate$#', 'staff_page_investigate', 'messages.investigate'],
        ['POST', "#^/messages/investigate/$id$#", 'staff_post_investigate', 'messages.investigate'],
    ];
}

// ---- Helpers -----------------------------------------------------------------------------------

/** Sign-in opens once accounts are copied across. Local preview (php -S) always has it open. */
function staff_sign_in_open(): bool
{
    return PHP_SAPI === 'cli-server' || PHP_SAPI === 'cli' || (bool) config('staff.sign_in_open', false);
}

function staff_redirect(string $to, int $status = 303): void
{
    header('Location: ' . $to, true, $status);
}

function staff_request_uri(): string
{
    return staff_safe_return((string) ($_SERVER['REQUEST_URI'] ?? '/'));
}

/** A page inside the app frame (menu, top bar). */
function staff_app_view(array $session, string $view, array $vars = [], int $status = 200): void
{
    staff_view('app/' . $view, $vars + ['session' => $session], $status);
}

function staff_json_body(): array
{
    $data = json_decode((string) file_get_contents('php://input'), true);
    return is_array($data) ? $data : [];
}

// ---- Public pages ------------------------------------------------------------------------------

function staff_page_health(): void
{
    $checks = staff_health_checks();
    $ok = staff_health_ok($checks);
    if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'text/html')) {
        staff_view('health', ['checks' => $checks, 'ok' => $ok], $ok ? 200 : 503);
    } else {
        staff_json(['ok' => $ok, 'checks' => $checks], $ok ? 200 : 503);
    }
}

function staff_page_sign_in(array $vars = [], int $status = 200): void
{
    if (staff_current_session()) {
        staff_redirect(staff_safe_return($_GET['next'] ?? '/'));
        return;
    }
    staff_view('sign-in', $vars + ['next' => staff_safe_return($_GET['next'] ?? $_POST['next'] ?? '/'), 'login' => ''], $status);
}

function staff_post_sign_in(): void
{
    $login = trim((string) ($_POST['login'] ?? ''));
    $result = staff_sign_in_with_password($login, (string) ($_POST['password'] ?? ''));
    $next = staff_safe_return($_POST['next'] ?? '/');
    if (isset($result['error'])) {
        staff_page_sign_in(['error' => $result['error'], 'login' => $login, 'next' => $next], 422);
        return;
    }
    staff_redirect($result['ok'] === 'needs_code' ? '/sign-in/code?next=' . rawurlencode($next) : $next);
}

function staff_page_sign_in_code(array $vars = [], int $status = 200): void
{
    if (!staff_flow_get('two_factor')) {
        staff_redirect('/sign-in');
        return;
    }
    staff_view('sign-in-code', $vars + ['next' => staff_safe_return($_GET['next'] ?? $_POST['next'] ?? '/')], $status);
}

function staff_post_sign_in_code(): void
{
    $result = staff_sign_in_with_code((string) ($_POST['code'] ?? ''));
    $next = staff_safe_return($_POST['next'] ?? '/');
    if (isset($result['error'])) {
        if (!empty($result['restart'])) {
            staff_page_sign_in(['error' => $result['error'], 'next' => $next], 422);
            return;
        }
        staff_page_sign_in_code(['error' => $result['error'], 'next' => $next], 422);
        return;
    }
    staff_redirect($next);
}

function staff_page_handoff(): void
{
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
    $to = staff_handoff_redeem((string) ($_GET['pass'] ?? ''));
    if ($to === null) {
        // Expired or used: they just sign in with their unchanged details.
        staff_redirect('/sign-in');
        return;
    }
    staff_redirect($to);
}

/** Server to server, from the old address only (shared secret). */
function staff_api_handoff_issue(): void
{
    $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $given = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : null;
    if (!staff_handoff_secret_ok($given)) {
        staff_json(['error' => 'not allowed'], 403);
        return;
    }
    if (!staff_rate_limit('handoff-issue', 600, 60)) {
        staff_json(['error' => 'busy'], 429);
        return;
    }
    $body = staff_json_body();
    $url = staff_handoff_issue((string) ($body['token'] ?? ''), (string) ($body['return_to'] ?? '/'));
    staff_json($url ? ['url' => $url] : ['url' => null]);
}

// ---- Signed in ---------------------------------------------------------------------------------

function staff_post_sign_out(array $session): void
{
    staff_sign_out();
    staff_redirect('/sign-in');
}

function staff_page_home(array $session): void
{
    staff_app_view($session, 'home', ['title' => 'Home']);
}

function staff_page_password(array $session, array $vars = [], int $status = 200): void
{
    staff_app_view($session, 'password', $vars + ['title' => 'Change password'], $status);
}

function staff_post_password(array $session): void
{
    $current = (string) ($_POST['current'] ?? '');
    $new = (string) ($_POST['new'] ?? '');
    if (!staff_rate_limit('password-change|' . $session['user_id'], 5, 900)) {
        staff_page_password($session, ['error' => 'Too many attempts. Wait 15 minutes and try again.'], 429);
        return;
    }
    if (!staff_check_password($session['user'], $current)) {
        staff_page_password($session, ['error' => 'Your current password isn’t right.'], 422);
        return;
    }
    if ($new !== (string) ($_POST['confirm'] ?? '')) {
        staff_page_password($session, ['error' => 'The two new passwords don’t match.'], 422);
        return;
    }
    if (hash_equals($current, $new)) {
        staff_page_password($session, ['error' => 'Choose a password different from your current one.'], 422);
        return;
    }
    $problem = staff_password_problem($new, $session['user']);
    if ($problem) {
        staff_page_password($session, ['error' => $problem], 422);
        return;
    }
    staff_set_password($session['user_id'], $new);
    staff_end_all_sessions($session['user_id'], $session['id']);
    staff_audit('auth.password_changed', $session['user_id'], 'user', $session['user_id']);
    staff_redirect('/account/security?changed=1');
}

function staff_page_security(array $session, array $vars = [], int $status = 200): void
{
    $setupSecret = null;
    if (!(int) $session['user']['two_factor_enabled']) {
        $flow = staff_flow_get('two_factor_setup');
        $setupSecret = $flow ? staff_decrypt($flow['challenge']) : null;
        if ($setupSecret === null) {
            $setupSecret = totp_new_secret();
            staff_flow_start('two_factor_setup', $session['user_id'], staff_encrypt($setupSecret));
        }
    }
    staff_app_view($session, 'security', $vars + [
        'title' => 'Security',
        'setupSecret' => $setupSecret,
        'required' => staff_pending_requirement($session) === 'two_factor',
    ], $status);
}

function staff_post_two_factor(array $session): void
{
    if ((int) $session['user']['two_factor_enabled']) {
        staff_redirect('/account/security');
        return;
    }
    $flow = staff_flow_get('two_factor_setup');
    $secret = $flow && $flow['user_id'] === $session['user_id'] ? staff_decrypt($flow['challenge']) : null;
    if ($secret === null) {
        staff_redirect('/account/security');
        return;
    }
    if (!staff_rate_limit('two-factor-setup|' . $session['user_id'], 10, 900)) {
        staff_page_security($session, ['error' => 'Too many attempts. Wait 15 minutes and try again.'], 429);
        return;
    }
    $codes = staff_enable_two_factor($session['user_id'], $secret, (string) ($_POST['code'] ?? ''));
    if ($codes === null) {
        staff_page_security($session, ['error' => 'That code didn’t match. Check the time on your phone is automatic, and try the newest code.'], 422);
        return;
    }
    staff_flow_end($flow);
    $session = staff_current_session(true);
    staff_page_security($session, ['backupCodes' => $codes]);
}
