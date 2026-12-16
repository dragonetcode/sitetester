<?php
declare(strict_types=1);

namespace SiteTester;

use PDO;

/**
 * Opslag van groepen, rapporten en instellingen.
 * Online: MariaDB/MySQL (config 'db'). Lokaal zonder db-config: SQLite in storage/.
 */
final class Store
{
    private static ?PDO $pdo = null;
    private static bool $mysql = false;

    public static function pdo(): PDO
    {
        if (self::$pdo) {
            return self::$pdo;
        }
        $db = st_config()['db'] ?? [];
        if (!empty($db['host']) && !empty($db['name'])) {
            $dsn = "mysql:host={$db['host']};dbname={$db['name']};charset=utf8mb4";
            if (!empty($db['port'])) {
                $dsn .= ";port={$db['port']}";
            }
            self::$pdo = new PDO($dsn, $db['user'] ?? '', $db['password'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
            self::$mysql = true;
        } else {
            $file = ST_ROOT . '/storage/sitetester.sqlite';
            self::$pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
            self::$pdo->exec('PRAGMA foreign_keys = ON');
        }
        self::migrate();
        return self::$pdo;
    }

    private static function migrate(): void
    {
        $p = self::$pdo;
        $id = self::$mysql ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $big = self::$mysql ? 'LONGTEXT' : 'TEXT';
        $tail = self::$mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
        $p->exec("CREATE TABLE IF NOT EXISTS st_groups (
            id {$id},
            title VARCHAR(190) NOT NULL,
            url VARCHAR(255) NOT NULL,
            host VARCHAR(190) NOT NULL,
            created_at DATETIME NOT NULL
        ){$tail}");
        $p->exec("CREATE TABLE IF NOT EXISTS st_reports (
            id {$id},
            group_id INT NOT NULL,
            host VARCHAR(190) NOT NULL,
            scanned_at DATETIME NOT NULL,
            seo INT NULL, geo INT NULL, sec INT NULL,
            lh_mobile INT NULL, lh_desktop INT NULL,
            data {$big} NOT NULL,
            FOREIGN KEY (group_id) REFERENCES st_groups(id) ON DELETE CASCADE
        ){$tail}");
        $p->exec("CREATE TABLE IF NOT EXISTS st_settings (
            k VARCHAR(64) PRIMARY KEY,
            v TEXT NOT NULL
        ){$tail}");
        if (!self::hasColumn('st_reports', 'share_token')) {
            $p->exec('ALTER TABLE st_reports ADD COLUMN share_token VARCHAR(64) NULL');
            $p->exec('CREATE UNIQUE INDEX st_reports_share ON st_reports (share_token)');
        }
        if ((int)$p->query('SELECT COUNT(*) FROM st_reports')->fetchColumn() === 0) {
            self::importJson();
        }
    }

    private static function hasColumn(string $table, string $col): bool
    {
        if (self::$mysql) {
            $s = self::$pdo->prepare("SHOW COLUMNS FROM {$table} LIKE ?");
            $s->execute([$col]);
            return (bool)$s->fetch();
        }
        foreach (self::$pdo->query("PRAGMA table_info({$table})")->fetchAll() as $c) {
            if ($c['name'] === $col) {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------ delen

    /** Maakt (of hergebruikt) een geheime deellink-code voor een rapport. */
    public static function share(int $id): string
    {
        $s = self::pdo()->prepare('SELECT share_token FROM st_reports WHERE id = ?');
        $s->execute([$id]);
        $t = $s->fetchColumn();
        if ($t) {
            return $t;
        }
        $t = bin2hex(random_bytes(16));
        self::pdo()->prepare('UPDATE st_reports SET share_token = ? WHERE id = ?')->execute([$t, $id]);
        return $t;
    }

    public static function unshare(int $id): void
    {
        self::pdo()->prepare('UPDATE st_reports SET share_token = NULL WHERE id = ?')->execute([$id]);
    }

    public static function reportByToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }
        $s = self::pdo()->prepare('SELECT id FROM st_reports WHERE share_token = ?');
        $s->execute([$token]);
        $id = $s->fetchColumn();
        return $id ? self::report((int)$id) : null;
    }

    /** Eenmalig: oude JSON-rapporten uit storage/reports overnemen. */
    private static function importJson(): void
    {
        foreach (glob(ST_REPORTS . '/*/*.json') ?: [] as $f) {
            $j = json_decode((string)file_get_contents($f), true);
            if (!is_array($j) || empty($j['meta']['host'])) {
                continue;
            }
            $g = self::groupForUrl($j['meta']['final_url'] ?? $j['meta']['host']);
            $id = self::insertReport((int)$g['id'], $j);
            @rename($f, $f . '.imported');
            unset($id);
        }
    }

    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    // ------------------------------------------------------------ settings

    public static function setting(string $k, $default = null)
    {
        $s = self::pdo()->prepare('SELECT v FROM st_settings WHERE k = ?');
        $s->execute([$k]);
        $v = $s->fetchColumn();
        return $v === false ? $default : $v;
    }

    public static function setSetting(string $k, string $v): void
    {
        $p = self::pdo();
        $p->prepare('DELETE FROM st_settings WHERE k = ?')->execute([$k]);
        $p->prepare('INSERT INTO st_settings (k, v) VALUES (?, ?)')->execute([$k, $v]);
    }

    public static function keep(): int
    {
        return max(1, (int)self::setting('keep_reports', '10'));
    }

    // ------------------------------------------------------------ groups

    public static function normalizeUrl(string $url): array
    {
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        $host = preg_replace('/^www\./', '', $host);
        return [$url, $host];
    }

    public static function groups(): array
    {
        $sql = 'SELECT g.*, (SELECT COUNT(*) FROM st_reports r WHERE r.group_id = g.id) AS reports,
                       (SELECT MAX(id) FROM st_reports r WHERE r.group_id = g.id) AS last_id
                FROM st_groups g ORDER BY g.title';
        $rows = self::pdo()->query($sql)->fetchAll();
        foreach ($rows as &$r) {
            $r['last'] = $r['last_id'] ? self::summary((int)$r['last_id']) : null;
        }
        return $rows;
    }

    public static function group(int $id): ?array
    {
        $s = self::pdo()->prepare('SELECT * FROM st_groups WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    public static function saveGroup(?int $id, string $title, string $url): int
    {
        [$url, $host] = self::normalizeUrl($url);
        if ($host === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException('Ongeldige website');
        }
        $title = trim($title) !== '' ? trim($title) : $host;
        $p = self::pdo();
        if ($id) {
            $p->prepare('UPDATE st_groups SET title = ?, url = ?, host = ? WHERE id = ?')->execute([$title, $url, $host, $id]);
            return $id;
        }
        $p->prepare('INSERT INTO st_groups (title, url, host, created_at) VALUES (?, ?, ?, ?)')->execute([$title, $url, $host, self::now()]);
        return (int)$p->lastInsertId();
    }

    public static function deleteGroup(int $id): void
    {
        $p = self::pdo();
        $p->prepare('DELETE FROM st_reports WHERE group_id = ?')->execute([$id]);
        $p->prepare('DELETE FROM st_groups WHERE id = ?')->execute([$id]);
    }

    /** Groep bij een URL zoeken op host; maakt er een aan als die nog niet bestaat. */
    public static function groupForUrl(string $url): array
    {
        [$url, $host] = self::normalizeUrl($url);
        $s = self::pdo()->prepare('SELECT * FROM st_groups WHERE host = ? ORDER BY id LIMIT 1');
        $s->execute([$host]);
        $g = $s->fetch();
        if ($g) {
            return $g;
        }
        $id = self::saveGroup(null, $host, $url);
        return self::group($id);
    }

    // ------------------------------------------------------------ reports

    public static function insertReport(int $groupId, array $data): int
    {
        $p = self::pdo();
        $at = date('Y-m-d H:i:s', strtotime($data['meta']['scanned_at'] ?? 'now'));
        $p->prepare('INSERT INTO st_reports (group_id, host, scanned_at, seo, geo, sec, lh_mobile, lh_desktop, data) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
            $groupId,
            $data['meta']['host'] ?? '',
            $at,
            $data['scores']['seo'] ?? null,
            $data['scores']['geo'] ?? null,
            $data['scores']['sec'] ?? null,
            !empty($data['psi']['mobile']['ok']) ? $data['psi']['mobile']['scores']['performance'] : null,
            !empty($data['psi']['desktop']['ok']) ? $data['psi']['desktop']['scores']['performance'] : null,
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        ]);
        $id = (int)$p->lastInsertId();
        self::prune($groupId);
        return $id;
    }

    /** Alleen de laatste N rapporten per groep bewaren. */
    public static function prune(int $groupId): void
    {
        $p = self::pdo();
        $s = $p->prepare('SELECT id FROM st_reports WHERE group_id = ? ORDER BY scanned_at DESC, id DESC');
        $s->execute([$groupId]);
        $ids = array_column($s->fetchAll(), 'id');
        $old = array_slice($ids, self::keep());
        if ($old) {
            $in = implode(',', array_fill(0, count($old), '?'));
            $p->prepare("DELETE FROM st_reports WHERE id IN ({$in})")->execute($old);
        }
    }

    public static function pruneAll(): void
    {
        foreach (self::pdo()->query('SELECT id FROM st_groups')->fetchAll() as $g) {
            self::prune((int)$g['id']);
        }
    }

    public static function report(int $id): ?array
    {
        $s = self::pdo()->prepare('SELECT r.*, g.title AS group_title, g.id AS gid FROM st_reports r JOIN st_groups g ON g.id = r.group_id WHERE r.id = ?');
        $s->execute([$id]);
        $r = $s->fetch();
        if (!$r) {
            return null;
        }
        $data = json_decode($r['data'], true) ?: [];
        $data['id'] = (int)$r['id'];
        $data['group'] = ['id' => (int)$r['group_id'], 'title' => $r['group_title']];
        $data['psi'] ??= ['mobile' => null, 'desktop' => null];
        $data['share_token'] = $r['share_token'] ?? null;
        return $data;
    }

    public static function setPsi(int $id, string $strategy, array $psi): void
    {
        $p = self::pdo();
        $p->beginTransaction();
        $s = $p->prepare('SELECT data FROM st_reports WHERE id = ?' . (self::$mysql ? ' FOR UPDATE' : ''));
        $s->execute([$id]);
        $data = json_decode((string)$s->fetchColumn(), true) ?: [];
        $data['psi'][$strategy] = $psi;
        $col = $strategy === 'desktop' ? 'lh_desktop' : 'lh_mobile';
        $p->prepare("UPDATE st_reports SET data = ?, {$col} = ? WHERE id = ?")->execute([
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            !empty($psi['ok']) ? ($psi['scores']['performance'] ?? null) : null,
            $id,
        ]);
        $p->commit();
    }

    public static function deleteReport(int $id): void
    {
        self::pdo()->prepare('DELETE FROM st_reports WHERE id = ?')->execute([$id]);
    }

    private static function summary(int $id): ?array
    {
        $s = self::pdo()->prepare('SELECT id, group_id, host, scanned_at, seo, geo, sec, lh_mobile, lh_desktop FROM st_reports WHERE id = ?');
        $s->execute([$id]);
        $r = $s->fetch();
        return $r ? self::fmt($r) : null;
    }

    private static function fmt(array $r): array
    {
        $n = fn($v) => $v === null ? null : (int)$v;
        return [
            'id' => (int)$r['id'],
            'group_id' => (int)$r['group_id'],
            'host' => $r['host'],
            'date' => date('c', strtotime($r['scanned_at'])),
            'scores' => ['seo' => $n($r['seo']), 'geo' => $n($r['geo']), 'sec' => $n($r['sec'])],
            'lh' => ['mobile' => $n($r['lh_mobile']), 'desktop' => $n($r['lh_desktop'])],
            'group_title' => $r['group_title'] ?? null,
        ];
    }

    /** Rapportenlijst, optioneel per groep. */
    public static function reports(?int $groupId = null, int $limit = 40): array
    {
        $sql = 'SELECT r.id, r.group_id, r.host, r.scanned_at, r.seo, r.geo, r.sec, r.lh_mobile, r.lh_desktop, g.title AS group_title
                FROM st_reports r JOIN st_groups g ON g.id = r.group_id' . ($groupId ? ' WHERE r.group_id = ?' : '') .
               ' ORDER BY r.scanned_at DESC, r.id DESC LIMIT ' . (int)$limit;
        $s = self::pdo()->prepare($sql);
        $s->execute($groupId ? [$groupId] : []);
        return array_map([self::class, 'fmt'], $s->fetchAll());
    }
}
