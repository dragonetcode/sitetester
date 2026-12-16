<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use SiteTester\Store;

$authed = st_authed();
$asset = fn(string $f) => $f . '?v=' . filemtime(__DIR__ . '/' . $f);

function icon(string $name): string
{
    $p = [
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'edit' => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/>',
        'trash' => '<path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v6M14 11v6"/>',
        'eye' => '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>',
        'refresh' => '<path d="M21 12a9 9 0 1 1-2.6-6.4"/><path d="M21 3v6h-6"/>',
    ][$name] ?? '';
    return '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}

function head_html(string $title, callable $asset): void
{ ?>
<!DOCTYPE html>
<html lang="nl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<meta name="csrf" content="<?= e(st_csrf()) ?>">
<title><?= e($title) ?> · Sitetester</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Inter+Tight:wght@300;500;700&family=Inter:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= $asset('app.css') ?>">
</head>
<body>
<?php }

if (!$authed) {
    head_html('Inloggen', $asset); ?>
<header class="top"><div class="wrap"><span class="brand">Sitetester</span><p class="sub">Log in om verder te gaan.</p>
<form method="post"><label for="pw" class="sr">Wachtwoord</label><input id="pw" name="st_password" type="password" placeholder="Wachtwoord" autofocus required><button type="submit">Inloggen</button></form>
<?php if (isset($_POST['st_password'])): ?><p class="note">Onjuist wachtwoord.</p><?php endif; ?></div></header></body></html>
<?php
    exit;
}

$page = $_GET['page'] ?? 'home';
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$error = null;

// ------------------------------------------------------------ formulieren (POST, daarna redirect)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['do'])) {
    st_check_csrf();
    try {
        switch ($_POST['do']) {
            case 'save_group':
                $id = Store::saveGroup(($_POST['id'] ?? '') !== '' ? (int)$_POST['id'] : null, (string)$_POST['title'], (string)$_POST['url']);
                $_SESSION['flash'] = 'Opgeslagen.';
                header('Location: ' . (($_POST['id'] ?? '') === '' ? '?page=overzicht' : '?page=groep&id=' . $id));
                exit;
            case 'delete_group':
                Store::deleteGroup((int)$_POST['id']);
                $_SESSION['flash'] = 'Website en bijbehorende rapporten verwijderd.';
                header('Location: ?page=overzicht');
                exit;
            case 'delete_report':
                Store::deleteReport((int)$_POST['id']);
                $_SESSION['flash'] = 'Rapport verwijderd.';
                header('Location: ?page=groep&id=' . (int)$_POST['group']);
                exit;
            case 'save_settings':
                $keep = max(1, min(500, (int)($_POST['keep_reports'] ?? 10)));
                Store::setSetting('keep_reports', (string)$keep);
                Store::pruneAll();
                $_SESSION['flash'] = "Instellingen opgeslagen. Per website worden nu de laatste {$keep} rapporten bewaard.";
                header('Location: ?page=instellingen');
                exit;
            case 'refresh_vulns':
                $ok = SiteTester\Vuln::wordfence(true);
                $wst = SiteTester\Vuln::wordfenceStatus();
                $_SESSION['flash'] = $ok && $wst['updated'] > time() - 300
                    ? 'Kwetsbaarhedendatabase bijgewerkt: ' . number_format((int)$wst['records'], 0, ',', '.') . ' bekende lekken.'
                    : 'Bijwerken lukte niet. Controleer de Wordfence-sleutel; de vorige versie van de database blijft in gebruik.';
                header('Location: ?page=instellingen');
                exit;
        }
    } catch (Throwable $ex) {
        $error = $ex->getMessage();
    }
}

$hasKey = (bool)(st_config()['pagespeed_key'] ?? '');
$isReport = isset($_GET['id']) && $page === 'home';
$titles = ['home' => 'Home', 'overzicht' => 'Overzicht', 'groep' => 'Website', 'instellingen' => 'Instellingen'];
head_html($titles[$page] ?? 'Sitetester', $asset);

$score = function ($n): string {
    $c = $n === null ? 'info' : ($n >= 90 ? 'good' : ($n >= 50 ? 'warn' : 'bad'));
    return '<span class="sc ' . $c . '">' . ($n ?? '–') . '</span>';
};
$date = fn($d) => $d ? date('d-m-Y H:i', strtotime($d)) : '';
?>
<nav class="menu"><div class="wrap">
  <a class="logo" href="./">Sitetester</a>
  <a href="./" <?= $page === 'home' ? 'aria-current="page"' : '' ?>>Home</a>
  <a href="?page=overzicht" <?= in_array($page, ['overzicht', 'groep'], true) ? 'aria-current="page"' : '' ?>>Overzicht</a>
  <a href="?page=instellingen" <?= $page === 'instellingen' ? 'aria-current="page"' : '' ?>>Instellingen</a>
</div></nav>

<?php if ($page === 'home'): ?>
<header class="top">
  <div class="wrap">
    <h1 class="brand">Website controleren</h1>
    <p class="sub">SEO, GEO (zichtbaarheid in AI-antwoorden) en beveiliging van een website, met per punt een stappenplan.</p>
    <form id="f" autocomplete="off">
      <label for="u" class="sr">Website</label>
      <input id="u" name="url" type="text" inputmode="url" placeholder="bijv. voorbeeld.nl" required>
      <button type="submit" id="go">Controleer</button>
    </form>
    <?php if (!$hasKey): ?><p class="note">Lighthouse-scores komen van Google PageSpeed Insights. Zonder eigen gratis API-sleutel is die limiet vaak op. <a href="?page=instellingen">Zo stel je hem in</a>.</p><?php endif; ?>
  </div>
</header>
<main class="wrap">
  <section id="progress" hidden><h2 id="ptitle">Bezig…</h2><ul id="steps"></ul></section>
  <section id="report" hidden></section>
  <details id="history" class="fold">
    <summary><h2>Laatste 2 rapporten</h2></summary>
    <div id="hist" class="hist"><p class="muted">Nog geen rapporten.</p></div>
  </details>
</main>
<script src="<?= $asset('viz.js') ?>"></script>
<script src="<?= $asset('app.js') ?>"></script>

<?php elseif ($page === 'overzicht'): $groups = Store::groups(); $adding = isset($_GET['nieuw']) || $error; ?>
<main class="wrap page">
  <?php if ($flash): ?><p class="flash"><?= e($flash) ?></p><?php endif; ?>
  <?php if ($error): ?><p class="err"><?= e($error) ?></p><?php endif; ?>
  <div class="phead">
    <h1>Overzicht</h1>
    <a class="ic primary" href="?page=overzicht&amp;nieuw=1#nieuw" title="Website toevoegen" aria-label="Website toevoegen"><?= icon('plus') ?><span>Website toevoegen</span></a>
  </div>

  <form method="post" class="card form" id="nieuw" <?= $adding ? '' : 'hidden' ?>>
    <h2>Website toevoegen</h2>
    <input type="hidden" name="csrf" value="<?= e(st_csrf()) ?>"><input type="hidden" name="do" value="save_group">
    <label>Naam<input name="title" required placeholder="bijv. Winter Audio Service" value="<?= e($_POST['title'] ?? '') ?>" <?= $adding ? 'autofocus' : '' ?>></label>
    <label>Website<input name="url" required placeholder="bijv. winteraudioservice.nl" inputmode="url" value="<?= e($_POST['url'] ?? '') ?>"></label>
    <div class="row"><button type="submit">Toevoegen</button><a class="btn ghost" href="?page=overzicht">Annuleren</a></div>
  </form>

  <?php if ($groups): ?>
  <p class="muted">Laatste rapport per website. Klik op een naam voor alle rapporten van die website.</p>
  <table class="list">
    <thead><tr><th>Website</th><th>SEO</th><th class="x">LH mob.</th><th class="x">LH desk.</th><th>GEO</th><th>Sec.</th><th><span class="sr">Acties</span></th></tr></thead>
    <tbody>
    <?php foreach ($groups as $g): $l = $g['last']; ?>
    <tr>
      <td><a class="name" href="?page=groep&amp;id=<?= (int)$g['id'] ?>"><?= e($g['title']) ?></a><span class="sub2"><?= e($g['host']) ?> · <?= (int)$g['reports'] ?> rapport<?= (int)$g['reports'] === 1 ? '' : 'en' ?><?= $l ? ' · ' . e($date($l['date'])) : '' ?></span></td>
      <td><?= $score($l['scores']['seo'] ?? null) ?></td><td class="x"><?= $score($l['lh']['mobile'] ?? null) ?></td><td class="x"><?= $score($l['lh']['desktop'] ?? null) ?></td><td><?= $score($l['scores']['geo'] ?? null) ?></td><td><?= $score($l['scores']['sec'] ?? null) ?></td>
      <td class="acts">
        <?php if ($l): ?><a class="ic view" href="./?id=<?= (int)$l['id'] ?>" title="Laatste rapport bekijken" aria-label="Laatste rapport bekijken"><?= icon('eye') ?></a><?php endif; ?>
        <a class="ic" href="./?url=<?= e(rawurlencode($g['url'])) ?>&amp;group=<?= (int)$g['id'] ?>" title="Nu controleren" aria-label="Nu controleren"><?= icon('refresh') ?></a>
        <a class="ic" href="?page=groep&amp;id=<?= (int)$g['id'] ?>&amp;edit=1#bewerk" title="Naam of website aanpassen" aria-label="Aanpassen"><?= icon('edit') ?></a>
        <form method="post" onsubmit="return confirm(<?= e(json_encode('Website "' . $g['title'] . '" en alle ' . (int)$g['reports'] . ' rapporten verwijderen?')) ?>)"><input type="hidden" name="csrf" value="<?= e(st_csrf()) ?>"><input type="hidden" name="do" value="delete_group"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>"><button class="ic danger" type="submit" title="Verwijderen" aria-label="Verwijderen"><?= icon('trash') ?></button></form>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php else: ?><p class="muted">Nog geen websites. Klik op "Website toevoegen", of controleer een site op Home: dan wordt hij vanzelf toegevoegd.</p><?php endif; ?>
</main>

<?php elseif ($page === 'groep'): $g = Store::group((int)($_GET['id'] ?? 0)); ?>
<main class="wrap page">
  <?php if (!$g): ?><p class="err">Website niet gevonden. <a href="?page=overzicht">Terug naar het overzicht</a></p>
  <?php else: $reps = Store::reports((int)$g['id'], 500); $editing = isset($_GET['edit']) || $error; ?>
  <?php if ($flash): ?><p class="flash"><?= e($flash) ?></p><?php endif; ?>
  <?php if ($error): ?><p class="err"><?= e($error) ?></p><?php endif; ?>
  <p class="crumb"><a href="?page=overzicht">Overzicht</a> ›</p>
  <div class="phead">
    <div><h1><?= e($g['title']) ?></h1><a class="muted" href="<?= e($g['url']) ?>" target="_blank" rel="noopener"><?= e($g['host']) ?></a></div>
    <div class="acts">
      <a class="ic primary" href="./?url=<?= e(rawurlencode($g['url'])) ?>&amp;group=<?= (int)$g['id'] ?>" title="Nu controleren"><?= icon('refresh') ?><span>Nu controleren</span></a>
      <a class="ic" href="?page=groep&amp;id=<?= (int)$g['id'] ?>&amp;edit=1#bewerk" title="Naam of website aanpassen" aria-label="Aanpassen"><?= icon('edit') ?></a>
      <form method="post" onsubmit="return confirm(<?= e(json_encode('Website "' . $g['title'] . '" en alle ' . count($reps) . ' rapporten verwijderen? Gedeelde links werken dan ook niet meer.')) ?>)"><input type="hidden" name="csrf" value="<?= e(st_csrf()) ?>"><input type="hidden" name="do" value="delete_group"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>"><button class="ic danger" type="submit" title="Website verwijderen" aria-label="Website verwijderen"><?= icon('trash') ?></button></form>
    </div>
  </div>

  <form method="post" class="card form" id="bewerk" <?= $editing ? '' : 'hidden' ?>>
    <h2>Naam en website aanpassen</h2>
    <input type="hidden" name="csrf" value="<?= e(st_csrf()) ?>"><input type="hidden" name="do" value="save_group"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
    <label>Naam<input name="title" required value="<?= e($g['title']) ?>" <?= $editing ? 'autofocus' : '' ?>></label>
    <label>Website<input name="url" required value="<?= e($g['url']) ?>" inputmode="url"></label>
    <div class="row"><button type="submit">Opslaan</button><a class="btn ghost" href="?page=groep&amp;id=<?= (int)$g['id'] ?>">Annuleren</a></div>
  </form>

  <?php if (count($reps) > 1): ?>
  <div id="trend" class="viz one"></div>
  <script type="application/json" id="trend-data"><?= json_encode(array_map(fn($r) => ['date' => $r['date'], 'scores' => $r['scores'], 'host' => $r['host']], $reps), JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
  <script src="<?= $asset('viz.js') ?>"></script>
  <?php endif; ?>
  <h2>Rapporten <span class="muted small">(<?= count($reps) ?> van max. <?= Store::keep() ?>)</span></h2>
  <?php if ($reps): ?>
  <table class="list">
    <thead><tr><th>Datum</th><th>SEO</th><th class="x">LH mob.</th><th class="x">LH desk.</th><th>GEO</th><th>Sec.</th><th><span class="sr">Acties</span></th></tr></thead>
    <tbody>
    <?php foreach ($reps as $r): ?>
    <tr>
      <td><a class="name" href="./?id=<?= (int)$r['id'] ?>"><?= e($date($r['date'])) ?></a></td>
      <td><?= $score($r['scores']['seo']) ?></td><td class="x"><?= $score($r['lh']['mobile']) ?></td><td class="x"><?= $score($r['lh']['desktop']) ?></td><td><?= $score($r['scores']['geo']) ?></td><td><?= $score($r['scores']['sec']) ?></td>
      <td class="acts">
        <a class="ic" href="./?id=<?= (int)$r['id'] ?>" title="Rapport bekijken" aria-label="Rapport bekijken"><?= icon('eye') ?></a>
        <form method="post" onsubmit="return confirm('Dit rapport verwijderen?')"><input type="hidden" name="csrf" value="<?= e(st_csrf()) ?>"><input type="hidden" name="do" value="delete_report"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="group" value="<?= (int)$g['id'] ?>"><button class="ic danger" type="submit" title="Rapport verwijderen" aria-label="Rapport verwijderen"><?= icon('trash') ?></button></form>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php else: ?><p class="muted">Nog geen rapporten. Klik op "Nu controleren".</p><?php endif; ?>
  <?php endif; ?>
</main>

<?php elseif ($page === 'instellingen'): ?>
<main class="wrap page">
  <?php if ($flash): ?><p class="flash"><?= e($flash) ?></p><?php endif; ?>
  <h1>Instellingen</h1>
  <form method="post" class="card form">
    <input type="hidden" name="csrf" value="<?= e(st_csrf()) ?>"><input type="hidden" name="do" value="save_settings">
    <label>Aantal rapporten dat per website bewaard blijft<input name="keep_reports" type="number" min="1" max="500" value="<?= Store::keep() ?>" required></label>
    <p class="muted">Bij een nieuwe scan worden oudere rapporten boven dit aantal automatisch verwijderd. Verlaag je het getal, dan worden overtollige rapporten direct opgeruimd.</p>
    <button type="submit">Opslaan</button>
  </form>

  <h2>Status</h2>
  <div class="card">
    <p><span class="dot <?= $hasKey ? 'good' : 'warn' ?>"></span> PageSpeed API-sleutel: <?= $hasKey ? 'ingesteld' : 'niet ingesteld' ?></p>
    <p><span class="dot good"></span> Database: <?= !empty(st_config()['db']['host']) ? 'MariaDB/MySQL (' . e(st_config()['db']['name'] ?? '') . ')' : 'lokaal SQLite-bestand (storage/sitetester.sqlite)' ?></p>
    <?php $wf = SiteTester\Vuln::wordfenceStatus(); ?>
    <p><span class="dot <?= $wf['key'] && $wf['updated'] ? 'good' : 'warn' ?>"></span> Kwetsbaarhedendatabase (Wordfence): <?= !$wf['key'] ? 'geen sleutel ingesteld' : ($wf['updated'] ? number_format((int)$wf['records'], 0, ',', '.') . ' lekken, bijgewerkt ' . date('d-m-Y H:i', $wf['updated']) : 'nog niet opgehaald') ?>
    <?php if ($wf['key']): ?></p><form method="post" style="margin:0 0 12px"><input type="hidden" name="csrf" value="<?= e(st_csrf()) ?>"><input type="hidden" name="do" value="refresh_vulns"><button type="submit" class="ghost small-btn">Nu bijwerken</button> <span class="muted">Gebeurt ook automatisch elke 24 uur. Duurt ongeveer een halve minuut.</span></form><?php else: ?></p><?php endif; ?>
    <p><span class="dot <?= (st_config()['password'] ?? '') !== '' ? 'good' : 'info' ?>"></span> Wachtwoord: <?= (st_config()['password'] ?? '') !== '' ? 'aan' : 'uit (prima lokaal, niet online)' ?></p>
  </div>
  <?php if (!$hasKey): ?>
  <h2 id="sleutel">Gratis PageSpeed API-sleutel instellen</h2>
  <ol class="card">
    <li>Ga naar <a href="https://developers.google.com/speed/docs/insights/v5/get-started" target="_blank" rel="noopener">developers.google.com/speed/docs/insights/v5/get-started</a> en klik op <b>Get a Key</b>.</li>
    <li>Kies of maak een Google Cloud-project; de sleutel wordt direct getoond. Kopieer hem.</li>
    <li>Lokaal: zet hem in <code>config.php</code> (naast <code>public_html</code>) bij <code>pagespeed_key</code>. Online: zet hem als secret <code>PAGESPEED_KEY</code> in het GitHub-environment; de deploy maakt de config aan.</li>
  </ol>
  <?php endif; ?>
  <?php if (!$wf['key']): ?>
  <h2 id="wordfence">Gratis Wordfence-sleutel instellen (bekende lekken in WordPress)</h2>
  <ol class="card">
    <li>Maak een gratis account op <a href="https://www.wordfence.com/" target="_blank" rel="noopener">wordfence.com</a>.</li>
    <li>Ga in je account naar <b>Integrations</b> (Wordfence Intelligence) en maak een API-sleutel aan. Kopieer hem.</li>
    <li>Online: zet hem als secret <code>WORDFENCE_KEY</code> in het GitHub-environment. Lokaal: zet hem in <code>config.php</code> bij <code>wordfence_key</code>.</li>
    <li>Daarna vergelijkt elke scan WordPress, plugins en thema's met alle bekende lekken (CVE's). JavaScript-bibliotheken, PHP en de webserver worden ook zonder sleutel al gecontroleerd.</li>
  </ol>
  <?php endif; ?>
</main>
<?php endif; ?>
</body>
</html>
