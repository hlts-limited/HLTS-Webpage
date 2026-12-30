<?php
/** Frame for the client's pay page (no staff branding). Expects $title and $body. */
$org = (string) config('site_name', 'HLTS Limited');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="Content-Security-Policy" content="<?= staff_e(staff_csp(true)) ?>">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="same-origin">
<title><?= staff_e($title) ?> · <?= staff_e($org) ?></title>
<link rel="stylesheet" href="/assets/staff.css?v=31">
</head>
<body>
<main class="card wide pay-page">
<div class="brand"><span class="mark" aria-hidden="true">H</span> <?= staff_e($org) ?></div>
<?= $body ?>
<p class="muted small pay-foot"><?= $foot ?? 'Questions about this invoice? Reply to the email it came with, or contact us through <a href="https://hltsltd.com/contact">hltsltd.com</a>.' ?></p>
</main>
</body>
</html>
