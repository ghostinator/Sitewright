<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** Per-page audit checks: pure functions over the analysis array (SeoAnalyzer::analyseHtml), the fetch response and the DOM; no network. */
final class AuditChecks
{
    /** Required properties per schema.org type; "a|b" means at least one of them. */
    public const SCHEMA_REQUIRED = [
        'Organization' => ['name'],
        'LocalBusiness' => ['name', 'address'],
        'Article' => ['headline', 'image', 'datePublished', 'author'],
        'BlogPosting' => ['headline', 'image', 'datePublished', 'author'],
        'NewsArticle' => ['headline', 'image', 'datePublished', 'author'],
        'Product' => ['name', 'offers|review|aggregateRating'],
        'BreadcrumbList' => ['itemListElement'],
        'FAQPage' => ['mainEntity'],
        'Event' => ['name', 'startDate', 'location'],
    ];

    /** @return list<array{0:string,1:string}> [code, detail] */
    public static function page(array $a, array $res, \DOMDocument $dom): array   // $dom: part of the contract; today every fact is already in $a
    {
        $out = [];
        $final = (string)($res['final_url'] ?? '');
        $host = self::host($final);

        $o = $a['headings']['order'] ?? [];
        for ($i = 1; $i < count($o); $i++) {
            if ($o[$i] > $o[$i - 1] + 1) { $out[] = ['heading_skip', 'H' . $o[$i - 1] . ' then H' . $o[$i]]; break; }
        }

        $missing = array_keys(array_filter($a['social'] ?? [], static fn ($v) => !$v));
        if ($missing !== []) { $out[] = ['social_tags_missing', 'Missing: ' . implode(', ', $missing)]; }

        $mixed = $a['mixed'] ?? [];
        $csp = $res['headers']['content-security-policy'] ?? '';   // the browser upgrades every http address itself when the page asks for it
        $upgrades = preg_match('/(^|[;,])\s*upgrade-insecure-requests\b/i', is_array($csp) ? implode(', ', $csp) : (string)$csp) === 1;
        if ($mixed !== [] && str_starts_with($final, 'https://') && !$upgrades) { $out[] = ['mixed_content', count($mixed) . ' insecure resource(s), e.g. ' . implode(', ', array_slice($mixed, 0, 3))]; }

        $can = $a['links_canonical'] ?? [];
        if (count($can) > 1) { $out[] = ['canonical_multiple', count($can) . ' canonical tags']; }
        foreach ($can as $c) {
            $abs = $c === '' ? null : Url::resolve($final, $c);
            if ($abs !== null && self::host($abs) !== $host) { $out[] = ['canonical_offsite', 'Points to ' . $abs]; break; }
        }

        $imgs = $a['images']['images'] ?? [];
        $noDims = count(array_filter($imgs, static fn ($i) => empty($i['has_dims'])));
        if ($noDims > 0) { $out[] = ['image_no_dimensions', $noDims . ' of ' . count($imgs) . ' images have no width and height']; }
        $notLazy = count(array_filter(array_slice($imgs, 2), static fn ($i) => empty($i['lazy'])));
        if ($notLazy >= (int)Config::get('audit.lazy_min_images')) { $out[] = ['image_not_lazy', $notLazy . ' images below the first two are not lazy-loaded']; }

        $bytes = (int)($res['bytes'] ?? 0);
        if ($bytes > (int)Config::get('audit.html_max_kb') * 1024) { $out[] = ['page_heavy', (int)round($bytes / 1024) . ' KB of HTML']; }

        $errs = (int)($a['schema_errors'] ?? 0);
        if ($errs > 0) { $out[] = ['schema_invalid', $errs . ' structured-data block(s) are not valid JSON']; }
        $miss = self::schemaMissing($a['structured_data']['schemas'] ?? []);
        if ($miss !== []) { $out[] = ['schema_missing_fields', implode('; ', $miss)]; }

        $hl = $a['hreflang'] ?? [];
        if ($hl !== []) {
            $bad = array_values(array_filter(array_column($hl, 'lang'), static fn ($l) => !preg_match('/^(x-default|[a-z]{2,3}(-[a-z]{4})?(-([a-z]{2}|\d{3}))?)$/i', (string)$l)));
            if ($bad !== []) { $out[] = ['hreflang_bad_code', 'Invalid: ' . implode(', ', array_slice($bad, 0, 5))]; }
            $key = static fn (string $u): string => self::host($u) . '|' . rtrim((string)parse_url($u, PHP_URL_PATH), '/') . '|' . (string)parse_url($u, PHP_URL_QUERY);
            if (!in_array($key($final), array_map(static fn ($h) => $key((string)$h['href']), $hl), true)) { $out[] = ['hreflang_no_self', 'This page is not in its own hreflang set']; }
            if (!in_array('x-default', array_map('strtolower', array_column($hl, 'lang')), true)) { $out[] = ['hreflang_no_x_default', 'No x-default entry']; }
        }
        return $out;
    }

    /**
     * Checks that need several pages or site-level files at once. Pure: every fetch was done by the caller.
     * @param array<string,array{noindex?:bool,canon?:string,hl?:list<string>}> $pages crawled pages keyed by final URL ('canon' = resolved first canonical, 'hl' = hreflang hrefs)
     * @param array<string,array{status:int,final:?string,redirected:bool,hops:list<string>,loop:bool}> $fetches keyed by requested URL (every internal fetch)
     * @param array{urls:list<string>,files:list<string>,error:?string,partial?:bool,skip?:bool} $sitemap SitemapReader::read() result; skip=true means it was not read (setting is 0)
     * @param array{rules:array{disallow:list<string>,allow:list<string>,sitemaps:list<string>},status:int} $robots Robots::fetch() result; only status 200 counts
     * @return list<array{0:string,1:string,2:string}> [code, url, detail]
     */
    public static function crossPage(array $pages, array $fetches, array $sitemap, array $robots, string $base): array
    {
        $out = [];
        $origin = Url::origin(Url::normalize($base) ?? $base) ?? rtrim($base, '/');
        $final = static fn (string $u): string => ($fetches[$u]['final'] ?? null) !== null ? (Url::normalize((string)$fetches[$u]['final']) ?? (string)$fetches[$u]['final']) : $u;

        foreach ($fetches as $url => $f) {
            if (!empty($f['loop'])) { $out[] = ['redirect_loop', $url, 'The address keeps redirecting and never reaches a page']; }
            elseif (count($f['hops'] ?? []) >= 2) {
                $d = implode(' → ', array_merge($f['hops'], [(string)$f['final']]));
                if (mb_strlen($d) >= 500) { $d = $f['hops'][0] . ' → … → ' . (string)$f['final']; }   // the detail column holds 500 characters: keep the first and the final address whole
                $out[] = ['redirect_chain', $f['hops'][0], $d];
            }
        }

        foreach ($pages as $url => $p) {
            $c = (string)($p['canon'] ?? '');
            if ($c !== '' && self::key($c) !== self::key($url) && isset($fetches[$c])) {
                $f = $fetches[$c]; $t = $final($c);
                if ($f['status'] >= 400) { $out[] = ['canonical_broken', $url, 'Canonical ' . $c . ' answers HTTP ' . $f['status']]; }
                elseif ($f['status'] > 0 && !empty($f['redirected']) && $t !== $c) { $out[] = ['canonical_redirects', $url, 'Canonical ' . $c . ' redirects to ' . $t]; }
                elseif (!empty($pages[$t]['noindex'])) { $out[] = ['canonical_noindex', $url, 'Canonical ' . $c . ' is excluded from search results']; }
            }
            $n = 0;
            foreach ($p['hl'] ?? [] as $href) {
                $t = Url::normalize((string)$href);
                if ($t === null || self::key($t) === self::key($url)) { continue; }
                $t = isset($pages[$t]) ? $t : (isset($fetches[$t]) ? $final($t) : $t);
                if (!isset($pages[$t])) { continue; }
                if (!in_array(self::key($url), array_map([self::class, 'key'], $pages[$t]['hl'] ?? []), true) && $n++ < 5) { $out[] = ['hreflang_no_return', $url, $t . ' does not list this page in its hreflang set']; }
            }
        }

        if ($robots['status'] === 200) {
            $r = $robots['rules'];
            if (in_array('/', $r['disallow'], true) || in_array('/*', $r['disallow'], true)) {
                if (array_intersect(['/', '/*', '/$'], $r['allow']) === []) { $out[] = ['robots_blocks_all', $origin . '/robots.txt', 'robots.txt tells every crawler to stay away from the whole site']; }
            }
            if (($r['sitemaps'] ?? []) === []) { $out[] = ['robots_missing_sitemap', $origin . '/robots.txt', 'robots.txt has no Sitemap: line']; }
        }

        if (empty($sitemap['skip'])) {
            $urls = $sitemap['urls'] ?? [];
            if ($urls === []) { if (empty($sitemap['partial'])) { $out[] = ['sitemap_missing', $origin . '/', (string)($sitemap['error'] ?? 'No sitemap found')]; } }   // a sitemap that exists but could not be read (too large, 5xx, timed out, .gz) is not "missing"
            else {
                $listed = [];
                foreach ($urls as $u) {
                    $n = Url::normalize($u); if ($n === null) { continue; }
                    $listed[self::key($n)] = true;
                    if ($robots['status'] === 200 && self::host($n) === self::host($origin) && Robots::blocks($robots['rules'], (string)parse_url($n, PHP_URL_PATH) . (($q = parse_url($n, PHP_URL_QUERY)) ? '?' . $q : ''))) {
                        $out[] = ['sitemap_blocked', $n, 'Listed in the sitemap but blocked by robots.txt']; continue;
                    }
                    $f = $fetches[$n] ?? null; if ($f === null) { continue; }   // never fetched (page cap): nothing is known
                    if ($f['status'] >= 400) { $out[] = ['sitemap_error', $n, 'Listed in the sitemap but answers HTTP ' . $f['status']]; }
                    elseif ($f['status'] > 0 && !empty($f['redirected']) && $final($n) !== $n) { $out[] = ['sitemap_redirects', $n, 'Listed in the sitemap but redirects to ' . $final($n)]; }
                    elseif (!empty($pages[$final($n)]['noindex'])) { $out[] = ['sitemap_noindex', $n, 'Listed in the sitemap but excluded from search results']; }
                }
                if (empty($sitemap['partial']) && count($urls) < (int)Config::get('audit.sitemap_urls_max')) {   // a sitemap read only in part (cap, failed or unreadable files) cannot show what is missing
                    $m = 0;
                    foreach ($pages as $url => $p) {
                        if ($m >= 20) { break; }
                        $c = (string)($p['canon'] ?? '');
                        if (!empty($p['noindex']) || ($c !== '' && self::key($c) !== self::key($url)) || isset($listed[self::key($url)])) { continue; }
                        $out[] = ['indexable_not_in_sitemap', $url, 'Crawled and indexable, but not listed in the sitemap']; $m++;
                    }
                }
            }
        }
        return $out;
    }

    /** URL identity that ignores scheme, www. and a trailing slash. */
    /**
     * Security headers of the start page as the crawler received them. HSTS only counts on https. X-Frame-Options or a CSP frame-ancestors satisfies the frame check.
     * @param array<string,string|list<string>> $responseHeaders
     * @return list<array{0:string,1:string}> [code, detail]
     */
    public static function headers(array $responseHeaders, string $finalUrl): array
    {
        $h = [];
        foreach ($responseHeaders as $k => $v) { $h[strtolower((string)$k)] = is_array($v) ? implode(', ', $v) : (string)$v; }
        $out = [];
        if (str_starts_with(strtolower($finalUrl), 'https://') && empty($h['strict-transport-security'])) { $out[] = ['hdr_hsts', 'No Strict-Transport-Security header']; }
        if (strtolower(trim($h['x-content-type-options'] ?? '')) !== 'nosniff') { $out[] = ['hdr_nosniff', 'No X-Content-Type-Options: nosniff header']; }
        if (empty($h['x-frame-options']) && !preg_match('/(^|[;,])\s*frame-ancestors\b/i', $h['content-security-policy'] ?? '')) { $out[] = ['hdr_frame', 'No X-Frame-Options header and no frame-ancestors in a Content-Security-Policy']; }
        if (empty($h['referrer-policy'])) { $out[] = ['hdr_referrer', 'No Referrer-Policy header']; }
        return $out;
    }

    /**
     * HEAD each image (at most $maxChecks requests) and flag those whose Content-Length is over $maxKb. A missing length, a failed request or a passed deadline skips the image.
     * @param list<string> $imageUrls @return list<array{0:string,1:string,2:string}> [code, image url, detail]
     */
    public static function imageSizes(SafeHttpClient $c, array $imageUrls, int $maxKb, int $maxChecks, float $deadline): array
    {
        $out = [];
        foreach (array_slice(array_values(array_unique($imageUrls)), 0, max(0, $maxChecks)) as $u) {
            if (microtime(true) > $deadline) { break; }
            try { $res = $c->request('HEAD', $u, ['timeout' => 8, 'deadline' => $deadline]); } catch (\Throwable) { continue; }
            $len = $res['headers']['content-length'] ?? null;
            if ($res['status'] >= 400 || !is_numeric($len) || (int)$len <= $maxKb * 1024) { continue; }
            $name = basename((string)parse_url($u, PHP_URL_PATH)) ?: $u;
            $size = (int)$len >= 1048576 ? number_format((int)$len / 1048576, 1) . ' MB' : (int)round((int)$len / 1024) . ' KB';
            $out[] = ['image_too_large', $u, mb_substr($name, 0, 120) . ', ' . $size];
        }
        return $out;
    }

    /** HEAD each social-sharing image (at most $max); a 4xx or 5xx is og_image_broken. Unreachable images are not judged. @param list<string> $urls @return list<array{0:string,1:string,2:string}> [code, image url, detail] */
    public static function ogImages(SafeHttpClient $c, array $urls, int $max, float $deadline): array
    {
        $out = [];
        foreach (array_slice(array_values(array_unique($urls)), 0, max(0, $max)) as $u) {
            if (microtime(true) > $deadline) { break; }
            try {
                $res = $c->request('HEAD', $u, ['timeout' => 8, 'deadline' => $deadline]);
                // some servers refuse HEAD but serve the image: ask once with GET for a single byte before judging
                if (in_array($res['status'], [403, 405, 501], true)) { $res = $c->request('GET', $u, ['timeout' => 8, 'deadline' => $deadline, 'max_bytes' => 4096, 'headers' => ['Range: bytes=0-0']]); }
            } catch (\Throwable) { continue; }
            if ($res['status'] >= 400) { $out[] = ['og_image_broken', $u, $u . ' (HTTP ' . $res['status'] . ')']; }
        }
        return $out;
    }

    /**
     * Judge a stored certificate row (SiteExpiry::view, kind "cert"). A certificate a CDN renews by itself is flagged only in its last 7 days, as SiteExpiry warns.
     * @param array{state?:string,days_left?:?int,detail?:?string} $row @return list<array{0:string,1:string,2:string}> [code, detail, severity]
     */
    public static function certificate(array $row): array
    {
        $state = (string)($row['state'] ?? 'unknown'); $days = $row['days_left'] ?? null; $detail = (string)($row['detail'] ?? '');
        if ($state === 'problem') { return [['cert_invalid', $detail !== '' ? $detail : 'The certificate is not trusted', 'high']]; }
        if ($state !== 'ok' || $days === null) { return []; }
        $cdn = str_contains($detail, 'Served through');
        if ($days <= 0) { return [['cert_expiring', 'The certificate has expired', 'high']]; }
        if ($days <= ($cdn ? 7 : 30)) { return [['cert_expiring', 'Expires in ' . $days . ' day' . ($days === 1 ? '' : 's'), $days <= 14 ? 'high' : 'medium']]; }
        return [];
    }

    /**
     * Findings from what Sitewright last read from the site's host and Cloudflare (no call is made here; facts older than 90 days are ignored).
     * @param array<string,array{data:array<string,mixed>,read_at:string}> $facts HostingFacts::saved() @return list<array{0:string,1:string,2:string}> [code, detail, severity]
     */
    public static function hostFindings(array $facts, ?int $now = null): array
    {
        $now ??= time(); $out = []; $d = static function (string $k) use ($facts, $now): ?array { $f = $facts[$k] ?? null; return $f !== null && ($t = strtotime($f['read_at'] . ' UTC')) !== false && $now - $t <= 90 * 86400 ? $f['data'] : null; };
        if (($e = $d('errors')) !== null && !empty($e['found'])) { $n = (int)($e['levels']['Fatal error'] ?? 0) + (int)($e['levels']['Parse error'] ?? 0); if ($n > 0) { $out[] = ['host_php_fatal', $n . ' fatal or parse error' . ($n === 1 ? '' : 's') . ' in the PHP error log' . (!empty($e['last']) ? ', last ' . substr((string)$e['last'], 0, 10) : ''), 'high']; } }
        if (($l = $d('logs')) !== null && !empty($l['probe_answered'])) { $out[] = ['host_probe_open', 'Scanners asked for ' . implode(', ', array_slice(array_column((array)$l['probe_answered'], 'path'), 0, 5)) . ' and got a success answer', 'high']; }
        if (($a = $d('account')) !== null) { $days = array_filter(array_column((array)($a['backups']['folders'] ?? []), 'newest_days'), static fn ($x) => $x !== null); $age = $days ? min($days) : null;
            if (empty($a['backups']['full']) && ($age === null || $age > 30)) { $out[] = ['host_backup_old', $age === null ? 'No backup was found on the host' : 'The newest backup found on the host is ' . $age . ' days old', $age === null || $age > 60 ? 'high' : 'medium']; } }
        if (($u = $d('usage')) !== null && (float)($u['disk']['percent'] ?? 0) >= 85) { $out[] = ['host_disk_full', 'The hosting disk is ' . (int)$u['disk']['percent'] . '% full', (float)$u['disk']['percent'] >= 95 ? 'high' : 'medium']; }
        if (($s = $d('ssl')) !== null && is_array($s['cloudflare'] ?? null)) { $m = (string)($s['cloudflare']['mode'] ?? '');
            if (in_array($m, ['off', 'flexible'], true) && ($s['cloudflare']['proxied'] ?? null) === true) { $out[] = ['cf_ssl_weak', 'Cloudflare is in ' . ucfirst($m) . ' mode, so traffic between Cloudflare and the host is not encrypted', 'high']; }
            elseif ($m === 'full' && ($s['cloudflare']['proxied'] ?? null) === true && !empty($s['has_cert']) && empty($s['self_signed']) && (int)($s['days_left'] ?? 0) >= 21) { $out[] = ['cf_ssl_not_strict', 'Cloudflare is in Full mode and does not check the host certificate', 'low']; } }
        return $out;
    }

    /**
     * Core Web Vitals problems of one PageSpeed result row. INP only from field data.
     * @param array<string,mixed> $r PageSpeed::run() row @return list<array{0:string,1:string,2:string}> [code, detail, severity]
     */
    public static function vitals(array $r): array
    {
        $out = [];
        $sev = static fn (float $v, float $m, float $h): ?string => $v > $h ? 'high' : ($v > $m ? 'medium' : null);
        if (isset($r['lcp_ms']) && ($x = $sev((float)$r['lcp_ms'], 2500, 4000)) !== null) { $out[] = ['cwv_lcp', 'LCP ' . (int)$r['lcp_ms'] . ' ms (good is under 2500)', $x]; }
        if (isset($r['cls']) && ($x = $sev((float)$r['cls'], 0.1, 0.25)) !== null) { $out[] = ['cwv_cls', 'CLS ' . (float)$r['cls'] . ' (good is under 0.1)', $x]; }
        if (isset($r['field_inp_ms']) && ($x = $sev((float)$r['field_inp_ms'], 200, 500)) !== null) { $out[] = ['cwv_inp', 'INP ' . (int)$r['field_inp_ms'] . ' ms from real visitors (good is under 200)', $x]; }
        return $out;
    }

    private static function key(string $u): string
    {
        return self::host($u) . '|' . rtrim((string)parse_url($u, PHP_URL_PATH), '/') . '|' . (string)parse_url($u, PHP_URL_QUERY);
    }

    /** @param list<array> $schemas @return list<string> "Type: missing, fields" */
    private static function schemaMissing(array $schemas): array
    {
        $nodes = [];
        foreach ($schemas as $s) {
            foreach (isset($s['@graph']) && is_array($s['@graph']) ? $s['@graph'] : [$s] as $n) { if (is_array($n)) { $nodes[] = $n; } }
        }
        $out = [];
        foreach ($nodes as $n) {
            foreach ((array)($n['@type'] ?? []) as $t) {
                $t = is_string($t) ? preg_replace('~^.*[/#]~', '', $t) : '';
                $miss = [];
                foreach (self::SCHEMA_REQUIRED[$t] ?? [] as $f) {
                    foreach (explode('|', $f) as $alt) { $v = $n[$alt] ?? null; if ($v !== null && $v !== '' && $v !== []) { continue 2; } }
                    $miss[] = str_replace('|', ' or ', $f);
                }
                if ($miss !== []) { $out[] = $t . ': ' . implode(', ', $miss); }
            }
        }
        return array_slice(array_values(array_unique($out)), 0, 5);
    }

    private static function host(string $url): string
    {
        return preg_replace('/^www\./', '', strtolower((string)parse_url($url, PHP_URL_HOST))) ?? '';
    }
}
