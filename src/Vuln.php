<?php
declare(strict_types=1);

namespace SiteTester;

/**
 * Bekende kwetsbaarheden en versie-informatie.
 *
 * Bronnen (alle gratis):
 * - Wordfence Intelligence (WordPress-core, plugins, thema's): gratis API-sleutel nodig, config 'wordfence_key'.
 * - OSV.dev (JavaScript-bibliotheken uit npm, zoals jQuery en Bootstrap): geen sleutel.
 * - endoflife.date (PHP, Apache, nginx): geen sleutel.
 * - api.wordpress.org (nieuwste versies van WordPress en plugins, gesloten plugins): geen sleutel.
 *
 * Alles wordt 24 uur bewaard in storage/vuln/, zodat een scan snel blijft.
 */
final class Vuln
{
    private const TTL = 86400;
    private const WF_FEED = 'https://www.wordfence.com/api/intelligence/v3/vulnerabilities/production';
    private static ?bool $wf = null;
    private static array $shards = [];

    public static function dir(): string
    {
        $d = (defined('ST_ROOT') ? ST_ROOT : __DIR__ . '/..') . '/storage/vuln';
        if (!is_dir($d)) {
            @mkdir($d, 0775, true);
        }
        return $d;
    }

    /** JSON ophalen met cache. */
    public static function cachedJson(string $key, string $url, int $ttl = self::TTL, array $headers = []): ?array
    {
        $f = self::dir() . '/' . preg_replace('/[^a-z0-9_.-]/i', '_', $key) . '.json';
        if (is_file($f) && filemtime($f) > time() - $ttl) {
            $j = json_decode((string)file_get_contents($f), true);
            if (is_array($j)) {
                return $j;
            }
        }
        $r = self::http($url, null, $headers, 20);
        $j = $r['status'] === 200 ? json_decode($r['body'], true) : null;
        if (is_array($j)) {
            @file_put_contents($f, $r['body']);
            return $j;
        }
        // verlopen cache is beter dan niets
        if (is_file($f)) {
            $j = json_decode((string)file_get_contents($f), true);
            return is_array($j) ? $j : null;
        }
        return null;
    }

    public static function http(string $url, ?string $postJson = null, array $headers = [], int $timeout = 20, ?string $toFile = null): array
    {
        $ch = curl_init($url);
        $fh = $toFile ? fopen($toFile, 'wb') : null;
        $opts = [
            CURLOPT_RETURNTRANSFER => !$fh,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'Sitetester/1.0 (+security check)',
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers, $postJson !== null ? ['Content-Type: application/json'] : []),
        ];
        if ($fh) {
            $opts[CURLOPT_FILE] = $fh;
        }
        if ($postJson !== null) {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $postJson;
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_errno($ch) ? curl_error($ch) : null;
        curl_close($ch);
        if ($fh) {
            fclose($fh);
        }
        return ['status' => $status, 'body' => is_string($body) ? $body : '', 'error' => $err];
    }

    // ------------------------------------------------------------------ versies vergelijken

    /** Normaliseer "v1.2.3-beta" naar iets wat version_compare snapt. */
    public static function norm(string $v): string
    {
        $v = ltrim(trim($v), 'vV');
        return preg_replace('/[^0-9a-z.\-]/i', '', $v) ?: '0';
    }

    public static function lt(string $a, string $b): bool
    {
        return version_compare(self::norm($a), self::norm($b), '<');
    }

    // ------------------------------------------------------------------ Wordfence

    public static function wordfenceKey(): string
    {
        return function_exists('st_config') ? trim((string)(st_config()['wordfence_key'] ?? '')) : '';
    }

    /** Status van de lokale Wordfence-database, voor de instellingenpagina. */
    public static function wordfenceStatus(): array
    {
        $f = self::dir() . '/wordfence-index.json';
        return [
            'key' => self::wordfenceKey() !== '',
            'updated' => is_file($f) ? filemtime($f) : null,
            'records' => is_file($f) ? (json_decode((string)file_get_contents($f), true)['count'] ?? null) : null,
        ];
    }

    /**
     * Compacte index in 256 kleine bestanden (storage/vuln/wf/xx.json), zodat een scan alleen leest wat nodig is.
     * Per bestand: "type:slug" => [[from, fromIncl, to, toIncl, title, cvss, cve, patched], ...]
     * Wordt dagelijks opnieuw opgebouwd uit de feed van Wordfence.
     */
    public static function wordfence(bool $forceRefresh = false): bool
    {
        if (self::$wf !== null && !$forceRefresh) {
            return self::$wf;
        }
        $idx = self::dir() . '/wordfence-index.json';
        $fresh = is_file($idx) && filemtime($idx) > time() - self::TTL;
        if (($forceRefresh || !$fresh) && self::wordfenceKey() !== '') {
            self::buildWordfence($idx);
        }
        return self::$wf = is_file($idx);
    }

    private static function shardOf(string $key): string
    {
        return substr(md5($key), 0, 2);
    }

    private static function buildWordfence(string $idx): bool
    {
        @set_time_limit(180);
        $raw = self::dir() . '/wordfence-feed.tmp';
        $r = self::http(self::WF_FEED, null, ['Authorization: Bearer ' . self::wordfenceKey()], 120, $raw);
        if ($r['status'] !== 200 || !is_file($raw) || filesize($raw) < 1000) {
            @unlink($raw);
            if (is_file($idx)) {
                @touch($idx, time() - self::TTL + 3600); // over een uur opnieuw proberen
            }
            return false;
        }
        $ok = self::buildFromFile($raw, $idx);
        @unlink($raw);
        return $ok;
    }

    /** Index opbouwen uit een gedownloade feed (los aan te roepen voor tests). */
    public static function buildFromFile(string $raw, string $idx): bool
    {
        $items = [];
        $count = 0;
        self::streamRecords($raw, static function (array $rec) use (&$items, &$count) {
            $count++;
            $cvss = $rec['cvss']['score'] ?? null;
            $cve = $rec['cve'] ?? null;
            $title = (string)($rec['title'] ?? '');
            foreach ($rec['software'] ?? [] as $sw) {
                $key = ($sw['type'] ?? '') . ':' . strtolower((string)($sw['slug'] ?? ''));
                $patched = array_values((array)($sw['patched_versions'] ?? []));
                foreach ((array)($sw['affected_versions'] ?? []) as $range) {
                    $items[$key][] = [
                        (string)($range['from_version'] ?? '*'), (bool)($range['from_inclusive'] ?? true),
                        (string)($range['to_version'] ?? '*'), (bool)($range['to_inclusive'] ?? true),
                        $title, $cvss, $cve, $patched,
                    ];
                }
            }
        });
        if (!$count) {
            return false;
        }
        $dir = self::dir() . '/wf';
        $new = $dir . '.new';
        if (!is_dir($new)) {
            @mkdir($new, 0775, true);
        }
        foreach (glob($new . '/*.json') ?: [] as $old) {
            @unlink($old);
        }
        $shards = [];
        foreach ($items as $key => $rows) {
            $shards[self::shardOf($key)][$key] = $rows;
        }
        unset($items);
        foreach ($shards as $sh => $rows) {
            file_put_contents("{$new}/{$sh}.json", json_encode($rows, JSON_UNESCAPED_SLASHES));
        }
        // oude map vervangen
        if (is_dir($dir)) {
            foreach (glob($dir . '/*.json') ?: [] as $old) {
                @unlink($old);
            }
            @rmdir($dir);
        }
        rename($new, $dir);
        file_put_contents($idx, json_encode(['count' => $count, 'built' => date('c')]));
        return true;
    }

    /**
     * Leest een groot JSON-object van de vorm {"id": {...}, "id2": {...}} record voor record,
     * zodat de hele feed nooit in één keer in het geheugen hoeft.
     */
    public static function streamRecords(string $file, callable $fn): void
    {
        $fh = fopen($file, 'rb');
        if (!$fh) {
            return;
        }
        $buf = '';
        $depth = 0;
        $inStr = false;
        $esc = false;
        $start = -1;
        while (!feof($fh)) {
            $chunk = fread($fh, 1 << 20);
            $base = strlen($buf);
            $buf .= $chunk;
            $len = strlen($buf);
            for ($i = $base; $i < $len; $i++) {
                $c = $buf[$i];
                if ($inStr) {
                    if ($esc) {
                        $esc = false;
                    } elseif ($c === '\\') {
                        $esc = true;
                    } elseif ($c === '"') {
                        $inStr = false;
                    } else {
                        // spring snel naar het volgende " of \
                        $skip = strcspn($buf, "\"\\", $i);
                        $i += max(0, $skip - 1);
                    }
                    continue;
                }
                if ($c === '"') {
                    $inStr = true;
                } elseif ($c === '{' || $c === '[') {
                    $depth++;
                    if ($depth === 2 && $c === '{') {
                        $start = $i;
                    }
                } elseif ($c === '}' || $c === ']') {
                    if ($depth === 2 && $start >= 0) {
                        $rec = json_decode(substr($buf, $start, $i - $start + 1), true);
                        if (is_array($rec)) {
                            $fn($rec);
                        }
                        $start = -1;
                    }
                    $depth--;
                }
            }
            // gooi verwerkte tekst weg
            $keep = $start >= 0 ? $start : $len;
            if ($keep > 0) {
                $buf = substr($buf, $keep);
                if ($start >= 0) {
                    $start = 0;
                }
            }
        }
        fclose($fh);
    }

    /** Kwetsbaarheden voor één WordPress-onderdeel. type = core|plugin|theme */
    public static function wpVulns(string $type, string $slug, string $version): ?array
    {
        if (!self::wordfence()) {
            return null; // geen database beschikbaar
        }
        $key = $type . ':' . strtolower($slug);
        $sh = self::shardOf($key);
        if (!isset(self::$shards[$sh])) {
            $f = self::dir() . "/wf/{$sh}.json";
            self::$shards[$sh] = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
        }
        $out = [];
        foreach (self::$shards[$sh][$key] ?? [] as [$from, $fi, $to, $ti, $title, $cvss, $cve, $patched]) {
            if (!self::inRange($version, $from, $fi, $to, $ti)) {
                continue;
            }
            $out[$title . $cve] = ['title' => $title, 'cvss' => $cvss, 'cve' => $cve, 'fixed' => $patched ? max(array_map([self::class, 'norm'], $patched)) : null];
        }
        $out = array_values($out);
        usort($out, fn($a, $b) => ($b['cvss'] ?? 0) <=> ($a['cvss'] ?? 0));
        return $out;
    }

    public static function inRange(string $v, string $from, bool $fi, string $to, bool $ti): bool
    {
        $v = self::norm($v);
        if ($from !== '*' && $from !== '') {
            $c = version_compare($v, self::norm($from));
            if ($c < 0 || ($c === 0 && !$fi)) {
                return false;
            }
        }
        if ($to !== '*' && $to !== '') {
            $c = version_compare($v, self::norm($to));
            if ($c > 0 || ($c === 0 && !$ti)) {
                return false;
            }
        }
        return true;
    }

    // ------------------------------------------------------------------ OSV (npm)

    /**
     * @param list<array{0:string,1:string}> $pkgs [npm-naam, versie]
     * @return array<string,array>|null "naam@versie" => lijst van ['id','cve','summary','severity','fixed']; null = OSV niet bereikbaar
     */
    public static function osv(array $pkgs): ?array
    {
        if (!$pkgs) {
            return [];
        }
        $pkgs = array_values($pkgs);
        $cacheKey = 'osv-' . md5(json_encode($pkgs));
        $f = self::dir() . '/' . $cacheKey . '.json';
        if (is_file($f) && filemtime($f) > time() - self::TTL) {
            return json_decode((string)file_get_contents($f), true) ?: [];
        }
        $names = array_map(fn($p) => $p[0] . '@' . self::norm($p[1]), $pkgs);
        $q = ['queries' => array_map(fn($p) => ['package' => ['name' => $p[0], 'ecosystem' => 'npm'], 'version' => self::norm($p[1])], $pkgs)];
        $r = self::http('https://api.osv.dev/v1/querybatch', json_encode($q), [], 20);
        $j = json_decode($r['body'], true);
        if ($r['status'] !== 200 || !isset($j['results'])) {
            return null;
        }
        $ids = [];
        foreach ($j['results'] as $i => $res) {
            foreach ($res['vulns'] ?? [] as $v) {
                $ids[$names[$i]][] = $v['id'];
            }
        }
        // details parallel ophalen
        $urls = [];
        foreach ($ids as $list) {
            foreach (array_slice($list, 0, 15) as $id) {
                $urls[] = 'https://api.osv.dev/v1/vulns/' . rawurlencode($id);
            }
        }
        $det = $urls ? Http::multi($urls, 'GET', 15, 400_000) : [];
        $out = [];
        foreach ($ids as $name => $list) {
            foreach (array_slice($list, 0, 15) as $id) {
                $d = json_decode($det['https://api.osv.dev/v1/vulns/' . rawurlencode($id)]['body'] ?? '', true) ?: [];
                $cve = null;
                foreach (array_merge([$id], $d['aliases'] ?? []) as $a) {
                    if (str_starts_with($a, 'CVE-')) {
                        $cve = $a;
                    }
                }
                $fixed = null;
                foreach ($d['affected'] ?? [] as $af) {
                    foreach ($af['ranges'] ?? [] as $rg) {
                        foreach ($rg['events'] ?? [] as $ev) {
                            if (isset($ev['fixed']) && ($fixed === null || self::lt($fixed, $ev['fixed']))) {
                                $fixed = $ev['fixed'];
                            }
                        }
                    }
                }
                $sev = $d['database_specific']['severity'] ?? null; // LOW/MODERATE/HIGH/CRITICAL
                $out[$name][] = ['id' => $id, 'cve' => $cve, 'summary' => $d['summary'] ?? ($d['details'] ?? ''), 'severity' => $sev, 'fixed' => $fixed];
            }
        }
        @file_put_contents($f, json_encode($out));
        return $out;
    }

    // ------------------------------------------------------------------ endoflife.date

    /** @return array{cycle:string,eol:mixed,latest:?string,supported:bool}|null */
    public static function eol(string $product, string $version): ?array
    {
        $j = self::cachedJson('eol-' . $product, 'https://endoflife.date/api/' . $product . '.json');
        if (!$j) {
            return null;
        }
        $v = self::norm($version);
        foreach ($j as $c) {
            $cycle = (string)($c['cycle'] ?? '');
            if ($cycle !== '' && ($v === $cycle || str_starts_with($v, $cycle . '.'))) {
                $eol = $c['eol'] ?? false;
                $supported = $eol === false || (is_string($eol) && strtotime($eol) > time());
                return ['cycle' => $cycle, 'eol' => $eol, 'latest' => $c['latest'] ?? null, 'supported' => $supported];
            }
        }
        return null;
    }

    /** Nieuwste versie van een product (eerste cyclus van endoflife.date). */
    public static function newest(string $product): ?string
    {
        $j = self::cachedJson('eol-' . $product, 'https://endoflife.date/api/' . $product . '.json');
        return $j[0]['latest'] ?? null;
    }

    // ------------------------------------------------------------------ WordPress.org

    public static function wpCoreLatest(): ?string
    {
        $j = self::cachedJson('wp-core', 'https://api.wordpress.org/core/version-check/1.7/');
        return $j['offers'][0]['current'] ?? null;
    }

    /** @return array<string,array{latest:?string,closed:bool,updated:?string,name:?string,found:bool}> */
    public static function wpPlugins(array $slugs, string $type = 'plugin'): array
    {
        $out = [];
        $todo = [];
        foreach ($slugs as $s) {
            $f = self::dir() . "/wporg-{$type}-" . preg_replace('/[^a-z0-9_-]/i', '_', $s) . '.json';
            if (is_file($f) && filemtime($f) > time() - self::TTL) {
                $out[$s] = json_decode((string)file_get_contents($f), true);
            } else {
                $todo[$s] = $type === 'plugin'
                    ? 'https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request[slug]=' . rawurlencode($s) . '&request[fields][sections]=0&request[fields][versions]=0'
                    : 'https://api.wordpress.org/themes/info/1.2/?action=theme_information&request[slug]=' . rawurlencode($s) . '&request[fields][sections]=0';
            }
        }
        if ($todo) {
            $res = Http::multi(array_values($todo), 'GET', 12, 300_000);
            foreach ($todo as $s => $u) {
                $r = $res[$u] ?? null;
                if (!$r || ($r['status'] !== 200 && $r['status'] !== 404)) {
                    continue; // api tijdelijk niet bereikbaar
                }
                $j = json_decode($r['body'], true) ?: [];
                $closed = ($j['error'] ?? '') === 'closed';
                $row = [
                    'found' => isset($j['version']) || $closed,
                    'latest' => $j['version'] ?? null,
                    'closed' => $closed,
                    'closed_reason' => $j['reason_text'] ?? ($j['reason'] ?? null),
                    'updated' => $j['last_updated'] ?? null,
                    'name' => isset($j['name']) ? html_entity_decode(strip_tags((string)$j['name'])) : null,
                ];
                @file_put_contents(self::dir() . "/wporg-{$type}-" . preg_replace('/[^a-z0-9_-]/i', '_', $s) . '.json', json_encode($row));
                $out[$s] = $row;
            }
        }
        return $out;
    }
}
