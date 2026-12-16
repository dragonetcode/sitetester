<?php
declare(strict_types=1);

// Openbare, alleen-lezen weergave van één rapport via een geheime deellink.
require __DIR__ . '/../src/bootstrap.php';

use SiteTester\Store;

header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
$rep = Store::reportByToken((string)($_GET['t'] ?? ''));
$asset = fn(string $f) => $f . '?v=' . filemtime(__DIR__ . '/' . $f);
if (!$rep) {
    http_response_code(404);
}
unset($rep['share_token']);
?>
<!DOCTYPE html>
<html lang="nl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $rep ? 'Websitecheck ' . e($rep['group']['title'] ?? $rep['meta']['host']) : 'Rapport niet gevonden' ?> · Sitetester</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Inter+Tight:wght@300;500;700&family=Inter:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= $asset('app.css') ?>">
</head>
<body>
<nav class="menu"><div class="wrap"><span class="logo">Sitetester</span><span class="muted" style="color:#cdbfd6">Websitecheck: SEO, GEO en beveiliging</span></div></nav>
<main class="wrap">
<?php if (!$rep): ?>
  <div class="page"><h1>Rapport niet gevonden</h1><p class="muted">Deze deellink bestaat niet (meer). Vraag de afzender om een nieuwe link.</p></div>
<?php else: ?>
  <section id="report"></section>
  <script type="application/json" id="shared"><?= json_encode($rep, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
  <script src="<?= $asset('viz.js') ?>"></script>
<script src="<?= $asset('app.js') ?>"></script>
<?php endif; ?>
</main>
</body>
</html>
