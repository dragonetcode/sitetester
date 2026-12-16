<?php require __DIR__ . '/../src/bootstrap.php';
if (!st_authed()): ?>
<!DOCTYPE html>
<html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>Sitetester</title><link rel="stylesheet" href="app.css?v=<?= filemtime(__DIR__ . '/app.css') ?>"></head>
<body><header class="top"><div class="wrap"><span class="brand">Sitetester</span><p class="sub">Log in om verder te gaan.</p>
<form method="post"><label for="pw" class="sr">Wachtwoord</label><input id="pw" name="st_password" type="password" placeholder="Wachtwoord" autofocus required><button type="submit">Inloggen</button></form>
<?php if (isset($_POST['st_password'])): ?><p class="note">Onjuist wachtwoord.</p><?php endif; ?></div></header></body></html>
<?php exit; endif;
$hasKey = (bool)(st_config()['pagespeed_key'] ?? ''); ?>
<!DOCTYPE html>
<html lang="nl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Sitetester</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Inter+Tight:wght@300;500;700&family=Inter:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="app.css?v=<?= filemtime(__DIR__ . '/app.css') ?>">
</head>
<body>
<header class="top">
  <div class="wrap">
    <a class="brand" href="./">Sitetester</a>
    <p class="sub">SEO, GEO (zichtbaarheid in AI-antwoorden) en beveiliging van een website, met per punt een stappenplan.</p>
    <form id="f" autocomplete="off">
      <label for="u" class="sr">Website</label>
      <input id="u" name="url" type="text" inputmode="url" placeholder="bijv. voorbeeld.nl" required>
      <button type="submit" id="go">Controleer</button>
    </form>
    <?php if (!$hasKey): ?>
    <p class="note">Lighthouse-scores komen van Google PageSpeed Insights. Zonder eigen gratis API-sleutel is die limiet vaak op. <a href="#sleutel">Zo stel je hem in</a>.</p>
    <?php endif; ?>
  </div>
</header>

<main class="wrap">
  <section id="progress" hidden>
    <h2 id="ptitle">Bezig…</h2>
    <ul id="steps"></ul>
  </section>
  <section id="report" hidden></section>
  <section id="history">
    <h2>Eerdere rapporten</h2>
    <div id="hist" class="hist"><p class="muted">Nog geen rapporten.</p></div>
  </section>
  <?php if (!$hasKey): ?>
  <section id="sleutel" class="help">
    <h2>Gratis PageSpeed API-sleutel instellen</h2>
    <ol>
      <li>Ga naar <a href="https://developers.google.com/speed/docs/insights/v5/get-started" target="_blank" rel="noopener">developers.google.com/speed/docs/insights/v5/get-started</a> en klik op <b>Get a Key</b>.</li>
      <li>Kies of maak een Google Cloud-project; de sleutel wordt direct getoond. Kopieer hem.</li>
      <li>Lokaal: kopieer <code>config.sample.php</code> naar <code>config.php</code> (in de hoofdmap, naast <code>public_html</code>) en plak de sleutel bij <code>pagespeed_key</code>. Online: zet hem als GitHub-secret <code>PAGESPEED_KEY</code>; de deploy maakt dan zelf de config aan.</li>
      <li>Ververs deze pagina. Je kunt zo’n 25.000 controles per dag doen, gratis.</li>
    </ol>
  </section>
  <?php endif; ?>
</main>
<script src="app.js?v=<?= filemtime(__DIR__ . '/app.js') ?>"></script>
</body>
</html>
