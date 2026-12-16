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
                    'items' => self::items($au),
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

    /** Eerste paar regels uit de detailtabel (bijv. welke afbeeldingen te groot zijn). */
    private static function items(array $au): array
    {
        $out = [];
        foreach (array_slice($au['details']['items'] ?? [], 0, 6) as $it) {
            $label = $it['url'] ?? ($it['node']['snippet'] ?? ($it['source']['url'] ?? ($it['label'] ?? null)));
            if (is_string($label) && $label !== '') {
                $extra = '';
                if (isset($it['wastedBytes'])) {
                    $extra = ' (' . round($it['wastedBytes'] / 1024) . ' KB te besparen)';
                } elseif (isset($it['wastedMs'])) {
                    $extra = ' (' . round($it['wastedMs']) . ' ms)';
                }
                $out[] = mb_substr($label, 0, 160) . $extra;
            }
        }
        return $out;
    }
}
