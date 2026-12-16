<?php
declare(strict_types=1);

const ST_ROOT = __DIR__ . '/..';
const ST_REPORTS = ST_ROOT . '/storage/reports';

require __DIR__ . '/Http.php';
require __DIR__ . '/Checker.php';
require __DIR__ . '/PageSpeed.php';

function st_config(): array
{
    $file = ST_ROOT . '/config.php';
    $cfg = is_file($file) ? require $file : [];
    return is_array($cfg) ? $cfg : [];
}

function st_report_path(string $id): ?string
{
    if (!preg_match('#^[a-z0-9.-]+/\d{8}-\d{6}$#', $id)) {
        return null;
    }
    return ST_REPORTS . '/' . $id . '.json';
}

function st_load(string $id): ?array
{
    $p = st_report_path($id);
    if (!$p || !is_file($p)) {
        return null;
    }
    return json_decode((string)file_get_contents($p), true);
}

function st_save(string $id, array $data): void
{
    $p = st_report_path($id);
    if (!$p) {
        throw new RuntimeException('Ongeldig rapport-id');
    }
    if (!is_dir(dirname($p))) {
        mkdir(dirname($p), 0775, true);
    }
    file_put_contents($p, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
}

function st_list(int $limit = 40): array
{
    $out = [];
    foreach (glob(ST_REPORTS . '/*/*.json') ?: [] as $f) {
        $j = json_decode((string)file_get_contents($f), true);
        if (!$j) {
            continue;
        }
        $out[] = [
            'id' => basename(dirname($f)) . '/' . basename($f, '.json'),
            'host' => $j['meta']['host'] ?? basename(dirname($f)),
            'date' => $j['meta']['scanned_at'] ?? null,
            'scores' => $j['scores'] ?? [],
            'lh' => [
                'mobile' => $j['psi']['mobile']['scores']['performance'] ?? null,
                'desktop' => $j['psi']['desktop']['scores']['performance'] ?? null,
            ],
        ];
    }
    usort($out, fn($a, $b) => strcmp((string)$b['date'], (string)$a['date']));
    return array_slice($out, 0, $limit);
}

/** Zet één waarde in een rapport, met bestandslock (voor gelijktijdige requests). */
function st_merge(string $id, array $path, $value): void
{
    $p = st_report_path($id);
    $fh = fopen($p, 'c+');
    flock($fh, LOCK_EX);
    $data = json_decode(stream_get_contents($fh) ?: '{}', true) ?: [];
    $ref = &$data;
    foreach ($path as $k) {
        $ref = &$ref[$k];
    }
    $ref = $value;
    unset($ref);
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
}

/**
 * Optionele wachtwoordbeveiliging: zet 'password' in config.php.
 * Leeg wachtwoord = geen login (handig lokaal).
 */
function st_authed(): bool
{
    $pw = (string)(st_config()['password'] ?? '');
    if ($pw === '') {
        return true;
    }
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_set_cookie_params(['lifetime' => 60 * 60 * 24 * 30, 'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
        session_start();
    }
    if (isset($_POST['st_password'])) {
        usleep(300000); // remt raadpogingen af
        if (hash_equals($pw, (string)$_POST['st_password'])) {
            session_regenerate_id(true);
            $_SESSION['st_ok'] = true;
        }
    }
    return !empty($_SESSION['st_ok']);
}
