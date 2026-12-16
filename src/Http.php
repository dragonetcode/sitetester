<?php
declare(strict_types=1);

namespace SiteTester;

/**
 * Kleine HTTP-client op basis van cURL. Volgt redirects handmatig zodat de
 * hele keten (http -> https, www -> non-www) zichtbaar is.
 */
final class Http
{
    public const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36 SiteTester/1.0';

    /** @return array{url:string,status:int,headers:array<string,string[]>,body:string,time:float,ttfb:float,size:int,error:?string,ip:?string,http_version:?string} */
    public static function request(string $url, string $method = 'GET', int $timeout = 20, int $maxBytes = 5_000_000, ?string $ua = null): array
    {
        $headers = [];
        $ch = curl_init($url);
        $body = '';
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_NOBODY => $method === 'HEAD',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => $ua ?? self::UA,
            CURLOPT_ENCODING => '', // accepteer gzip/br en pak automatisch uit
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', 'Accept-Language: nl-NL,nl;q=0.9,en;q=0.8'],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                $len = strlen($line);
                if (preg_match('#^HTTP/\S+\s+\d+#', $line)) {
                    $headers = []; // nieuwe response (bijv. na 100 Continue)
                } elseif (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $headers[strtolower(trim($k))][] = trim($v);
                }
                return $len;
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, $maxBytes): int {
                $body .= $chunk;
                return strlen($body) > $maxBytes ? 0 : strlen($chunk);
            },
        ]);
        curl_exec($ch);
        $err = curl_errno($ch) ? curl_error($ch) : null;
        if ($err !== null && strlen($body) > $maxBytes) {
            $err = null; // bewust afgekapt
        }
        $info = curl_getinfo($ch);
        curl_close($ch);

        $ver = match ($info['http_version'] ?? 0) {
            CURL_HTTP_VERSION_1_0 => '1.0',
            CURL_HTTP_VERSION_1_1 => '1.1',
            CURL_HTTP_VERSION_2_0 => '2',
            (defined('CURL_HTTP_VERSION_3') ? CURL_HTTP_VERSION_3 : -99) => '3',
            default => null,
        };

        return [
            'url' => $url,
            'status' => (int)($info['http_code'] ?? 0),
            'headers' => $headers,
            'body' => $body,
            'time' => (float)($info['total_time'] ?? 0),
            'ttfb' => (float)($info['starttransfer_time'] ?? 0),
            'size' => (int)($info['size_download'] ?? strlen($body)),
            'error' => $err,
            'ip' => $info['primary_ip'] ?? null,
            'http_version' => $ver,
        ];
    }

    /**
     * Volgt redirects en geeft de keten terug. Laatste element is de eindpagina.
     * @return array<int,array>
     */
    public static function follow(string $url, int $max = 10, string $method = 'GET'): array
    {
        $chain = [];
        for ($i = 0; $i < $max; $i++) {
            $r = self::request($url, $method);
            $chain[] = $r;
            $loc = $r['headers']['location'][0] ?? null;
            if ($r['status'] >= 300 && $r['status'] < 400 && $loc) {
                $url = self::absolute($loc, $url);
                continue;
            }
            break;
        }
        return $chain;
    }

    /** Parallel GET/HEAD voor een lijst URL's. @return array<string,array{status:int,error:?string,body:string,headers:array}> */
    public static function multi(array $urls, string $method = 'GET', int $timeout = 12, int $maxBytes = 200_000): array
    {
        $mh = curl_multi_init();
        $handles = [];
        $bodies = [];
        $hdrs = [];
        foreach (array_unique($urls) as $u) {
            $ch = curl_init($u);
            $bodies[$u] = '';
            $hdrs[$u] = [];
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_NOBODY => $method === 'HEAD',
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_USERAGENT => self::UA,
                CURLOPT_ENCODING => '',
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$hdrs, $u): int {
                    if (preg_match('#^HTTP/#', $line)) {
                        $hdrs[$u] = [];
                    } elseif (str_contains($line, ':')) {
                        [$k, $v] = explode(':', $line, 2);
                        $hdrs[$u][strtolower(trim($k))][] = trim($v);
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$bodies, $u, $maxBytes): int {
                    $bodies[$u] .= $chunk;
                    return strlen($bodies[$u]) > $maxBytes ? 0 : strlen($chunk);
                },
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$u] = $ch;
        }
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running && $status === CURLM_OK);

        $out = [];
        foreach ($handles as $u => $ch) {
            $err = curl_errno($ch) ? curl_error($ch) : null;
            if ($err !== null && strlen($bodies[$u]) > $maxBytes) {
                $err = null;
            }
            $out[$u] = [
                'status' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
                'final' => (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL),
                'error' => $err,
                'body' => $bodies[$u],
                'headers' => $hdrs[$u],
            ];
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $out;
    }

    /** TLS-certificaat en protocol ophalen. */
    public static function tls(string $host, int $port = 443): array
    {
        $ctx = stream_context_create(['ssl' => [
            'capture_peer_cert' => true,
            'verify_peer' => false,
            'verify_peer_name' => false,
            'SNI_enabled' => true,
            'peer_name' => $host,
        ]]);
        $fp = @stream_socket_client("ssl://{$host}:{$port}", $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            return ['error' => $errstr ?: 'Geen TLS-verbinding mogelijk'];
        }
        $params = stream_context_get_params($fp);
        $meta = stream_get_meta_data($fp);
        fclose($fp);
        $cert = $params['options']['ssl']['peer_certificate'] ?? null;
        $parsed = $cert ? openssl_x509_parse($cert) : null;
        if (!$parsed) {
            return ['error' => 'Certificaat niet leesbaar', 'protocol' => $meta['crypto']['protocol'] ?? null];
        }
        $san = [];
        if (!empty($parsed['extensions']['subjectAltName'])) {
            foreach (explode(',', $parsed['extensions']['subjectAltName']) as $p) {
                $san[] = trim(str_replace('DNS:', '', $p));
            }
        }
        return [
            'error' => null,
            'protocol' => $meta['crypto']['protocol'] ?? null,
            'cipher' => $meta['crypto']['cipher_name'] ?? null,
            'subject' => $parsed['subject']['CN'] ?? null,
            'issuer' => $parsed['issuer']['O'] ?? ($parsed['issuer']['CN'] ?? null),
            'valid_from' => $parsed['validFrom_time_t'] ?? null,
            'valid_to' => $parsed['validTo_time_t'] ?? null,
            'san' => $san,
        ];
    }

    public static function absolute(string $href, string $base): string
    {
        $href = trim($href);
        if ($href === '') {
            return $base;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $href)) {
            return $href;
        }
        $b = parse_url($base);
        $scheme = $b['scheme'] ?? 'https';
        $host = $b['host'] ?? '';
        $port = isset($b['port']) ? ':' . $b['port'] : '';
        if (str_starts_with($href, '//')) {
            return $scheme . ':' . $href;
        }
        if (str_starts_with($href, '#')) {
            return preg_replace('/#.*$/', '', $base) . $href;
        }
        if (str_starts_with($href, '?')) {
            return preg_replace('/[?#].*$/', '', $base) . $href;
        }
        if (str_starts_with($href, '/')) {
            $path = $href;
        } else {
            $dir = preg_replace('#/[^/]*$#', '/', $b['path'] ?? '/');
            $path = $dir . $href;
        }
        // normaliseer ./ en ../
        $parts = [];
        $q = '';
        if (($pos = strpos($path, '?')) !== false) {
            $q = substr($path, $pos);
            $path = substr($path, 0, $pos);
        }
        foreach (explode('/', $path) as $seg) {
            if ($seg === '..') {
                array_pop($parts);
            } elseif ($seg !== '.') {
                $parts[] = $seg;
            }
        }
        $path = implode('/', $parts);
        if (!str_starts_with($path, '/')) {
            $path = '/' . $path;
        }
        return "{$scheme}://{$host}{$port}{$path}{$q}";
    }
}
