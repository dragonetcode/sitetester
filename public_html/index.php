<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use SiteTester\Store;

$authed = st_authed();
$asset = fn(string $f) => $f . '?v=' . filemtime(__DIR__ . '/' . $f);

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
                $_SESSION['flash'] = 'Groep opgeslagen.';
                header('Location: ?page=groep&id=' . $id);
                exit;
            case 'delete_group':
                Store::deleteGroup((int)$_POST['id']);
                $_SESSION['flash'] = 'Groep en bijbehorende rapporten verwijderd.';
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
                $_SESSION['flash'] = "Instellingen opgeslagen. Per groep worden nu de laatste {$keep} rapporten bewaard.";
                header('Location: ?page=instellingen');
                exit;
        }
    } catch (Throwable $ex) {
        $error = $ex->getMessage();
    }
}

$hasKey = (bool)(st_config()['pagespeed_key'] ?? '');
$isReport = isset($_GET['id']) && $page === 'home';
$titles = ['home' => 'Home', 'overzicht' => 'Overzicht', 'groep' => 'Groep', 'instellingen' => 'Instellingen'];
head_html($titles[$page] ?? 'Sitetester', $asset);

$score = function ($n): string {
    $c = $n === null ? 'info' : ($n >= 90 ? 'good' : ($n >= 50 ? 'warn' : 'bad'));
    return '<span class="c ' . $c . '">' . ($n ?? '–') . '</span>';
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
    <summary><h2>Laatste rapporten <span class="tag" id="hcount"></span></h2></summary>
    <div id="hist" class="hist"><p class="muted">Nog geen rapporten.</p></div>
  </details>
</main>
<script src="<?= $asset('app.js') ?>"></script>

<?php elseif ($page === 'overzicht'): $groups = Store::groups(); ?>
<main class="wrap page">
  <?php if ($flash): ?><p class="flash"><?= e($flash) ?></p><?php endif; ?>
  <?php if ($error): ?><p class="err"><?= e($error) ?></p><?php endif; ?>
  <h1>Overzicht</h1>
  <p class="muted">Elke groep is één website met een eigen titel. Rapporten worden per groep bewaard (nu de laatste <?= Store::keep() ?>, aan te passen bij <a href="?page=instellingen">Instellingen</a>).</p>
  <div class="hist">
    <?php if ($groups): ?>
    <div class="hrow grow hhead"><span>Groep</span><span class="c">SEO</span><span class="c x">LH mob.</span><span class="c x">LH desk.</span><span class="c">GEO</span><span class="c">Sec.</span><span></span></div>
    <?php foreach ($groups as $g): $l = $g['last']; ?>
    <div class="hrow grow">
      <span><a href="?page=groep&amp;id=<?= (int)$g['id'] ?>"><b><?= e($g['title']) ?></b></a><br><span class="muted"><?= e($g['host']) ?> · <?= (int)$g['reports'] ?> rapport(en)<?= $l ? ' · laatste ' . e($date($l['date'])) : '' ?></span></span>
      <?= $score($l['scores']['seo'] ?? null) ?><span class="x"><?= $score($l['lh']['mobile'] ?? null) ?></span><span class="x"><?= $score($l['lh']['desktop'] ?? null) ?></span><?= $score($l['scores']['geo'] ?? null) ?><?= $score($l['scores']['sec'] ?? null) ?>
      <span class="acts"><?php if ($l): ?><a class="btn ghost" href="./?id=<?= (int)$l['id'] ?>">Rapport</a><?php endif; ?><a class="btn" href="./?url=<?= e(rawurlencode($g['url'])) ?>&amp;group=<?= (int)$g['id'] ?>">Controleer</a></span>
    </div>
    <?php endforeach; else: ?><p class="muted">Nog geen groepen. Maak er hieronder een aan, of controleer een site op Home: dan wordt de groep vanzelf aangemaakt.</p><?php endif; ?>
  </div>

  <h2>Nieuwe groep</h2>
  <form method="post" class="card form">
    <input type="hidden" name="csrf" value="<?= e(st_csrf()) ?>"><input type="hidden" name="do" value="save_group">
    <label>Titel<input name="title" required placeholder="bijv. Winter Audio Service"></label>
    <label>Website<input name="url" required placeholder="bijv. winteraudioservice.nl" inputmode="url"></label>
    <button type="submit">Groep aanmaken</button>
  </form>
</main>

<?php elseif ($page === 'groep'): $g = Store::group((int)($_GET['id'] ?? 0)); ?>
<main class="wrap page">
  <?php if (!$g): ?><p class="err">Groep niet gevonden. <a href="?page=overzicht">Terug naar het overzicht</a></p>
  <?php else: $reps = Store::reports((int)$g['id'], 500); ?>
  <?php if ($flash): ?><p class="flash"><?= e($flash) ?></p><?php endif; ?>
  <?php if ($error): ?><p class="err"><?= e($error) ?></p><?php endif; ?>
  <p class="crumb"><a href="?page=overzicht">Overzicht</a> ›</p>
  <div class="rhead"><div><h1><?= e($g['title']) ?></h1><div class="facts"><a href="<?= e($g['url']) ?>" target="_blank" rel="noopener"><?= e($g['url']) ?></a></div></div>
    <div class="actions"><a class="btn" href="./?url=<?= e(rawurlencode($g['url'])) ?>&amp;group=<?= (int)$g['id'] ?>">Nu controleren</a></div></div>

  <h2>Rapporten (<?= count($reps) ?> van max. <?= Store::keep() ?>)</h2>
  <div class="hist">
    <?php if ($reps): ?>
    <div class="hrow grow hhead"><span>Datum</span><span class="c">SEO</span><span class="c x">LH mob.</span><span class="c x">LH desk.</span><span class="c">GEO</span><span class="c">Sec.</span><span></span></div>
    <?php foreach ($reps as $r): ?>
    <div class="hrow grow">
      <span><a href="./?id=<?= (int)$r['id'] ?>"><b><?= e($date($r['date'])) ?></b></a></span>
      <?= $score($r['scores']['seo']) ?><span class="x"><?= $score($r['lh']['mobile']) ?></span><span class="x"><?= $score($r['lh']['desktop']) ?></span><?= $score($r['scores']['geo']) ?><?= $score($r['scores']['sec']) ?>
      <span class="acts"><a class="btn ghost" href="./?id=<?= (int)$r['id'] ?>">Bekijk</a>
        <form method="post" onsubmit="return confirm('Dit rapport verwijderen?')"><input type="hidden" name="csrf" value="<?= e(st_csrf()) ?>"><input type="hidden" name="do" value="delete_report"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="group" value="<?= (int)$g['id'] ?>"><button class="ghost small" type="submit">Verwijder</button></form></span>
    </div>
    <?php endforeach; else: ?><p class="muted">Nog geen rapporten voor deze groep.</p><?php endif; ?>
  </div>

  <h2>Groep aanpassen</h2>
  <form method="post" class="card form">
    <input type="hidden" name="csrf" value="<?= e(st_csrf()) ?>"><input type="hidden" name="do" value="save_group"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
    <label>Titel<input name="title" required value="<?= e($g['title']) ?>"></label>
    <label>Website<input name="url" required value="<?= e($g['url']) ?>" inputmode="url"></label>
    <button type="submit">Opslaan</button>
  </form>

  <h2>Groep verwijderen</h2>
  <form method="post" class="card form" onsubmit="return confirm('Groep &quot;<?= e($g['title']) ?>&quot; en alle <?= count($reps) ?> rapporten definitief verwijderen?')">
    <input type="hidden" name="csrf" value="<?= e(st_csrf()) ?>"><input type="hidden" name="do" value="delete_group"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
    <p class="muted">Verwijdert de groep en alle bijbehorende rapporten. Dit kan niet ongedaan worden gemaakt.</p>
    <button type="submit" class="danger">Verwijder groep</button>
  </form>
  <?php endif; ?>
</main>

<?php elseif ($page === 'instellingen'): ?>
<main class="wrap page">
  <?php if ($flash): ?><p class="flash"><?= e($flash) ?></p><?php endif; ?>
  <h1>Instellingen</h1>
  <form method="post" class="card form">
    <input type="hidden" name="csrf" value="<?= e(st_csrf()) ?>"><input type="hidden" name="do" value="save_settings">
    <label>Aantal rapporten dat per groep bewaard blijft<input name="keep_reports" type="number" min="1" max="500" value="<?= Store::keep() ?>" required></label>
    <p class="muted">Bij een nieuwe scan worden oudere rapporten boven dit aantal automatisch verwijderd. Verlaag je het getal, dan worden overtollige rapporten direct opgeruimd.</p>
    <button type="submit">Opslaan</button>
  </form>

  <h2>Status</h2>
  <div class="card">
    <p><span class="dot <?= $hasKey ? 'good' : 'warn' ?>"></span> PageSpeed API-sleutel: <?= $hasKey ? 'ingesteld' : 'niet ingesteld' ?></p>
    <p><span class="dot good"></span> Database: <?= !empty(st_config()['db']['host']) ? 'MariaDB/MySQL (' . e(st_config()['db']['name'] ?? '') . ')' : 'lokaal SQLite-bestand (storage/sitetester.sqlite)' ?></p>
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
</main>
<?php endif; ?>
</body>
</html>
