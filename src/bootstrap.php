<?php
declare(strict_types=1);

const ST_ROOT = __DIR__ . '/..';
const ST_REPORTS = ST_ROOT . '/storage/reports'; // alleen nog voor de eenmalige import van oude JSON-rapporten

require __DIR__ . '/Http.php';
require __DIR__ . '/Vuln.php';
require __DIR__ . '/Checker.php';
require __DIR__ . '/PageSpeed.php';
require __DIR__ . '/Store.php';

function st_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $file = ST_ROOT . '/config.php';
        $cfg = is_file($file) ? require $file : [];
        $cfg = is_array($cfg) ? $cfg : [];
    }
    return $cfg;
}

function st_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_set_cookie_params(['lifetime' => 60 * 60 * 24 * 30, 'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
        session_start();
    }
}

/**
 * Optionele wachtwoordbeveiliging: zet 'password' in config.php.
 * Leeg wachtwoord = geen login (handig lokaal).
 */
function st_authed(): bool
{
    st_session();
    $pw = (string)(st_config()['password'] ?? '');
    if ($pw === '') {
        return true;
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

function st_csrf(): string
{
    st_session();
    return $_SESSION['st_csrf'] ??= bin2hex(random_bytes(16));
}

function st_check_csrf(): void
{
    if (!hash_equals(st_csrf(), (string)($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF'] ?? ''))) {
        http_response_code(400);
        exit('Ongeldig formulier, ververs de pagina en probeer opnieuw.');
    }
}

function e($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}
