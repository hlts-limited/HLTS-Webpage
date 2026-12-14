<?php
/**
 * Spreadsheets without extra libraries: write .xlsx and .csv for the accountant, and read the
 * first sheet of a bank statement (.xlsx or .csv). Works with or without PHP's zip add-on.
 */
declare(strict_types=1);

// ---- Writing ---------------------------------------------------------------------------------------

/** A CSV with a byte-order mark so Excel reads ₦ and accents correctly. Cells that look like formulas are made safe. */
function staff_csv(array $rows): string
{
    $h = fopen('php://temp', 'w+');
    fwrite($h, "\xEF\xBB\xBF");
    foreach ($rows as $row) {
        fputcsv($h, array_map('staff_sheet_safe', $row), ',', '"', '');
    }
    rewind($h);
    return (string) stream_get_contents($h);
}

/** Stop text such as "=HYPERLINK(...)" running as a formula when opened in Excel. */
function staff_sheet_safe($v)
{
    if (is_string($v) && $v !== '' && strpbrk($v[0], '=+-@') !== false && !is_numeric($v)) {
        return "'" . $v;
    }
    return $v;
}

/** A one-sheet .xlsx. Numbers stay numbers (with two decimals); everything else is text. */
function staff_xlsx(array $rows, string $sheetName = 'Sheet1'): string
{
    $x = fn ($s) => htmlspecialchars((string) $s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><cols><col min="1" max="1" width="14" customWidth="1"/><col min="2" max="2" width="44" customWidth="1"/><col min="3" max="12" width="16" customWidth="1"/></cols><sheetData>';
    foreach (array_values($rows) as $r => $row) {
        $sheet .= '<row r="' . ($r + 1) . '">';
        foreach (array_values($row) as $c => $v) {
            if ($v === '' || $v === null) {
                continue;
            }
            $ref = staff_sheet_col($c) . ($r + 1);
            if (is_int($v) || is_float($v)) {
                $sheet .= '<c r="' . $ref . '" s="1"><v>' . $v . '</v></c>';
            } else {
                $bold = $r === 0 ? ' s="2"' : '';
                $sheet .= '<c r="' . $ref . '" t="inlineStr"' . $bold . '><is><t xml:space="preserve">' . $x(staff_sheet_safe((string) $v)) . '</t></is></c>';
            }
        }
        $sheet .= '</row>';
    }
    $sheet .= '</sheetData></worksheet>';
    $files = [
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' . $x(mb_substr(preg_replace('~[\[\]:*?/\\\\]~', ' ', $sheetName), 0, 31)) . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
        'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs></styleSheet>',
        'xl/worksheets/sheet1.xml' => $sheet,
    ];
    return staff_zip($files);
}

function staff_sheet_col(int $i): string
{
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
        $s = chr(65 + ($i - 1) % 26) . $s;
    }
    return $s;
}

/** A zip file from [name => bytes], compressed when zlib is there. */
function staff_zip(array $files): string
{
    $out = '';
    $central = '';
    [$time, $date] = [0, (2027 - 1980) << 9 | 1 << 5 | 1];
    foreach ($files as $name => $data) {
        $crc = crc32($data);
        $packed = function_exists('gzdeflate') ? gzdeflate($data, 6) : $data;
        $method = function_exists('gzdeflate') ? 8 : 0;
        $offset = strlen($out);
        $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, $method, $time, $date, $crc, strlen($packed), strlen($data), strlen($name), 0) . $name . $packed;
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, $method, $time, $date, $crc, strlen($packed), strlen($data), strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
    }
    return $out . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, count($files), count($files), strlen($central), strlen($out), 0);
}

/** Send rows as a download: $format 'xlsx' or 'csv'. */
function staff_send_sheet(array $rows, string $baseName, string $format): void
{
    $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $baseName);
    if ($format === 'xlsx') {
        $body = staff_xlsx($rows, $baseName);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $name . '.xlsx"');
    } else {
        $body = staff_csv($rows);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '.csv"');
    }
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('Content-Length: ' . strlen($body));
    echo $body;
}

// ---- Reading ---------------------------------------------------------------------------------------

/** The files inside a zip: [name => bytes]. Returns null if it isn't a zip we can read. */
function staff_unzip(string $bytes, int $maxTotal = 20000000): ?array
{
    $eocd = strrpos($bytes, "PK\x05\x06");
    if ($eocd === false || strlen($bytes) < $eocd + 22) {
        return null;
    }
    $e = unpack('vdisk/vcdisk/vcount/vtotal/Vsize/Voffset', substr($bytes, $eocd + 4, 16));
    $pos = $e['offset'];
    $files = [];
    $total = 0;
    for ($i = 0; $i < $e['total'] && $i < 500; $i++) {
        if (substr($bytes, $pos, 4) !== "PK\x01\x02") {
            return null;
        }
        $c = unpack('vmade/vneed/vflag/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/velen/vclen/vdisk/viattr/Veattr/Voffset', substr($bytes, $pos + 4, 42));
        $name = substr($bytes, $pos + 46, $c['nlen']);
        $pos += 46 + $c['nlen'] + $c['elen'] + $c['clen'];
        $local = unpack('vnlen/velen', substr($bytes, $c['offset'] + 26, 4));
        $data = substr($bytes, $c['offset'] + 30 + $local['nlen'] + $local['elen'], $c['csize']);
        $total += $c['size'];
        if ($total > $maxTotal) {
            return null; // refuse zip bombs
        }
        if ($c['method'] === 8) {
            $data = function_exists('gzinflate') ? @gzinflate($data, $c['size'] + 1) : false;
        } elseif ($c['method'] !== 0) {
            $data = false;
        }
        if ($data !== false) {
            $files[$name] = $data;
        }
    }
    return $files;
}

/** Rows of the first sheet of an .xlsx (cells as strings; dates as Excel serial numbers). */
function staff_read_xlsx(string $bytes): ?array
{
    $files = staff_unzip($bytes);
    if (!$files) {
        return null;
    }
    $sheetPath = 'xl/worksheets/sheet1.xml';
    if (isset($files['xl/workbook.xml'], $files['xl/_rels/workbook.xml.rels'])) {
        $wb = staff_xml($files['xl/workbook.xml']);
        $rels = staff_xml($files['xl/_rels/workbook.xml.rels']);
        $first = $wb?->sheets?->sheet[0] ?? null;
        if ($first && $rels) {
            $rid = (string) $first->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            foreach ($rels->Relationship as $rel) {
                if ((string) $rel['Id'] === $rid) {
                    $target = ltrim((string) $rel['Target'], '/');
                    $sheetPath = str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
                }
            }
        }
    }
    if (!isset($files[$sheetPath])) {
        return null;
    }
    $shared = [];
    if (isset($files['xl/sharedStrings.xml']) && ($ss = staff_xml($files['xl/sharedStrings.xml']))) {
        foreach ($ss->si as $si) {
            $shared[] = staff_xml_text($si);
        }
    }
    $sheet = staff_xml($files[$sheetPath]);
    if (!$sheet) {
        return null;
    }
    $rows = [];
    foreach ($sheet->sheetData->row as $row) {
        $cells = [];
        foreach ($row->c as $c) {
            $col = preg_replace('/\d+/', '', (string) $c['r']);
            $index = 0;
            foreach (str_split($col) as $ch) {
                $index = $index * 26 + (ord($ch) - 64);
            }
            $type = (string) $c['t'];
            $value = $type === 's' ? ($shared[(int) $c->v] ?? '') : ($type === 'inlineStr' ? staff_xml_text($c->is) : (string) $c->v);
            $cells[max(0, $index - 1)] = trim($value);
        }
        $at = (int) $row['r'] > 0 ? (int) $row['r'] - 1 : count($rows);
        while (count($rows) < $at && count($rows) < 100000) {
            $rows[] = []; // keep blank rows so row numbers match the sheet
        }
        $rows[] = $cells ? array_map(fn ($i) => $cells[$i] ?? '', range(0, max(array_keys($cells)))) : [];
    }
    return $rows;
}

function staff_xml(string $text): ?SimpleXMLElement
{
    if (stripos($text, '<!DOCTYPE') !== false) {
        return null; // no external entities
    }
    $x = @simplexml_load_string($text, 'SimpleXMLElement', LIBXML_NONET);
    return $x === false ? null : $x;
}

function staff_xml_text(SimpleXMLElement $node): string
{
    if (isset($node->t)) {
        return (string) $node->t;
    }
    $s = '';
    foreach ($node->r as $r) {
        $s .= (string) $r->t;
    }
    return $s;
}

/** Rows of a CSV (comma, semicolon or tab; Windows-1252 is converted to UTF-8). */
function staff_read_csv(string $bytes): ?array
{
    if (str_contains($bytes, "\0")) {
        return null;
    }
    $bytes = preg_replace('/^\xEF\xBB\xBF/', '', $bytes);
    if (!mb_check_encoding($bytes, 'UTF-8')) {
        $bytes = mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
    }
    $firstLine = strtok($bytes, "\n") ?: '';
    $sep = ',';
    foreach ([';', "\t"] as $s) {
        if (substr_count($firstLine, $s) > substr_count($firstLine, $sep)) {
            $sep = $s;
        }
    }
    $h = fopen('php://temp', 'w+');
    fwrite($h, $bytes);
    rewind($h);
    $rows = [];
    while (($row = fgetcsv($h, 0, $sep, '"', '')) !== false) {
        if ($row !== [null]) {
            $rows[] = array_map(fn ($v) => trim((string) $v), $row);
        }
        if (count($rows) > 20000) {
            break;
        }
    }
    return $rows;
}
