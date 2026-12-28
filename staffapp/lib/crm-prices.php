<?php
/**
 * The school price list (per term, in kobo): the sales team's guide and calculator, the value put on
 * a lead, and the list hltsltd.com reads (signed request, /webhooks/website/prices) so prices are
 * changed in ONE place. The CEO edits it; the wording on the website stays in lib/content.php.
 */

declare(strict_types=1);

const STAFF_PRICE_PACKAGES = ['basic' => 'Basic', 'professional' => 'Professional', 'premium' => 'Premium'];
/** Teacher counts with a listed price. Others (4, or 6 and more) are a custom quote. */
const STAFF_PRICE_COUNTS = [1, 2, 3, 5];

const STAFF_PRICE_COMPARISON = [
    ['Technology teacher', '✓', '✓', '✓'],
    ['Curriculum and scheme of work', '✓', '✓', '✓'],
    ['Lesson notes', '✓', '✓', '✓'],
    ['Practical ICT activities', '✓', '✓', '✓'],
    ['Student assessment', '✓', '✓', '✓'],
    ['Teacher supervision', '✓', '✓', '✓'],
    ['Termly academic report', '✓', '✓', '✓'],
    ['CBT', '', '✓', '✓'],
    ['Examination management', '', '✓', '✓'],
    ['Result processing', '', '✓', '✓'],
    ['Academic analytics', '', '✓', '✓'],
    ['Teacher digital training', '', '✓', '✓'],
    ['Technology projects', '', '✓', '✓'],
    ['School website', '', '', '✓'],
    ['Online admission', '', '', '✓'],
    ['Student and parent portal', '', '', '✓'],
    ['Digital school records', '', '', '✓'],
    ['Technical support', 'Basic', 'Standard', 'Priority'],
    ['Technology and AI programmes', '', 'Selected', '✓'],
];

const STAFF_PRICE_ADVICE = [
    'Lead with Professional. Don’t push every school to Premium straight away.',
    'Don’t reduce the price because a school negotiates. Reduce the scope instead: “At ₦750k we can offer Basic, or remove specific Professional services.”',
    'Quote add-ons separately. They are never included automatically.',
    'Prices are per term. The minimum protects us when a school has few pupils.',
];

function staff_price_defaults(): array
{
    $k = fn (int $naira) => $naira * 100;
    return [
        'packages' => [
            'basic' => ['base' => $k(250000), 'per_pupil' => $k(4000), 'minimum' => $k(400000)],
            'professional' => ['base' => $k(350000), 'per_pupil' => $k(6500), 'minimum' => $k(600000)],
            'premium' => ['base' => $k(500000), 'per_pupil' => $k(10000), 'minimum' => $k(1000000)],
        ],
        'full_time' => [
            1 => ['basic' => $k(900000), 'professional' => $k(1200000), 'premium' => $k(1650000)],
            2 => ['basic' => $k(1700000), 'professional' => $k(2250000), 'premium' => $k(3000000)],
            3 => ['basic' => $k(2450000), 'professional' => $k(3200000), 'premium' => $k(4200000)],
            5 => ['basic' => $k(3950000), 'professional' => $k(5200000), 'premium' => $k(6500000)],
        ],
        'part_time' => [1 => $k(400000), 2 => $k(750000), 3 => $k(1050000), 5 => $k(1650000)],
        'add_ons' => [
            ['name' => 'School website development', 'from' => $k(250000), 'to' => $k(500000), 'unit' => 'once'],
            ['name' => 'Website annual maintenance', 'from' => $k(100000), 'to' => $k(200000), 'unit' => 'a year'],
            ['name' => 'Online admission system', 'from' => $k(100000), 'to' => $k(250000), 'unit' => 'once'],
            ['name' => 'CBT setup', 'from' => $k(100000), 'to' => $k(200000), 'unit' => 'per term'],
            ['name' => 'Result management', 'from' => $k(100000), 'to' => $k(200000), 'unit' => 'per term'],
            ['name' => 'Teacher digital training', 'from' => $k(50000), 'to' => $k(150000), 'unit' => 'per session'],
            ['name' => 'Technology club', 'from' => $k(100000), 'to' => $k(250000), 'unit' => 'per month'],
            ['name' => 'AI training for teachers', 'from' => $k(50000), 'to' => $k(150000), 'unit' => 'per session'],
            ['name' => 'Robotics programme', 'from' => null, 'to' => null, 'unit' => 'custom'],
            ['name' => 'Computer lab setup', 'from' => null, 'to' => null, 'unit' => 'custom'],
            ['name' => 'School management software', 'from' => null, 'to' => null, 'unit' => 'subscription'],
        ],
    ];
}

/** The price list in use (saved by the CEO, or the defaults). */
function staff_prices(): array
{
    $saved = json_decode((string) staff_value("SELECT value FROM settings WHERE name = 'prices'"), true);
    $d = staff_price_defaults();
    if (!is_array($saved)) {
        return $d;
    }
    foreach (['packages', 'full_time', 'part_time'] as $part) {
        if (isset($saved[$part]) && is_array($saved[$part])) {
            $d[$part] = array_replace_recursive($d[$part], $saved[$part]);
        }
    }
    if (isset($saved['add_ons']) && is_array($saved['add_ons'])) {
        $d['add_ons'] = $saved['add_ons'];
    }
    return $d;
}

/** CEO only (route). Every amount in naira; add-on "from"/"to" blank = custom quote. Returns null or the problem. */
function staff_save_prices(array $session, array $in): ?string
{
    $money = function ($v, string $what) {
        $k = staff_parse_naira((string) $v);
        if ($k === null || $k <= 0) {
            throw new InvalidArgumentException('Check ' . $what . '.');
        }
        return $k;
    };
    try {
        $out = ['packages' => [], 'full_time' => [], 'part_time' => [], 'add_ons' => []];
        foreach (STAFF_PRICE_PACKAGES as $key => $label) {
            $p = $in['packages'][$key] ?? [];
            $out['packages'][$key] = ['base' => $money($p['base'] ?? '', "$label base fee"), 'per_pupil' => $money($p['per_pupil'] ?? '', "$label per pupil"),
                'minimum' => $money($p['minimum'] ?? '', "$label minimum")];
            foreach (STAFF_PRICE_COUNTS as $n) {
                $out['full_time'][$n][$key] = $money($in['full_time'][$n][$key] ?? '', "$label, $n full-time");
            }
        }
        foreach (STAFF_PRICE_COUNTS as $n) {
            $out['part_time'][$n] = $money($in['part_time'][$n] ?? '', "$n part-time");
        }
        foreach ((array) ($in['add_ons'] ?? []) as $a) {
            $name = trim((string) ($a['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $from = trim((string) ($a['from'] ?? '')) === '' ? null : $money($a['from'], $name . ' (from)');
            $to = trim((string) ($a['to'] ?? '')) === '' ? null : $money($a['to'], $name . ' (to)');
            if (($from === null) !== ($to === null) || ($from !== null && $to < $from)) {
                return 'For ' . $name . ', give both “from” and “to” (to at least from), or leave both blank for a custom quote.';
            }
            $out['add_ons'][] = ['name' => mb_substr($name, 0, 80), 'from' => $from, 'to' => $to, 'unit' => mb_substr(trim((string) ($a['unit'] ?? '')) ?: 'custom', 0, 30)];
        }
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }
    foreach ($out['packages'] as $key => $p) {
        if ($p['minimum'] < $p['base']) {
            return 'The ' . STAFF_PRICE_PACKAGES[$key] . ' minimum can’t be below its base fee.';
        }
    }
    staff_acct_write_setting('prices', $out);
    staff_audit('crm.prices_changed', $session['user_id'], 'settings', 'prices');
    return null;
}

/** Base + pupils × per-pupil fee, never below the package minimum. */
function staff_price_per_pupil(string $pkg, int $pupils, ?array $prices = null): array
{
    $p = ($prices ?? staff_prices())['packages'][$pkg] ?? null;
    if (!$p || $pupils < 1) {
        return ['total' => null, 'lines' => ['Choose a package and the number of pupils.']];
    }
    $raw = $p['base'] + $pupils * $p['per_pupil'];
    $total = max($raw, $p['minimum']);
    $lines = [STAFF_PRICE_PACKAGES[$pkg] . ': ' . staff_naira($p['base']) . ' + ' . $pupils . ' × ' . staff_naira($p['per_pupil']) . ' = ' . staff_naira($raw)];
    if ($raw < $p['minimum']) {
        $lines[] = 'Below the ' . staff_naira($p['minimum']) . ' minimum, so ' . staff_naira($p['minimum']);
    }
    return ['total' => $total, 'lines' => $lines];
}

function staff_price_full_time(string $pkg, int $teachers, ?array $prices = null): array
{
    $label = (STAFF_PRICE_PACKAGES[$pkg] ?? '?') . ', ' . $teachers . ' full-time teacher' . ($teachers === 1 ? '' : 's');
    $total = ($prices ?? staff_prices())['full_time'][$teachers][$pkg] ?? null;
    return $total === null ? ['total' => null, 'lines' => [$teachers < 1 ? 'Choose at least one teacher.' : $label . ': custom quote.']] : ['total' => (int) $total, 'lines' => [$label]];
}

function staff_price_part_time(int $teachers, ?array $prices = null): array
{
    $label = $teachers . ' part-time teacher' . ($teachers === 1 ? '' : 's') . ', 2 days a week';
    $total = ($prices ?? staff_prices())['part_time'][$teachers] ?? null;
    return $total === null ? ['total' => null, 'lines' => [$teachers < 1 ? 'Choose at least one teacher.' : $label . ': custom quote.']] : ['total' => (int) $total, 'lines' => [$label]];
}

/** Work out a quote from a form: basis pupils|fulltime|parttime, package, pupils, teachers, add_ons[] (names). */
function staff_price_quote(array $in, ?array $prices = null): array
{
    $prices = $prices ?? staff_prices();
    $basis = (string) ($in['basis'] ?? 'pupils');
    $pkg = (string) ($in['package'] ?? 'professional');
    $q = match ($basis) {
        'fulltime' => staff_price_full_time($pkg, (int) ($in['teachers'] ?? 0), $prices),
        'parttime' => staff_price_part_time((int) ($in['teachers'] ?? 0), $prices),
        default => staff_price_per_pupil($pkg, (int) preg_replace('/\D/', '', (string) ($in['pupils'] ?? '')), $prices),
    };
    $chosen = array_values(array_filter($prices['add_ons'], fn ($a) => in_array($a['name'], (array) ($in['add_ons'] ?? []), true)));
    $q['add_ons'] = array_map(fn ($a) => $a['name'] . ': ' . ($a['from'] === null ? 'custom quote' : staff_naira((int) $a['from']) . ' to ' . staff_naira((int) $a['to']) . ' ' . $a['unit']), $chosen);
    return $q;
}

/** The list in the shape the website reads (the same as the old app's). */
function staff_prices_for_website(): array
{
    $p = staff_prices();
    $packages = [];
    foreach (STAFF_PRICE_PACKAGES as $key => $name) {
        $packages[$key] = ['name' => $name] + $p['packages'][$key];
    }
    return ['ok' => true, 'v' => 1, 'packages' => $packages, 'full_time' => $p['full_time'], 'part_time' => $p['part_time'],
        'add_ons' => array_map(fn ($a) => ['name' => $a['name'], 'from' => $a['from'], 'to' => $a['to']], $p['add_ons'])];
}
