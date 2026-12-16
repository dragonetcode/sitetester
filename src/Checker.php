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
    private ?string $plugin = null;   // Yoast SEO, Rank Math, ...
    private ?string $builder = null;  // Elementor, Divi, Gutenberg, ...
    private array $socials = [];
    private ?string $phone = null;
    private ?string $email = null;
    private ?string $siteName = null;
    private ?string $logo = null;
    private string $server = '';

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
        $h = $this->html;
        if (stripos($h, 'yoast') !== false) {
            $this->plugin = 'Yoast SEO';
        } elseif (stripos($h, 'rank-math') !== false || stripos($h, 'rank math') !== false) {
            $this->plugin = 'Rank Math';
        } elseif (stripos($h, 'aioseo') !== false) {
            $this->plugin = 'All in One SEO';
        } elseif (stripos($h, 'seopress') !== false) {
            $this->plugin = 'SEOPress';
        }
        if (stripos($h, 'elementor') !== false) {
            $this->builder = 'Elementor';
        } elseif (str_contains($h, 'et_pb_')) {
            $this->builder = 'Divi';
        } elseif (str_contains($h, 'vc_row') || str_contains($h, 'wpb_')) {
            $this->builder = 'WPBakery';
        } elseif ($this->isWp && str_contains($h, 'wp-block-')) {
            $this->builder = 'Gutenberg';
        }
        $this->meta['seo_plugin'] = $this->plugin;
        $this->meta['builder'] = $this->builder;
        $this->server = strtolower((string)$this->header('server'));

        foreach ($this->q('//a[@href]') as $a) {
            $href = trim($a->getAttribute('href'));
            if (!$this->phone && stripos($href, 'tel:') === 0) {
                $this->phone = preg_replace('/[^\d+]/', '', substr($href, 4));
            } elseif (!$this->email && stripos($href, 'mailto:') === 0) {
                $this->email = strtok(substr($href, 7), '?');
            } elseif (preg_match('#^https?://(www\.)?(facebook|instagram|linkedin|youtube|x|twitter|tiktok|pinterest|vimeo)\.com/[^?\#]+#i', $href, $m)
                && !preg_match('#/(sharer|share|intent|dialog)#i', $href)) {
                $this->socials[rtrim($m[0], '/')] = true;
            }
        }
        $this->socials = array_keys($this->socials);
        $this->siteName = $this->attr('//meta[@property="og:site_name"]', 'content') ?: null;
        if (!$this->siteName) {
            $t = $this->q('//title')[0] ?? null;
            $parts = $t ? preg_split('/\s[|\-–—]\s/u', $this->text($t)) : [];
            $this->siteName = $parts ? trim(end($parts)) : $this->host;
        }
        foreach ($this->q('//img') as $img) {
            $sig = strtolower($img->getAttribute('class') . ' ' . $img->getAttribute('src') . ' ' . $img->getAttribute('alt'));
            if (str_contains($sig, 'logo')) {
                $this->logo = Http::absolute($img->getAttribute('src') ?: $img->getAttribute('data-src'), $this->finalUrl);
                break;
            }
        }
    }

    // ------------------------------------------------------------------ advieshulpjes

    /** Kies de juiste instructie voor het CMS/de SEO-plugin van de site. */
    private function cms(array $opt): string
    {
        $key = match (true) {
            $this->plugin === 'Yoast SEO' && isset($opt['yoast']) => 'yoast',
            $this->plugin === 'Rank Math' && isset($opt['rankmath']) => 'rankmath',
            $this->isWp && isset($opt['wp']) => 'wp',
            default => 'other',
        };
        return $opt[$key] ?? ($opt['other'] ?? '');
    }

    /** Hoe open je de homepage in de editor van deze site? */
    private function editHome(bool $builder = true): string
    {
        if (!$this->isWp) {
            return 'Open de homepage in de editor van je CMS of in het templatebestand.';
        }
        $b = !$builder ? ($this->builder && $this->builder !== 'Gutenberg' ? ' in de gewone WordPress-editor (niet via ' . $this->builder . ')' : '') : match ($this->builder) {
            'Elementor' => ' en klik op "Bewerken met Elementor"',
            'Divi' => ' en klik op "Enable Visual Builder"',
            'WPBakery' => ' en open de WPBakery-editor',
            default => '',
        };
        return 'Ga in WordPress naar Pagina\'s, open de pagina die als homepage is ingesteld (zie Instellingen > Lezen)' . $b . '.';
    }

    private const FIELD_NL = ['name' => 'bedrijfsnaam', 'url' => 'website-URL', 'logo' => 'logo', 'telephone' => 'telefoonnummer', 'email' => 'e-mailadres', 'address' => 'adres', 'sameAs' => 'links naar social-media-profielen (sameAs)'];

    /** Postcode + plaats uit de zichtbare tekst, als die er staat. */
    private function postal(): array
    {
        if (preg_match('/\b(\d{4}\s?[A-Z]{2})\s+([A-Z][a-zà-ÿ\'\-]+(?:[\s\-][A-Z][a-zà-ÿ]+)?)/u', $this->visibleText(), $m)) {
            return [$m[1], $m[2]];
        }
        return ['VUL-IN', 'VUL-IN'];
    }

    /** Stappen om ontbrekende organisatievelden in te vullen, per CMS. */
    private function orgWhere(array $missing): array
    {
        $steps = [];
        $soc = $this->socials ? ' Gevonden op je site: ' . implode(', ', $this->socials) . '.' : '';
        $contact = array_values(array_intersect($missing, ['telephone', 'email', 'address']));
        if ($this->plugin === 'Yoast SEO') {
            if (array_intersect($missing, ['name', 'logo'])) {
                $steps[] = 'Waar (naam/logo): Yoast SEO > Instellingen > Site-weergave > kies "Organisatie" en vul de organisatienaam en het logo in (minimaal 112x112 px).';
            }
            if (in_array('sameAs', $missing, true)) {
                $steps[] = 'Waar (social media): Yoast SEO > Instellingen > Site-weergave > "Andere profielen": vul de URL\'s van je Facebook-, Instagram-, LinkedIn- en YouTube-pagina in.' . $soc;
            }
            if ($contact) {
                $steps[] = 'Waar (' . implode(', ', array_map(fn($f) => self::FIELD_NL[$f], $contact)) . '): de gratis Yoast-versie heeft hier geen velden voor. Kies Yoast Local SEO (betaald), of voeg het gratis toe met de plugin WPCode: Code Snippets > + Snippet toevoegen > "Aangepaste PHP-code" > plak onderstaande code > zet op Actief. Dit vult de bestaande Yoast-organisatie aan, zonder dubbel schema:';
                $steps[] = $this->yoastFilter($contact);
            }
        } elseif ($this->plugin === 'Rank Math') {
            $steps[] = 'Waar: Rank Math > Dashboard > Modules > zet "Local SEO & Knowledge Graph" aan. Ga daarna naar Rank Math > Titels & Meta > Lokale SEO, kies "Organisatie" en vul naam, logo, e-mail, telefoon, adres en eventueel openingstijden in.';
            if (in_array('sameAs', $missing, true)) {
                $steps[] = 'Social media (sameAs): Rank Math > Titels & Meta > Social Meta, en/of het veld voor social profielen in Lokale SEO.' . $soc;
            }
        } elseif ($this->isWp) {
            $steps[] = 'Waar: installeer Yoast SEO of Rank Math (gratis) en vul daar de organisatiegegevens in. Of plak onderstaand blok met de gratis plugin WPCode (Code Snippets > + Snippet toevoegen > HTML-snippet > Locatie: Site-brede header):';
            $steps[] = $this->orgSnippet($missing);
        } else {
            $steps[] = 'Waar: plak onderstaand blok in de <head> van het template (of via de "eigen code/header"-instelling van je CMS). Vervang VUL-IN door de juiste gegevens:';
            $steps[] = $this->orgSnippet($missing);
        }
        $steps[] = 'Controleer het resultaat met https://validator.schema.org/#url=' . rawurlencode($this->finalUrl) . ' (zoek naar "Organization").';
        return $steps;
    }

    private function yoastFilter(array $fields): string
    {
        [$pc, $city] = $this->postal();
        $lines = [];
        if (in_array('telephone', $fields, true)) {
            $lines[] = "    \$data['telephone'] = '" . ($this->phone ?: '+31VUL-IN') . "';";
        }
        if (in_array('email', $fields, true)) {
            $lines[] = "    \$data['email'] = '" . ($this->email ?: 'VUL-IN') . "';";
        }
        if (in_array('address', $fields, true)) {
            $lines[] = "    \$data['address'] = [\n        '@type' => 'PostalAddress',\n        'streetAddress' => 'VUL-IN straat en huisnummer',\n        'postalCode' => '{$pc}',\n        'addressLocality' => '{$city}',\n        'addressCountry' => 'NL',\n    ];";
        }
        return "Code (PHP):\nadd_filter('wpseo_schema_organization', function (\$data) {\n" . implode("\n", $lines) . "\n    return \$data;\n});";
    }

    private function orgSnippet(array $fields): string
    {
        [$pc, $city] = $this->postal();
        $d = ['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => $this->siteName ?: 'VUL-IN', 'url' => $this->origin . '/'];
        if (in_array('logo', $fields, true)) {
            $d['logo'] = $this->logo ?: $this->origin . '/VUL-IN/logo.png';
        }
        if (in_array('telephone', $fields, true)) {
            $d['telephone'] = $this->phone ?: '+31VUL-IN';
        }
        if (in_array('email', $fields, true)) {
            $d['email'] = $this->email ?: 'VUL-IN';
        }
        if (in_array('address', $fields, true)) {
            $d['address'] = ['@type' => 'PostalAddress', 'streetAddress' => 'VUL-IN', 'postalCode' => $pc, 'addressLocality' => $city, 'addressCountry' => 'NL'];
        }
        if (in_array('sameAs', $fields, true)) {
            $d['sameAs'] = $this->socials ?: ['https://www.linkedin.com/company/VUL-IN'];
        }
        return "Code (alles wat al bekend was van je site is ingevuld; vervang VUL-IN):\n<script type=\"application/ld+json\">\n" . json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n</script>";
    }

    private function cspDirectives(string $csp): array
    {
        return array_values(array_filter(array_map('trim', explode(';', $csp))));
    }

    private function cspWeakAdvice(string $csp): array
    {
        $bad = [];
        foreach ($this->cspDirectives($csp) as $d) {
            if (preg_match("/^(script-src|default-src)\b.*'(unsafe-inline|unsafe-eval)'/", $d, $m)) {
                $bad[] = $m[1] . " bevat '" . $m[2] . "'";
            }
        }
        return [
            'Je CSP is er, maar heeft een zwakke plek: ' . ($bad ? implode(' en ', $bad) : "scripts mogen inline ('unsafe-inline')") . '. Daardoor beschermt hij niet tegen ingevoegde scripts (XSS), het belangrijkste doel van een CSP.',
            "Oplossing in stappen: verplaats inline <script>-blokken naar losse .js-bestanden, of geef ze een nonce (een willekeurige code per pagina) en zet die in de header als 'nonce-...'. Haal daarna 'unsafe-inline' uit script-src.",
            'Dit vergt meestal een aanpassing in het thema of de code; scripts van tagmanagers en cookiebanners (Google Tag Manager, iubenda) moeten dan ook met een nonce geladen worden. Het is geen urgent lek, wel een verbetering.',
            'De volledige CSP staat hieronder, regel voor regel.',
        ];
    }

    private function cspProposal(): string
    {
        $hosts = [];
        foreach ($this->q('//script[@src]') as $s) {
            $h = parse_url(Http::absolute($s->getAttribute('src'), $this->finalUrl), PHP_URL_HOST);
            if ($h && $h !== $this->host) {
                $hosts[$h] = true;
            }
        }
        $ext = $hosts ? ' ' . implode(' ', array_map(fn($h) => "https://{$h}", array_keys($hosts))) : '';
        return "default-src 'self'; script-src 'self' 'unsafe-inline'{$ext}; style-src 'self' 'unsafe-inline' https:; img-src 'self' data: https:; font-src 'self' data: https:; frame-ancestors 'self'; upgrade-insecure-requests";
    }

    private function cookieAdvice(array $bad): array
    {
        $out = [];
        $names = array_map(fn($b) => strtok($b, ':'), $bad);
        if (preg_grep('/^PHPSESSID$/i', $names)) {
            $out[] = 'PHPSESSID is het sessiecookie van PHP. ' . ($this->isWp ? 'WordPress zelf gebruikt dit niet: een plugin (vaak een formulier-, shop- of cookieplugin) start een sessie voor elke bezoeker. Dat maakt de site ook trager, omdat caching dan vaak niet werkt.' : '');
            $out[] = 'Waar: zet de cookievlaggen in de PHP-instellingen van je hosting (DirectAdmin: "Select PHP version > Options", Plesk: "PHP Settings"), of maak in de webroot (public_html) een bestand .user.ini met:' . "\nsession.cookie_secure = 1\nsession.cookie_httponly = 1\nsession.cookie_samesite = \"Lax\"";
            if ($this->isWp) {
                $out[] = 'Wil je weten welke plugin het is? Zet plugins één voor één uit (bij voorkeur op een testkopie) en kijk in de browser (F12 > Application > Cookies) wanneer PHPSESSID verdwijnt.';
            }
        }
        $other = array_diff($names, ['PHPSESSID']);
        if ($other) {
            $out[] = 'Overige cookies (' . implode(', ', $other) . ') worden door je site of een plugin gezet. Zoek in de instellingen van die plugin naar "secure cookies", of vraag de leverancier om Secure; HttpOnly; SameSite=Lax te zetten.';
        }
        $out[] = 'Wat de vlaggen doen: Secure = alleen via HTTPS versturen; HttpOnly = niet leesbaar voor JavaScript (beschermt tegen sessiediefstal); SameSite = niet meesturen vanaf andere sites.';
        return $out;
    }

    private function en(): bool
    {
        return str_starts_with(strtolower((string)$this->attr('//html', 'lang')), 'en');
    }

    private function cut(string $t, int $max): string
    {
        $t = trim(preg_replace('/\s+/u', ' ', $t));
        if (mb_strlen($t) <= $max) {
            return $t;
        }
        $t = mb_substr($t, 0, $max);
        return rtrim(preg_replace('/\s+\S*$/u', '', $t), ' ,.;:-') ;
    }

    /** Eerste inhoudelijke alinea van de pagina. */
    private function intro(): string
    {
        foreach ($this->q('//main//p|//article//p|//body//p') as $p) {
            $t = $this->text($p);
            if (mb_strlen($t) > 60 && !preg_match('/cookie|privacy|©/i', $t)) {
                return $t;
            }
        }
        return '';
    }

    private function h1(): string
    {
        $n = $this->q('//h1')[0] ?? null;
        return $n ? $this->text($n) : '';
    }

    /** Hoofdmenu-links: [tekst, url]. */
    private function navLinks(int $max = 12): array
    {
        $out = [];
        $nodes = $this->q('//nav//a[@href]') ?: $this->q('//header//a[@href]');
        foreach ($nodes as $a) {
            $t = $this->text($a);
            $u = Http::absolute($a->getAttribute('href'), $this->finalUrl);
            $h = strtolower(parse_url($u, PHP_URL_HOST) ?? '');
            if ($t === '' || mb_strlen($t) > 50 || ($h !== $this->host && $h !== 'www.' . $this->host) || str_contains($u, '#')) {
                continue;
            }
            $out[rtrim($u, '/')] ??= [$t, $u];
            if (count($out) >= $max) {
                break;
            }
        }
        return array_values($out);
    }

    private function exampleTitle(): string
    {
        $h1 = $this->h1();
        $base = $h1 && stripos($h1, (string)$this->siteName) === false ? $h1 : ($this->en() ? 'What you offer in Place' : 'Wat je aanbiedt in Plaats');
        $t = $this->cut($base, 57 - mb_strlen((string)$this->siteName));
        return $t . ' | ' . $this->siteName;
    }

    private function exampleDescription(): string
    {
        $intro = $this->intro();
        $cta = $this->en() ? ' Contact us today.' : ' Neem vandaag contact op.';
        $start = $this->siteName . ': ';
        $body = $intro ?: ($this->h1() ?: ($this->en() ? 'what you do, for whom and where' : 'wat je doet, voor wie en waar'));
        // hele zinnen zolang ze passen
        $txt = $start;
        foreach (preg_split('/(?<=[.!?])\s+/u', $body) as $sent) {
            if (mb_strlen($txt . $sent) > 158) {
                break;
            }
            $txt .= $sent . ' ';
        }
        $txt = trim($txt);
        if ($txt === trim($start)) {
            $txt = $this->cut($start . $body, 150) . '…';
            return $txt;
        }
        $txt = rtrim($txt, '.') . '.';
        return mb_strlen($txt . $cta) <= 160 ? $txt . $cta : $txt;
    }

    private function exampleLlms(): string
    {
        $desc = (string)$this->attr('//meta[translate(@name,"DESCRIPTION","description")="description"]', 'content');
        $summary = mb_strlen($desc) >= 70 ? $desc : ($this->intro() ?: ($desc ?: 'VUL-IN: wat jullie doen, voor wie en waar.'));
        $en = $this->en();
        $lines = ["# {$this->siteName}", '', '> ' . $this->cut($summary, 300), ''];
        $intro = $this->intro();
        if ($intro && $intro !== $summary) {
            $lines[] = $this->cut($intro, 400);
            $lines[] = '';
        }
        $nav = $this->navLinks();
        if ($nav) {
            $lines[] = $en ? '## Main pages' : "## Belangrijkste pagina's";
            $lines[] = '';
            foreach ($nav as [$t, $u]) {
                $lines[] = "- [{$t}]({$u}): " . ($en ? 'VUL-IN short description' : 'VUL-IN korte omschrijving');
            }
            $lines[] = '';
        }
        $lines[] = $en ? '## Contact' : '## Contact';
        $lines[] = '';
        $lines[] = "- Website: {$this->origin}/";
        if ($this->phone) {
            $lines[] = ($en ? '- Phone: ' : '- Telefoon: ') . $this->phone;
        }
        if ($this->email) {
            $lines[] = '- E-mail: ' . $this->email;
        }
        return implode("\n", $lines);
    }

    /** "se-wireless-v8mc2-1024x683.jpg" -> "SE wireless v8mc2" */
    private function altFromFile(string $f): string
    {
        $n = preg_replace('/\.[a-z0-9]+$/i', '', $f);
        $n = preg_replace('/-\d+x\d+$|-scaled$|-e\d{10,}$/', '', $n);
        $n = trim(preg_replace('/[-_]+/', ' ', $n));
        return mb_strlen($n) < 4 || preg_match('/^(img|dsc|image|photo)?\s?\d+$/i', $n) ? 'VUL-IN: beschrijf wat er op de foto staat' : ucfirst($n);
    }

    /** Hoe pas je het niveau van een kop aan in de editor van deze site? */
    private function headingHow(string $level = 'het juiste niveau'): string
    {
        return match ($this->builder) {
            'Elementor' => "Klik op de kop (Heading-widget) en kies in het linkerpaneel onder Inhoud > HTML-tag: {$level}.",
            'Divi' => "Open de module-instellingen van de kop > Ontwerp > Koptekst > Kopniveau: {$level}.",
            'WPBakery' => "Open het element (Custom Heading) en kies bij Element tag: {$level}.",
            'Gutenberg' => "Klik op het kop-blok en kies in de werkbalk erboven (de knop met H2/H3) {$level}.",
            default => $this->isWp ? "Selecteer de kop in de editor en kies {$level} in de werkbalk of de instellingen van het element." : "Pas in de HTML de tag aan naar {$level}.",
        };
    }

    /** Waar en hoe je een HTTP-header toevoegt op deze server. */
    private function headerHow(string $apache, string $nginx): string
    {
        if (str_contains($this->server, 'cloudflare')) {
            $intro = 'Je site loopt via Cloudflare. Het eenvoudigst: Cloudflare-dashboard > je domein > Rules > Transform Rules > "Modify Response Header" > Add. Of op de server zelf, in .htaccess in de webroot (public_html):';
        } elseif (str_contains($this->server, 'nginx')) {
            return "Waar: in het nginx-serverblok van dit domein (vraag je host als je daar niet bij kunt), daarna nginx herladen:\n{$nginx}";
        } else {
            $intro = 'Waar: in het bestand .htaccess in de webroot (meestal public_html), via FTP of het bestandsbeheer van je hosting. Zet dit bovenaan het bestand, boven "# BEGIN WordPress" als die er staat:';
        }
        return "{$intro}\n<IfModule mod_headers.c>\n  {$apache}\n</IfModule>";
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
        $whereTitle = $this->cms([
            'yoast' => 'Waar: ' . $this->editHome(false) . ' Scrol in de editor naar het Yoast SEO-blok en pas "SEO-titel" aan. Toont je homepage de laatste berichten? Dan staat hij bij Yoast SEO > Instellingen > Inhoudstypen > Homepage.',
            'rankmath' => 'Waar: ' . $this->editHome(false) . ' Klik rechtsboven op het Rank Math-icoon > "Bewerk snippet" > Titel. Toont je homepage de laatste berichten? Dan staat hij bij Rank Math > Titels & Meta > Homepage.',
            'wp' => 'Waar: installeer een SEO-plugin (Yoast SEO of Rank Math, allebei gratis). Daarna kun je per pagina onder de editor de SEO-titel invullen.',
            'other' => 'Waar: in de SEO-instellingen van je CMS, of in de <title>-tag in de <head> van het template.',
        ]);
        if ($title === '') {
            $this->add('seo', $G, 'title', 'Paginatitel', 'bad', 'Geen <title> gevonden', [
                $whereTitle,
                'Schrijf een unieke titel van 30 tot 60 tekens, belangrijkste zoekwoord vooraan en merknaam achteraan. Voorbeeld op basis van je pagina:' . "\n" . $this->exampleTitle(),
            ], 3);
        } elseif ($tl < 30 || $tl > 60) {
            $this->add('seo', $G, 'title', 'Paginatitel', 'warn', "\"{$title}\" ({$tl} tekens)", [
                $tl < 30 ? "De titel is {$tl} tekens; Google toont er ongeveer 60. Benut die ruimte: voeg toe wat je doet en waar." : 'De titel is ' . $tl . ' tekens; Google kapt af na ongeveer 60. Zichtbaar blijft: "' . mb_substr($title, 0, 57) . '…". Kort hem in of zet de merknaam achteraan.',
                'Voorbeeld op basis van je pagina (pas aan naar je belangrijkste zoekwoord):' . "\n" . $this->exampleTitle(),
                $whereTitle,
            ], 3);
        } else {
            $this->add('seo', $G, 'title', 'Paginatitel', 'good', "\"{$title}\" ({$tl} tekens)", [], 3);
        }
        if ($titles > 1) {
            $this->add('seo', $G, 'title_multi', 'Eén title-tag', 'warn', "{$titles} <title>-tags gevonden", ['Verwijder dubbele <title>-tags; vaak zetten thema én SEO-plugin er allebei een.'], 1);
        }

        $desc = $this->attr('//meta[translate(@name,"DESCRIPTION","description")="description"]', 'content') ?? '';
        $dl = $this->len($desc);
        $whereDesc = $this->cms([
            'yoast' => 'Waar: ' . $this->editHome(false) . ' Scrol naar het Yoast SEO-blok en pas "Metabeschrijving" aan (of bij een berichtenoverzicht: Yoast SEO > Instellingen > Inhoudstypen > Homepage).',
            'rankmath' => 'Waar: ' . $this->editHome(false) . ' Klik rechtsboven op het Rank Math-icoon > "Bewerk snippet" > Beschrijving (of Rank Math > Titels & Meta > Homepage).',
            'wp' => 'Waar: installeer Yoast SEO of Rank Math (gratis); daarna vul je per pagina onder de editor de metabeschrijving in.',
            'other' => 'Waar: in de SEO-instellingen van je CMS, of als <meta name="description" content="..."> in de <head>.',
        ]);
        if ($desc === '') {
            $this->add('seo', $G, 'description', 'Meta description', 'bad', 'Geen meta description', [
                $whereDesc,
                'Schrijf 120 tot 160 tekens: wat vindt de bezoeker hier, voor wie, waar, en sluit af met een aansporing. Voorbeeld, samengesteld uit de tekst op je pagina:' . "\n" . $this->exampleDescription(),
            ], 2);
        } elseif ($dl < 70 || $dl > 160) {
            $this->add('seo', $G, 'description', 'Meta description', 'warn', "{$dl} tekens: \"{$desc}\"", [
                $dl < 70 ? "De description is {$dl} tekens; Google toont er tot ongeveer 160. Vul aan met wat je onderscheidt (specialisme, regio, voordeel) en een aansporing." : "De description is {$dl} tekens, " . ($dl - 160) . ' te veel. Google toont ongeveer: "' . mb_substr($desc, 0, 155) . '…". Haal een paar woorden weg zodat de hele zin zichtbaar blijft.',
                $dl < 70 ? 'Voorbeeld, samengesteld uit de tekst op je pagina (controleer en pas aan):' . "\n" . $this->exampleDescription() : 'Voorbeeld van een ingekorte versie (max. 160 tekens):' . "\n" . $this->cut($desc, 157) . '.',
                $whereDesc,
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
            'Ontbreekt: ' . implode(', ', $missingOg) . '. Dit bepaalt hoe de link eruitziet als iemand hem deelt via WhatsApp, LinkedIn of Facebook.',
            $this->cms([
                'yoast' => 'Waar: ' . $this->editHome(false) . ' Yoast SEO-blok > tabblad "Social": kies een afbeelding (1200x630 px). Een standaardafbeelding voor de hele site zet je bij Yoast SEO > Instellingen > Site-weergave.',
                'rankmath' => 'Waar: ' . $this->editHome(false) . ' Rank Math-icoon > "Bewerk snippet" > tabblad Social. Standaardafbeelding: Rank Math > Titels & Meta > Algemeen > OpenGraph-miniatuur.',
                'wp' => 'Waar: installeer Yoast SEO of Rank Math; die zetten de Open Graph-tags automatisch.',
                'other' => "Waar: in de <head>:\n<meta property=\"og:title\" content=\"...\">\n<meta property=\"og:description\" content=\"...\">\n<meta property=\"og:image\" content=\"https://{$this->host}/pad/naar/afbeelding-1200x630.jpg\">",
            ]),
            'Controleer het resultaat met https://www.opengraph.xyz/url/' . rawurlencode($this->finalUrl),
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
                'Geef de homepage precies één H1: de hoofdkop bovenaan die zegt wat je doet, bijv. "Verhuur van professionele audioapparatuur". Het logo hoort geen H1 te zijn.',
                $this->editHome() . ' ' . $this->headingHow('H1'),
            ], 2);
        } else {
            $this->add('seo', $G, 'h1', 'H1-kop', 'warn', count($h1s) . ' H1-koppen: ' . implode(' | ', array_slice($h1s, 0, 4)), [
                'Houd "' . $h1s[0] . '" als H1 en maak van de andere (' . implode(', ', array_map(fn($t) => '"' . $t . '"', array_slice($h1s, 1, 4))) . ') een H2.',
                $this->editHome() . ' ' . $this->headingHow('H2'),
                'Staat een H1 in de header of footer van elke pagina (bijv. de sitenaam)? Dan zit hij in het thema: ' . ($this->builder === 'Elementor' ? 'Elementor > Templates > Theme Builder > Header.' : 'Weergave > Editor (blokthema) of Weergave > Customizer, of het headerbestand van het thema.'),
            ], 2);
        }

        $levels = [];
        foreach ($this->q('//h1|//h2|//h3|//h4|//h5|//h6') as $h) {
            $levels[] = ['l' => (int)substr($h->nodeName, 1), 't' => mb_substr($this->text($h), 0, 90)];
        }
        $skips = [];
        $fixes = [];
        $prev = null;
        foreach ($levels as $i => $h) {
            if ($prev && $h['l'] > $prev['l'] + 1) {
                $skips[] = "H{$prev['l']} naar H{$h['l']} (\"{$h['t']}\")";
                $want = $prev['l'] + 1;
                $fixes[] = "Kop \"{$h['t']}\" is nu een H{$h['l']}, maar staat direct na de H{$prev['l']} \"{$prev['t']}\". Maak er een H{$want} van.";
            }
            if ($i === 0 && $h['l'] > 1 && count($levels) > 1) {
                $fixes[] = "De eerste kop op de pagina is \"{$h['t']}\" (H{$h['l']}), nog vóór de H1. Is het een ondertitel of slogan? Maak er dan gewone tekst (paragraaf) van, of zet hem ná de H1.";
            }
            $prev = $h;
        }
        $h2 = count(array_filter($levels, fn($h) => $h['l'] === 2));
        if ($h2 === 0) {
            $this->add('seo', $G, 'headings', 'Kopstructuur', 'warn', 'Geen H2-koppen', ['Deel de tekst op met H2-tussenkoppen die de subonderwerpen beschrijven.'], 1, $levels);
        } elseif ($skips) {
            $this->add('seo', $G, 'headings', 'Kopstructuur', 'warn', count($skips) . ' sprong(en) in de kopvolgorde', array_merge(
                ['Op ' . $this->finalUrl . ':'],
                $fixes,
                [$this->editHome() . ' ' . $this->headingHow(), 'Wil je de kop er groter of kleiner uit laten zien? Pas dan de lettergrootte aan (Stijl/Typografie), niet het kopniveau.'],
            ), 1, array_merge($skips, ['---'], array_map(fn($h) => "H{$h['l']}: {$h['t']}", $levels)));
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
                'Het gaat om deze bestanden. Voorstel voor de alt-tekst op basis van de bestandsnaam (controleer of het klopt met wat er op de foto staat):' . "\n" . implode("\n", array_map(fn($f) => $f . '  ->  ' . $this->altFromFile($f), array_slice($noAlt, 0, 15))),
                $this->isWp ? 'Waar: ' . $this->editHome() . ' Klik op de afbeelding en vul ' . ($this->builder === 'Elementor' ? 'in het linkerpaneel bij de afbeelding (of via "Media kiezen") het veld "Alternatieve tekst" in.' : 'in de zijbalk rechts het veld "Alternatieve tekst" in.') . ' Staat de afbeelding in de header/footer of een slider, zoek hem dan op bestandsnaam in Media > Bibliotheek en vul daar "Alternatieve tekst" in; let op dat sommige blokken die pas overnemen als je de afbeelding opnieuw kiest.' : 'Waar: voeg in het template of CMS bij elke <img> een alt="..." toe.',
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
                'Deze links staan op ' . $this->finalUrl . ' (zie de lijst hieronder). Zoek de linktekst op de pagina' . ($this->isWp ? ', of in het menu (Weergave > Menu\'s) als het een menulink is' : '') . ', en pas de link aan of verwijder hem.',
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
        $this->add('seo', $G, 'compression', 'Compressie (gzip/brotli)', $enc ? 'good' : 'warn', $enc ?: 'Geen compressie', $enc ? [] : ['Compressie maakt de HTML, CSS en JavaScript tot 70% kleiner, waardoor de site sneller laadt.', $this->isWp ? 'Waar: de meeste cacheplugins doen dit met één vinkje (WP Rocket, LiteSpeed Cache, W3 Total Cache: "Gzip/Browser cache"). Of in .htaccess in de webroot:' . "\n<IfModule mod_deflate.c>\n  AddOutputFilterByType DEFLATE text/html text/css application/javascript application/json image/svg+xml\n</IfModule>" : "Waar: in .htaccess in de webroot (Apache):\n<IfModule mod_deflate.c>\n  AddOutputFilterByType DEFLATE text/html text/css application/javascript application/json image/svg+xml\n</IfModule>\nOf vraag je host om gzip/brotli aan te zetten."], 1);
        $hv = $page['http_version'];
        $this->add('seo', $G, 'http2', 'HTTP/2 of HTTP/3', in_array($hv, ['2', '3'], true) ? 'good' : 'warn', $hv ? "HTTP/{$hv}" : 'Onbekend', in_array($hv, ['2', '3'], true) ? [] : ['Vraag je hostingpartij om HTTP/2 (of HTTP/3) aan te zetten; dit maakt laden van veel bestanden sneller.'], 0.5);

        // robots.txt & sitemap
        $G = 'Crawlen en indexeren';
        if ($this->robotsTxt === null) {
            $this->add('seo', $G, 'robots', 'robots.txt', 'warn', 'Geen robots.txt gevonden', [
                $this->cms([
                    'yoast' => 'Waar: Yoast SEO > Hulpmiddelen > Bestandseditor > "Maak robots.txt-bestand aan".',
                    'rankmath' => 'Waar: Rank Math > Algemene instellingen > "robots.txt bewerken".',
                    'wp' => 'Waar: zet via FTP een bestand robots.txt in de webroot (public_html, naast wp-config.php).',
                    'other' => 'Waar: zet via FTP een bestand robots.txt in de webroot van de site.',
                ]),
                "Inhoud:\nUser-agent: *\nAllow: /\n\nSitemap: https://{$this->host}/sitemap.xml",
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
                $this->cms([
                    'yoast' => 'Waar: Yoast SEO > Instellingen > Site-functies > zet "XML-sitemaps" aan. De sitemap staat dan op https://' . $this->host . '/sitemap_index.xml.',
                    'rankmath' => 'Waar: Rank Math > Dashboard > Modules > zet "Sitemap" aan. De sitemap staat dan op https://' . $this->host . '/sitemap_index.xml.',
                    'wp' => 'WordPress maakt standaard /wp-sitemap.xml; is die er niet, dan heeft een plugin of het thema hem uitgezet. Installeer Yoast SEO of Rank Math voor een complete sitemap.',
                    'other' => 'Laat je CMS een XML-sitemap genereren of maak er een met een sitemap-generator.',
                ]),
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
            $first = array_slice(array_values(array_filter(array_map('trim', preg_split('/\r\n|\n/', $l['body'])))), 0, 4);
            $this->add('geo', $G, 'llms', 'llms.txt', $hasH1 ? 'good' : 'warn', 'Aanwezig (' . strlen($l['body']) . ' bytes, ' . $links . ' links)' . ($hasH1 ? '' : ', maar zonder # titel'), $hasH1 ? [] : [
                'Volgens de standaard (llmstxt.org) begint het bestand met één regel "# Naam", gevolgd door een korte samenvatting met ">". Jouw bestand begint nu met: "' . ($first[0] ?? '') . '".',
                "Zet deze regels bovenaan het bestand (de rest kan blijven staan):\n# {$this->siteName}\n\n> " . $this->cut((string)($this->attr('//meta[translate(@name,\"DESCRIPTION\",\"description\")=\"description\"]', 'content') ?: 'VUL-IN: wat jullie doen, voor wie en waar.'), 300) . "\n",
                "Of vervang het hele bestand door deze opzet, gemaakt van je eigen site (menu, beschrijving, contactgegevens; vul de omschrijvingen aan):\n" . $this->exampleLlms(),
                $this->cms([
                    'yoast' => 'Waar: wordt het bestand door Yoast gemaakt (Yoast SEO > Instellingen > Site-functies > llms.txt)? Dan bepaalt Yoast de opbouw; zet anders een eigen bestand llms.txt via FTP in de webroot (public_html) en zet de Yoast-functie uit.',
                    'rankmath' => 'Waar: wordt het bestand door Rank Math gemaakt (Rank Math > Algemene instellingen > llms.txt)? Pas het daar aan; anders staat het als bestand in de webroot (public_html), te bewerken via FTP.',
                    'wp' => 'Waar: het bestand llms.txt staat in de webroot (public_html) of wordt door een plugin gemaakt; bewerk het via FTP of in de instellingen van die plugin.',
                    'other' => 'Waar: het bestand llms.txt in de webroot van de site; bewerk het via FTP of bestandsbeheer.',
                ]),
            ], 1, $first);
        } else {
            $this->add('geo', $G, 'llms', 'llms.txt', 'warn', 'Geen /llms.txt', [
                'Maak een bestand /llms.txt (Markdown) in de hoofdmap. Het is een nog niet officiële, maar groeiende standaard die AI-tools een samenvatting en een kaart van je site geeft.',
                "Voorbeeld, gemaakt van je eigen site (menu, beschrijving, contactgegevens). Vul de omschrijvingen per pagina aan en sla op als llms.txt:\n" . $this->exampleLlms(),
                $this->cms([
                    'yoast' => 'Waar: Yoast SEO kan dit automatisch: Yoast SEO > Instellingen > Site-functies > zet "llms.txt" aan. Of upload een eigen bestand via FTP naar de webroot (public_html).',
                    'rankmath' => 'Waar: Rank Math kan dit automatisch: Rank Math > Dashboard > Modules > zet "LLMS Txt" aan en stel het in bij Algemene instellingen. Of upload een eigen bestand via FTP naar de webroot (public_html).',
                    'wp' => 'Waar: upload het bestand llms.txt via FTP of bestandsbeheer naar de webroot (public_html, dezelfde map als wp-config.php), of gebruik de plugin "Website LLMs.txt".',
                    'other' => 'Waar: upload het bestand llms.txt via FTP of bestandsbeheer naar de webroot van de site, zodat het op https://' . $this->host . '/llms.txt staat.',
                ]),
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
                'Gestructureerde data vertelt zoekmachines en AI-assistenten in machinetaal wie je bent: naam, logo, adres, telefoon en social media.',
                $this->cms([
                    'wp' => 'Waar: installeer Yoast SEO of Rank Math (gratis); die maken dit automatisch aan zodra je de organisatiegegevens invult.',
                    'yoast' => 'Waar: Yoast SEO > Instellingen > Site-weergave: kies "Organisatie" en vul naam en logo in.',
                    'rankmath' => 'Waar: Rank Math > Titels & Meta > Lokale SEO: vul de bedrijfsgegevens in.',
                    'other' => 'Waar: plak onderstaand blok in de <head> van je template.',
                ]),
                $this->orgSnippet(['name', 'url', 'logo', 'telephone', 'email', 'address', 'sameAs']),
                'Test het resultaat met https://search.google.com/test/rich-results en https://validator.schema.org.',
            ], 3);
        } else {
            $this->add('geo', $G, 'schema', 'Schema.org (JSON-LD)', $errors ? 'warn' : 'good', ($types ? 'Types: ' . implode(', ', array_slice($types, 0, 15)) : '') . ($micro ? " (+{$micro} microdata-elementen)" : '') . ($errors ? ", {$errors} ongeldig JSON-LD-blok" : ''), $errors ? ['Herstel het ongeldige JSON-LD-blok; test met https://validator.schema.org.'] : [], 3);
        }
        $bizTypes = array_filter($types, fn($t) => preg_match('/Organization|LocalBusiness|Store|Shop|Service|Corporation|Restaurant|Dentist|Attorney|Electrician|Plumber|ProfessionalService|AutoRepair|HomeAndConstruction|Person/i', $t));
        if (!$bizTypes) {
            $this->add('geo', $G, 'org', 'Bedrijfsgegevens (Organization/LocalBusiness)', 'warn', 'Geen Organization- of LocalBusiness-schema', [
                'AI-assistenten en Google gebruiken dit om feiten als adres, telefoon en openingstijden correct te noemen.',
                ...$this->orgWhere(['name', 'url', 'logo', 'telephone', 'email', 'address', 'sameAs']),
            ], 2);
        } else {
            $missing = [];
            foreach (['name', 'url', 'logo', 'telephone', 'address', 'sameAs'] as $f) {
                if (!$org || empty($org[$f])) {
                    $missing[] = $f;
                }
            }
            $this->add('geo', $G, 'org', 'Bedrijfsgegevens (Organization/LocalBusiness)', count($missing) > 2 ? 'warn' : 'good', implode(', ', $bizTypes) . ($missing ? '; ontbreekt: ' . implode(', ', $missing) : '; volledig'), $missing ? array_merge(['Het schema (de verborgen bedrijfsgegevens voor Google en AI) mist: ' . implode(', ', array_map(fn($f) => self::FIELD_NL[$f] ?? $f, $missing)) . '.'], $this->orgWhere($missing)) : [], 2);
        }
        $hasFaq = (bool)array_filter($types, fn($t) => in_array($t, ['FAQPage', 'QAPage', 'HowTo'], true));
        $questions = $this->xp ? count(array_filter($this->q('//h2|//h3|//summary|//dt'), fn($n) => str_ends_with($this->text($n), '?'))) : 0;
        $this->add('geo', $G, 'faq', 'Vraag-en-antwoord-content', ($hasFaq || $questions >= 3) ? 'good' : 'warn', ($hasFaq ? 'FAQ-schema aanwezig. ' : '') . "{$questions} koppen geformuleerd als vraag", ($hasFaq || $questions >= 3) ? [] : [
            'AI-antwoorden citeren graag pagina\'s die concrete vragen beantwoorden. Zet op de homepage (of een aparte FAQ-pagina) 4 tot 8 echte klantvragen, elk als kop met een kort, feitelijk antwoord van 2 tot 4 zinnen eronder.',
            'Goede vragen komen uit e-mails en telefoontjes van klanten. Voorbeeldopzet (vervang de antwoorden door je eigen feiten; concrete getallen en namen worden het vaakst geciteerd):' . "\n" . ($this->en()
                ? "What does {$this->siteName} do?\n  VUL-IN: one or two sentences: what you offer, for whom, where.\n\nWhat does it cost?\n  VUL-IN: price indication or how pricing works.\n\nHow quickly can you deliver / help?\n  VUL-IN: lead time, opening hours, same-day options.\n\nWhich area do you serve?\n  VUL-IN: cities, regions or countries.\n\nHow do I get started?\n  VUL-IN: steps, and how to contact you" . ($this->phone ? " (phone {$this->phone})" : '') . '.'
                : "Wat doet {$this->siteName}?\n  VUL-IN: één of twee zinnen: wat je aanbiedt, voor wie en waar.\n\nWat kost het?\n  VUL-IN: prijsindicatie of hoe de prijs tot stand komt.\n\nHoe snel kunnen jullie leveren of helpen?\n  VUL-IN: levertijd, openingstijden, spoedmogelijkheden.\n\nIn welke regio werken jullie?\n  VUL-IN: plaatsen, regio's of landen.\n\nHoe begin ik?\n  VUL-IN: stappen, en hoe je contact opneemt" . ($this->phone ? " (telefoon {$this->phone})" : '') . '.'),
            $this->cms([
                'yoast' => 'Waar: ' . $this->editHome(false) . ' Voeg het blok "Yoast FAQ" toe (zoek op "FAQ" in de blokken); dat maakt automatisch FAQPage-schema aan.' . ($this->builder === 'Elementor' ? ' Let op: dat blok werkt niet binnen Elementor. Maak de FAQ dan op een aparte pagina in de blokeditor en link ernaar vanaf de homepage.' : ''),
                'rankmath' => 'Waar: ' . $this->editHome(false) . ' Voeg het blok "FAQ by Rank Math" toe; dat maakt automatisch FAQPage-schema aan.' . ($this->builder === 'Elementor' ? ' In Elementor: gebruik de Rank Math FAQ-widget of een Accordion-widget.' : ''),
                'wp' => 'Waar: ' . $this->editHome() . ' Voeg een FAQ- of accordion-blok toe; met Yoast SEO of Rank Math krijg je er automatisch FAQPage-schema bij.',
                'other' => 'Waar: voeg een FAQ-sectie toe aan de homepage en markeer die met FAQPage-schema (JSON-LD) in de <head>.',
            ]),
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
            $this->add('sec', $G, 'hsts', 'Strict-Transport-Security (HSTS)', $age >= 15552000 ? 'good' : 'warn', $hsts, $age >= 15552000 ? [] : ["max-age is nu {$age} seconden (" . round($age / 86400) . ' dagen). Verhoog naar 31536000 (1 jaar).', $this->headerHow('Header always set Strict-Transport-Security "max-age=31536000; includeSubDomains"', 'add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;')], 2);
        } else {
            $this->add('sec', $G, 'hsts', 'Strict-Transport-Security (HSTS)', 'bad', 'Ontbreekt', [
                'Dit dwingt browsers om de site altijd via HTTPS te openen, ook als iemand http:// typt. Controleer eerst of alle subdomeinen HTTPS hebben; laat anders "; includeSubDomains" weg.',
                $this->headerHow('Header always set Strict-Transport-Security "max-age=31536000; includeSubDomains"', 'add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;'),
                $this->isWp ? 'Liever via WordPress? De plugin "Headers Security Advanced & HSTS WP" zet dit en de andere security headers met een paar vinkjes.' : '',
                'Controleer daarna met https://securityheaders.com/?q=' . rawurlencode($this->finalUrl),
            ], 2);
        }
        $csp = $this->header('content-security-policy');
        if ($csp) {
            $weak = str_contains($csp, "'unsafe-inline'") && str_contains($csp, 'script-src') || str_contains($csp, "'unsafe-eval'");
            $this->add('sec', $G, 'csp', 'Content-Security-Policy', $weak ? 'warn' : 'good', mb_substr($csp, 0, 200) . (mb_strlen($csp) > 200 ? '...' : ''), $weak ? $this->cspWeakAdvice($csp) : [], 2, $weak ? $this->cspDirectives($csp) : null);
        } else {
            $this->add('sec', $G, 'csp', 'Content-Security-Policy', 'bad', 'Ontbreekt', [
                'Een CSP beperkt waar scripts vandaan mogen komen en verkleint de impact van XSS.',
                'Begin in rapportagemodus: dan blokkeert de browser nog niets, maar meldt hij in de console (F12) wat er geblokkeerd zou worden. Op basis van de externe scripts op je homepage is dit een startpunt:',
                $this->headerHow('Header always set Content-Security-Policy-Report-Only "' . $this->cspProposal() . '"', 'add_header Content-Security-Policy-Report-Only "' . $this->cspProposal() . '" always;'),
                'Klik daarna een paar dagen door de site met de console open (F12 > Console). Zie je "Refused to load ... because it violates the Content Security Policy", voeg dat domein dan toe aan de juiste regel (script-src, img-src, frame-src).',
                'Geen meldingen meer? Vervang dan Content-Security-Policy-Report-Only door Content-Security-Policy.',
            ], 2);
        }
        $xfo = $this->header('x-frame-options');
        $fa = $csp && str_contains($csp, 'frame-ancestors');
        $this->add('sec', $G, 'xfo', 'Clickjacking-bescherming', ($xfo || $fa) ? 'good' : 'bad', $xfo ? "X-Frame-Options: {$xfo}" : ($fa ? 'Via CSP frame-ancestors' : 'Ontbreekt'), ($xfo || $fa) ? [] : [
            'Voorkomt dat een andere site jouw site onzichtbaar in een frame laadt om bezoekers ongemerkt te laten klikken (clickjacking).',
            $this->headerHow('Header always set X-Frame-Options "SAMEORIGIN"', 'add_header X-Frame-Options "SAMEORIGIN" always;'),
        ], 1.5);
        $xcto = $this->header('x-content-type-options');
        $this->add('sec', $G, 'xcto', 'X-Content-Type-Options', $xcto && stripos($xcto, 'nosniff') !== false ? 'good' : 'bad', $xcto ?: 'Ontbreekt', $xcto ? [] : ['Voorkomt dat de browser bestanden als iets anders uitvoert dan ze zijn (bijv. een geüploade afbeelding als script).', $this->headerHow('Header always set X-Content-Type-Options "nosniff"', 'add_header X-Content-Type-Options "nosniff" always;')], 1);
        $rp = $this->header('referrer-policy');
        $this->add('sec', $G, 'referrer', 'Referrer-Policy', $rp ? 'good' : 'warn', $rp ?: 'Ontbreekt', $rp ? [] : ['Bepaalt hoeveel van de URL andere sites te zien krijgen als een bezoeker doorklikt. Met deze instelling zien ze alleen je domein.', $this->headerHow('Header always set Referrer-Policy "strict-origin-when-cross-origin"', 'add_header Referrer-Policy "strict-origin-when-cross-origin" always;')], 1);
        $pp = $this->header('permissions-policy');
        $this->add('sec', $G, 'permissions', 'Permissions-Policy', $pp ? 'good' : 'warn', $pp ? mb_substr($pp, 0, 150) : 'Ontbreekt', $pp ? [] : ['Schakelt browserfuncties uit die je site niet gebruikt (camera, microfoon, locatie), zodat ook een gehackt script ze niet kan aanroepen. Gebruik je een van deze functies wel, laat die dan weg.', $this->headerHow('Header always set Permissions-Policy "camera=(), microphone=(), geolocation=()"', 'add_header Permissions-Policy "camera=(), microphone=(), geolocation=()" always;')], 0.5);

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
            preg_grep('/x-powered-by/i', $leaks) ? 'X-Powered-By (PHP-versie): zet "expose_php" uit. Waar: in je hostingpaneel bij PHP-instellingen (DirectAdmin: "PHP-instellingen"/"Select PHP version > Options", Plesk: "PHP Settings"), of in een bestand .user.ini in de webroot (public_html) met de regel:' . "\nexpose_php = Off" : '',
            preg_grep('/^server:/i', $leaks) ? 'Server-header: dit regelt de webserver; op gedeelde hosting kun je dit meestal niet zelf. Vraag je host om "ServerTokens Prod" (Apache) of "server_tokens off" (nginx).' : '',
            preg_grep('/generator/i', $leaks) ? 'Generator-tag: ' . ($this->isWp ? 'voeg met de plugin WPCode (Code Snippets > + Snippet toevoegen > PHP) deze regel toe:' . "\nremove_action('wp_head', 'wp_generator');" : 'verwijder de <meta name="generator"> uit het template.') : '',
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
            $this->add('sec', $G, 'cookies', 'Cookie-vlaggen', $bad ? 'warn' : 'good', count($cookies) . ' cookie(s) gezet' . ($bad ? ', ' . count($bad) . ' zonder alle vlaggen' : ', allemaal veilig'), $bad ? $this->cookieAdvice($bad) : [], 1, $bad);
        }

        // security.txt
        $st = Http::request($this->origin . '/.well-known/security.txt', 'GET', 10, 50_000);
        $ok = $st['status'] === 200 && stripos($st['body'], 'contact:') !== false;
        $this->add('sec', $G, 'securitytxt', 'security.txt', $ok ? 'good' : 'warn', $ok ? 'Aanwezig' : 'Geen /.well-known/security.txt', $ok ? [] : [
            'Een klein tekstbestand dat vertelt waar iemand een beveiligingslek kan melden. Zonder dit bestand weten goedwillende onderzoekers niet bij wie ze terechtkunnen.',
            'Waar: maak via FTP of het bestandsbeheer van je hosting in de webroot (public_html) een map ".well-known" (met punt) als die er nog niet is, en zet daarin een bestand "security.txt" met:' . "\nContact: mailto:" . ($this->email ?: "security@{$this->host}") . "\nExpires: " . date('Y', strtotime('+1 year')) . "-12-31T23:00:00.000Z\nPreferred-Languages: nl, en\nCanonical: https://{$this->host}/.well-known/security.txt",
            'Controleer daarna of https://' . $this->host . '/.well-known/security.txt opent. Zet een herinnering om de Expires-datum elk jaar te verlengen.',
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

        $this->softwareChecks();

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
            $this->add('sec', 'Software en kwetsbaarheden', 'thirdparty', 'Scripts van derden', 'info', "{$ext} externe script(s), {$noSri} zonder integrity-hash (SRI)", ['Elk extern script heeft volledige toegang tot je pagina. Houd de lijst kort en gebruik bij vaste CDN-bestanden een integrity-attribuut.'], 0);
        }
    }

    // ------------------------------------------------------------------ Software, kwetsbaarheden, server, DNS

    /** Bekende JS-bibliotheken: npm-naam => [label, banner-regex] */
    private const LIBS = [
        'jquery' => ['jQuery', '/jQuery (?:JavaScript Library )?v(\d+\.\d+\.\d+)/'],
        'jquery-migrate' => ['jQuery Migrate', '/jQuery Migrate\s*-?\s*v(\d+\.\d+\.\d+)/'],
        'jquery-ui' => ['jQuery UI', '/jQuery UI\s*-?\s*v(\d+\.\d+\.\d+)/'],
        'bootstrap' => ['Bootstrap', '/Bootstrap v(\d+\.\d+\.\d+)/'],
        'lodash' => ['Lodash', '/(?:Lodash|lodash)\s+(?:v)?(\d+\.\d+\.\d+)|var VERSION\s*=\s*\'(\d+\.\d+\.\d+)\'.{0,80}lodash/s'],
        'underscore' => ['Underscore.js', '/Underscore\.js (\d+\.\d+\.\d+)/'],
        'modernizr' => ['Modernizr', '/[Mm]odernizr (?:v)?(\d+\.\d+\.\d+)/'],
        'moment' => ['Moment.js', '/moment\.js[\s\S]{0,40}version\s*:\s*(\d+\.\d+\.\d+)/'],
        'vue' => ['Vue.js', '/Vue\.js v(\d+\.\d+\.\d+)/'],
        'angular' => ['AngularJS', '/AngularJS v(\d+\.\d+\.\d+)/'],
        'handlebars' => ['Handlebars', '/handlebars v(\d+\.\d+\.\d+)/i'],
        'dompurify' => ['DOMPurify', '/DOMPurify (\d+\.\d+\.\d+)/'],
        'select2' => ['Select2', '/Select2 (\d+\.\d+\.\d+)/'],
        'swiper' => ['Swiper', '/Swiper (\d+\.\d+\.\d+)/'],
        '@fancyapps/fancybox' => ['fancyBox', '/fancyBox v(\d+\.\d+\.\d+)/i'],
        'owl.carousel' => ['OWL Carousel', '/Owl Carousel v(\d+\.\d+\.\d+)/i'],
    ];

    /** Wie levert een bestand mee: WordPress zelf, een plugin of het thema. */
    private function owner(string $url): string
    {
        if (preg_match('#/wp-content/plugins/([^/]+)/#', $url, $m)) {
            return "plugin \"{$m[1]}\"";
        }
        if (preg_match('#/wp-content/themes/([^/]+)/#', $url, $m)) {
            return "thema \"{$m[1]}\"";
        }
        if (str_contains($url, '/wp-includes/')) {
            return 'WordPress zelf';
        }
        $h = parse_url($url, PHP_URL_HOST);
        return $h && $h !== $this->host ? "externe bron {$h}" : 'de site zelf';
    }

    private function vulnLine(array $v): string
    {
        $id = $v['cve'] ?? ($v['id'] ?? '');
        $score = isset($v['cvss']) && $v['cvss'] !== null ? " (CVSS {$v['cvss']})" : (!empty($v['severity']) ? " ({$v['severity']})" : '');
        $fix = !empty($v['fixed']) ? " · opgelost in {$v['fixed']}" : ' · nog geen oplossing bekend';
        $t = trim((string)($v['title'] ?? $v['summary'] ?? ''));
        return trim("{$id}{$score}: " . mb_substr($t, 0, 160)) . $fix;
    }

    private function softwareChecks(): void
    {
        $G = 'Software en kwetsbaarheden';
        $wfOn = Vuln::wordfence();

        // ---------- WordPress, plugins, thema
        if ($this->isWp) {
            // core-versie
            $core = null;
            if (preg_match('/WordPress\s+(\d+\.\d+(?:\.\d+)?)/i', (string)($this->meta['generator'] ?? ''), $m)) {
                $core = $m[1];
            }
            $feed = null;
            if (!$core) {
                $feed = Http::request($this->origin . '/feed/', 'GET', 10, 30_000);
                if (preg_match('#wordpress\.org/\?v=(\d+\.\d+(?:\.\d+)?)#', $feed['body'], $m)) {
                    $core = $m[1];
                }
            }
            if (!$core && preg_match('#/wp-includes/[^"\']+\?ver=(\d+\.\d+(?:\.\d+)?)#', $this->html, $m)) {
                $core = $m[1];
            }
            $latest = Vuln::wpCoreLatest();
            if ($core) {
                $vul = $wfOn ? (Vuln::wpVulns('core', 'wordpress', $core) ?? []) : [];
                $old = $latest && Vuln::lt($core, $latest);
                $st = $vul ? 'bad' : ($old ? 'warn' : 'good');
                $this->add('sec', $G, 'wp_core', 'WordPress-versie', $st, "WordPress {$core}" . ($latest ? ", nieuwste is {$latest}" : '') . ($vul ? ', ' . count($vul) . ' bekende kwetsbaarhe(i)d(en)' : ''), $st === 'good' ? [] : [
                    'Waar: WordPress-dashboard > Dashboard > Updates > "Nu bijwerken". Maak eerst een back-up (bij je host of met UpdraftPlus).',
                    'Zet automatische updates aan: Dashboard > Updates > "Automatische updates inschakelen voor alle nieuwe versies van WordPress".',
                    'Lukt bijwerken niet, of loopt de site vast? Dan blokkeert meestal een verouderde plugin of PHP-versie de update. Controleer de punten hieronder.',
                ], $vul ? 4 : 2, $vul ? array_map([$this, 'vulnLine'], array_slice($vul, 0, 15)) : null);
            } else {
                $this->add('sec', $G, 'wp_core', 'WordPress-versie', 'info', 'Versie niet zichtbaar van buitenaf (goed: dat maakt gerichte aanvallen lastiger)', ['Controleer zelf in het dashboard onder Dashboard > Updates of WordPress actueel is' . ($latest ? " (nieuwste: {$latest})" : '') . '.'], 0);
            }

            // plugins en thema's uit de HTML
            preg_match_all('#/wp-content/plugins/([a-z0-9_.-]+)/[^"\'\s)]*#i', $this->html, $pm);
            $plugins = [];
            foreach ($pm[0] as $i => $path) {
                $slug = strtolower($pm[1][$i]);
                $plugins[$slug] ??= null;
                if (!$plugins[$slug] && preg_match('#\?ver=(\d+(?:\.\d+){1,3})#', $path, $vm) && $vm[1] !== $core) {
                    $plugins[$slug] = $vm[1];
                }
            }
            preg_match_all('#/wp-content/themes/([a-z0-9_.-]+)/#i', $this->html, $tm);
            $themes = array_values(array_unique(array_map('strtolower', $tm[1])));
            $plugins = array_slice($plugins, 0, 40, true);

            // versies uit readme.txt (plugins) en style.css (thema's)
            $urls = [];
            foreach (array_keys($plugins) as $s) {
                $urls[$s] = $this->origin . "/wp-content/plugins/{$s}/readme.txt";
            }
            foreach ($themes as $t) {
                $urls['theme:' . $t] = $this->origin . "/wp-content/themes/{$t}/style.css";
            }
            $res = $urls ? Http::multi(array_values($urls), 'GET', 10, 12_000) : [];
            $themeVer = [];
            $themeName = [];
            foreach ($urls as $k => $u) {
                $r = $res[$u] ?? null;
                if (!$r || $r['status'] !== 200) {
                    continue;
                }
                if (str_starts_with($k, 'theme:')) {
                    if (preg_match('/^\s*\*?\s*Version:\s*([0-9][0-9a-z.\-]*)/mi', $r['body'], $m)) {
                        $themeVer[substr($k, 6)] = $m[1];
                    }
                    if (preg_match('/^\s*\*?\s*Theme Name:\s*(.+)$/mi', $r['body'], $m)) {
                        $themeName[substr($k, 6)] = trim($m[1]);
                    }
                } elseif (preg_match('/^\s*Stable tag:\s*([0-9][0-9a-z.\-]*)/mi', $r['body'], $m)) {
                    $plugins[$k] = $m[1];
                }
            }

            $info = Vuln::wpPlugins(array_keys($plugins));
            $tinfo = $themes ? Vuln::wpPlugins($themes, 'theme') : [];
            $rows = [];
            $vulnerable = [];
            $outdated = [];
            $closed = [];
            $unknown = [];
            $check = function (string $type, string $slug, ?string $ver, array $i) use (&$rows, &$vulnerable, &$outdated, &$closed, &$unknown, $wfOn) {
                $name = $i['name'] ?? ($type === 'theme' ? 'thema ' : '') . $slug;
                $line = "{$name}" . ($ver ? " {$ver}" : ' (versie onbekend)');
                if (!empty($i['latest'])) {
                    $line .= " · nieuwste {$i['latest']}";
                }
                if (!empty($i['closed'])) {
                    $closed[] = "{$name} ({$slug}): verwijderd uit wordpress.org" . (!empty($i['closed_reason']) ? ', reden: ' . $i['closed_reason'] : '');
                }
                if ($ver && !empty($i['latest']) && Vuln::lt($ver, $i['latest'])) {
                    $outdated[] = "{$name}: {$ver} → {$i['latest']}";
                }
                if (!$ver) {
                    $unknown[] = $name;
                }
                $vul = ($ver && $wfOn) ? (Vuln::wpVulns($type, $slug, $ver) ?? []) : [];
                if ($vul) {
                    $vulnerable[] = ['name' => $name, 'slug' => $slug, 'type' => $type, 'ver' => $ver, 'vulns' => $vul, 'latest' => $i['latest'] ?? null];
                    $line .= ' · ' . count($vul) . ' kwetsbaarhe(i)d(en)';
                }
                $rows[] = $line;
            };
            foreach ($plugins as $s => $v) {
                $check('plugin', $s, $v, $info[$s] ?? []);
            }
            foreach ($themes as $t) {
                $check('theme', $t, $themeVer[$t] ?? null, ($tinfo[$t] ?? []) + ['name' => $themeName[$t] ?? null]);
            }

            if ($plugins || $themes) {
                $this->add('sec', $G, 'wp_inventory', 'Gevonden plugins en thema\'s', 'info', count($plugins) . ' plugin(s) en ' . count($themes) . ' thema(\'s) zichtbaar in de broncode', [
                    'Dit zijn alleen de onderdelen die van buitenaf zichtbaar zijn. Bekijk de volledige lijst in het dashboard onder Plugins en Weergave > Thema\'s, en verwijder wat je niet gebruikt: ook uitgeschakelde plugins kunnen een risico zijn.',
                ], 0, $rows);
            }

            // kwetsbaarheden per plugin/thema: één item per onderdeel, zodat het in "Eerst aanpakken" komt
            foreach ($vulnerable as $p) {
                $top = $p['vulns'][0];
                $max = max(array_map(fn($v) => (float)($v['cvss'] ?? 0), $p['vulns']));
                $fixes = array_filter(array_column($p['vulns'], 'fixed'));
                $fixTo = $fixes ? max(array_map([Vuln::class, 'norm'], $fixes)) : null;
                $where = $p['type'] === 'theme'
                    ? 'Waar: dashboard > Weergave > Thema\'s > klik op het thema > "Nu bijwerken". Gebruik je een child-theme, werk dan het hoofdthema bij.'
                    : "Waar: dashboard > Plugins > zoek \"{$p['name']}\" > \"Nu bijwerken\". Zie je geen updateknop, dan is het een premium-plugin: vul de licentiesleutel in bij de instellingen van die plugin, of download de nieuwste versie uit je account bij de maker en upload die via Plugins > Nieuwe plugin > Plugin uploaden.";
                $this->add('sec', $G, 'vuln_' . $p['type'] . '_' . $p['slug'], ucfirst($p['type'] === 'theme' ? 'thema' : 'plugin') . ": {$p['name']} {$p['ver']}", $max >= 7 ? 'bad' : 'warn', count($p['vulns']) . ' bekende kwetsbaarhe(i)d(en), hoogste CVSS ' . ($max ?: 'onbekend') . '. Bijvoorbeeld: ' . mb_substr((string)$top['title'], 0, 140), array_values(array_filter([
                    $fixTo ? "Werk bij naar minimaal versie {$fixTo}" . ($p['latest'] ? " (nieuwste: {$p['latest']})" : '') . '.' : 'Voor ten minste één lek is nog geen update. Schakel de ' . ($p['type'] === 'theme' ? 'thema' : 'plugin') . ' uit als je hem kunt missen, of zet een firewall-plugin aan (Wordfence) tot er een update is.',
                    $where,
                    'Controleer na de update of formulieren, menu\'s en de winkel nog werken, en draai daarna deze scan opnieuw.',
                    'Bron en details per lek: https://www.wordfence.com/threat-intel/vulnerabilities/wordpress-' . ($p['type'] === 'theme' ? 'themes' : 'plugins') . '/' . $p['slug'],
                ])), $max >= 7 ? 4 : 2.5, array_map([$this, 'vulnLine'], array_slice($p['vulns'], 0, 15)));
            }
            if ($plugins || $themes) {
                if ($outdated) {
                    $this->add('sec', $G, 'wp_outdated', 'Plugins en thema\'s up-to-date', 'warn', count($outdated) . ' onderdeel/onderdelen niet op de nieuwste versie', [
                        'Waar: dashboard > Plugins > link "Update beschikbaar" bovenaan de lijst > selecteer alles > Bijwerken. Thema\'s: Weergave > Thema\'s.',
                        'Zet automatische updates aan: Plugins > kolom "Automatische updates" > "Automatische updates inschakelen" per plugin. Laat alleen grote plugins (bijv. WooCommerce, page builder) handmatig, zodat je die eerst kunt testen.',
                        'Let op: de versie van een plugin lezen we uit zijn readme.txt. Wijkt die af van wat het dashboard zegt, dan geldt het dashboard.',
                    ], 2, $outdated);
                } elseif (!$vulnerable) {
                    $this->add('sec', $G, 'wp_outdated', 'Plugins en thema\'s up-to-date', 'good', 'Alle zichtbare onderdelen met een bekende versie zijn actueel', [], 2);
                }
                if ($closed) {
                    $this->add('sec', $G, 'wp_closed', 'Verwijderde plugins', 'bad', count($closed) . ' plugin(s) of thema(\'s) zijn uit de WordPress-bibliotheek gehaald', [
                        'WordPress haalt plugins weg bij een openstaand beveiligingslek of als de maker stopt. Er komen dan geen updates meer.',
                        'Zoek een vervangende plugin, zet die op, en verwijder daarna de oude via dashboard > Plugins > Deactiveren > Verwijderen.',
                    ], 3, $closed);
                }
                if (!$wfOn) {
                    $this->add('sec', $G, 'wp_vulndb', 'Kwetsbaarhedendatabase', 'info', 'Plugins en thema\'s zijn alleen op leeftijd gecontroleerd, niet op bekende lekken', [
                        'Zet een gratis Wordfence Intelligence-sleutel in de instellingen, dan vergelijkt de tool elke plugin, elk thema en WordPress zelf met de database van bekende lekken (CVE\'s).',
                        'Zo regel je de sleutel: maak een gratis account op https://www.wordfence.com, ga naar Account > Integrations (Wordfence Intelligence) en maak een API-sleutel aan. Zet die online als GitHub-secret WORDFENCE_KEY en lokaal in config.php bij \'wordfence_key\'.',
                    ], 0);
                }
            }
        }

        // ---------- JavaScript-bibliotheken
        $scripts = [];
        foreach ($this->xp ? $this->q('//script[@src]') : [] as $s) {
            $u = Http::absolute($s->getAttribute('src'), $this->finalUrl);
            if (str_starts_with($u, 'http')) {
                $scripts[] = $u;
            }
        }
        $scripts = array_values(array_unique($scripts));
        $found = []; // "npm@versie" => [npm, versie, url]
        $put = function (string $lib, string $v, string $u) use (&$found) {
            $found["{$lib}@{$v}"] ??= [$lib, $v, $u];
        };
        foreach ($scripts as $u) {
            $path = strtolower((string)parse_url($u, PHP_URL_PATH));
            $q = (string)parse_url($u, PHP_URL_QUERY);
            // versie in pad (cdnjs, jsdelivr, unpkg): /jquery/3.6.0/ of bootstrap@5.3.0
            foreach (array_keys(self::LIBS) as $lib) {
                $l = preg_quote($lib, '#');
                if (preg_match("#/{$l}[@/-](\d+\.\d+\.\d+)[/.]#", $path, $m)) {
                    $put($lib, $m[1], $u);
                }
            }
            // WordPress-core jQuery: ?ver= is betrouwbaar voor wp-includes
            if (preg_match('#/wp-includes/js/jquery/jquery(?:\.min)?\.js$#', $path) && preg_match('/ver=(\d+\.\d+\.\d+)/', $q, $m)) {
                $put('jquery', $m[1], $u);
            }
            if (preg_match('#/wp-includes/js/jquery/jquery-migrate(?:\.min)?\.js$#', $path) && preg_match('/ver=(\d+\.\d+\.\d+)/', $q, $m)) {
                $put('jquery-migrate', $m[1], $u);
            }
        }
        // banners lezen uit de eerste paar KB van de scripts (max 25)
        $sample = array_slice(array_values(array_filter($scripts, fn($u) => !preg_match('#googletagmanager|google-analytics|gstatic|recaptcha|facebook|hotjar|clarity|linkedin|bing\.com#i', $u))), 0, 25);
        $bodies = $sample ? Http::multi($sample, 'GET', 10, 6_000) : [];
        foreach ($bodies as $u => $r) {
            if ($r['status'] !== 200) {
                continue;
            }
            $head = substr($r['body'], 0, 6000);
            foreach (self::LIBS as $lib => [$label, $re]) {
                if (preg_match($re, $head, $m)) {
                    $v = $m[1] ?: ($m[2] ?? '');
                    // jQuery UI-banners noemen ook jQuery; sla dubbele treffers in hetzelfde bestand over
                    if ($v !== '' && !($lib === 'jquery' && preg_match('/jQuery UI/', $head))) {
                        $put($lib, $v, $u);
                    }
                }
            }
        }
        if ($found) {
            $osv = Vuln::osv(array_map(fn($f) => [$f[0], $f[1]], array_values($found)));
            if ($osv === null) {
                $this->add('sec', $G, 'libs_ok', 'JavaScript-bibliotheken', 'info', 'Gevonden: ' . implode(', ', array_map(fn($f) => self::LIBS[$f[0]][0] . ' ' . $f[1], $found)) . '. De kwetsbaarhedendatabase (OSV.dev) was even niet bereikbaar; draai de scan later opnieuw.', [], 0);
                $found = [];
            }
            $okLibs = [];
            foreach ($found as $key => [$lib, $ver, $src]) {
                $label = self::LIBS[$lib][0];
                $vul = $osv[$lib . '@' . Vuln::norm($ver)] ?? [];
                if (!$vul) {
                    $okLibs[] = "{$label} {$ver}";
                    continue;
                }
                $sev = array_column($vul, 'severity');
                $high = (bool)array_intersect($sev, ['HIGH', 'CRITICAL']);
                $fixes = array_filter(array_column($vul, 'fixed'));
                $fixTo = $fixes ? array_reduce($fixes, fn($c, $f) => $c === null || Vuln::lt($c, $f) ? $f : $c) : null;
                $owner = $this->owner($src);
                $how = match (true) {
                    str_starts_with($owner, 'plugin') => "Dit bestand wordt meegeleverd door {$owner}. Werk die plugin bij (dashboard > Plugins). Blijft de oude versie staan, dan wordt de plugin niet meer goed onderhouden: zoek een alternatief of meld het bij de maker.",
                    str_starts_with($owner, 'thema') => "Dit bestand wordt meegeleverd door het {$owner}. Werk het thema bij (Weergave > Thema's). Een thema dat nog {$label} {$ver} gebruikt, wordt waarschijnlijk niet meer onderhouden: vraag de bouwer van de site om het bestand te vervangen door de nieuwste versie, of plan een nieuw thema.",
                    $owner === 'WordPress zelf' => 'Dit bestand komt van WordPress zelf: werk WordPress bij (Dashboard > Updates).',
                    str_starts_with($owner, 'externe') => "Dit bestand wordt geladen van {$owner}. Pas in het template de URL aan naar de nieuwste versie" . ($fixTo ? " (minimaal {$fixTo})" : '') . '.',
                    default => "Vervang het bestand door de nieuwste versie" . ($fixTo ? " (minimaal {$fixTo})" : '') . '. Test daarna de onderdelen die het gebruiken (sliders, menu\'s, pop-ups).',
                };
                $this->add('sec', $G, 'lib_' . preg_replace('/[^a-z0-9]/', '', $lib . $ver), "{$label} {$ver}", $high ? 'bad' : 'warn', count($vul) . ' bekende kwetsbaarhe(i)d(en) in deze versie' . ($fixTo ? ", opgelost vanaf {$fixTo}" : ''), [
                    $how,
                    "Bestand: {$src}",
                    'Het risico hangt af van hoe de bibliotheek gebruikt wordt; de meeste van deze lekken zijn XSS (kwaadaardige scripts) en vereisen een tweede fout. Toch is bijwerken de enige echte oplossing.',
                ], $high ? 3 : 2, array_map([$this, 'vulnLine'], array_slice($vul, 0, 15)));
            }
            if ($okLibs) {
                $this->add('sec', $G, 'libs_ok', 'JavaScript-bibliotheken zonder bekende lekken', 'good', implode(', ', $okLibs), [], 1);
            }
        }

        // ---------- Server en PHP
        $G = 'Server en PHP';
        $sw = [];
        $srv = (string)$this->header('server');
        $pwr = (string)$this->header('x-powered-by');
        if (preg_match('#Apache/(\d+\.\d+\.\d+)#i', $srv, $m)) {
            $sw[] = ['Apache', 'apache-http-server', $m[1]];
        }
        if (preg_match('#nginx/(\d+\.\d+\.\d+)#i', $srv, $m)) {
            $sw[] = ['nginx', 'nginx', $m[1]];
        }
        if (preg_match('#PHP/(\d+\.\d+\.\d+)#i', $pwr . ' ' . $srv, $m)) {
            $sw[] = ['PHP', 'php', $m[1]];
        }
        foreach ($sw as [$label, $prod, $ver]) {
            $e = Vuln::eol($prod, $ver);
            if (!$e) {
                $this->add('sec', $G, 'srv_' . $prod, "{$label}-versie", 'info', "{$label} {$ver} (geen levenscyclusgegevens gevonden)", [], 0);
                continue;
            }
            $behind = $e['latest'] && Vuln::lt($ver, $e['latest']);
            $st = !$e['supported'] ? 'bad' : ($behind ? 'warn' : 'good');
            $eolTxt = is_string($e['eol']) ? date('d-m-Y', strtotime($e['eol'])) : null;
            $advice = [];
            if ($prod === 'php') {
                $newest = Vuln::newest('php');
                $advice = [
                    !$e['supported'] ? "PHP {$e['cycle']} krijgt sinds {$eolTxt} geen beveiligingsupdates meer. Nieuwe lekken in PHP worden voor deze versie niet meer gerepareerd." : "Er is een nieuwere patch: {$e['latest']}. Die bevat beveiligingsreparaties.",
                    'Waar: in je hostingpaneel. DirectAdmin: "Select PHP version" of "PHP-versie". Plesk: Websites & Domains > PHP. cPanel: "MultiPHP Manager". Kies ' . ($newest ? 'PHP ' . implode('.', array_slice(explode('.', $newest), 0, 2)) : 'de nieuwste versie') . ' of minimaal een versie die nog ondersteund wordt (zie https://www.php.net/supported-versions.php).',
                    $this->isWp ? 'Werk eerst WordPress, thema en plugins bij en maak een back-up. Controleer na het wisselen de site; gaat er iets mis, zet de vorige versie terug in hetzelfde menu.' : 'Test de site na het wisselen; gaat er iets mis, zet de vorige versie terug in hetzelfde menu.',
                    'Daarna: zet "expose_php" uit, zodat de versie niet meer zichtbaar is (zie "Softwareversies verborgen").',
                ];
            } else {
                $advice = [
                    !$e['supported'] ? "{$label} {$e['cycle']} wordt sinds {$eolTxt} niet meer ondersteund." : "Er is een nieuwere versie: {$e['latest']}.",
                    "De webserver beheert je hostingpartij. Vraag hen om {$label} bij te werken naar {$e['latest']} of nieuwer. Let op: sommige hosts (zoals Ubuntu/Debian-pakketten) repareren lekken zonder het versienummer te verhogen; vraag dat dan na.",
                    "Vraag tegelijk om het versienummer te verbergen (" . ($prod === 'nginx' ? 'server_tokens off' : 'ServerTokens Prod') . ').',
                ];
            }
            $this->add('sec', $G, 'srv_' . $prod, "{$label}-versie", $st, "{$label} {$ver}" . ($e['latest'] ? ", nieuwste in deze reeks {$e['latest']}" : '') . (!$e['supported'] ? ", niet meer ondersteund sinds {$eolTxt}" : ''), $st === 'good' ? [] : $advice, !$e['supported'] ? 3 : 1);
        }
        if (!$sw && ($srv || $pwr)) {
            $this->add('sec', $G, 'srv_hidden', 'Server- en PHP-versie', 'good', 'Versienummers niet zichtbaar' . ($srv ? " (server: {$srv})" : ''), [], 0.5);
        }

        // Headers ook buiten de homepage?
        $probe = $this->origin . '/sitetester-check-' . substr(md5($this->host), 0, 6) . '.txt';
        $asset = null;
        foreach ($scripts as $u) {
            if (parse_url($u, PHP_URL_HOST) === $this->host) {
                $asset = $u;
                break;
            }
        }
        $chk = Http::multi(array_filter([$probe, $asset]), 'GET', 10, 5_000);
        $homeHas = array_filter(['x-content-type-options', 'strict-transport-security', 'x-frame-options'], fn($h) => $this->header($h));
        if ($homeHas) {
            $missing = [];
            foreach ($chk as $u => $r) {
                if (!$r['status']) {
                    continue;
                }
                $lack = array_filter($homeHas, fn($h) => empty($r['headers'][$h]));
                if ($lack) {
                    $missing[] = ($u === $probe ? 'Foutpagina (404)' : 'Bestand ' . basename((string)parse_url($u, PHP_URL_PATH))) . ': mist ' . implode(', ', $lack);
                }
            }
            $this->add('sec', $G, 'headers_everywhere', 'Security headers op alle antwoorden', $missing ? 'warn' : 'good', $missing ? 'Headers staan wel op de homepage, maar niet op elk antwoord van de server' : 'Ook foutpagina\'s en bestanden krijgen de security headers', $missing ? [
                'Waarschijnlijk zet WordPress of een plugin de headers, in plaats van de webserver. Dan gelden ze niet voor bestanden (scripts, afbeeldingen, uploads) en foutpagina\'s.',
                'Waar: zet de headers in het bestand .htaccess in de webroot (public_html), bovenaan, buiten het blok "# BEGIN WordPress". Gebruik "Header always set", zodat ze ook bij fouten worden meegestuurd:' . "\n<IfModule mod_headers.c>\n  Header always set X-Content-Type-Options \"nosniff\"\n  Header always set Strict-Transport-Security \"max-age=31536000; includeSubDomains\"\n  Header always set X-Frame-Options \"SAMEORIGIN\"\n  Header always set Referrer-Policy \"strict-origin-when-cross-origin\"\n</IfModule>",
                'Gebruik je nginx of Cloudflare, zet ze dan daar (Cloudflare: Rules > Transform Rules > Modify Response Header).',
            ] : [], 1, $missing);
        }

        // HTTP-methoden
        $tr = Http::request($this->origin . '/', 'TRACE', 10, 5_000);
        $op = Http::request($this->origin . '/', 'OPTIONS', 10, 5_000);
        $allow = strtoupper(implode(',', $op['headers']['allow'] ?? []));
        $risky = array_values(array_filter(['TRACE', 'PUT', 'DELETE'], fn($m) => str_contains($allow, $m)));
        $traceOn = $tr['status'] === 200 && stripos($tr['body'], 'TRACE /') !== false;
        if ($traceOn && !in_array('TRACE', $risky, true)) {
            $risky[] = 'TRACE';
        }
        $this->add('sec', $G, 'methods', 'Onveilige HTTP-methoden uit', $risky ? 'warn' : 'good', $risky ? 'Server accepteert: ' . implode(', ', $risky) : 'TRACE, PUT en DELETE niet aangeboden', $risky ? [
            'TRACE kan in combinatie met andere fouten cookies lekken; PUT en DELETE horen op een gewone website niet open te staan.',
            "Apache (.htaccess):\nRewriteEngine On\nRewriteCond %{REQUEST_METHOD} ^(TRACE|TRACK|PUT|DELETE)\nRewriteRule .* - [F]",
            'Vraag je host ook om "TraceEnable off" in de Apache-configuratie.',
        ] : [], 1);

        // Oude TLS-versies
        if (str_starts_with($this->finalUrl, 'https://')) {
            $old = [];
            $tested = 0;
            foreach (['TLS 1.0' => STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT, 'TLS 1.1' => STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT] as $label => $method) {
                $ctx = stream_context_create(['ssl' => ['crypto_method' => $method, 'verify_peer' => false, 'verify_peer_name' => false, 'SNI_enabled' => true, 'peer_name' => $this->host, 'ciphers' => 'DEFAULT@SECLEVEL=0']]);
                $fp = @stream_socket_client("ssl://{$this->host}:443", $no, $str, 6, STREAM_CLIENT_CONNECT, $ctx);
                if ($fp) {
                    $meta = stream_get_meta_data($fp);
                    $proto = $meta['crypto']['protocol'] ?? '';
                    fclose($fp);
                    $tested++;
                    if (in_array($proto, ['TLSv1', 'TLSv1.1'], true)) {
                        $old[] = $label;
                    }
                } elseif (stripos((string)$str, 'unsupported protocol') === false && stripos((string)$str, 'no protocols available') === false) {
                    $tested++; // server weigerde: goed
                }
            }
            if ($tested) {
                $this->add('sec', $G, 'oldtls', 'Oude TLS-versies uit', $old ? 'warn' : 'good', $old ? 'Server accepteert nog ' . implode(' en ', $old) : 'TLS 1.0 en 1.1 worden geweigerd', $old ? [
                    'Deze oude versleuteling is niet meer veilig en wordt door browsers niet meer gebruikt. Alleen aanvallers en heel oude systemen hebben er nog iets aan.',
                    'Vraag je host om alleen TLS 1.2 en 1.3 toe te staan (Apache: "SSLProtocol -all +TLSv1.2 +TLSv1.3"; nginx: "ssl_protocols TLSv1.2 TLSv1.3;"). Via Cloudflare: SSL/TLS > Edge Certificates > Minimum TLS Version = 1.2.',
                ] : [], 1.5);
            }
        }

        // E-mailadressen in de broncode
        preg_match_all('/[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}/i', strip_tags($this->html) . ' ' . implode(' ', array_map(fn($n) => $n->getAttribute('href'), $this->xp ? $this->q('//a[starts-with(@href,"mailto:")]') : [])), $em);
        $mails = array_values(array_unique(array_filter(array_map('strtolower', $em[0]), fn($m) => !preg_match('/\.(png|jpe?g|gif|webp|svg|css|js)$/', $m) && !str_contains($m, 'sentry') && !str_contains($m, 'example.'))));
        if ($mails) {
            $this->add('sec', 'Informatielekken', 'emails', 'E-mailadressen leesbaar voor bots', 'info', count($mails) . ' adres(sen) leesbaar in de broncode', [
                'Bots verzamelen deze adressen voor spam en phishing. Voor een contactadres is dat vaak een bewuste keuze; zorg dan dat er een goed spamfilter op staat en gebruik algemene adressen (info@) in plaats van persoonlijke.',
                $this->isWp ? 'Wil je ze verbergen voor bots, maar zichtbaar houden voor bezoekers? De plugin "Email Address Encoder" doet dat automatisch.' : 'Of gebruik een contactformulier in plaats van een zichtbaar adres.',
            ], 0, $mails);
        }

        $this->dnsChecks();
    }

    /** DNS via DNS-over-HTTPS (Google), zodat we ook DNSSEC-validatie zien. */
    private function doh(string $name, string $type): array
    {
        $r = Http::request('https://dns.google/resolve?name=' . rawurlencode($name) . '&type=' . $type . '&do=1', 'GET', 8, 100_000);
        $j = json_decode($r['body'], true);
        return is_array($j) ? $j : [];
    }

    private function dnsChecks(): void
    {
        $G = 'Domein en e-mail';
        $domain = preg_replace('/^www\./', '', $this->host);
        $a = $this->doh($domain, 'A');
        if (!$a) {
            return; // DNS-dienst niet bereikbaar
        }
        $txt = fn(array $j) => array_map(fn($x) => trim(str_replace('" "', '', (string)$x['data']), '"'), array_filter($j['Answer'] ?? [], fn($x) => ($x['type'] ?? 0) === 16));

        // DNSSEC
        $sec = !empty($a['AD']);
        $this->add('sec', $G, 'dnssec', 'DNSSEC', $sec ? 'good' : 'warn', $sec ? 'Ingeschakeld en geldig' : 'Niet ingeschakeld', $sec ? [] : [
            'DNSSEC ondertekent je DNS-gegevens, zodat niemand bezoekers of e-mail ongemerkt naar een valse server kan sturen.',
            'Waar: bij de partij waar je domeinnaam staat (registrar). Vaak is het één schakelaar: TransIP: Domein > DNSSEC aan. Versio en Vimexx: Domeinbeheer > DNSSEC. Cloudflare: DNS > Settings > Enable DNSSEC (en daarna de DS-record bij je registrar invullen).',
        ], 1);

        // SPF
        $spf = array_values(array_filter($txt($this->doh($domain, 'TXT')), fn($t) => stripos($t, 'v=spf1') === 0));
        $hasMx = !empty(array_filter($this->doh($domain, 'MX')['Answer'] ?? [], fn($x) => ($x['type'] ?? 0) === 15));
        if (!$spf) {
            $this->add('sec', $G, 'spf', 'SPF (wie mag mailen namens jou)', $hasMx ? 'bad' : 'warn', 'Geen SPF-record', [
                'Zonder SPF kan iedereen e-mail versturen die van @' . $domain . ' lijkt te komen (phishing uit jouw naam).',
                'Waar: DNS-beheer bij je registrar of host. Voeg een TXT-record toe op ' . $domain . '. Je mailprovider geeft de juiste waarde, bijvoorbeeld Microsoft 365: "v=spf1 include:spf.protection.outlook.com -all", Google Workspace: "v=spf1 include:_spf.google.com ~all".' . ($hasMx ? '' : ' Verstuur je nooit mail vanaf dit domein, gebruik dan: "v=spf1 -all".'),
            ], 2);
        } else {
            $s = $spf[0];
            $weak = str_contains($s, '+all') || str_contains($s, '?all') || count($spf) > 1;
            $this->add('sec', $G, 'spf', 'SPF (wie mag mailen namens jou)', $weak ? 'warn' : 'good', count($spf) > 1 ? 'Meerdere SPF-records (ongeldig): ' . implode(' | ', $spf) : $s, $weak ? [
                count($spf) > 1 ? 'Er mag maar één SPF-record zijn. Voeg ze samen tot één TXT-record.' : 'Eindig het SPF-record met "-all" of "~all". "+all" of "?all" laat iedereen namens jou mailen.',
            ] : [], 2);
        }

        // DMARC
        $dm = array_values(array_filter($txt($this->doh('_dmarc.' . $domain, 'TXT')), fn($t) => stripos($t, 'v=DMARC1') === 0));
        $p = $dm && preg_match('/\bp=(\w+)/i', $dm[0], $m) ? strtolower($m[1]) : null;
        $st = !$dm ? ($hasMx ? 'bad' : 'warn') : ($p === 'none' ? 'warn' : 'good');
        $this->add('sec', $G, 'dmarc', 'DMARC (wat te doen met nepmail)', $st, $dm ? $dm[0] : 'Geen DMARC-record', $st === 'good' ? [] : [
            'DMARC vertelt mailservers wat ze moeten doen met mail die niet door SPF/DKIM komt: doorlaten, in spam zetten of weigeren.',
            $dm ? 'Je DMARC staat op p=none: nepmail wordt dan nog gewoon bezorgd. Controleer de rapporten een paar weken en zet het daarna op p=quarantine, later p=reject.' : 'Waar: DNS-beheer. Voeg een TXT-record toe met naam "_dmarc" en waarde:' . "\nv=DMARC1; p=quarantine; rua=mailto:" . ($this->email && str_ends_with($this->email, $domain) ? $this->email : "dmarc@{$domain}") . '; adkim=s; aspf=s',
            'Gratis rapportages lezen kan met bijvoorbeeld dmarcian, Postmark DMARC of Cloudflare DMARC Management.',
        ], 2);

        // CAA
        $caa = array_filter($this->doh($domain, 'CAA')['Answer'] ?? [], fn($x) => ($x['type'] ?? 0) === 257);
        $this->add('sec', $G, 'caa', 'CAA (wie mag certificaten uitgeven)', $caa ? 'good' : 'warn', $caa ? implode(', ', array_map(fn($x) => $x['data'], $caa)) : 'Geen CAA-record', $caa ? [] : [
            'Een CAA-record legt vast welke partij SSL-certificaten voor je domein mag uitgeven. Dat maakt een vals certificaat lastiger.',
            'Waar: DNS-beheer. Voeg een CAA-record toe op ' . $domain . ' met: 0 issue "letsencrypt.org" (pas aan als je certificaat van een andere partij komt; je huidige certificaat staat bij "SSL-certificaat").',
        ], 0.5);
    }
}
