<?php
declare(strict_types=1);

namespace SiteTester;

use DOMDocument;
use DOMXPath;

/**
 * Voert SEO-, GEO- en security-checks uit op één URL.
 * Elke check levert een item op met status (good/warn/bad/info), bevinding en stappenplan.
 */
final class Checker
{
    private array $items = [];
    private array $meta = [];
    private string $url;
    private string $finalUrl = '';
    private string $host = '';
    private string $origin = '';
    private string $html = '';
    private array $headers = [];
    private ?DOMXPath $xp = null;
    private ?string $robotsTxt = null;
    private bool $isWp = false;

    public function __construct(string $url)
    {
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }
        $this->url = $url;
    }

    public function run(): array
    {
        $started = microtime(true);
        $chain = Http::follow($this->url);
        $page = end($chain);
        $this->finalUrl = $page['url'];
        $p = parse_url($this->finalUrl);
        $this->host = strtolower($p['host'] ?? '');
        $this->origin = ($p['scheme'] ?? 'https') . '://' . $this->host . (isset($p['port']) ? ':' . $p['port'] : '');
        $this->headers = $page['headers'];
        $this->html = $page['body'];

        $this->meta = [
            'input' => $this->url,
            'final_url' => $this->finalUrl,
            'host' => $this->host,
            'status' => $page['status'],
            'ip' => $page['ip'],
            'http_version' => $page['http_version'],
            'ttfb' => round($page['ttfb'], 3),
            'load_time' => round($page['time'], 3),
            'size' => $page['size'],
            'redirects' => array_map(fn($r) => ['url' => $r['url'], 'status' => $r['status']], $chain),
            'error' => $page['error'],
            'scanned_at' => date('c'),
        ];

        if ($page['error'] || $page['status'] === 0) {
            $this->add('seo', 'Bereikbaarheid', 'reachable', 'Website bereikbaar', 'bad', 'Kon de pagina niet ophalen: ' . ($page['error'] ?? 'onbekende fout'), [
                'Controleer of de domeinnaam goed is gespeld en of de site online is.',
                'Controleer DNS (A/AAAA-records) en of het SSL-certificaat geldig is.',
            ], 5);
            return $this->result($started);
        }

        $this->parse();
        $this->robotsTxt = $this->fetchRobots();

        $this->seoChecks($chain, $page);
        $this->geoChecks();
        $this->securityChecks($chain);

        return $this->result($started);
    }

    // ------------------------------------------------------------------ helpers

    private function add(string $cat, string $group, string $id, string $title, string $status, string $value, array $advice = [], float $weight = 1, $details = null): void
    {
        $this->items[] = compact('cat', 'group', 'id', 'title', 'status', 'value', 'advice', 'weight', 'details');
    }

    private function result(float $started): array
    {
        $scores = [];
        foreach (['seo', 'geo', 'sec'] as $cat) {
            $tot = 0;
            $got = 0;
            foreach ($this->items as $it) {
                if ($it['cat'] !== $cat || $it['status'] === 'info') {
                    continue;
                }
                $tot += $it['weight'];
                $got += $it['weight'] * ['good' => 1, 'warn' => 0.5, 'bad' => 0][$it['status']];
            }
            $scores[$cat] = $tot > 0 ? (int)round($got / $tot * 100) : null;
        }
        $this->meta['duration'] = round(microtime(true) - $started, 1);
        $this->meta['cms'] = $this->isWp ? 'WordPress' : ($this->meta['cms'] ?? null);
        return ['meta' => $this->meta, 'scores' => $scores, 'items' => $this->items];
    }

    private function parse(): void
    {
        if ($this->html === '') {
            return;
        }
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $html = $this->html;
        if (!preg_match('/<meta[^>]+charset/i', substr($html, 0, 4000))) {
            $html = '<meta charset="utf-8">' . $html;
        }
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_COMPACT);
        libxml_clear_errors();
        $this->xp = new DOMXPath($doc);

        $gen = $this->attr('//meta[@name="generator"]', 'content');
        if ($gen) {
            $this->meta['generator'] = $gen;
        }
        $this->isWp = (bool)preg_match('#/wp-(content|includes)/#', $this->html) || stripos((string)$gen, 'wordpress') !== false;
        if (!$this->isWp) {
            foreach (['Shopify' => 'cdn.shopify.com', 'Wix' => 'wixstatic.com', 'Joomla' => '/media/jui/', 'Drupal' => 'drupal-settings-json', 'Squarespace' => 'squarespace', 'Magento' => 'Magento_', 'Lightspeed' => 'webshopapp.com', 'Webflow' => 'webflow'] as $cms => $sig) {
                if (stripos($this->html, $sig) !== false) {
                    $this->meta['cms'] = $cms;
                    break;
                }
            }
        }
    }

    private function q(string $xpath): array
    {
        if (!$this->xp) {
            return [];
        }
        $r = $this->xp->query($xpath);
        return $r ? iterator_to_array($r) : [];
    }

    private function attr(string $xpath, string $attr): ?string
    {
        $n = $this->q($xpath)[0] ?? null;
        return $n ? trim((string)$n->getAttribute($attr)) : null;
    }

    private function text(\DOMNode $n): string
    {
        return trim(preg_replace('/\s+/u', ' ', $n->textContent));
    }

    private function header(string $name): ?string
    {
        $v = $this->headers[strtolower($name)] ?? null;
        return $v ? implode(', ', $v) : null;
    }

    private function len(string $s): int
    {
        return mb_strlen($s, 'UTF-8');
    }

    private function fetchRobots(): ?string
    {
        $r = Http::request($this->origin . '/robots.txt', 'GET', 10, 500_000);
        $ct = strtolower($r['headers']['content-type'][0] ?? '');
        if ($r['status'] === 200 && !str_contains($ct, 'html') && stripos($r['body'], '<html') === false) {
            return $r['body'];
        }
        return null;
    }

    /** Parse robots.txt in groepen: [ [agents=>[], rules=>[[allow|disallow, path]]] ] */
    private function robotsGroups(): array
    {
        $groups = [];
        $cur = null;
        $lastWasAgent = false;
        foreach (preg_split('/\r\n|\r|\n/', (string)$this->robotsTxt) as $line) {
            $line = trim(preg_replace('/#.*$/', '', $line));
            if ($line === '' || !str_contains($line, ':')) {
                continue;
            }
            [$k, $v] = array_map('trim', explode(':', $line, 2));
            $k = strtolower($k);
            if ($k === 'user-agent') {
                if (!$lastWasAgent || $cur === null) {
                    $groups[] = ['agents' => [], 'rules' => []];
                    $cur = count($groups) - 1;
                }
                $groups[$cur]['agents'][] = strtolower($v);
                $lastWasAgent = true;
            } elseif (in_array($k, ['allow', 'disallow'], true) && $cur !== null) {
                $groups[$cur]['rules'][] = [$k, $v];
                $lastWasAgent = false;
            } else {
                $lastWasAgent = false;
            }
        }
        return $groups;
    }

    /** Mag deze bot de homepage (/) crawlen? */
    private function robotsAllows(string $bot, string $path = '/'): array
    {
        $groups = $this->robotsGroups();
        $bot = strtolower($bot);
        $match = null;
        foreach ($groups as $g) {
            foreach ($g['agents'] as $a) {
                if ($a !== '*' && str_contains($bot, $a)) {
                    $match = $g;
                    break 2;
                }
            }
        }
        $specific = $match !== null;
        if (!$match) {
            foreach ($groups as $g) {
                if (in_array('*', $g['agents'], true)) {
                    $match = $g;
                    break;
                }
            }
        }
        if (!$match) {
            return [true, false];
        }
        $best = ['allow', ''];
        foreach ($match['rules'] as [$type, $rule]) {
            if ($rule === '' && $type === 'disallow') {
                continue;
            }
            $re = '#^' . str_replace(['\*', '\$'], ['.*', '$'], preg_quote($rule, '#')) . '#';
            if (preg_match($re, $path) && strlen($rule) >= strlen($best[1])) {
                if (strlen($rule) > strlen($best[1]) || $type === 'allow') {
                    $best = [$type, $rule];
                }
            }
        }
        return [$best[0] === 'allow', $specific];
    }

    // ------------------------------------------------------------------ SEO

    private function seoChecks(array $chain, array $page): void
    {
        $G = 'Basis';
        // Status
        if ($page['status'] === 200) {
            $this->add('seo', $G, 'status', 'HTTP-status homepage', 'good', '200 OK', [], 3);
        } else {
            $this->add('seo', $G, 'status', 'HTTP-status homepage', 'bad', "Status {$page['status']}", ['Zorg dat de homepage met status 200 antwoordt; controleer server- en CMS-instellingen.'], 3);
        }

        // Redirectketen
        $hops = count($chain) - 1;
        if ($hops <= 1) {
            $this->add('seo', $G, 'redirects', 'Redirects naar de homepage', 'good', $hops === 0 ? 'Geen redirect nodig' : '1 redirect: ' . $chain[0]['status'] . ' naar ' . $this->finalUrl, [], 1);
        } else {
            $this->add('seo', $G, 'redirects', 'Redirects naar de homepage', 'warn', "{$hops} redirects achter elkaar", [
                'Laat de ingevoerde URL in één stap (301) doorsturen naar de definitieve URL.',
                'Pas de redirectregels in .htaccess/nginx of de hostinginstellingen aan zodat http, www en non-www direct naar de juiste https-variant gaan.',
            ], 1, array_map(fn($r) => $r['status'] . ' ' . $r['url'], $chain));
        }
        foreach ($chain as $r) {
            if ($r['status'] === 302 || $r['status'] === 307) {
                $this->add('seo', $G, 'redirect302', 'Permanente redirects', 'warn', "Tijdelijke redirect ({$r['status']}) op {$r['url']}", [
                    'Gebruik een 301 (permanente) redirect in plaats van 302/307, zodat zoekmachines de waarde doorgeven aan de nieuwe URL.',
                ], 1);
                break;
            }
        }

        // www vs non-www
        $alt = str_starts_with($this->host, 'www.') ? substr($this->host, 4) : 'www.' . $this->host;
        $altChain = Http::follow('https://' . $alt . '/', 6, 'HEAD');
        $altEnd = end($altChain);
        $altHost = strtolower(parse_url($altEnd['url'], PHP_URL_HOST) ?? '');
        if ($altEnd['status'] === 0) {
            $this->add('seo', $G, 'www', 'www / zonder www', 'info', "{$alt} is niet bereikbaar (geen DNS of certificaat).", ['Overweeg ook ' . $alt . ' via DNS en certificaat te laten doorsturen, voor bezoekers die het intypen.'], 0);
        } elseif ($altHost === $this->host) {
            $this->add('seo', $G, 'www', 'www / zonder www', 'good', "{$alt} stuurt door naar {$this->host}", [], 1);
        } else {
            $this->add('seo', $G, 'www', 'www / zonder www', 'bad', "{$alt} en {$this->host} tonen allebei content (dubbele content)", [
                "Kies één hoofdvariant ({$this->host}).",
                "Stel een 301-redirect in van {$alt} naar {$this->host}.",
                'Zet de canonical tag op elke pagina naar de hoofdvariant.',
            ], 2);
        }

        // Soft 404
        $rnd = Http::request($this->origin . '/sitetester-' . bin2hex(random_bytes(4)), 'GET', 10, 100_000);
        if (in_array($rnd['status'], [404, 410], true)) {
            $this->add('seo', $G, 'soft404', 'Foutpagina geeft 404', 'good', 'Niet-bestaande pagina geeft ' . $rnd['status'], [], 1);
        } else {
            $this->add('seo', $G, 'soft404', 'Foutpagina geeft 404', 'warn', 'Niet-bestaande pagina geeft status ' . $rnd['status'] . ' (soft 404)', [
                'Laat niet-bestaande URL\'s status 404 teruggeven in plaats van 200 of een redirect naar de homepage.',
                'Maak een nuttige 404-pagina met zoekveld en links naar belangrijke pagina\'s.',
            ], 1);
        }

        if (!$this->xp) {
            return;
        }

        // ------------- Meta
        $G = 'Meta-gegevens';
        $titleNode = $this->q('//head/title')[0] ?? ($this->q('//title')[0] ?? null);
        $title = $titleNode ? $this->text($titleNode) : '';
        $tl = $this->len($title);
        $titles = count($this->q('//head/title'));
        if ($title === '') {
            $this->add('seo', $G, 'title', 'Paginatitel', 'bad', 'Geen <title> gevonden', [
                'Voeg een unieke <title> toe van 30 tot 60 tekens.',
                'Zet het belangrijkste zoekwoord vooraan en eindig met de merknaam, bijv. "Dienst in Plaats | Merk".',
            ], 3);
        } elseif ($tl < 30 || $tl > 60) {
            $this->add('seo', $G, 'title', 'Paginatitel', 'warn', "\"{$title}\" ({$tl} tekens)", [
                $tl < 30 ? 'De titel is kort: breid hem uit tot 30 tot 60 tekens met je belangrijkste zoekwoord en plaats.' : 'De titel is te lang en wordt in Google afgekapt: kort hem in tot maximaal 60 tekens.',
                'Zet het belangrijkste zoekwoord vooraan.',
            ], 3);
        } else {
            $this->add('seo', $G, 'title', 'Paginatitel', 'good', "\"{$title}\" ({$tl} tekens)", [], 3);
        }
        if ($titles > 1) {
            $this->add('seo', $G, 'title_multi', 'Eén title-tag', 'warn', "{$titles} <title>-tags gevonden", ['Verwijder dubbele <title>-tags; vaak zetten thema én SEO-plugin er allebei een.'], 1);
        }

        $desc = $this->attr('//meta[translate(@name,"DESCRIPTION","description")="description"]', 'content') ?? '';
        $dl = $this->len($desc);
        if ($desc === '') {
            $this->add('seo', $G, 'description', 'Meta description', 'bad', 'Geen meta description', [
                'Schrijf per pagina een unieke meta description van 120 tot 160 tekens.',
                'Beschrijf wat de bezoeker vindt, noem het zoekwoord en sluit af met een aansporing ("Vraag een offerte aan").',
                $this->isWp ? 'In WordPress: vul hem in via Yoast SEO / Rank Math onder de pagina-editor.' : 'Vul hem in via de SEO-instellingen van je CMS.',
            ], 2);
        } elseif ($dl < 70 || $dl > 160) {
            $this->add('seo', $G, 'description', 'Meta description', 'warn', "{$dl} tekens: \"{$desc}\"", [
                $dl < 70 ? 'Breid de description uit tot 120 tot 160 tekens.' : 'Kort de description in tot maximaal 160 tekens, anders wordt hij afgekapt.',
            ], 2);
        } else {
            $this->add('seo', $G, 'description', 'Meta description', 'good', "{$dl} tekens: \"{$desc}\"", [], 2);
        }

        $robotsMeta = strtolower(($this->attr('//meta[translate(@name,"ROBTS","robts")="robots"]', 'content') ?? '') . ' ' . ($this->header('x-robots-tag') ?? ''));
        if (str_contains($robotsMeta, 'noindex')) {
            $this->add('seo', $G, 'noindex', 'Indexeerbaar', 'bad', 'Pagina staat op noindex: ' . trim($robotsMeta), [
                'Verwijder "noindex" uit de meta robots tag en/of de X-Robots-Tag header.',
                $this->isWp ? 'In WordPress: Instellingen > Lezen > vink "Zoekmachines ontmoedigen" uit, en controleer de SEO-plugin per pagina.' : 'Controleer de SEO-instellingen van je CMS.',
            ], 5);
        } else {
            $this->add('seo', $G, 'noindex', 'Indexeerbaar', 'good', 'Geen noindex' . (trim($robotsMeta) ? ' (' . trim($robotsMeta) . ')' : ''), [], 5);
        }

        $canon = $this->attr('//link[translate(@rel,"CANONICAL","canonical")="canonical"]', 'href');
        if (!$canon) {
            $this->add('seo', $G, 'canonical', 'Canonical tag', 'warn', 'Geen canonical tag', [
                'Voeg <link rel="canonical" href="https://' . $this->host . '/"> toe in de <head>.',
                'Gebruik op elke pagina een absolute canonical naar de eigen, gewenste URL.',
            ], 1);
        } else {
            $abs = Http::absolute($canon, $this->finalUrl);
            $norm = fn($u) => rtrim(strtolower(preg_replace('/[?#].*$/', '', $u)), '/');
            if ($norm($abs) === $norm($this->finalUrl)) {
                $this->add('seo', $G, 'canonical', 'Canonical tag', 'good', $canon, [], 1);
            } else {
                $this->add('seo', $G, 'canonical', 'Canonical tag', 'warn', "Canonical wijst naar een andere URL: {$canon}", [
                    'Controleer of dit bewust is. De homepage hoort meestal naar zichzelf te verwijzen.',
                ], 1);
            }
        }

        $lang = $this->attr('//html', 'lang');
        $this->add('seo', $G, 'lang', 'Taal (html lang)', $lang ? 'good' : 'warn', $lang ?: 'Geen lang-attribuut', $lang ? [] : ['Zet <html lang="nl"> in de template, zodat zoekmachines en schermlezers de taal kennen.'], 1);

        $vp = $this->attr('//meta[@name="viewport"]', 'content');
        $this->add('seo', $G, 'viewport', 'Mobiele viewport', $vp ? 'good' : 'bad', $vp ?: 'Geen viewport meta tag', $vp ? [] : ['Voeg <meta name="viewport" content="width=device-width, initial-scale=1"> toe en zorg voor een responsive ontwerp.'], 2);

        $charset = $this->q('//meta[@charset]') || preg_match('/charset=/i', (string)$this->header('content-type'));
        $this->add('seo', $G, 'charset', 'Tekenset', $charset ? 'good' : 'warn', $charset ? 'Gedefinieerd' : 'Niet gedefinieerd', $charset ? [] : ['Voeg <meta charset="utf-8"> toe als eerste element in de <head>.'], 0.5);

        $fav = $this->q('//link[contains(translate(@rel,"ICON","icon"),"icon")]');
        $this->add('seo', $G, 'favicon', 'Favicon', $fav ? 'good' : 'warn', $fav ? 'Aanwezig' : 'Geen favicon-link', $fav ? [] : ['Voeg een favicon toe (minimaal 48x48 px); Google toont deze in de zoekresultaten.'], 0.5);

        $og = [];
        foreach (['og:title', 'og:description', 'og:image', 'og:url', 'og:type'] as $p) {
            if ($this->attr("//meta[@property=\"{$p}\"]", 'content')) {
                $og[] = $p;
            }
        }
        $missingOg = array_diff(['og:title', 'og:description', 'og:image'], $og);
        $this->add('seo', $G, 'opengraph', 'Open Graph (social delen)', $missingOg ? 'warn' : 'good', $og ? 'Aanwezig: ' . implode(', ', $og) : 'Geen Open Graph tags', $missingOg ? [
            'Voeg ontbrekende tags toe: ' . implode(', ', $missingOg) . '.',
            'Gebruik voor og:image een afbeelding van 1200x630 px.',
            $this->isWp ? 'Yoast SEO en Rank Math vullen deze automatisch; controleer of het tabblad "Social" is ingevuld.' : 'Veel CMS\'en hebben hier een social/SEO-instelling voor.',
        ] : [], 1);

        $hreflang = $this->q('//link[@hreflang]');
        if ($hreflang) {
            $this->add('seo', $G, 'hreflang', 'Hreflang', 'info', count($hreflang) . ' hreflang-links', [], 0);
        }

        // ------------- Inhoud
        $G = 'Inhoud en structuur';
        $h1s = array_map(fn($n) => $this->text($n), $this->q('//h1'));
        if (count($h1s) === 1 && $h1s[0] !== '') {
            $this->add('seo', $G, 'h1', 'H1-kop', 'good', '"' . $h1s[0] . '"', [], 2);
        } elseif (count($h1s) === 0) {
            $this->add('seo', $G, 'h1', 'H1-kop', 'bad', 'Geen H1 gevonden', [
                'Geef elke pagina precies één H1 die het onderwerp beschrijft, met het belangrijkste zoekwoord.',
                'Gebruik het logo niet als H1.',
            ], 2);
        } else {
            $this->add('seo', $G, 'h1', 'H1-kop', 'warn', count($h1s) . ' H1-koppen: ' . implode(' | ', array_slice($h1s, 0, 4)), [
                'Gebruik precies één H1 per pagina; maak van de overige H2 of H3.',
            ], 2);
        }

        $levels = [];
        foreach ($this->q('//h1|//h2|//h3|//h4|//h5|//h6') as $h) {
            $levels[] = ['l' => (int)substr($h->nodeName, 1), 't' => mb_substr($this->text($h), 0, 90)];
        }
        $skips = [];
        $prev = 0;
        foreach ($levels as $h) {
            if ($prev && $h['l'] > $prev + 1) {
                $skips[] = "H{$prev} naar H{$h['l']} (\"{$h['t']}\")";
            }
            $prev = $h['l'];
        }
        $h2 = count(array_filter($levels, fn($h) => $h['l'] === 2));
        if ($h2 === 0) {
            $this->add('seo', $G, 'headings', 'Kopstructuur', 'warn', 'Geen H2-koppen', ['Deel de tekst op met H2-tussenkoppen die de subonderwerpen beschrijven.'], 1, $levels);
        } elseif ($skips) {
            $this->add('seo', $G, 'headings', 'Kopstructuur', 'warn', count($skips) . ' sprong(en) in de kopvolgorde', ['Gebruik koppen in volgorde (H1 > H2 > H3) zonder niveaus over te slaan; kies koppen op betekenis, niet op lettergrootte.'], 1, array_merge($skips, ['---'], array_map(fn($h) => "H{$h['l']}: {$h['t']}", $levels)));
        } else {
            $this->add('seo', $G, 'headings', 'Kopstructuur', 'good', count($levels) . ' koppen, logische volgorde', [], 1, array_map(fn($h) => "H{$h['l']}: {$h['t']}", $levels));
        }

        // Tekst
        $bodyText = $this->visibleText();
        $words = $bodyText === '' ? 0 : count(preg_split('/\s+/u', $bodyText));
        $this->meta['words'] = $words;
        if ($words >= 300) {
            $this->add('seo', $G, 'words', 'Hoeveelheid tekst', 'good', "{$words} woorden", [], 2);
        } else {
            $this->add('seo', $G, 'words', 'Hoeveelheid tekst', $words < 150 ? 'bad' : 'warn', "{$words} woorden in de HTML", [
                'Zorg voor minimaal 300 woorden unieke, nuttige tekst op de homepage.',
                'Beschrijf wie je bent, wat je aanbiedt, voor wie, waar (plaats/regio) en waarom men voor jou kiest.',
                'Let op: tekst die pas via JavaScript wordt geladen telt voor veel crawlers niet mee.',
            ], 2);
        }
        $ratio = strlen($this->html) ? round(strlen($bodyText) / strlen($this->html) * 100, 1) : 0;
        $this->add('seo', $G, 'ratio', 'Verhouding tekst/code', $ratio >= 10 ? 'good' : 'info', "{$ratio}% van de HTML is zichtbare tekst", $ratio >= 10 ? [] : ['Lage verhouding is niet direct een probleem, maar wijst vaak op veel inline code of builder-markup. Minder inline CSS/JS maakt de pagina sneller.'], 0);

        // Afbeeldingen
        $imgs = $this->q('//img');
        $noAlt = [];
        foreach ($imgs as $img) {
            if (!$img->hasAttribute('alt')) {
                $src = $img->getAttribute('src') ?: $img->getAttribute('data-src');
                $noAlt[] = basename(parse_url($src, PHP_URL_PATH) ?: $src);
            }
        }
        if (!$imgs) {
            $this->add('seo', $G, 'alt', 'Alt-teksten afbeeldingen', 'info', 'Geen <img>-afbeeldingen in de HTML', [], 0);
        } elseif (!$noAlt) {
            $this->add('seo', $G, 'alt', 'Alt-teksten afbeeldingen', 'good', count($imgs) . ' afbeeldingen, allemaal met alt-attribuut', [], 1);
        } else {
            $this->add('seo', $G, 'alt', 'Alt-teksten afbeeldingen', count($noAlt) / count($imgs) > 0.3 ? 'bad' : 'warn', count($noAlt) . ' van ' . count($imgs) . ' afbeeldingen zonder alt', [
                'Geef elke inhoudelijke afbeelding een korte, beschrijvende alt-tekst (wat staat erop, eventueel met zoekwoord).',
                'Gebruik alt="" alleen voor puur decoratieve afbeeldingen.',
                $this->isWp ? 'In WordPress: Media > Bibliotheek > afbeelding > "Alternatieve tekst". Let op: bestaande blokken nemen dat niet altijd over.' : 'Pas de alt-teksten aan in je CMS of template.',
            ], 1, array_slice($noAlt, 0, 30));
        }

        // Links
        $internal = [];
        $external = 0;
        $emptyAnchor = 0;
        foreach ($this->q('//a[@href]') as $a) {
            $href = trim($a->getAttribute('href'));
            if ($href === '' || preg_match('#^(mailto:|tel:|javascript:|\#)#i', $href)) {
                continue;
            }
            $abs = Http::absolute($href, $this->finalUrl);
            $h = strtolower(parse_url($abs, PHP_URL_HOST) ?? '');
            $txt = $this->text($a) . $a->getAttribute('aria-label') . $a->getAttribute('title');
            if (trim($txt) === '') {
                foreach ($a->getElementsByTagName('img') as $im) {
                    $txt .= $im->getAttribute('alt');
                }
                if (trim($txt) === '') {
                    $emptyAnchor++;
                }
            }
            if ($h === $this->host || $h === 'www.' . $this->host || 'www.' . $h === $this->host) {
                $internal[preg_replace('/#.*$/', '', $abs)] = true;
            } else {
                $external++;
            }
        }
        $this->meta['internal_links'] = count($internal);
        $this->meta['external_links'] = $external;
        $this->add('seo', $G, 'links', 'Interne links', count($internal) >= 5 ? 'good' : 'warn', count($internal) . ' unieke interne links, ' . $external . ' externe', count($internal) >= 5 ? [] : [
            'Link vanaf de homepage naar je belangrijkste pagina\'s (diensten, producten, contact) met beschrijvende linkteksten.',
        ], 1);
        if ($emptyAnchor) {
            $this->add('seo', $G, 'anchors', 'Linkteksten', 'warn', "{$emptyAnchor} link(s) zonder tekst", [
                'Geef elke link een beschrijvende tekst, of bij icoonlinks een aria-label (bijv. aria-label="Facebook").',
            ], 0.5);
        }

        // Gebroken links (steekproef)
        $sample = array_slice(array_keys($internal), 0, 25);
        if ($sample) {
            $res = Http::multi($sample, 'GET', 12, 50_000);
            $broken = [];
            foreach ($res as $u => $r) {
                if ($r['status'] >= 400 || $r['status'] === 0) {
                    $broken[] = ($r['status'] ?: 'fout') . ' ' . $u;
                }
            }
            $this->add('seo', $G, 'broken', 'Gebroken interne links', $broken ? 'bad' : 'good', $broken ? count($broken) . ' van ' . count($sample) . ' gecontroleerde links werken niet' : count($sample) . ' interne links gecontroleerd, allemaal in orde', $broken ? [
                'Pas de links aan naar de juiste pagina of verwijder ze.',
                'Is de pagina verhuisd? Zet dan een 301-redirect van de oude naar de nieuwe URL.',
            ] : [], 2, $broken);
        }

        // ------------- Techniek
        $G = 'Techniek en snelheid';
        $ttfb = $page['ttfb'];
        $this->add('seo', $G, 'ttfb', 'Server-reactietijd (TTFB)', $ttfb < 0.6 ? 'good' : ($ttfb < 1.5 ? 'warn' : 'bad'), round($ttfb * 1000) . ' ms (gemeten vanaf deze computer)', $ttfb < 0.6 ? [] : [
            'Zet paginacaching aan (bijv. WP Rocket, LiteSpeed Cache of de cache van je hosting).',
            'Controleer of de hosting snel genoeg is en een recente PHP-versie gebruikt.',
            'Overweeg een CDN zoals Cloudflare.',
        ], 1);
        $kb = round(strlen($this->html) / 1024);
        $this->add('seo', $G, 'htmlsize', 'HTML-grootte', $kb < 150 ? 'good' : ($kb < 400 ? 'warn' : 'bad'), "{$kb} KB (onverpakt)", $kb < 150 ? [] : ['Verminder inline CSS/JS en overbodige builder-markup; laad scripts als losse, cachebare bestanden.'], 0.5);
        $enc = $this->header('content-encoding');
        $this->add('seo', $G, 'compression', 'Compressie (gzip/brotli)', $enc ? 'good' : 'warn', $enc ?: 'Geen compressie', $enc ? [] : ['Zet gzip of brotli aan op de server (bij Apache: mod_deflate; bij nginx: gzip on;). Veel hosts hebben hiervoor een schakelaar.'], 1);
        $hv = $page['http_version'];
        $this->add('seo', $G, 'http2', 'HTTP/2 of HTTP/3', in_array($hv, ['2', '3'], true) ? 'good' : 'warn', $hv ? "HTTP/{$hv}" : 'Onbekend', in_array($hv, ['2', '3'], true) ? [] : ['Vraag je hostingpartij om HTTP/2 (of HTTP/3) aan te zetten; dit maakt laden van veel bestanden sneller.'], 0.5);

        // robots.txt & sitemap
        $G = 'Crawlen en indexeren';
        if ($this->robotsTxt === null) {
            $this->add('seo', $G, 'robots', 'robots.txt', 'warn', 'Geen robots.txt gevonden', [
                'Maak een robots.txt in de hoofdmap met minimaal:' . "\nUser-agent: *\nAllow: /\nSitemap: https://{$this->host}/sitemap.xml",
            ], 1);
        } else {
            [$ok] = $this->robotsAllows('Googlebot');
            $this->add('seo', $G, 'robots', 'robots.txt', $ok ? 'good' : 'bad', $ok ? 'Aanwezig; Googlebot mag de homepage crawlen' : 'robots.txt blokkeert Googlebot voor de homepage', $ok ? [] : ['Verwijder "Disallow: /" voor User-agent * of Googlebot in robots.txt.'], $ok ? 1 : 5, mb_substr($this->robotsTxt, 0, 3000));
        }
        $sitemaps = [];
        if ($this->robotsTxt && preg_match_all('/^\s*sitemap:\s*(\S+)/mi', $this->robotsTxt, $m)) {
            $sitemaps = $m[1];
        }
        $smUrl = $sitemaps[0] ?? null;
        $candidates = $smUrl ? [$smUrl] : [$this->origin . '/sitemap.xml', $this->origin . '/sitemap_index.xml', $this->origin . '/wp-sitemap.xml'];
        $found = null;
        foreach ($candidates as $c) {
            $r = Http::request($c, 'GET', 15, 3_000_000);
            if ($r['status'] === 200 && preg_match('/<(urlset|sitemapindex)/i', $r['body'])) {
                $found = [$c, $r['body']];
                break;
            }
        }
        if ($found) {
            $count = preg_match_all('/<loc>/i', $found[1]);
            $isIndex = stripos($found[1], '<sitemapindex') !== false;
            preg_match_all('/<lastmod>([^<]+)</i', $found[1], $lm);
            $last = $lm[1] ? max(array_map('strtotime', $lm[1])) : null;
            $this->meta['sitemap_lastmod'] = $last ? date('Y-m-d', $last) : null;
            $adv = [];
            $st = 'good';
            if (!$sitemaps) {
                $st = 'warn';
                $adv[] = "Verwijs in robots.txt naar de sitemap: Sitemap: {$found[0]}";
            }
            $adv[] = 'Meld de sitemap aan in Google Search Console én Bing Webmaster Tools.';
            $this->add('seo', $G, 'sitemap', 'XML-sitemap', $st, $found[0] . ' (' . ($isIndex ? "index met {$count} sitemaps" : "{$count} URL's") . ')' . ($last ? ', laatst gewijzigd ' . date('d-m-Y', $last) : ''), $st === 'good' ? [] : $adv, 2);
        } else {
            $this->add('seo', $G, 'sitemap', 'XML-sitemap', 'bad', 'Geen XML-sitemap gevonden', [
                $this->isWp ? 'WordPress maakt standaard /wp-sitemap.xml; Yoast/Rank Math maken /sitemap_index.xml. Controleer of die aan staat.' : 'Laat je CMS een XML-sitemap genereren of maak er een met een sitemap-generator.',
                'Voeg de regel "Sitemap: https://' . $this->host . '/sitemap.xml" toe aan robots.txt.',
                'Meld de sitemap aan in Google Search Console en Bing Webmaster Tools.',
            ], 2);
        }
    }

    private function visibleText(): string
    {
        if (!$this->xp) {
            return '';
        }
        $body = $this->q('//body')[0] ?? null;
        if (!$body) {
            return '';
        }
        $clone = $body->cloneNode(true);
        $doc = new DOMDocument();
        $doc->appendChild($doc->importNode($clone, true));
        $xp = new DOMXPath($doc);
        foreach (iterator_to_array($xp->query('//script|//style|//noscript|//template|//svg|//iframe')) as $n) {
            $n->parentNode->removeChild($n);
        }
        return trim(preg_replace('/\s+/u', ' ', $doc->textContent));
    }

    // ------------------------------------------------------------------ GEO

    private const AI_BOTS = [
        // naam => [eigenaar, soort]
        'OAI-SearchBot' => ['OpenAI', 'zoeken'],
        'ChatGPT-User' => ['OpenAI', 'zoeken'],
        'GPTBot' => ['OpenAI', 'training'],
        'Claude-SearchBot' => ['Anthropic', 'zoeken'],
        'Claude-User' => ['Anthropic', 'zoeken'],
        'ClaudeBot' => ['Anthropic', 'training'],
        'PerplexityBot' => ['Perplexity', 'zoeken'],
        'Perplexity-User' => ['Perplexity', 'zoeken'],
        'Google-Extended' => ['Google Gemini', 'training'],
        'Bingbot' => ['Microsoft Bing / Copilot', 'zoeken'],
        'Applebot-Extended' => ['Apple Intelligence', 'training'],
        'CCBot' => ['Common Crawl', 'training'],
        'meta-externalagent' => ['Meta AI', 'training'],
    ];

    private function geoChecks(): void
    {
        $G = 'AI-crawlers';
        $blockedSearch = [];
        $blockedTrain = [];
        $rows = [];
        foreach (self::AI_BOTS as $bot => [$owner, $kind]) {
            [$ok, $specific] = $this->robotsTxt === null ? [true, false] : $this->robotsAllows($bot);
            $rows[] = ($ok ? 'toegestaan' : 'GEBLOKKEERD') . " - {$bot} ({$owner}, {$kind})" . ($specific ? ' [eigen regel]' : '');
            if (!$ok) {
                $kind === 'zoeken' ? $blockedSearch[] = $bot : $blockedTrain[] = $bot;
            }
        }
        if ($blockedSearch) {
            $this->add('geo', $G, 'aibots_search', 'AI-zoekbots toegestaan', 'bad', 'Geblokkeerd: ' . implode(', ', $blockedSearch), [
                'Deze bots halen pagina\'s op om in AI-antwoorden (ChatGPT, Claude, Perplexity, Copilot) naar je te verwijzen. Blokkeren betekent: niet genoemd worden.',
                'Haal de Disallow-regels voor deze bots weg uit robots.txt, of voeg toe:' . "\nUser-agent: OAI-SearchBot\nAllow: /",
                'Controleer ook firewall/Cloudflare-instellingen ("Block AI bots") die dit los van robots.txt kunnen blokkeren.',
            ], 3, $rows);
        } else {
            $this->add('geo', $G, 'aibots_search', 'AI-zoekbots toegestaan', 'good', 'robots.txt laat de AI-zoekbots toe', [
                'Let op: een firewall of Cloudflare-instelling kan bots alsnog blokkeren; dat is van buitenaf niet altijd te zien.',
            ], 3, $rows);
        }
        $this->add('geo', $G, 'aibots_train', 'AI-trainingsbots', 'info', $blockedTrain ? 'Geblokkeerd: ' . implode(', ', $blockedTrain) : 'Geen trainingsbots geblokkeerd', [
            'Dit is een eigen keuze: trainingsbots (GPTBot, ClaudeBot, Google-Extended, CCBot) gebruiken content om modellen te trainen. Blokkeren beperkt dat, maar kan de bekendheid van je merk in AI-modellen op termijn verkleinen.',
        ], 0, $rows);

        // Cloudflare/bot-protectie test: vraag homepage op met GPTBot UA
        $botUa = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; OAI-SearchBot/1.0; +https://openai.com/searchbot';
        $r = Http::request($this->finalUrl, 'GET', 15, 300_000, $botUa);
        if ($r['status'] === 200) {
            $this->add('geo', $G, 'botaccess', 'Toegang met AI-bot user-agent', 'good', 'Homepage geeft 200 aan een AI-zoekbot', [], 2);
        } else {
            $this->add('geo', $G, 'botaccess', 'Toegang met AI-bot user-agent', 'bad', 'Homepage geeft status ' . ($r['status'] ?: 'fout') . ' aan een AI-zoekbot', [
                'De server, firewall of Cloudflare weigert AI-bots. Kijk in Cloudflare bij Security > Bots / "AI Scrapers and Crawlers" of in je beveiligingsplugin (Wordfence e.d.).',
                'Sta in elk geval OAI-SearchBot, ChatGPT-User, Claude-SearchBot, PerplexityBot en Bingbot toe.',
            ], 2);
        }

        // llms.txt
        $G = 'AI-leesbaarheid';
        $l = Http::request($this->origin . '/llms.txt', 'GET', 10, 500_000);
        $lct = strtolower($l['headers']['content-type'][0] ?? '');
        if ($l['status'] === 200 && !str_contains($lct, 'html') && trim($l['body']) !== '') {
            $hasH1 = (bool)preg_match('/^#\s+\S/m', $l['body']);
            $links = preg_match_all('/\]\((https?:[^)]+)\)/', $l['body']);
            $this->add('geo', $G, 'llms', 'llms.txt', $hasH1 ? 'good' : 'warn', 'Aanwezig (' . strlen($l['body']) . ' bytes, ' . $links . ' links)' . ($hasH1 ? '' : ', maar zonder # titel'), $hasH1 ? [] : ['Begin llms.txt met "# Bedrijfsnaam", dan een samenvatting met ">" en daarna kopjes met links naar je belangrijkste pagina\'s.'], 1);
        } else {
            $this->add('geo', $G, 'llms', 'llms.txt', 'warn', 'Geen /llms.txt', [
                'Maak een bestand /llms.txt (Markdown) in de hoofdmap. Het is een nog niet officiële, maar groeiende standaard die AI-tools een samenvatting en een kaart van je site geeft.',
                "Opbouw:\n# Bedrijfsnaam\n> Eén of twee zinnen: wat doe je, voor wie, waar.\n\n## Diensten\n- [Dienst A](https://{$this->host}/dienst-a): korte omschrijving\n\n## Contact\n- [Contact](https://{$this->host}/contact): adres, telefoon, openingstijden",
                $this->isWp ? 'In WordPress kan dit met een plugin (bijv. "Website LLMs.txt") of door het bestand via FTP in de hoofdmap te zetten.' : 'Upload het bestand via FTP of je hostingpaneel naar de hoofdmap.',
            ], 1);
        }

        // Structured data
        $G = 'Gestructureerde data';
        $types = [];
        $errors = 0;
        $org = null;
        foreach ($this->xp ? $this->q('//script[@type="application/ld+json"]') : [] as $s) {
            $json = json_decode(trim($s->textContent), true);
            if ($json === null) {
                $errors++;
                continue;
            }
            $this->collectTypes($json, $types, $org);
        }
        $micro = $this->xp ? count($this->q('//*[@itemtype]')) : 0;
        $types = array_unique($types);
        $this->meta['schema_types'] = array_values($types);
        if (!$types && !$micro) {
            $this->add('geo', $G, 'schema', 'Schema.org (JSON-LD)', 'bad', 'Geen gestructureerde data gevonden', [
                'Voeg JSON-LD toe met minimaal Organization of LocalBusiness (naam, logo, adres, telefoon, openingstijden, sameAs-links naar social media) en WebSite.',
                $this->isWp ? 'Yoast SEO / Rank Math voegen Organization en WebSite toe na het invullen van de "Organisatie"-gegevens; voor LocalBusiness is Yoast Local SEO of Rank Math Local nodig.' : 'Gebruik een schema-generator (bijv. technicalseo.com/tools/schema-markup-generator) en plak de code in de <head>.',
                'Test het resultaat met https://search.google.com/test/rich-results en https://validator.schema.org.',
            ], 3);
        } else {
            $this->add('geo', $G, 'schema', 'Schema.org (JSON-LD)', $errors ? 'warn' : 'good', ($types ? 'Types: ' . implode(', ', array_slice($types, 0, 15)) : '') . ($micro ? " (+{$micro} microdata-elementen)" : '') . ($errors ? ", {$errors} ongeldig JSON-LD-blok" : ''), $errors ? ['Herstel het ongeldige JSON-LD-blok; test met https://validator.schema.org.'] : [], 3);
        }
        $bizTypes = array_filter($types, fn($t) => preg_match('/Organization|LocalBusiness|Store|Shop|Service|Corporation|Restaurant|Dentist|Attorney|Electrician|Plumber|ProfessionalService|AutoRepair|HomeAndConstruction|Person/i', $t));
        if (!$bizTypes) {
            $this->add('geo', $G, 'org', 'Bedrijfsgegevens (Organization/LocalBusiness)', 'warn', 'Geen Organization- of LocalBusiness-schema', [
                'Beschrijf je bedrijf in JSON-LD: @type LocalBusiness (of specifieker, bijv. ElectronicsStore), name, url, logo, telephone, email, address, geo, openingHoursSpecification, sameAs.',
                'AI-assistenten gebruiken dit om feiten (adres, telefoon, openingstijden) correct te noemen.',
            ], 2);
        } else {
            $missing = [];
            foreach (['name', 'url', 'logo', 'telephone', 'address', 'sameAs'] as $f) {
                if (!$org || empty($org[$f])) {
                    $missing[] = $f;
                }
            }
            $this->add('geo', $G, 'org', 'Bedrijfsgegevens (Organization/LocalBusiness)', count($missing) > 2 ? 'warn' : 'good', implode(', ', $bizTypes) . ($missing ? '; ontbreekt: ' . implode(', ', $missing) : '; volledig'), $missing ? ['Vul in het Organization/LocalBusiness-schema aan: ' . implode(', ', $missing) . '.'] : [], 2);
        }
        $hasFaq = (bool)array_filter($types, fn($t) => in_array($t, ['FAQPage', 'QAPage', 'HowTo'], true));
        $questions = $this->xp ? count(array_filter($this->q('//h2|//h3|//summary|//dt'), fn($n) => str_ends_with($this->text($n), '?'))) : 0;
        $this->add('geo', $G, 'faq', 'Vraag-en-antwoord-content', ($hasFaq || $questions >= 3) ? 'good' : 'warn', ($hasFaq ? 'FAQ-schema aanwezig. ' : '') . "{$questions} koppen geformuleerd als vraag", ($hasFaq || $questions >= 3) ? [] : [
            'AI-antwoorden citeren graag pagina\'s die concrete vragen beantwoorden. Voeg een FAQ-blok toe met echte klantvragen als H2/H3 en een kort, feitelijk antwoord direct eronder.',
            'Markeer het blok met FAQPage-schema.',
        ], 1);
        $hasBreadcrumb = in_array('BreadcrumbList', $types, true);
        $this->add('geo', $G, 'website', 'WebSite-schema', in_array('WebSite', $types, true) ? 'good' : 'info', in_array('WebSite', $types, true) ? 'Aanwezig' : 'Niet aanwezig', in_array('WebSite', $types, true) ? [] : ['Voeg WebSite-schema toe met name en url; dit helpt zoekmachines je merknaam te herkennen.'], 0);

        // Content zonder JS
        $G = 'Inhoud voor AI';
        $words = $this->meta['words'] ?? 0;
        $spa = $this->xp && preg_match('#<div id="(root|app|__next|__nuxt)"[^>]*>\s*</div>#i', $this->html);
        if ($spa || $words < 100) {
            $this->add('geo', $G, 'nojs', 'Inhoud leesbaar zonder JavaScript', 'bad', $spa ? 'De pagina lijkt een JavaScript-app met een lege HTML-schil' : "Slechts {$words} woorden in de HTML", [
                'De meeste AI-crawlers voeren geen JavaScript uit. Zorg dat de belangrijkste tekst al in de HTML staat (server-side rendering of pre-rendering).',
            ], 3);
        } else {
            $this->add('geo', $G, 'nojs', 'Inhoud leesbaar zonder JavaScript', 'good', "{$words} woorden direct in de HTML", [], 3);
        }

        $text = $this->visibleText();
        $phone = (bool)preg_match('/(\+31|0031|\b0)[\s\-]?[1-9](?:[\s\-]?\d){8}\b/', $text) || ($this->xp && $this->q('//a[starts-with(@href,"tel:")]'));
        $mail = (bool)preg_match('/[\w.+-]+@[\w-]+\.[\w.]+/', $text) || ($this->xp && $this->q('//a[starts-with(@href,"mailto:")]'));
        $addr = (bool)preg_match('/\b\d{4}\s?[A-Z]{2}\b/', $text);
        $found = array_keys(array_filter(['telefoon' => $phone, 'e-mail' => $mail, 'postcode/adres' => $addr]));
        $this->add('geo', $G, 'nap', 'Contactgegevens zichtbaar (NAW)', count($found) >= 2 ? 'good' : 'warn', $found ? 'Gevonden: ' . implode(', ', $found) : 'Geen contactgegevens in de tekst gevonden', count($found) >= 2 ? [] : [
            'Zet naam, adres, telefoon en e-mail als tekst op de site (bijv. in de footer), identiek aan je Google Bedrijfsprofiel.',
            'Consistente NAW-gegevens helpen zowel lokale SEO als AI-assistenten.',
        ], 1);

        $about = false;
        foreach ($this->xp ? $this->q('//a[@href]') : [] as $a) {
            if (preg_match('/over[\s-]?(ons|mij)|about|wie[\s-]zijn|ons[\s-]team/i', $a->getAttribute('href') . ' ' . $this->text($a))) {
                $about = true;
                break;
            }
        }
        $this->add('geo', $G, 'about', 'Over ons / expertise', $about ? 'good' : 'warn', $about ? 'Link naar "over ons" gevonden' : 'Geen "over ons"-pagina gelinkt', $about ? [] : [
            'Maak een "Over ons"-pagina met wie er achter het bedrijf zit, ervaring, certificeringen en sinds wanneer. Dit versterkt vertrouwen (E-E-A-T) voor Google en AI.',
        ], 1);

        $mod = $this->attr('//meta[@property="article:modified_time"]', 'content') ?? null;
        if (!$mod && preg_match('/"dateModified"\s*:\s*"([^"]+)"/', $this->html, $mm)) {
            $mod = $mm[1];
        }
        $mod = $mod ?: ($this->meta['sitemap_lastmod'] ?? null);
        if ($mod && strtotime($mod)) {
            $age = (int)floor((time() - strtotime($mod)) / 86400);
            $this->add('geo', $G, 'fresh', 'Actualiteit', $age < 365 ? 'good' : 'warn', 'Laatst bijgewerkt: ' . date('d-m-Y', strtotime($mod)) . " ({$age} dagen geleden)", $age < 365 ? [] : ['Werk belangrijke pagina\'s regelmatig bij (prijzen, aanbod, jaartallen). AI-zoekmachines geven de voorkeur aan actuele bronnen.'], 1);
        } else {
            $this->add('geo', $G, 'fresh', 'Actualiteit', 'info', 'Geen wijzigingsdatum gevonden', ['Voeg dateModified toe aan het schema of article:modified_time, zodat crawlers zien dat de inhoud actueel is.'], 0);
        }

        $this->add('geo', 'Zichtbaarheid', 'bing', 'Bing Webmaster Tools & IndexNow', 'info', 'Niet van buitenaf te controleren', [
            'ChatGPT Search en Microsoft Copilot gebruiken de Bing-index. Meld de site aan bij Bing Webmaster Tools (importeren uit Google Search Console kan in één klik).',
            'Zet IndexNow aan (bijv. via de Yoast/Rank Math-instelling of de IndexNow-plugin) zodat wijzigingen direct worden doorgegeven.',
            'Controleer je Google Bedrijfsprofiel: AI-assistenten gebruiken die gegevens voor lokale vragen.',
        ], 0);
    }

    private function collectTypes($json, array &$types, ?array &$org): void
    {
        if (!is_array($json)) {
            return;
        }
        if (isset($json['@type'])) {
            foreach ((array)$json['@type'] as $t) {
                if (is_string($t)) {
                    $types[] = $t;
                    if (!$org && preg_match('/Organization|LocalBusiness|Store|Corporation|ProfessionalService/i', $t)) {
                        $org = $json;
                    }
                }
            }
        }
        foreach ($json as $k => $v) {
            if (is_array($v)) {
                $this->collectTypes($v, $types, $org);
            }
        }
    }

    // ------------------------------------------------------------------ Security

    private function securityChecks(array $chain): void
    {
        $G = 'HTTPS en certificaat';
        $https = str_starts_with($this->finalUrl, 'https://');
        $this->add('sec', $G, 'https', 'HTTPS', $https ? 'good' : 'bad', $https ? 'Site draait op HTTPS' : 'Site draait niet op HTTPS', $https ? [] : ['Installeer een (gratis) Let\'s Encrypt-certificaat via je hostingpaneel en stuur alle http-verkeer door naar https.'], 5);

        $h = Http::request('http://' . $this->host . '/', 'GET', 10, 50_000);
        $loc = $h['headers']['location'][0] ?? '';
        if (in_array($h['status'], [301, 308], true) && str_starts_with(strtolower($loc), 'https://')) {
            $this->add('sec', $G, 'http_redirect', 'HTTP stuurt door naar HTTPS', 'good', "http:// geeft {$h['status']} naar {$loc}", [], 2);
        } elseif (in_array($h['status'], [302, 307], true) && str_starts_with(strtolower($loc), 'https://')) {
            $this->add('sec', $G, 'http_redirect', 'HTTP stuurt door naar HTTPS', 'warn', "http:// stuurt tijdelijk ({$h['status']}) door", ['Maak er een permanente 301-redirect van.'], 2);
        } elseif ($h['status'] === 0) {
            $this->add('sec', $G, 'http_redirect', 'HTTP stuurt door naar HTTPS', 'info', 'Poort 80 niet bereikbaar', [], 0);
        } else {
            $this->add('sec', $G, 'http_redirect', 'HTTP stuurt door naar HTTPS', 'bad', "http:// geeft status {$h['status']} zonder doorsturen naar https", [
                'Stuur alle http-verkeer met 301 door naar https. Apache (.htaccess):' . "\nRewriteEngine On\nRewriteCond %{HTTPS} off\nRewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]",
                'Veel hostingpanelen (DirectAdmin, Plesk, cPanel) hebben hiervoor een vinkje "Forceer HTTPS".',
            ], 3);
        }

        if ($https) {
            $tls = Http::tls($this->host);
            if ($tls['error'] ?? null) {
                $this->add('sec', $G, 'cert', 'SSL-certificaat', 'bad', $tls['error'], ['Controleer de certificaatinstallatie bij je hostingpartij.'], 3);
            } else {
                $days = (int)floor(($tls['valid_to'] - time()) / 86400);
                $nameOk = false;
                foreach ($tls['san'] as $s) {
                    if ($s === $this->host || (str_starts_with($s, '*.') && str_ends_with($this->host, substr($s, 1)))) {
                        $nameOk = true;
                    }
                }
                $st = !$nameOk || $days < 0 ? 'bad' : ($days < 14 ? 'warn' : 'good');
                $this->add('sec', $G, 'cert', 'SSL-certificaat', $st, "Uitgegeven door {$tls['issuer']}, geldig tot " . date('d-m-Y', $tls['valid_to']) . " (nog {$days} dagen)" . ($nameOk ? '' : ', naam komt NIET overeen'), $st === 'good' ? [] : ['Vernieuw het certificaat of zet automatische verlenging aan (Let\'s Encrypt doet dit standaard elke 60 tot 90 dagen).'], 3, ['SAN: ' . implode(', ', array_slice($tls['san'], 0, 10))]);
                $proto = $tls['protocol'] ?? '';
                $this->add('sec', $G, 'tls', 'TLS-versie', in_array($proto, ['TLSv1.3', 'TLSv1.2'], true) ? 'good' : 'warn', ($proto ?: 'onbekend') . ($tls['cipher'] ? " ({$tls['cipher']})" : ''), in_array($proto, ['TLSv1.3'], true) ? [] : ['Zet TLS 1.3 aan en schakel TLS 1.0/1.1 uit. Volledige test: https://www.ssllabs.com/ssltest/analyze.html?d=' . $this->host], 1);
            }
            // mixed content
            $mixed = [];
            foreach ($this->xp ? $this->q('//script[@src]|//img[@src]|//iframe[@src]|//video[@src]|//audio[@src]|//source[@src]|//link[@rel="stylesheet"][@href]') : [] as $n) {
                $u = trim($n->getAttribute('src') ?: $n->getAttribute('href'));
                if (stripos($u, 'http://') === 0) {
                    $mixed[] = $u;
                }
            }
            $mixed = array_values(array_unique($mixed));
            $this->add('sec', $G, 'mixed', 'Mixed content', $mixed ? 'warn' : 'good', $mixed ? count($mixed) . ' bron(nen) via onveilig http://' : 'Geen http://-bronnen gevonden', $mixed ? ['Vervang http:// door https:// in de genoemde URL\'s (bij WordPress: plugin "Better Search Replace").'] : [], 1, array_slice($mixed, 0, 20));
        }

        // Headers
        $G = 'Security headers';
        $hsts = $this->header('strict-transport-security');
        if ($hsts) {
            preg_match('/max-age=(\d+)/i', $hsts, $m);
            $age = (int)($m[1] ?? 0);
            $this->add('sec', $G, 'hsts', 'Strict-Transport-Security (HSTS)', $age >= 15552000 ? 'good' : 'warn', $hsts, $age >= 15552000 ? [] : ['Verhoog max-age naar minimaal 31536000 (1 jaar).'], 2);
        } else {
            $this->add('sec', $G, 'hsts', 'Strict-Transport-Security (HSTS)', 'bad', 'Ontbreekt', [
                'Dwingt browsers om altijd HTTPS te gebruiken. Begin voorzichtig en verhoog daarna:',
                "Apache (.htaccess):\nHeader always set Strict-Transport-Security \"max-age=31536000; includeSubDomains\"",
                "nginx:\nadd_header Strict-Transport-Security \"max-age=31536000; includeSubDomains\" always;",
                'Gebruik je Cloudflare? Zet HSTS aan onder SSL/TLS > Edge Certificates.',
            ], 2);
        }
        $csp = $this->header('content-security-policy');
        if ($csp) {
            $weak = str_contains($csp, "'unsafe-inline'") && str_contains($csp, 'script-src') || str_contains($csp, "'unsafe-eval'");
            $this->add('sec', $G, 'csp', 'Content-Security-Policy', $weak ? 'warn' : 'good', mb_substr($csp, 0, 200) . (mb_strlen($csp) > 200 ? '...' : ''), $weak ? ['De CSP staat unsafe-inline/unsafe-eval toe voor scripts; vervang die waar mogelijk door nonces of hashes.'] : [], 2);
        } else {
            $this->add('sec', $G, 'csp', 'Content-Security-Policy', 'bad', 'Ontbreekt', [
                'Een CSP beperkt waar scripts vandaan mogen komen en verkleint de impact van XSS.',
                'Start in rapportagemodus zodat er niets breekt:' . "\nHeader always set Content-Security-Policy-Report-Only \"default-src 'self'; script-src 'self' 'unsafe-inline' https:; style-src 'self' 'unsafe-inline' https:; img-src 'self' data: https:; frame-ancestors 'self'; upgrade-insecure-requests\"",
                'Bekijk een week de console/rapportages, voeg benodigde domeinen (Google Analytics, fonts, chat-widgets) toe en zet hem daarna om naar Content-Security-Policy.',
                $this->isWp ? 'In WordPress kan dit ook met de plugin "Headers Security Advanced & HSTS WP".' : '',
            ], 2);
        }
        $xfo = $this->header('x-frame-options');
        $fa = $csp && str_contains($csp, 'frame-ancestors');
        $this->add('sec', $G, 'xfo', 'Clickjacking-bescherming', ($xfo || $fa) ? 'good' : 'bad', $xfo ? "X-Frame-Options: {$xfo}" : ($fa ? 'Via CSP frame-ancestors' : 'Ontbreekt'), ($xfo || $fa) ? [] : [
            "Voeg toe (Apache):\nHeader always set X-Frame-Options \"SAMEORIGIN\"",
            "nginx:\nadd_header X-Frame-Options \"SAMEORIGIN\" always;",
        ], 1.5);
        $xcto = $this->header('x-content-type-options');
        $this->add('sec', $G, 'xcto', 'X-Content-Type-Options', $xcto && stripos($xcto, 'nosniff') !== false ? 'good' : 'bad', $xcto ?: 'Ontbreekt', $xcto ? [] : ["Voeg toe:\nHeader always set X-Content-Type-Options \"nosniff\""], 1);
        $rp = $this->header('referrer-policy');
        $this->add('sec', $G, 'referrer', 'Referrer-Policy', $rp ? 'good' : 'warn', $rp ?: 'Ontbreekt', $rp ? [] : ["Voeg toe:\nHeader always set Referrer-Policy \"strict-origin-when-cross-origin\""], 1);
        $pp = $this->header('permissions-policy');
        $this->add('sec', $G, 'permissions', 'Permissions-Policy', $pp ? 'good' : 'warn', $pp ? mb_substr($pp, 0, 150) : 'Ontbreekt', $pp ? [] : ["Voeg toe (pas aan als je deze functies wel gebruikt):\nHeader always set Permissions-Policy \"camera=(), microphone=(), geolocation=()\""], 0.5);

        // Info disclosure
        $G = 'Informatielekken';
        $leaks = [];
        foreach (['server', 'x-powered-by', 'x-aspnet-version', 'x-generator'] as $hn) {
            $v = $this->header($hn);
            if ($v && preg_match('/\d/', $v)) {
                $leaks[] = "{$hn}: {$v}";
            }
        }
        if (!empty($this->meta['generator']) && preg_match('/\d/', $this->meta['generator'])) {
            $leaks[] = 'meta generator: ' . $this->meta['generator'];
        }
        if ($this->isWp && preg_match_all('#\?ver=(\d+\.\d+(?:\.\d+)?)#', $this->html, $vm)) {
            // niet als lek tellen: plugins gebruiken eigen versies
        }
        $this->add('sec', $G, 'versions', 'Softwareversies verborgen', $leaks ? 'warn' : 'good', $leaks ? implode('; ', $leaks) : 'Geen versienummers in headers', $leaks ? [
            'Verberg versienummers: aanvallers zoeken gericht op kwetsbare versies.',
            'PHP: zet expose_php = Off (php.ini of hostingpaneel). Apache: ServerTokens Prod en ServerSignature Off. nginx: server_tokens off;',
            $this->isWp ? 'WordPress: verwijder de generator-tag (bijv. via een security-plugin of remove_action(\'wp_head\', \'wp_generator\');).' : '',
        ] : [], 1);

        // Cookies
        $cookies = $this->headers['set-cookie'] ?? [];
        if ($cookies) {
            $bad = [];
            foreach ($cookies as $c) {
                $name = explode('=', $c, 2)[0];
                $miss = [];
                if (stripos($c, 'secure') === false) {
                    $miss[] = 'Secure';
                }
                if (stripos($c, 'httponly') === false) {
                    $miss[] = 'HttpOnly';
                }
                if (stripos($c, 'samesite') === false) {
                    $miss[] = 'SameSite';
                }
                if ($miss) {
                    $bad[] = "{$name}: mist " . implode(', ', $miss);
                }
            }
            $this->add('sec', $G, 'cookies', 'Cookie-vlaggen', $bad ? 'warn' : 'good', count($cookies) . ' cookie(s) gezet' . ($bad ? ', ' . count($bad) . ' zonder alle vlaggen' : ', allemaal veilig'), $bad ? ['Zet cookies met Secure; HttpOnly; SameSite=Lax. In PHP: session.cookie_secure=1, session.cookie_httponly=1, session.cookie_samesite=Lax.'] : [], 1, $bad);
        }

        // security.txt
        $st = Http::request($this->origin . '/.well-known/security.txt', 'GET', 10, 50_000);
        $ok = $st['status'] === 200 && stripos($st['body'], 'contact:') !== false;
        $this->add('sec', $G, 'securitytxt', 'security.txt', $ok ? 'good' : 'warn', $ok ? 'Aanwezig' : 'Geen /.well-known/security.txt', $ok ? [] : [
            'Maak /.well-known/security.txt zodat onderzoekers kwetsbaarheden kunnen melden:' . "\nContact: mailto:security@{$this->host}\nExpires: " . date('Y', strtotime('+1 year')) . "-12-31T23:00:00.000Z\nPreferred-Languages: nl, en",
            'Genereer hem eventueel met https://securitytxt.org.',
        ], 0.5);

        // Gevoelige bestanden
        $G = 'Blootgestelde bestanden';
        $probes = [
            '/.git/HEAD' => fn($b) => str_starts_with(trim($b), 'ref:') || preg_match('/^[0-9a-f]{40}$/', trim($b)),
            '/.env' => fn($b) => (bool)preg_match('/^(APP_|DB_|MAIL_|AWS_|SECRET|[A-Z_]+=)/m', $b) && stripos($b, '<html') === false,
            '/.DS_Store' => fn($b) => str_contains(substr($b, 0, 16), 'Bud1'),
            '/phpinfo.php' => fn($b) => str_contains($b, 'phpinfo()') || str_contains($b, 'PHP Version'),
            '/info.php' => fn($b) => str_contains($b, 'PHP Version'),
            '/server-status' => fn($b) => str_contains($b, 'Apache Server Status'),
            '/backup.zip' => fn($b) => str_starts_with($b, "PK\x03\x04"),
            '/wp-config.php.bak' => fn($b) => str_contains($b, 'DB_PASSWORD'),
            '/.vscode/sftp.json' => fn($b) => str_contains($b, '"host"'),
            '/composer.json' => fn($b) => str_contains($b, '"require"'),
        ];
        $res = Http::multi(array_map(fn($p) => $this->origin . $p, array_keys($probes)), 'GET', 10, 20_000);
        $exposed = [];
        foreach ($probes as $p => $fn) {
            $r = $res[$this->origin . $p] ?? null;
            if ($r && $r['status'] === 200 && $fn($r['body'])) {
                $exposed[] = $p;
            }
        }
        $this->add('sec', $G, 'exposed', 'Gevoelige bestanden afgeschermd', $exposed ? 'bad' : 'good', $exposed ? 'Publiek bereikbaar: ' . implode(', ', $exposed) : count($probes) . ' bekende gevoelige paden gecontroleerd, niets gevonden', $exposed ? [
            'Verwijder deze bestanden van de webserver of blokkeer ze direct.',
            "Apache (.htaccess):\n<FilesMatch \"^\\.(git|env|DS_Store)|composer\\.(json|lock)$\">\n  Require all denied\n</FilesMatch>\nRedirectMatch 404 /\\.git",
            'Heb je een .git of .env publiek gehad? Beschouw wachtwoorden en API-sleutels als gelekt en vervang ze.',
        ] : [], 4, $exposed);

        // Directory listing
        $dirs = $this->isWp ? ['/wp-content/uploads/', '/wp-content/plugins/'] : ['/images/', '/uploads/', '/assets/'];
        $dl = Http::multi(array_map(fn($d) => $this->origin . $d, $dirs), 'GET', 10, 50_000);
        $listing = [];
        foreach ($dl as $u => $r) {
            if ($r['status'] === 200 && preg_match('/<title>Index of|Directory listing for/i', $r['body'])) {
                $listing[] = $u;
            }
        }
        $this->add('sec', $G, 'dirlisting', 'Directory listing uit', $listing ? 'bad' : 'good', $listing ? 'Mappen zijn doorzoekbaar: ' . implode(', ', $listing) : 'Geen open mapoverzichten gevonden', $listing ? ["Zet directory listing uit. Apache (.htaccess):\nOptions -Indexes"] : [], 1.5);

        // WordPress-specifiek
        if ($this->isWp) {
            $G = 'WordPress';
            $wp = Http::multi([
                $this->origin . '/xmlrpc.php',
                $this->origin . '/wp-json/wp/v2/users',
                $this->origin . '/?author=1',
                $this->origin . '/readme.html',
                $this->origin . '/wp-login.php',
            ], 'GET', 10, 100_000);
            $x = $wp[$this->origin . '/xmlrpc.php'];
            $xmlOn = in_array($x['status'], [200, 405], true) && stripos($x['body'], 'XML-RPC server accepts POST') !== false || $x['status'] === 405;
            $this->add('sec', $G, 'xmlrpc', 'XML-RPC uitgeschakeld', $xmlOn ? 'warn' : 'good', $xmlOn ? '/xmlrpc.php is actief' : 'Niet bereikbaar', $xmlOn ? [
                'XML-RPC wordt misbruikt voor wachtwoord-aanvallen. Gebruik je de WordPress-app of Jetpack niet? Blokkeer het dan.',
                "Apache (.htaccess):\n<Files xmlrpc.php>\n  Require all denied\n</Files>",
                'Of via een plugin zoals "Disable XML-RPC" of de instelling in Wordfence / Solid Security.',
            ] : [], 1);
            $u = $wp[$this->origin . '/wp-json/wp/v2/users'];
            $users = [];
            if ($u['status'] === 200) {
                $j = json_decode($u['body'], true);
                if (is_array($j)) {
                    foreach ($j as $row) {
                        if (isset($row['slug'])) {
                            $users[] = $row['slug'];
                        }
                    }
                }
            }
            $a = $wp[$this->origin . '/?author=1'];
            $authorEnum = $a['status'] === 200 && preg_match('#/author/([^/]+)/#', $a['final'], $am);
            if ($authorEnum) {
                $users[] = $am[1];
            }
            $users = array_unique($users);
            $this->add('sec', $G, 'userenum', 'Gebruikersnamen afgeschermd', $users ? 'warn' : 'good', $users ? 'Gebruikersnamen op te vragen: ' . implode(', ', array_slice($users, 0, 5)) : 'Niet op te vragen via REST API of ?author=', $users ? [
                'Aanvallers gebruiken deze namen voor inlogpogingen. Schakel de users-endpoint uit voor niet-ingelogde bezoekers en blokkeer ?author=-scans (Wordfence, Solid Security of All-In-One Security kunnen dit).',
                'Zorg dat de weergavenaam afwijkt van de inlognaam.',
            ] : [], 1);
            $rd = $wp[$this->origin . '/readme.html'];
            if ($rd['status'] === 200 && stripos($rd['body'], 'wordpress') !== false) {
                $this->add('sec', $G, 'readme', 'readme.html verwijderd', 'warn', '/readme.html is bereikbaar', ['Verwijder /readme.html (en /license.txt); ze verraden dat het WordPress is.'], 0.5);
            }
            $lg = $wp[$this->origin . '/wp-login.php'];
            $this->add('sec', $G, 'login', 'Inlogpagina beschermd', 'info', $lg['status'] === 200 ? '/wp-login.php is publiek bereikbaar' : "/wp-login.php geeft {$lg['status']}", [
                'Zet tweestapsverificatie aan voor alle beheerders (bijv. Wordfence Login Security of WP 2FA).',
                'Beperk inlogpogingen (Limit Login Attempts Reloaded) of verplaats de inlog-URL (WPS Hide Login).',
                'Houd WordPress-core, thema\'s en plugins automatisch up-to-date en verwijder ongebruikte plugins.',
            ], 0);
        }

        // Verouderde jQuery
        if (preg_match('#jquery(?:\.min)?\.js\?ver=(\d+\.\d+\.\d+)|jquery[-.](\d+\.\d+\.\d+)(?:\.min)?\.js#i', $this->html, $jm)) {
            $v = $jm[1] ?: $jm[2];
            $old = version_compare($v, '3.5.0', '<');
            $this->add('sec', 'Software', 'jquery', 'jQuery-versie', $old ? 'warn' : 'good', "jQuery {$v}", $old ? ['jQuery-versies onder 3.5 hebben bekende XSS-kwetsbaarheden. Werk bij naar de nieuwste 3.x of verwijder jQuery als het niet nodig is.'] : [], 1);
        }
        $ext = 0;
        $noSri = 0;
        foreach ($this->xp ? $this->q('//script[@src]') : [] as $s) {
            $h = strtolower(parse_url(Http::absolute($s->getAttribute('src'), $this->finalUrl), PHP_URL_HOST) ?? '');
            if ($h && $h !== $this->host) {
                $ext++;
                if (!$s->hasAttribute('integrity')) {
                    $noSri++;
                }
            }
        }
        if ($ext) {
            $this->add('sec', 'Software', 'thirdparty', 'Scripts van derden', 'info', "{$ext} externe script(s), {$noSri} zonder integrity-hash (SRI)", ['Elk extern script heeft volledige toegang tot je pagina. Houd de lijst kort en gebruik bij vaste CDN-bestanden een integrity-attribuut.'], 0);
        }
    }
}
