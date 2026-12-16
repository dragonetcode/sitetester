<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use SiteTester\Store;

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
    if (in_array($action, ['scan', 'psi_save', 'delete_report', 'share', 'unshare'], true)) {
        st_check_csrf();
    }
    switch ($action) {
        case 'scan':
            $url = trim((string)($_GET['url'] ?? ''));
            [$norm, $host] = Store::normalizeUrl($url);
            if ($url === '' || !filter_var($norm, FILTER_VALIDATE_URL)) {
                out(['error' => 'Ongeldige URL'], 400);
            }
            $ip = gethostbyname((string)parse_url($norm, PHP_URL_HOST));
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                out(['error' => 'Dit adres is niet publiek bereikbaar (of bestaat niet).'], 400);
            }
            $group = !empty($_GET['group']) ? Store::group((int)$_GET['group']) : null;
            $res = (new SiteTester\Checker($url))->run();
            $group ??= Store::groupForUrl($res['meta']['final_url'] ?: $norm);
            $res['psi'] = ['mobile' => null, 'desktop' => null];
            $id = Store::insertReport((int)$group['id'], $res);
            out(Store::report($id));

        case 'psi_start':
            $rep = Store::report((int)($_GET['id'] ?? 0));
            if (!$rep) {
                out(['error' => 'Rapport niet gevonden'], 404);
            }
            out(['url' => $rep['meta']['final_url'], 'key' => st_config()['pagespeed_key'] ?? '']);

        case 'psi_save':
            $id = (int)($_GET['id'] ?? 0);
            $strategy = ($_GET['strategy'] ?? 'mobile') === 'desktop' ? 'desktop' : 'mobile';
            $rep = Store::report($id);
            if (!$rep) {
                out(['error' => 'Rapport niet gevonden'], 404);
            }
            $raw = json_decode((string)file_get_contents('php://input'), true);
            if (!is_array($raw)) {
                out(['error' => 'Ongeldige PageSpeed-data'], 400);
            }
            if (isset($raw['error'])) {
                $msg = $raw['error']['message'] ?? 'Onbekende fout';
                $psi = ['ok' => false, 'error' => $msg, 'hint' => str_contains($msg, 'Quota') ? 'De gratis anonieme limiet van Google is op. Zet een eigen gratis API-sleutel in de configuratie.' : null];
            } else {
                $psi = SiteTester\PageSpeed::parse($raw, $rep['meta']['final_url'], $strategy);
            }
            Store::setPsi($id, $strategy, $psi);
            out($psi);

        case 'report':
            $rep = Store::report((int)($_GET['id'] ?? 0));
            $rep ? out($rep) : out(['error' => 'Rapport niet gevonden'], 404);

        case 'list':
            $g = isset($_GET['group']) ? (int)$_GET['group'] : null;
            out(['reports' => Store::reports($g ?: null), 'has_key' => (bool)(st_config()['pagespeed_key'] ?? '')]);

        case 'share':
            $id = (int)($_GET['id'] ?? 0);
            if (!Store::report($id)) {
                out(['error' => 'Rapport niet gevonden'], 404);
            }
            $base = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
            out(['url' => $base . '/share.php?t=' . Store::share($id)]);

        case 'unshare':
            Store::unshare((int)($_GET['id'] ?? 0));
            out(['ok' => true]);

        case 'delete_report':
            Store::deleteReport((int)($_GET['id'] ?? 0));
            out(['ok' => true]);

        default:
            out(['error' => 'Onbekende actie'], 400);
    }
} catch (Throwable $e) {
    out(['error' => $e->getMessage()], 500);
}
