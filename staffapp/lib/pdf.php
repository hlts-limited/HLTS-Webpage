<?php
/**
 * A very small PDF writer (A4, the built-in Helvetica fonts, text, lines and filled boxes).
 * The server has no PDF library, and payslips need nothing more. Positions are in points from
 * the top-left corner. Text is kept to plain Latin characters (₦ is written as NGN).
 */

declare(strict_types=1);

final class StaffPdf
{
    private const W = 595.28;
    private const H = 841.89;
    private const REGULAR = [32 => 278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556,
        278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944,
        667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556,
        500, 722, 500, 500, 500, 334, 260, 334, 584];
    private const BOLD = [32 => 278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556,
        333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944,
        667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611,
        556, 778, 556, 556, 500, 389, 280, 389, 584];

    private array $pages = [];
    private string $ops = '';

    public function __construct(private string $title)
    {
    }

    public function addPage(): void
    {
        if ($this->ops !== '') {
            $this->pages[] = $this->ops;
        }
        $this->ops = '';
    }

    /** Plain printable ASCII only. */
    public static function clean(string $s): string
    {
        $s = strtr($s, ['₦' => 'NGN ', '–' => '-', '—' => '-', '‘' => "'", '’' => "'", '“' => '"', '”' => '"', '…' => '...', '›' => '>', '•' => '-', "\u{a0}" => ' ']);
        if (function_exists('iconv')) {
            $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if ($t !== false) {
                $s = $t;
            }
        }
        return preg_replace('/[^\x20-\x7e]/', '?', $s) ?? '';
    }

    public static function width(string $text, float $size, bool $bold = false): float
    {
        $table = $bold ? self::BOLD : self::REGULAR;
        $w = 0;
        foreach (str_split(self::clean($text)) as $ch) {
            $w += $table[ord($ch)] ?? 556;
        }
        return $w * $size / 1000;
    }

    /** Cut text with "..." so it fits the width. */
    public static function fit(string $text, float $size, float $max, bool $bold = false): string
    {
        $t = self::clean($text);
        if (self::width($t, $size, $bold) <= $max) {
            return $t;
        }
        while (strlen($t) > 1 && self::width($t . '...', $size, $bold) > $max) {
            $t = substr($t, 0, -1);
        }
        return rtrim($t) . '...';
    }

    private static function rgb(array $c): string
    {
        return sprintf('%.3F %.3F %.3F', $c[0] / 255, $c[1] / 255, $c[2] / 255);
    }

    /** Text with its baseline at y. align: L, R (x is the right edge) or C (x is the centre). */
    public function text(float $x, float $y, string $text, float $size = 10, bool $bold = false, array $color = [35, 31, 32], string $align = 'L'): void
    {
        $t = self::clean($text);
        if ($align !== 'L') {
            $w = self::width($t, $size, $bold);
            $x -= $align === 'R' ? $w : $w / 2;
        }
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $t);
        $this->ops .= sprintf("BT %s rg /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n", self::rgb($color), $bold ? 'F2' : 'F1', $size, $x, self::H - $y, $escaped);
    }

    public function rect(float $x, float $y, float $w, float $h, array $fill): void
    {
        $this->ops .= sprintf("%s rg %.2F %.2F %.2F %.2F re f\n", self::rgb($fill), $x, self::H - $y - $h, $w, $h);
    }

    public function line(float $x1, float $y1, float $x2, float $y2, float $width = 0.6, array $color = [210, 210, 210]): void
    {
        $this->ops .= sprintf("%s RG %.2F w %.2F %.2F m %.2F %.2F l S\n", self::rgb($color), $width, $x1, self::H - $y1, $x2, self::H - $y2);
    }

    public function output(): string
    {
        $pages = $this->pages;
        if ($this->ops !== '' || !$pages) {
            $pages[] = $this->ops;
        }
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        $n = 5;
        foreach ($pages as $p) {
            $kids[] = $n . ' 0 R';
            $n += 2;
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($pages) . ' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $n = 5;
        foreach ($pages as $p) {
            $objects[$n] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', self::W, self::H, $n + 1);
            $objects[$n + 1] = '<< /Length ' . strlen($p) . " >>\nstream\n" . $p . "endstream";
            $n += 2;
        }
        $info = $n;
        $objects[$info] = '<< /Title (' . str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], self::clean($this->title)) . ') /Producer (HLTS staff app) >>';
        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($out);
            $out .= $num . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($out);
        $out .= 'xref' . "\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $out .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $out .= 'trailer << /Size ' . (count($objects) + 1) . ' /Root 1 0 R /Info ' . $info . " 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
        return $out;
    }
}

/** NGN 1,234.56 */
function staff_pdf_money(int $kobo): string
{
    return ($kobo < 0 ? '- ' : '') . 'NGN ' . number_format(abs($kobo) / 100, 2);
}

/** The payslip PDF for one payroll item (from staff_payroll_payslip). */
function staff_payslip_pdf(array $it): string
{
    $label = staff_payroll_label($it['period']);
    $pdf = new StaffPdf('Payslip ' . $label . ' - ' . $it['full_name']);
    $pdf->addPage();
    $ink = [35, 31, 32];
    $muted = [105, 105, 112];
    $blue = [29, 78, 216];
    $tint = [238, 242, 252];
    $L = 48.0;
    $R = 547.0;

    $pdf->rect(0, 0, 595.28, 10, $blue);
    $pdf->text($L, 58, (string) config('site_name', 'HLTS Limited'), 15, true);
    $pdf->text($L, 74, 'hltsltd.com', 9, false, $muted);
    $pdf->text($R, 58, 'PAYSLIP', 17, true, $blue, 'R');
    $pdf->text($R, 74, $label, 11, true, $ink, 'R');
    $pdf->line($L, 88, $R, 88, 1, $blue);

    $bank = $it['bank_last4'] ? trim(($it['bank_name'] ?? '') . ' ****' . $it['bank_last4']) : '-';
    $fields = [['Name', $it['full_name']], ['Staff code', $it['employee_code']], ['Position', $it['position'] ?: '-'], ['Bank', $bank],
        ['TIN', $it['tin'] ?: '-'], ['RSA PIN', ($it['rsa_pin'] ?: '-') . ($it['pfa'] ? ' (' . $it['pfa'] . ')' : '')]];
    $y = 110.0;
    foreach ($fields as $i => [$k, $v]) {
        $x = $i % 2 === 0 ? $L : 305;
        if ($i % 2 === 0 && $i) {
            $y += 17;
        }
        $pdf->text($x, $y, $k, 8.5, false, $muted);
        $pdf->text($x + 62, $y, StaffPdf::fit((string) $v, 10, 175, true), 10, true);
    }
    $y += 30;

    $section = function (string $title) use ($pdf, &$y, $L, $R, $tint, $blue) {
        $pdf->rect($L, $y - 13, $R - $L, 19, $tint);
        $pdf->text($L + 8, $y, strtoupper($title), 8.5, true, $blue);
        $y += 21;
    };
    $row = function (string $k, int $v, bool $bold = false, bool $minus = false, ?string $note = null) use ($pdf, &$y, $L, $R, $muted) {
        $pdf->text($L + 8, $y, StaffPdf::fit($k, 10, 220, $bold), 10, $bold);
        $below = false;
        if ($note) {
            if (StaffPdf::width($note, 8.5) <= 170) {
                $pdf->text($L + 235, $y, $note, 8.5, false, $muted);
            } else {
                $pdf->text($L + 20, $y + 12, StaffPdf::fit($note, 8.5, $R - $L - 40), 8.5, false, $muted);
                $below = true;
            }
        }
        $pdf->text($R - 8, $y, ($minus && $v ? '- ' : '') . staff_pdf_money($v), 10, $bold, [35, 31, 32], 'R');
        $y += $below ? 28 : 16;
    };
    $d = $it['detail'];
    $section('Earnings');
    foreach ($d['statutory']['breakdown'] ?? [] as $b) {
        $pdf->text($L + 20, $y, $b['name'], 9.5, false, $muted);
        $pdf->text($R - 8, $y, staff_pdf_money((int) $b['monthly']), 9.5, false, $muted, 'R');
        $y += 14;
    }
    $row('Monthly gross salary', (int) $it['gross_kobo'], true);
    $y += 6;
    $off = $d['statutory']['off'] ?? [];
    $section('Stage 1: statutory deductions');
    $row('Pension (your share)', (int) $it['pension_kobo'], false, true, isset($off['pension']) ? 'switched off: ' . $off['pension'] : null);
    $row('National Housing Fund (NHF)', (int) $it['nhf_kobo'], false, true, isset($off['nhf']) ? 'switched off: ' . $off['nhf'] : null);
    if ((int) $it['nhis_kobo'] || isset($off['nhis'])) {
        $row('Health insurance (NHIS)', (int) $it['nhis_kobo'], false, true, isset($off['nhis']) ? 'switched off: ' . $off['nhis'] : null);
    }
    $y += 6;
    $section('Stage 2: income tax (PAYE)');
    $t = $d['tax'] ?? [];
    $row('Income tax this month', (int) $it['tax_kobo'], false, true, 'on ' . staff_pdf_money((int) ($t['taxable'] ?? 0)) . ' taxable a year'
        . (!empty($t['rent_relief']) ? ', after ' . staff_pdf_money((int) $t['rent_relief']) . ' rent relief' : ''));
    $y += 6;
    $section('Stage 3: penalties and repayments');
    $df = $d['defaults'] ?? null;
    if ($df) {
        $days = fn (int $n) => $n . ' day' . ($n === 1 ? '' : 's');
        if ($df['late']) {
            $row('Lateness (' . $days((int) $df['days']['late']) . ')', (int) $df['late'], false, true);
        }
        if ($df['absence']) {
            $row('Absence without permission (' . $days((int) $df['days']['absent']) . ')', (int) $df['absence'], false, true);
        }
        // Payslips from before Tasks was taken out (Dec 2026) may still carry a missed-task fine.
        if (!empty($df['tasks'])) {
            $n = (int) $df['task_count'];
            $row('Missed tasks (' . $n . ')', (int) $df['tasks'], false, true, implode(', ', (array) $df['task_titles']) . ($n > count((array) $df['task_titles']) ? ' …' : ''));
        }
        if (!empty($df['kpi'])) {
            $row('KPI below the line (' . staff_kpi_period_label((string) $df['kpi_period']) . ': ' . rtrim(rtrim(number_format((float) $df['kpi_score'], 1), '0'), '.') . '%)', (int) $df['kpi'], false, true);
        }
        foreach ($df['by_category'] as $c) {
            $row($c['name'], (int) $c['amount'], false, true);
        }
        if ($df['carried']) {
            $row('Carried from last month', (int) $df['carried'], false, true);
        }
        if ($df['waived']) {
            $row('Waived', (int) $df['waived']);
        }
        if ($df['carry_forward']) {
            $row('Carried to next month', (int) $df['carry_forward'], false, false, 'over the monthly limit, not taken now');
        }
    }
    $row('Penalties taken', (int) $it['penalties_kobo'], true, true);
    foreach ($df['loans'] ?? [] as $l) {
        $row(($l['kind'] === 'advance' ? 'Salary advance' : 'Loan') . ' repayment', (int) $l['amount'], false, true, staff_pdf_money((int) $l['balance_after']) . ' left to repay');
    }
    if ((int) $it['bonus_kobo']) {
        $y += 6;
        $section('Bonuses (paid after tax, not taxed)');
        foreach ($df['bonuses'] ?? [] as $b) {
            $row($b['type'], (int) $b['amount'], false, false, $b['reason']);
        }
        $row('Bonuses', (int) $it['bonus_kobo'], true);
    }
    $y += 10;
    $pdf->rect($L, $y - 18, $R - $L, 28, $blue);
    $pdf->text($L + 10, $y, 'NET PAY', 12, true, [255, 255, 255]);
    $pdf->text($R - 10, $y, staff_pdf_money((int) $it['net_kobo']), 13, true, [255, 255, 255], 'R');
    $y += 40;

    $year = substr($it['period'], 0, 4);
    $pdf->text($L, $y, 'Year to date (' . $year . ')', 11, true);
    $y += 18;
    foreach ([['Gross', $it['ytd']['gross']], ['Pension', $it['ytd']['pension']], ['Tax (PAYE)', $it['ytd']['tax']], ['Net pay', $it['ytd']['net']]] as $i => [$k, $v]) {
        $x = $L + $i * (($R - $L) / 4);
        $pdf->text($x, $y, $k, 8.5, false, $muted);
        $pdf->text($x, $y + 14, staff_pdf_money((int) $v), 10, true);
    }

    $p = $it['payment'];
    $foot = $p ? 'Paid on ' . date('j F Y', strtotime($p['updated_at'] . ' UTC')) . '. Reference ' . ($p['bank_reference'] ?: $p['reference']) . '.'
        : ((int) $it['held'] ? 'Held: ' . $it['held_reason'] . '.' : 'Approved for payment.');
    $pdf->line($L, 790, $R, 790, 0.4);
    $pdf->text($L, 804, $foot, 8.5, false, $muted);
    $pdf->text($L, 816, 'HLTS | ' . $it['employee_code'] . ' | ' . $label . ' | Employer pension, NSITF and ITF are paid by HLTS on top of your salary.', 7.5, false, $muted);
    return $pdf->output();
}

/** Split text into lines that fit a width (words longer than the width are cut). */
function staff_pdf_wrap(string $text, float $size, float $max, bool $bold = false): array
{
    $lines = [];
    foreach (preg_split('/\R/', StaffPdf::clean($text)) ?: [] as $para) {
        $line = '';
        foreach (preg_split('/\s+/', trim($para)) ?: [] as $word) {
            $try = $line === '' ? $word : $line . ' ' . $word;
            if (StaffPdf::width($try, $size, $bold) <= $max) {
                $line = $try;
                continue;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
            $line = StaffPdf::fit($word, $size, $max, $bold);
        }
        $lines[] = $line;
    }
    return $lines;
}

/** The letterhead shared by invoices and receipts. Returns the y below it. */
function staff_pdf_head(StaffPdf $pdf, string $kind, string $number, array $facts): float
{
    $L = 48.0;
    $R = 547.0;
    $blue = [29, 78, 216];
    $muted = [105, 105, 112];
    $pdf->rect(0, 0, 595.28, 10, $blue);
    $pdf->text($L, 58, (string) config('site_name', 'HLTS Limited'), 15, true);
    $pdf->text($L, 74, 'hltsltd.com', 9, false, $muted);
    $pdf->text($R, 58, $kind, 17, true, $blue, 'R');
    $pdf->text($R, 74, $number, 11, true, [35, 31, 32], 'R');
    $y = 92.0;
    foreach ($facts as [$k, $v]) {
        $pdf->text($R - 110, $y, $k, 8.5, false, $muted, 'R');
        $pdf->text($R, $y, $v, 9.5, true, [35, 31, 32], 'R');
        $y += 14;
    }
    return max($y, 120.0);
}

/** An invoice (from staff_fin_invoice). */
function staff_invoice_pdf(array $inv, array $settings, ?string $payUrl): string
{
    $number = $inv['number'] ?: 'DRAFT';
    $pdf = new StaffPdf('Invoice ' . $number . ' - ' . $inv['client_name']);
    $pdf->addPage();
    $ink = [35, 31, 32];
    $muted = [105, 105, 112];
    $blue = [29, 78, 216];
    $tint = [238, 242, 252];
    $L = 48.0;
    $R = 547.0;
    $facts = [['Invoice date', date('j M Y', strtotime($inv['issue_date']))], ['Due date', date('j M Y', strtotime($inv['due_date']))]];
    if ($inv['status'] === 'void') {
        $facts[] = ['Status', 'VOID'];
    } elseif ($inv['state'] === 'paid') {
        $facts[] = ['Status', 'PAID'];
    }
    $top = staff_pdf_head($pdf, 'INVOICE', $number, $facts);

    // Bill to, on the left of the facts.
    $y = 104.0;
    $pdf->text($L, $y, 'BILL TO', 8.5, true, $blue);
    $y += 15;
    $pdf->text($L, $y, StaffPdf::fit($inv['client_name'], 11, 260, true), 11, true);
    foreach ([$inv['contact_person'] ? 'Attn: ' . $inv['contact_person'] : null, $inv['client_address'], $inv['client_email'], $inv['client_phone']] as $v) {
        if ($v) {
            foreach (array_slice(staff_pdf_wrap($v, 9, 260), 0, 2) as $line) {
                $y += 13;
                $pdf->text($L, $y, $line, 9, false, $muted);
            }
        }
    }
    $y = max($y, $top) + 26;

    // Lines.
    $cols = ['desc' => $L + 8, 'qty' => 365.0, 'unit' => 450.0, 'amt' => $R - 8];
    $header = function () use ($pdf, &$y, $L, $R, $tint, $blue, $cols) {
        $pdf->rect($L, $y - 13, $R - $L, 19, $tint);
        $pdf->text($cols['desc'], $y, 'DESCRIPTION', 8.5, true, $blue);
        $pdf->text($cols['qty'], $y, 'QTY', 8.5, true, $blue, 'R');
        $pdf->text($cols['unit'], $y, 'UNIT PRICE', 8.5, true, $blue, 'R');
        $pdf->text($cols['amt'], $y, 'AMOUNT', 8.5, true, $blue, 'R');
        $y += 22;
    };
    $header();
    foreach ($inv['lines'] as $l) {
        $wrapped = staff_pdf_wrap($l['description'], 9.5, 290);
        if ($y + 14 * count($wrapped) > 700) {
            $pdf->addPage();
            $y = 60;
            $header();
        }
        foreach ($wrapped as $i => $line) {
            $pdf->text($cols['desc'], $y + $i * 13, $line, 9.5);
        }
        $pdf->text($cols['qty'], $y, (string) $l['quantity'], 9.5, false, $ink, 'R');
        $pdf->text($cols['unit'], $y, number_format($l['unit_kobo'] / 100, 2), 9.5, false, $ink, 'R');
        $pdf->text($cols['amt'], $y, number_format($l['amount_kobo'] / 100, 2), 9.5, false, $ink, 'R');
        $y += 13 * count($wrapped) + 6;
        $pdf->line($L, $y - 9, $R, $y - 9, 0.4);
    }
    if ($y > 640) {
        $pdf->addPage();
        $y = 60;
    }

    // Totals.
    $y += 6;
    $total = function (string $k, int $v, bool $bold = false) use ($pdf, &$y, $R) {
        $pdf->text($R - 150, $y, $k, 9.5, $bold, $bold ? [35, 31, 32] : [105, 105, 112], 'R');
        $pdf->text($R - 8, $y, staff_pdf_money($v), 10, $bold, [35, 31, 32], 'R');
        $y += 16;
    };
    $total('Subtotal', (int) $inv['subtotal_kobo']);
    if ((int) $inv['vat_kobo']) {
        $total('VAT ' . rtrim(rtrim(number_format($inv['vat_bp'] / 100, 2), '0'), '.') . '%', (int) $inv['vat_kobo']);
    }
    $total('Total', (int) $inv['total_kobo'], true);
    if ((int) $inv['paid_kobo']) {
        $total('Paid', (int) $inv['paid_kobo']);
    }
    $y += 6;
    $pdf->rect($R - 260, $y - 17, 260, 26, $blue);
    $pdf->text($R - 250, $y, $inv['status'] === 'void' ? 'VOID - NOTHING TO PAY' : 'BALANCE DUE', 11, true, [255, 255, 255]);
    $pdf->text($R - 10, $y, staff_pdf_money($inv['status'] === 'void' ? 0 : (int) $inv['balance_kobo']), 12, true, [255, 255, 255], 'R');
    $y += 36;

    // How to pay.
    if ($inv['status'] === 'issued' && (int) $inv['balance_kobo'] > 0) {
        $pdf->text($L, $y, 'HOW TO PAY', 8.5, true, $blue);
        $y += 15;
        if ($settings['account_number']) {
            $pdf->text($L, $y, 'Bank transfer: ' . $settings['bank_name'] . ', ' . $settings['account_name'] . ', account ' . $settings['account_number'], 9.5, true);
            $y += 13;
            $pdf->text($L, $y, 'Please use ' . $number . ' as the payment reference.', 9, false, $muted);
            $y += 15;
        }
        if ($payUrl) {
            $pdf->text($L, $y, 'Pay online by card, transfer or USSD:', 9, false, $muted);
            $y += 13;
            $pdf->text($L, $y, $payUrl, 9, true, $blue);
            $y += 15;
        }
    }
    if ($inv['notes']) {
        $y += 6;
        foreach (array_slice(staff_pdf_wrap($inv['notes'], 9, $R - $L), 0, 5) as $line) {
            $pdf->text($L, $y, $line, 9, false, $muted);
            $y += 12;
        }
    }
    $pdf->line($L, 790, $R, 790, 0.4);
    $foot = $settings['invoice_note'] ?: 'Thank you for your business.';
    foreach (array_slice(staff_pdf_wrap($foot, 8, $R - $L), 0, 2) as $i => $line) {
        $pdf->text($L, 804 + $i * 11, $line, 8, false, $muted);
    }
    return $pdf->output();
}

/** A receipt for one payment (from staff_fin_payment). */
function staff_receipt_pdf(array $p): string
{
    $inv = $p['invoice'];
    $pdf = new StaffPdf('Receipt ' . $p['number'] . ' - ' . $inv['client_name']);
    $pdf->addPage();
    $muted = [105, 105, 112];
    $blue = [29, 78, 216];
    $L = 48.0;
    $R = 547.0;
    $y = staff_pdf_head($pdf, $p['status'] === 'void' ? 'RECEIPT (VOID)' : 'RECEIPT', $p['number'], [['Date', date('j M Y', strtotime($p['paid_on']))]]) + 20;
    $pdf->text($L, 104, 'RECEIVED FROM', 8.5, true, $blue);
    $pdf->text($L, 119, StaffPdf::fit($inv['client_name'], 11, 260, true), 11, true);
    $rows = [['For invoice', $inv['number'] ?: '-'], ['Paid by', STAFF_FIN_METHODS[$p['method']] ?? $p['method']]];
    if ($p['reference']) {
        $rows[] = ['Reference', $p['reference']];
    }
    $rows[] = ['Amount received', staff_pdf_money((int) $p['amount_kobo'])];
    if ((int) $p['wht_kobo']) {
        $rows[] = ['Withholding tax deducted', staff_pdf_money((int) $p['wht_kobo'])];
        $rows[] = ['Settled in total', staff_pdf_money((int) $p['amount_kobo'] + (int) $p['wht_kobo'])];
    }
    foreach ($rows as [$k, $v]) {
        $pdf->text($L, $y, $k, 9.5, false, $muted);
        $pdf->text($L + 170, $y, StaffPdf::fit((string) $v, 10, 300, true), 10, true);
        $y += 18;
    }
    $y += 10;
    $pdf->rect($L, $y - 17, $R - $L, 26, $blue);
    $pdf->text($L + 10, $y, 'AMOUNT RECEIVED', 11, true, [255, 255, 255]);
    $pdf->text($R - 10, $y, staff_pdf_money((int) $p['amount_kobo']), 12, true, [255, 255, 255], 'R');
    $y += 34;
    if ($inv['status'] === 'issued') {
        $pdf->text($L, $y, 'Invoice balance after payments to date: ' . staff_pdf_money((int) $inv['balance_kobo']), 9.5, false, $muted);
    }
    if ($p['status'] === 'void') {
        $y += 18;
        $pdf->text($L, $y, 'This receipt was voided: ' . ($p['void_reason'] ?? ''), 9.5, true, [185, 28, 28]);
    }
    $pdf->line($L, 790, $R, 790, 0.4);
    $pdf->text($L, 804, 'Thank you. Keep this receipt for your records.', 8, false, $muted);
    return $pdf->output();
}
