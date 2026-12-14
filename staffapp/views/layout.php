<?php
/** Shared page frame. Expects $title and $body (already-escaped HTML). */
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="Content-Security-Policy" content="<?= staff_e(staff_csp(true)) ?>">
<meta name="robots" content="noindex, nofollow">
<title><?= staff_e($title) ?> · HLTS staff</title>
<link rel="stylesheet" href="/assets/staff.css?v=2">
</head>
<body>
<main class="card">
<div class="brand"><span class="mark" aria-hidden="true">H</span> HLTS staff</div>
<?= $body ?>
</main>
</body>
</html>
