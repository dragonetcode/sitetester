<?php
declare(strict_types=1);

namespace SiteTester;

/** Lighthouse-resultaten via de Google PageSpeed Insights API (v5). */
final class PageSpeed
{
    public static function run(string $url, string $strategy, ?string $key): array
    {
        $q = 'url=' . rawurlencode($url) . '&strategy=' . ($strategy === 'desktop' ? 'desktop' : 'mobile') . '&locale=nl';
        foreach (['performance', 'accessibility', 'best-practices', 'seo'] as $c) {
            $q .= '&category=' . $c;
        }
        if ($key) {
            $q .= '&key=' . rawurlencode($key);
        }
        $ch = curl_init('https://www.googleapis.com/pagespeedonline/v5/runPagespeed?' . $q);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 150, CURLOPT_ENCODING => '']);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $j = json_decode((string)$raw, true);
        if ($code !== 200 || !is_array($j) || empty($j['lighthouseResult'])) {
            $msg = $j['error']['message'] ?? ($err ?: "HTTP {$code}");
            $hint = null;
            if ($code === 429 || str_contains((string)$msg, 'Quota')) {
                $hint = 'De gratis anonieme limiet van Google is op. Maak een gratis API-sleutel aan (zie instructie onderaan de pagina) en zet hem in config.php.';
            }
            return ['ok' => false, 'error' => $msg, 'hint' => $hint];
        }
        return self::parse($j, $url, $strategy);
    }

    /** Zet een ruwe PageSpeed-respons om naar een compact resultaat. */
    public static function parse(array $j, string $url, string $strategy): array
    {
        if (empty($j['lighthouseResult'])) {
            return ['ok' => false, 'error' => $j['error']['message'] ?? 'Geen Lighthouse-resultaat'];
        }
        $lh = $j['lighthouseResult'];
        $scores = [];
        foreach ($lh['categories'] as $id => $c) {
            $scores[$id] = isset($c['score']) ? (int)round($c['score'] * 100) : null;
        }
        $a = $lh['audits'];
        $metric = fn($id) => isset($a[$id]) ? ['value' => $a[$id]['displayValue'] ?? null, 'score' => $a[$id]['score'] ?? null] : null;
        $lab = [
            'FCP' => $metric('first-contentful-paint'),
            'LCP' => $metric('largest-contentful-paint'),
            'TBT' => $metric('total-blocking-time'),
            'CLS' => $metric('cumulative-layout-shift'),
            'Speed Index' => $metric('speed-index'),
        ];
        $field = null;
        $le = $j['loadingExperience']['metrics'] ?? null;
        if ($le) {
            $map = ['LARGEST_CONTENTFUL_PAINT_MS' => 'LCP', 'INTERACTION_TO_NEXT_PAINT' => 'INP', 'CUMULATIVE_LAYOUT_SHIFT_SCORE' => 'CLS', 'FIRST_CONTENTFUL_PAINT_MS' => 'FCP', 'EXPERIMENTAL_TIME_TO_FIRST_BYTE' => 'TTFB'];
            foreach ($map as $k => $label) {
                if (isset($le[$k])) {
                    $p = $le[$k]['percentile'];
                    $field[$label] = [
                        'value' => $label === 'CLS' ? number_format($p / 100, 2) : ($p >= 1000 ? number_format($p / 1000, 1, ',', '') . ' s' : $p . ' ms'),
                        'category' => $le[$k]['category'] ?? null,
                    ];
                }
            }
            $field['_overall'] = $j['loadingExperience']['overall_category'] ?? null;
        }

        $issues = [];
        foreach ($lh['categories'] as $catId => $cat) {
            foreach ($cat['auditRefs'] as $ref) {
                $au = $a[$ref['id']] ?? null;
                if (!$au || !isset($au['score']) || $au['score'] === null) {
                    continue;
                }
                if (in_array($au['scoreDisplayMode'] ?? '', ['informative', 'notApplicable', 'manual'], true)) {
                    continue;
                }
                if (($ref['group'] ?? '') === 'metrics') {
                    continue;
                }
                if ($au['score'] >= 0.9) {
                    continue;
                }
                $savings = $au['metricSavings']['LCP'] ?? ($au['details']['overallSavingsMs'] ?? 0);
                $issues[] = [
                    'cat' => $catId,
                    'id' => $ref['id'],
                    'title' => $au['title'],
                    'display' => $au['displayValue'] ?? null,
                    'score' => $au['score'],
                    'weight' => $ref['weight'] ?? 0,
                    'savings' => $savings,
                    'description' => $au['description'] ?? '',
                    'items' => self::items($au + ['id' => $ref['id']]),
                    'advice' => self::advice($ref['id']),
                ];
            }
        }
        usort($issues, fn($x, $y) => [$y['weight'] > 0, $y['savings'], $y['weight']] <=> [$x['weight'] > 0, $x['savings'], $x['weight']]);

        return [
            'ok' => true,
            'strategy' => $strategy,
            'scores' => $scores,
            'lab' => $lab,
            'field' => $field,
            'issues' => $issues,
            'fetched' => $lh['fetchTime'] ?? null,
            'report_url' => 'https://pagespeed.web.dev/analysis?url=' . rawurlencode($url),
        ];
    }

    /** Regels uit de detailtabel: precies welk bestand, element of welke fout het is. */
    private static function items(array $au): array
    {
        $rows = $au['details']['items'] ?? [];
        // sommige audits (zoals layout-shifts/insights) nesten de echte tabel
        if ($rows && isset($rows[0]['items']) && is_array($rows[0]['items'])) {
            $rows = $rows[0]['items'];
        }
        $out = [];
        foreach (array_slice($rows, 0, 12) as $it) {
            if (!is_array($it)) {
                continue;
            }
            $parts = [];
            $desc = $it['description'] ?? null;
            if (is_string($desc) && $desc !== '') {
                $parts[] = $desc;
            }
            $loc = $it['sourceLocation'] ?? ($it['source'] ?? null);
            $locStr = null;
            if (is_array($loc) && !empty($loc['url'])) {
                $locStr = $loc['url'] . (isset($loc['line']) ? ':' . ($loc['line'] + 1) : '');
            }
            $label = $it['url'] ?? ($it['node']['snippet'] ?? null);
            if (!$label && !empty($it['node']['nodeLabel'])) {
                $label = $it['node']['nodeLabel'];
            }
            if (!$label) {
                foreach (['label', 'entity', 'groupLabel', 'text', 'name'] as $k) {
                    if (isset($it[$k]) && is_string($it[$k])) {
                        $label = $it[$k];
                        break;
                    }
                    if (isset($it[$k]['text']) && is_string($it[$k]['text'])) {
                        $label = $it[$k]['text'];
                        break;
                    }
                }
            }
            if ($label && !in_array($label, $parts, true)) {
                $parts[] = $label;
            }
            if ($locStr && $locStr !== $label) {
                $parts[] = 'in ' . $locStr;
            }
            if (!empty($it['node']['selector']) && is_string($label) && str_starts_with($label, '<')) {
                $parts[] = 'selector: ' . $it['node']['selector'];
            }
            if (!$parts) {
                continue;
            }
            $extra = '';
            if (isset($it['wastedBytes']) && $it['wastedBytes'] > 0) {
                $extra = ' (' . round($it['wastedBytes'] / 1024) . ' KB te besparen)';
            } elseif (isset($it['wastedMs']) && $it['wastedMs'] > 0) {
                $extra = ' (' . round($it['wastedMs']) . ' ms te besparen)';
            } elseif (isset($it['totalBytes']) && $it['totalBytes'] > 0) {
                $extra = ' (' . round($it['totalBytes'] / 1024) . ' KB)';
            } elseif (isset($it['cacheLifetimeMs'])) {
                $extra = ' (cache: ' . ($it['cacheLifetimeMs'] > 0 ? round($it['cacheLifetimeMs'] / 86400000, 1) . ' dagen' : 'geen') . ')';
            }
            $line = mb_substr(implode(' · ', array_map(fn($p) => trim(preg_replace('/\s+/', ' ', (string)$p)), $parts)), 0, 300) . $extra;
            if (($au['id'] ?? '') === 'errors-in-console') {
                $hint = self::consoleHint((string)$desc, (string)($locStr ?? ''), (string)($it['source'] ?? ''));
                if ($hint) {
                    $line .= "\n→ " . $hint;
                }
            }
            $out[] = $line;
        }
        return $out;
    }

    /** Uitleg bij een consolefout: wat het betekent en waar je het oplost. */
    public static function consoleHint(string $desc, string $url, string $source = ''): string
    {
        $who = '';
        if (preg_match('#/wp-content/plugins/([^/]+)/#', $url . ' ' . $desc, $m)) {
            $who = "Komt van plugin \"{$m[1]}\". ";
        } elseif (preg_match('#/wp-content/themes/([^/]+)/#', $url . ' ' . $desc, $m)) {
            $who = "Komt van thema \"{$m[1]}\". ";
        } elseif (preg_match('#https?://([^/]+)/#', $url, $m)) {
            $who = "Komt van {$m[1]}. ";
        }
        $d = strtolower($desc);
        return $who . match (true) {
            str_contains($d, 'status of 404') => 'Er wordt een bestand opgevraagd dat niet bestaat. Zoek de URL op (in het thema, een plugin of de pagina-inhoud) en verwijder of corrigeer de verwijzing. Bij WordPress: vaak een oude afbeelding of een bestand van een verwijderde plugin; zoek de bestandsnaam met de plugin "Better Search Replace" (alleen zoeken).',
            str_contains($d, 'status of 403') => 'De server weigert dit bestand. Vaak een beveiligingsplugin, hotlink-bescherming of een verkeerde bestandsrechten-instelling. Controleer de map en de rechten (644 voor bestanden).',
            str_contains($d, 'status of 5') => 'De server geeft een fout bij dit verzoek. Bekijk het foutlogboek van je hosting (error_log) op het tijdstip van de scan.',
            str_contains($d, 'cors') || str_contains($d, 'access-control-allow-origin') => 'Een bestand van een ander domein wordt geblokkeerd (CORS). Laad het van je eigen domein, of laat het andere domein de header Access-Control-Allow-Origin meesturen. Bij lettertypen: zet ze lokaal (plugin "OMGF" voor Google Fonts).',
            str_contains($d, 'content security policy') => 'Je eigen Content-Security-Policy blokkeert dit. Voeg het genoemde domein toe aan de juiste regel (script-src, img-src, connect-src of frame-src), of verwijder het script als je het niet gebruikt.',
            str_contains($d, 'mixed content') => 'Er wordt iets via http:// geladen op een https-pagina. Vervang http:// door https:// in die URL.',
            str_contains($d, 'is not defined') || str_contains($d, 'is not a function') || str_contains($d, 'cannot read prop') || str_contains($d, 'undefined') => 'Een JavaScript-fout: een script verwacht iets wat er niet is (vaak een script dat te vroeg laadt, of jQuery dat wordt uitgesteld). Komt het na een update of na het aanzetten van "JavaScript uitstellen/combineren" in een cache-plugin (WP Rocket, LiteSpeed, Autoptimize)? Zet die optie dan uit voor dit bestand. Anders: werk de genoemde plugin of het thema bij.',
            str_contains($d, 'err_blocked_by_client') => 'Geblokkeerd door een adblocker of privacy-instelling van de testbrowser. Meestal geen probleem van de site zelf.',
            str_contains($d, 'recaptcha') => 'reCAPTCHA-melding: controleer bij Google reCAPTCHA of dit domein is toegevoegd aan de sleutel.',
            str_contains($d, 'third-party cookie') || str_contains($d, 'cookie') => 'Een cookie-melding van de browser, meestal door een extern script (advertenties, video, chat). Niet altijd op te lossen; laad zulke scripts pas na toestemming via je cookiebanner.',
            $source === 'network' => 'Een netwerkverzoek mislukt. Controleer of de URL nog klopt en bereikbaar is.',
            default => 'Open de site in Chrome, druk F12 en kies het tabblad Console. Daar zie je dezelfde fout; klik op de bestandsnaam rechts om de regel te zien die de fout geeft.',
        };
    }

    /** Concreet stappenplan per Lighthouse-audit (Nederlands, met waar je het aanpast). */
    public static function advice(string $id): array
    {
        $wpCache = 'Bij WordPress regelt een cache-plugin dit meestal met een paar vinkjes: WP Rocket, LiteSpeed Cache (als je host LiteSpeed gebruikt), W3 Total Cache of Autoptimize.';
        $map = [
            'errors-in-console' => ['Hieronder staat per fout wat hij betekent en waar je hem oplost.', 'Zelf bekijken: open de site in Chrome, druk F12 > tabblad Console en herlaad de pagina. Rode regels zijn fouten; rechts staat welk bestand en welke regel.', 'Na het oplossen: draai Lighthouse opnieuw om te controleren of de fouten weg zijn.'],
            'inspector-issues' => ['Chrome meldt problemen in het tabblad Issues (F12 > Issues, of het blauwe vlaggetje in de console). Vaak gaat het om cookies zonder SameSite, gemengde inhoud of een te strenge CSP.', 'De regels hieronder zeggen welk type probleem het is.'],
            'deprecations' => ['De site gebruikt browserfuncties die binnenkort verdwijnen. Hieronder staat welk bestand. Meestal komt het uit een plugin of extern script: werk die bij.'],
            'third-party-cookies' => ['Externe scripts zetten cookies die browsers gaan blokkeren. Laad deze scripts pas na toestemming (cookiebanner) of vervang ze door een privacyvriendelijke variant (bijv. YouTube via youtube-nocookie.com).'],
            'image-size-responsive' => ['Afbeeldingen zijn kleiner dan nodig voor scherpe weergave op dit scherm. Upload ze op minimaal 2x de getoonde breedte.'],
            'image-aspect-ratio' => ['Afbeeldingen worden uitgerekt of samengedrukt. Geef ze in CSS alleen een breedte (height: auto) of gebruik object-fit: cover.'],
            'uses-responsive-images' => ['Afbeeldingen zijn groter dan ze getoond worden. Upload ze niet groter dan nodig (meestal max. 1920 px breed) en laat WordPress verschillende formaten maken (gebeurt automatisch bij afbeeldingen uit de mediabibliotheek).', 'Bij page builders: kies bij de afbeelding een kleiner formaat ("Large" of "Medium Large" in plaats van "Full").'],
            'offscreen-images' => ['Afbeeldingen onder de vouw laden meteen. Zet "lazy loading" aan: WordPress doet dit standaard; anders via je cache-plugin (WP Rocket: Media > LazyLoad). Let op: de eerste grote afbeelding bovenaan juist níet lazy laden.'],
            'modern-image-formats' => ['Gebruik WebP of AVIF in plaats van JPG/PNG: vaak 30 tot 50% kleiner.', 'WordPress: plugin "Converter for Media" of "EWWW Image Optimizer" zet bestaande afbeeldingen automatisch om.'],
            'uses-optimized-images' => ['Comprimeer de afbeeldingen. WordPress: "EWWW Image Optimizer", "ShortPixel" of "Imagify" doen dit automatisch, ook voor bestaande afbeeldingen (bulkoptimalisatie).'],
            'image-delivery-insight' => ['Afbeeldingen kunnen kleiner: juiste afmetingen, WebP/AVIF en compressie.', 'WordPress: "Converter for Media" (WebP) plus "EWWW Image Optimizer" (compressie). Upload niet groter dan 1920 px breed.'],
            'render-blocking-resources' => ['CSS en scripts in de <head> houden het tonen van de pagina tegen. Stel scripts uit (defer) en laad alleen kritieke CSS direct.', $wpCache . ' Zoek naar "JavaScript uitstellen" (defer) en "Critical CSS / Unused CSS verwijderen". Test na het aanzetten of menu\'s en sliders nog werken.'],
            'render-blocking-insight' => ['CSS en scripts in de <head> houden het tonen van de pagina tegen. Stel scripts uit (defer) en laad alleen kritieke CSS direct.', $wpCache . ' Zoek naar "JavaScript uitstellen" (defer) en "Critical CSS".'],
            'unused-css-rules' => ['Er wordt veel CSS geladen die deze pagina niet gebruikt, vaak van plugins die op elke pagina hun stijl laden.', 'WP Rocket: "Ongebruikte CSS verwijderen". Of laad plugins alleen waar nodig met "Asset CleanUp" of "Perfmatters".'],
            'unused-javascript' => ['Er wordt JavaScript geladen die deze pagina niet gebruikt. Kijk in de lijst welke plugin of dienst het is.', 'Schakel plugins per pagina uit met "Asset CleanUp" of "Perfmatters" (bijv. formulier-scripts alleen op de contactpagina), en stel externe scripts uit (WP Rocket: "JavaScript-uitvoering uitstellen").'],
            'unminified-css' => ['CSS-bestanden zijn niet verkleind. ' . $wpCache . ' Zet "CSS verkleinen (minify)" aan.'],
            'unminified-javascript' => ['JavaScript-bestanden zijn niet verkleind. ' . $wpCache . ' Zet "JavaScript verkleinen (minify)" aan.'],
            'uses-text-compression' => ['Bestanden worden zonder compressie verstuurd. Zet gzip of Brotli aan.', "Apache (.htaccess):\n<IfModule mod_deflate.c>\n  AddOutputFilterByType DEFLATE text/html text/css application/javascript application/json image/svg+xml\n</IfModule>", 'Of vraag je host / zet het aan in je cache-plugin.'],
            'uses-long-cache-ttl' => ['Statische bestanden mogen niet lang in de browser bewaard worden, dus terugkerende bezoekers downloaden ze opnieuw.', "Apache (.htaccess):\n<IfModule mod_expires.c>\n  ExpiresActive On\n  ExpiresByType image/webp \"access plus 1 year\"\n  ExpiresByType image/jpeg \"access plus 1 year\"\n  ExpiresByType image/png \"access plus 1 year\"\n  ExpiresByType text/css \"access plus 1 year\"\n  ExpiresByType application/javascript \"access plus 1 year\"\n  ExpiresByType font/woff2 \"access plus 1 year\"\n</IfModule>", 'Externe bestanden (Google, Facebook) kun je niet aanpassen; die mag je negeren.'],
            'cache-insight' => ['Statische bestanden mogen niet lang in de browser bewaard worden. Zet een cacheduur van een jaar op afbeeldingen, CSS, JS en lettertypen (via .htaccess, je cache-plugin of je host). Externe bestanden kun je negeren.'],
            'server-response-time' => ['De server reageert traag op het eerste verzoek. Zet paginacache aan (cache-plugin of server-cache bij je host) en controleer de PHP-versie (8.2 of nieuwer is merkbaar sneller).', 'Blijft het traag met cache? Dan is de hosting te licht of vertraagt een plugin de site: test met "Query Monitor".'],
            'document-latency-insight' => ['Het eerste HTML-document laadt traag. Zet paginacache aan, gebruik compressie en voorkom redirects naar de homepage.'],
            'redirects' => ['De pagina gaat via een of meer doorverwijzingen. Link direct naar de uiteindelijke URL (met https en de juiste www-variant).'],
            'font-display' => ['Tekst is onzichtbaar zolang lettertypen laden. Voeg font-display: swap toe; bij Google Fonts: zet ze lokaal met de plugin "OMGF" (die doet dit automatisch).'],
            'font-display-insight' => ['Tekst is onzichtbaar zolang lettertypen laden. Voeg font-display: swap toe; bij Google Fonts: plugin "OMGF".'],
            'lcp-lazy-loaded' => ['De grootste afbeelding bovenaan wordt lazy geladen en verschijnt daardoor laat. Zet lazy loading uit voor die ene afbeelding (WP Rocket: uitsluiten; Elementor: bij de afbeelding "Lazy load" uit; of voeg fetchpriority="high" toe).'],
            'prioritize-lcp-image' => ['Laad de grootste afbeelding bovenaan eerder: voeg een preload toe of fetchpriority="high". WP Rocket en Perfmatters hebben hiervoor een optie ("Preload critical images").'],
            'lcp-discovery-insight' => ['De grootste afbeelding bovenaan wordt laat ontdekt. Zet hem niet als CSS-achtergrond maar als <img>, niet lazy, en met fetchpriority="high".'],
            'largest-contentful-paint-element' => ['Dit is het grootste element dat bij het laden verschijnt. Maak dat zo licht mogelijk: kleine WebP-afbeelding, niet lazy, geen animatie bij het binnenkomen.'],
            'layout-shifts' => ['Onderdelen verspringen tijdens het laden. Geef afbeeldingen en video\'s een vaste breedte en hoogte, reserveer ruimte voor banners en cookiemeldingen, en voorkom lettertypes die later inladen.'],
            'cls-culprits-insight' => ['Onderdelen verspringen tijdens het laden. Hieronder staat welke. Geef afbeeldingen breedte en hoogte, reserveer ruimte voor banners en laad lettertypen met font-display: swap.'],
            'unsized-images' => ['Afbeeldingen zonder width/height laten de pagina verspringen. Voeg ze toe in de HTML; bij WordPress-afbeeldingen uit de mediabibliotheek gaat dat vanzelf, bij page builders vaak via een instelling.'],
            'total-byte-weight' => ['De pagina is zwaar. Kijk in de lijst welke bestanden het grootst zijn: meestal afbeeldingen, video\'s of grote scripts.'],
            'dom-size' => ['De pagina heeft heel veel HTML-elementen. Dat komt vaak door page builders met veel geneste secties. Vereenvoudig de opbouw of verdeel lange pagina\'s.'],
            'dom-size-insight' => ['De pagina heeft heel veel HTML-elementen, vaak door geneste secties in een page builder. Vereenvoudig de opbouw.'],
            'bootup-time' => ['JavaScript kost veel rekentijd. Kijk welke scripts bovenaan de lijst staan en stel ze uit of verwijder ze.'],
            'mainthread-work-breakdown' => ['De browser is lang bezig met scripts en opmaak. Verminder (externe) scripts en stel ze uit tot na het laden.'],
            'third-party-summary' => ['Externe diensten (tracking, chat, video) vertragen de pagina. Verwijder wat je niet gebruikt en laad de rest pas na interactie of toestemming.'],
            'third-parties-insight' => ['Externe diensten vertragen de pagina. Verwijder wat je niet gebruikt en laad de rest pas na interactie of toestemming.'],
            'legacy-javascript' => ['Er wordt oude JavaScript-code meegestuurd voor oude browsers. Meestal uit een plugin of thema; werk die bij.'],
            'legacy-javascript-insight' => ['Er wordt oude JavaScript-code meegestuurd voor oude browsers. Meestal uit een plugin of thema; werk die bij.'],
            'duplicated-javascript' => ['Dezelfde bibliotheek wordt meerdere keren geladen (bijv. twee keer jQuery of Swiper). Zoek welke plugin of het thema een eigen kopie laadt en schakel die uit.'],
            'uses-rel-preconnect' => ['Maak alvast verbinding met belangrijke externe domeinen. Voeg in de <head> toe: <link rel="preconnect" href="https://het-domein">. WP Rocket en Perfmatters hebben hier een veld voor.'],
            'color-contrast' => ['Tekst heeft te weinig contrast met de achtergrond. Hieronder staan de elementen. Maak de tekst donkerder of de achtergrond lichter (minimaal 4,5:1; check met https://webaim.org/resources/contrastchecker/).', 'Waar: meestal in de thema-instellingen (Weergave > Customizer > Kleuren) of in de stijl van de sectie in je page builder.'],
            'image-alt' => ['Afbeeldingen zonder alt-tekst. Mediabibliotheek > klik op de afbeelding > vul "Alternatieve tekst" in.'],
            'link-name' => ['Links zonder leesbare naam (vaak icoontjes zoals social media). Voeg een aria-label toe, bijv. aria-label="LinkedIn".'],
            'button-name' => ['Knoppen zonder leesbare naam (vaak icoonknoppen zoals menu of zoeken). Voeg een aria-label toe.'],
            'label' => ['Formuliervelden zonder label. Zet in je formulierplugin de labels aan (eventueel visueel verborgen).'],
            'heading-order' => ['Koppen slaan een niveau over. Zie het onderdeel Kopstructuur in het SEO-deel voor de exacte koppen.'],
            'target-size' => ['Klikbare elementen zijn te klein of staan te dicht op elkaar voor vingers. Maak ze minimaal 24x24 px (liever 44x44) met ruimte ertussen.'],
            'tap-targets' => ['Klikbare elementen zijn te klein of staan te dicht op elkaar. Maak ze minimaal 44x44 px met ruimte ertussen.'],
            'html-has-lang' => ['Voeg een taal toe aan de pagina: <html lang="nl">. WordPress: Instellingen > Algemeen > Taal van de site.'],
            'meta-viewport' => ['Zoomen is uitgeschakeld of de viewport-tag mist. Gebruik: <meta name="viewport" content="width=device-width, initial-scale=1">.'],
            'viewport-insight' => ['Gebruik <meta name="viewport" content="width=device-width, initial-scale=1"> en sta zoomen toe.'],
            'is-crawlable' => ['Google mag deze pagina niet indexeren (noindex). WordPress: Instellingen > Lezen > vinkje "Zoekmachines ontmoedigen" uitzetten.'],
            'crawlable-anchors' => ['Links zonder geldige href (bijv. href="#" of javascript:). Gebruik echte URL\'s zodat Google ze kan volgen.'],
            'link-text' => ['Links met nietszeggende tekst zoals "klik hier" of "lees meer". Maak de tekst beschrijvend ("Bekijk onze tarieven").'],
            'canonical' => ['De canonical-URL is ongeldig. Controleer in je SEO-plugin bij de pagina het veld "Canonieke URL"; meestal leeg laten.'],
            'hreflang' => ['De taalverwijzingen (hreflang) kloppen niet. Controleer de instellingen van je vertaalplugin (WPML/Polylang).'],
            'robots-txt' => ['robots.txt bevat fouten. Zie het onderdeel robots.txt in het SEO-deel.'],
            'csp-xss' => ['De Content-Security-Policy beschermt niet goed tegen XSS. Zie het onderdeel Content-Security-Policy in het security-deel.'],
            'no-document-write' => ['Een script gebruikt document.write. Dit komt meestal uit een oud extern script (advertenties, widgets): vervang of verwijder het.'],
            'uses-passive-event-listeners' => ['Scrollen kan haperen door een script. Meestal uit een plugin of thema; werk die bij.'],
            'paste-preventing-inputs' => ['Een formulier blokkeert plakken (bijv. in een wachtwoord- of e-mailveld). Zet dat uit in de formulierinstellingen.'],
            'valid-source-maps' => ['Grote eigen scripts hebben geen source map. Alleen relevant voor ontwikkelaars; kun je negeren.'],
            'efficient-animated-content' => ['Gebruik video (MP4/WebM) in plaats van grote GIF-animaties.'],
            'forced-reflow-insight' => ['Een script vraagt herhaaldelijk afmetingen op terwijl de pagina wordt opgebouwd. Meestal uit een slider- of animatie-plugin; werk die bij of laad hem uitgesteld.'],
            'network-dependency-tree-insight' => ['Bestanden laden in een lange keten na elkaar. Laad belangrijke bestanden eerder (preload) en verwijder onnodige tussenstappen.'],
        ];
        return $map[$id] ?? [];
    }
}
