<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

set_time_limit(300);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!st_authed()) {
    out(['error' => 'Niet ingelogd'], 401);
}

try {
    $action = $_GET['action'] ?? '';
    switch ($action) {
        case 'scan':
            $url = trim((string)($_GET['url'] ?? ''));
            if ($url === '' || !filter_var(preg_match('#^https?://#i', $url) ? $url : 'https://' . $url, FILTER_VALIDATE_URL)) {
                out(['error' => 'Ongeldige URL'], 400);
            }
            $h = parse_url(preg_match('#^https?://#i', $url) ? $url : 'https://' . $url, PHP_URL_HOST) ?: '';
            $ip = gethostbyname($h);
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                out(['error' => 'Dit adres is niet publiek bereikbaar (of bestaat niet).'], 400);
            }
            $res = (new SiteTester\Checker($url))->run();
            $host = preg_replace('/[^a-z0-9.-]/', '', $res['meta']['host'] ?: 'onbekend');
            $id = $host . '/' . date('Ymd-His');
            $res['id'] = $id;
            $res['psi'] = ['mobile' => null, 'desktop' => null];
            st_save($id, $res);
            out($res);

        case 'psi':
            $id = (string)($_GET['id'] ?? '');
            $strategy = ($_GET['strategy'] ?? 'mobile') === 'desktop' ? 'desktop' : 'mobile';
            $rep = st_load($id);
            if (!$rep) {
                out(['error' => 'Rapport niet gevonden'], 404);
            }
            $key = st_config()['pagespeed_key'] ?? null;
            $psi = SiteTester\PageSpeed::run($rep['meta']['final_url'], $strategy, $key ?: null);
            st_merge($id, ['psi', $strategy], $psi); // mobiel en desktop lopen tegelijk
            out($psi);

        case 'psi_start':
            // De browser roept Google zelf aan (dat duurt 30-90 s en zou anders op een servertimeout stuklopen)
            $rep = st_load((string)($_GET['id'] ?? ''));
            if (!$rep) {
                out(['error' => 'Rapport niet gevonden'], 404);
            }
            out(['url' => $rep['meta']['final_url'], 'key' => st_config()['pagespeed_key'] ?? '']);

        case 'psi_save':
            $id = (string)($_GET['id'] ?? '');
            $strategy = ($_GET['strategy'] ?? 'mobile') === 'desktop' ? 'desktop' : 'mobile';
            $rep = st_load($id);
            if (!$rep) {
                out(['error' => 'Rapport niet gevonden'], 404);
            }
            $raw = json_decode((string)file_get_contents('php://input'), true);
            if (!is_array($raw)) {
                out(['error' => 'Ongeldige PageSpeed-data'], 400);
            }
            if (isset($raw['error'])) {
                $msg = $raw['error']['message'] ?? 'Onbekende fout';
                $psi = ['ok' => false, 'error' => $msg, 'hint' => str_contains($msg, 'Quota') ? 'De gratis anonieme limiet van Google is op. Zet een eigen gratis API-sleutel in config.php (zie instructie onderaan).' : null];
            } else {
                $psi = SiteTester\PageSpeed::parse($raw, $rep['meta']['final_url'], $strategy);
            }
            st_merge($id, ['psi', $strategy], $psi);
            out($psi);

        case 'report':
            $rep = st_load((string)($_GET['id'] ?? ''));
            $rep ? out($rep) : out(['error' => 'Rapport niet gevonden'], 404);

        case 'list':
            out(['reports' => st_list(), 'has_key' => (bool)(st_config()['pagespeed_key'] ?? '')]);

        default:
            out(['error' => 'Onbekende actie'], 400);
    }
} catch (Throwable $e) {
    out(['error' => $e->getMessage()], 500);
}
