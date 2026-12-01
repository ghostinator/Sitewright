<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Reads and builds DMARC and SPF records from plain fields, so a record can be edited with a form and checked before anything is written.
 * Tags and mechanisms this class does not know are kept as they are. Invalid input is refused with a sentence (ResponseException 400); things worth a look but allowed come back as warnings.
 */
final class EmailRecords
{
    public const CF_HOST = 'dmarc-reports.cloudflare.net';
    private const POLICIES = ['none', 'quarantine', 'reject'];
    private const MAIL = '/^[A-Za-z0-9._%+-]{1,64}@[A-Za-z0-9.-]{1,190}\.[A-Za-z]{2,}$/D';

    private static function fail(string $m): never { Response::error($m, 400); }

    /** @return array{p:string,sp:string,pct:int,rua:list<string>,ruf:list<string>,fo:string,adkim:string,aspf:string,other:array<string,string>} the fields of a DMARC record (addresses without "mailto:") */
    public static function parseDmarc(?string $content): array
    {
        $o = ['p' => 'none', 'sp' => '', 'pct' => 100, 'rua' => [], 'ruf' => [], 'fo' => '', 'adkim' => '', 'aspf' => '', 'other' => []];
        foreach (explode(';', trim((string)$content, '" ')) as $part) {
            if (!str_contains($part, '=')) { continue; }
            [$k, $v] = array_map('trim', explode('=', $part, 2)); $k = strtolower($k); $lv = strtolower($v);
            if ($k === 'v') { continue; }
            if ($k === 'p' || $k === 'sp') { $o[$k] = $lv; } elseif ($k === 'pct') { $o['pct'] = max(0, min(100, (int)$v)); }
            elseif ($k === 'rua' || $k === 'ruf') { $o[$k] = array_values(array_filter(array_map(static fn ($x) => preg_replace('/^mailto:/i', '', trim($x)) ?? '', explode(',', $v)))); }
            elseif ($k === 'fo' || $k === 'adkim' || $k === 'aspf') { $o[$k] = $lv; } else { $o['other'][$k] = $v; }
        }
        return $o;
    }

    /** @param array<string,mixed> $in the fields from the form @param ?string $existing the record now (unknown tags are kept) @return array{content:string,warnings:list<string>} */
    public static function buildDmarc(array $in, ?string $existing = null, ?string $cloudflareAddress = null): array
    {
        $cur = self::parseDmarc($existing); $w = [];
        $p = strtolower(trim((string)($in['p'] ?? $cur['p']))); if (!in_array($p, self::POLICIES, true)) { self::fail('The policy must be none, quarantine or reject.'); }
        $sp = strtolower(trim((string)($in['sp'] ?? ''))); if ($sp !== '' && !in_array($sp, self::POLICIES, true)) { self::fail('The subdomain policy must be empty (same as the policy), none, quarantine or reject.'); }
        $pct = (int)($in['pct'] ?? 100); if ($pct < 0 || $pct > 100) { self::fail('The percentage must be between 0 and 100.'); }
        $lists = [];
        foreach (['rua', 'ruf'] as $k) {
            $raw = $in[$k] ?? []; $raw = is_array($raw) ? $raw : (preg_split('/[\s,]+/', (string)$raw) ?: []); $out = [];
            foreach ($raw as $a) { $a = trim(preg_replace('/^mailto:/i', '', trim((string)$a)) ?? ''); if ($a === '') { continue; } if (preg_match(self::MAIL, $a) !== 1) { self::fail('"' . mb_substr($a, 0, 80) . '" is not an e-mail address.'); } $out[strtolower($a)] ??= $a; }
            $lists[$k] = array_values($out);
        }
        $cf = $in['cloudflare'] ?? null;
        if ($cf === true && $cloudflareAddress !== null && !in_array(strtolower($cloudflareAddress), array_map('strtolower', $lists['rua']), true)) { $lists['rua'][] = $cloudflareAddress; }
        if ($cf === false && $cloudflareAddress !== null) { $lists['rua'] = array_values(array_filter($lists['rua'], static fn ($a) => strtolower($a) !== strtolower($cloudflareAddress))); }
        if (count($lists['rua']) > 5 || count($lists['ruf']) > 5) { self::fail('At most five addresses in each list.'); }
        $fo = strtolower(trim((string)($in['fo'] ?? ''))); if ($fo !== '' && preg_match('/^[01ds](:[01ds])*$/D', $fo) !== 1) { self::fail('Forensic options are 0, 1, d or s, separated by colons.'); }
        $adkim = strtolower(trim((string)($in['adkim'] ?? ''))); $aspf = strtolower(trim((string)($in['aspf'] ?? '')));
        foreach ([$adkim, $aspf] as $x) { if ($x !== '' && $x !== 'r' && $x !== 's') { self::fail('Alignment is r (relaxed) or s (strict).'); } }
        $t = ['v=DMARC1', 'p=' . $p]; if ($sp !== '') { $t[] = 'sp=' . $sp; } if ($pct !== 100) { $t[] = 'pct=' . $pct; }
        if ($lists['rua']) { $t[] = 'rua=' . implode(',', array_map(static fn ($a) => 'mailto:' . $a, $lists['rua'])); } if ($lists['ruf']) { $t[] = 'ruf=' . implode(',', array_map(static fn ($a) => 'mailto:' . $a, $lists['ruf'])); }
        if ($fo !== '') { $t[] = 'fo=' . $fo; } if ($adkim !== '') { $t[] = 'adkim=' . $adkim; } if ($aspf !== '') { $t[] = 'aspf=' . $aspf; }
        foreach ($cur['other'] as $k => $v) { $t[] = $k . '=' . $v; }
        $c = implode('; ', $t);
        if ($p === 'none' && $pct !== 100) { $w[] = 'A percentage has no effect while the policy is none.'; }
        if (!$lists['rua']) { $w[] = 'No report address: nobody receives DMARC reports for this domain.'; }
        if ($lists['ruf'] && $fo === '') { $w[] = 'Forensic reports (ruf) are only sent for mail that fails every check unless you choose forensic options, and most large receivers never send them.'; }
        if (strlen($c) > 255) { $w[] = 'The record is longer than 255 characters; some DNS hosts need it split into several strings.'; }
        return ['content' => $c, 'warnings' => $w];
    }

    /** @return array{includes:list<string>,ip4:list<string>,ip6:list<string>,a:bool,mx:bool,all:string,other:list<string>} */
    public static function parseSpf(?string $content): array
    {
        $o = ['includes' => [], 'ip4' => [], 'ip6' => [], 'a' => false, 'mx' => false, 'all' => '-all', 'other' => []];
        foreach (preg_split('/\s+/', trim((string)$content, '" ')) ?: [] as $t) {
            if ($t === '' || strtolower($t) === 'v=spf1') { continue; } $l = strtolower($t);
            if (str_starts_with($l, 'include:')) { $o['includes'][] = substr($t, 8); } elseif (str_starts_with($l, 'ip4:')) { $o['ip4'][] = substr($t, 4); } elseif (str_starts_with($l, 'ip6:')) { $o['ip6'][] = substr($t, 4); }
            elseif ($l === 'a') { $o['a'] = true; } elseif ($l === 'mx') { $o['mx'] = true; } elseif (in_array($l, ['-all', '~all', '?all', '+all', 'all'], true)) { $o['all'] = $l === 'all' ? '+all' : $l; } else { $o['other'][] = $t; }
        }
        return $o;
    }

    /** @return array{content:string,warnings:list<string>,lookups:int} */
    public static function buildSpf(array $in, ?string $existing = null): array
    {
        $cur = self::parseSpf($existing); $w = [];
        $list = static function ($v): array { $v = is_array($v) ? $v : (preg_split('/[\s,]+/', (string)$v) ?: []); return array_values(array_unique(array_filter(array_map('trim', array_map('strval', $v))))); };
        $inc = $list($in['includes'] ?? []); $ip4 = $list($in['ip4'] ?? []); $ip6 = $list($in['ip6'] ?? []);
        foreach ($inc as $d) { if (preg_match('/^[A-Za-z0-9_]([A-Za-z0-9_.-]{0,251}[A-Za-z0-9])?\.[A-Za-z]{2,}$/D', $d) !== 1) { self::fail('"' . mb_substr($d, 0, 80) . '" is not a domain name to include.'); } }
        foreach ($ip4 as $x) { if (preg_match('#^(\d{1,3}\.){3}\d{1,3}(/\d{1,2})?$#D', $x) !== 1 || filter_var(explode('/', $x)[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) { self::fail('"' . mb_substr($x, 0, 60) . '" is not an IPv4 address or range.'); } }
        foreach ($ip6 as $x) { if (filter_var(explode('/', $x)[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) { self::fail('"' . mb_substr($x, 0, 60) . '" is not an IPv6 address or range.'); } }
        $all = strtolower(trim((string)($in['all'] ?? '-all'))); if (!in_array($all, ['-all', '~all', '?all'], true)) { self::fail('End the record with -all (refuse), ~all (soft fail) or ?all (neutral).'); }
        $a = ($in['a'] ?? false) === true; $mx = ($in['mx'] ?? false) === true;
        $t = ['v=spf1']; if ($a) { $t[] = 'a'; } if ($mx) { $t[] = 'mx'; } foreach ($ip4 as $x) { $t[] = 'ip4:' . $x; } foreach ($ip6 as $x) { $t[] = 'ip6:' . $x; } foreach ($inc as $d) { $t[] = 'include:' . $d; } foreach ($cur['other'] as $x) { $t[] = $x; } $t[] = $all;
        $lookups = count($inc) + ($a ? 1 : 0) + ($mx ? 1 : 0) + count(array_filter($cur['other'], static fn ($x) => preg_match('/^[-+~?]?(include:|a\b|mx\b|ptr|exists:|redirect=)/i', $x) === 1));
        if ($lookups > 10) { self::fail('This record needs ' . $lookups . ' DNS lookups; SPF allows at most 10, and receivers then treat the whole record as an error. Remove an include.'); }
        if ($lookups >= 8) { $w[] = 'This record uses ' . $lookups . ' of the 10 DNS lookups SPF allows.'; }
        if ($all === '?all') { $w[] = '?all says nothing about forged mail; ~all or -all is stronger.'; }
        if ($cur['other']) { $w[] = 'Kept as they were: ' . implode(' ', array_slice($cur['other'], 0, 5)) . '.'; }
        return ['content' => implode(' ', $t), 'warnings' => $w, 'lookups' => $lookups];
    }

    /** Cloudflare's report address for a zone, from its DMARC Management prefix. */
    public static function cloudflareAddress(?string $ruaPrefix): ?string
    {
        return $ruaPrefix !== null && preg_match('/^[a-f0-9]{16,64}$/D', $ruaPrefix) === 1 ? $ruaPrefix . '@' . self::CF_HOST : null;
    }
}
