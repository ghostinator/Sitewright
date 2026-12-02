<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Spaceship shared hosting without a cPanel API token: the "cPanel access token" Spaceship's own page takes. That page posts {"token": ...} to Spaceship's gateway, which answers with a
 * one-time sign-in link to the hosting server's cPanel; following it gives a cPanel session (cookies and a /cpsessNNN/ path), through which cPanel's normal API (/cpsessNNN/execute/...) works.
 * Sitewright does the same steps, with its own honest User-Agent. The link must lead to a Spaceship hosting host; nothing else is followed. The token and the link never appear in a message.
 */
final class SpaceshipAccess
{
    public const GATEWAY = 'https://www.spaceship.com/gateway/api/v1/controlpanelaccess-ui/requestAutologinLink';
    private const WARMUP = ['https://www.spaceship.com/gateway/api/v1/activitycollection-ui/ipHash/get', 'https://www.spaceship.com/gateway/api/v1/identitybff/LoginStatus'];   // what the page asks for as it loads
    public const RETRIEVE = 'https://www.spaceship.com/gateway/api/v1/controlpanelaccess-ui/retreiveAutologinLink';   // (sic) the page's own spelling
    private const POLLS = 4;   // the page waits 3 seconds, then asks, up to four times (an earlier ask makes the link never arrive)
    /** Test seam: fn(int $milliseconds). */
    public static $sleeper = null;
    private const HOP_LIMIT = 6;

    private static function allowedHost(string $h): bool { $h = strtolower($h); return $h === 'spaceship.host' || str_ends_with($h, '.spaceship.host') || $h === 'spaceship.com' || str_ends_with($h, '.spaceship.com'); }

    /** @return list<string> every https address anywhere in the gateway's answer */
    private static function links(mixed $n): array
    {
        if (is_string($n)) { return str_starts_with($n, 'https://') ? [$n] : []; }
        $out = []; if (is_array($n)) { foreach ($n as $v) { $out = array_merge($out, self::links($v)); } }
        return $out;
    }

    /** The sign-in link: one on a hosting server (*.spaceship.host) is preferred over any other Spaceship address. */
    private static function findLink(mixed $n): ?string
    {
        $all = self::links($n);
        foreach ($all as $l) { $h = strtolower((string)parse_url($l, PHP_URL_HOST)); if ($h === 'spaceship.host' || str_ends_with($h, '.spaceship.host')) { return $l; } }
        return $all[0] ?? null;
    }

    /** host and path of an address, without its query string (a one-time secret may be in it) */
    private static function bare(string $u): string { $p = parse_url($u); return mb_substr(strtolower((string)($p['host'] ?? '?')) . (string)($p['path'] ?? ''), 0, 80); }

    /** The value of a key anywhere in a decoded answer. */
    private static function findKey(mixed $n, string $key): ?string
    {
        if (!is_array($n)) { return null; }
        if (isset($n[$key]) && is_string($n[$key]) && $n[$key] !== '') { return $n[$key]; }
        foreach ($n as $v) { $f = self::findKey($v, $key); if ($f !== null) { return $f; } }
        return null;
    }

    /** What the answer looked like, with no values: its keys and nesting, for a message when the link cannot be found. */
    private static function shape(mixed $n, int $depth = 0): string
    {
        if (!is_array($n)) { return gettype($n); }
        if ($depth >= 3) { return 'array'; }
        $parts = []; foreach (array_slice($n, 0, 8, true) as $k => $v) { $parts[] = (is_int($k) ? '#' : preg_replace('/[^A-Za-z0-9_.-]/', '', (string)$k)) . ':' . self::shape($v, $depth + 1); }
        return '{' . implode(', ', $parts) . '}';
    }

    /** @return array<string,string> cookie name => value from the Set-Cookie header(s), attributes dropped */
    private static function cookies(string $header): array
    {
        $out = [];
        if (preg_match_all('/(?:^|,\s*)([A-Za-z0-9_.-]+)=([^;,\s]*)/', $header, $m, PREG_SET_ORDER)) {
            foreach ($m as $c) { if (!in_array(strtolower($c[1]), ['path', 'domain', 'expires', 'max-age', 'samesite', 'secure', 'httponly', 'priority'], true)) { $out[$c[1]] = $c[2]; } }
        }
        return $out;
    }

    private static function jarHeader(array $jar): string { return implode('; ', array_map(static fn ($k, $v) => $k . '=' . $v, array_keys($jar), $jar)); }

    /** @return array{base:string,cookie:string,port:int} the session prefix (https://host:2083/cpsessNNN) and the cookie header value */
    public static function session(array $account): array
    {
        $token = HostingAccounts::token((int)$account['id']); $http = SafeHttpClient::default();
        $hdr = ['Content-Type: application/json', 'Accept: application/json', 'User-Agent: Sitewright/1 (hosting access)', 'z-lang: en-US', 'z-currency: USD', 'Origin: https://www.spaceship.com', 'Referer: https://www.spaceship.com/hosting/tools/cpanel-access/'];
        $gj = [];   // Spaceship ties the sign-in request to a web session that the page's own load calls start; without them the link never arrives
        foreach (self::WARMUP as $w) {
            try { $wr = $http->request('GET', $w, ['headers' => array_merge(array_values(array_filter($hdr, static fn ($h) => !str_starts_with($h, 'Content-Type'))), $gj ? ['Cookie: ' . self::jarHeader($gj)] : []), 'follow' => false, 'max_bytes' => 262144, 'timeout' => 25]); $gj = self::cookies((string)($wr['headers']['set-cookie'] ?? '')) + $gj; }
            catch (\Throwable $e) { /* a failed warm-up only means the next step may be refused; that step says why */ }
        }
        try { $res = $http->request('POST', self::GATEWAY, ['headers' => $gj ? array_merge($hdr, ['Cookie: ' . self::jarHeader($gj)]) : $hdr, 'body' => (string)json_encode(['token' => $token]), 'follow' => false, 'max_bytes' => 1048576, 'timeout' => 25]); }
        catch (\Throwable $e) { throw new CpanelException('Could not reach Spaceship: ' . str_replace($token, '***', mb_substr($e->getMessage(), 0, 120))); }
        if ((int)$res['status'] === 403 && str_contains(strtolower((string)($res['headers']['cf-mitigated'] ?? '')), 'challenge')) { throw new CpanelException('Spaceship\'s page showed its bot check to this server, so it cannot sign in automatically right now.'); }
        $j = json_decode((string)$res['body'], true);
        if (!is_array($j)) { throw new CpanelException('Spaceship answered HTTP ' . (int)$res['status'] . ' with something that is not JSON.'); }
        if (is_string($j['code'] ?? null) && str_contains($j['code'], 'Invalid')) { throw new CpanelException('Spaceship says the access token is invalid, expired or revoked. Make a new one in the hosting manager (cPanel access).'); }
        if (is_string($j['code'] ?? null) && str_starts_with($j['code'], 'business.')) { throw new CpanelException('Spaceship refused it: ' . mb_substr((string)($j['detail'] ?? $j['code']), 0, 140)); }
        $gj = self::cookies((string)($res['headers']['set-cookie'] ?? '')) + $gj;   // keep the session cookies, as a browser does
        $rid = self::findKey($j, 'requestId');
        if ($rid === null) { throw new CpanelException('Spaceship\'s answer had no request id. It looked like ' . mb_substr(self::shape($j), 0, 160) . '.'); }
        $link = null; $last = $j;   // the link is not in that answer: the page asks for it with the request id every 3 seconds, for up to 12
        for ($i = 0; $i < self::POLLS && $link === null; $i++) {
            $ms = 3000; if (self::$sleeper !== null) { (self::$sleeper)($ms); } else { usleep($ms * 1000); }   // always wait first, like the page
            try { $res = $http->request('POST', self::RETRIEVE, ['headers' => $gj ? array_merge($hdr, ['Cookie: ' . self::jarHeader($gj)]) : $hdr, 'body' => (string)json_encode(['requestId' => $rid]), 'follow' => false, 'max_bytes' => 1048576, 'timeout' => 25]); }
            catch (\Throwable $e) { throw new CpanelException('Could not reach Spaceship: ' . str_replace($token, '***', mb_substr($e->getMessage(), 0, 120))); }
            $gj = self::cookies((string)($res['headers']['set-cookie'] ?? '')) + $gj;
            if ((int)$res['status'] === 403 && str_contains(strtolower((string)($res['headers']['cf-mitigated'] ?? '')), 'challenge')) { throw new CpanelException('Spaceship\'s page showed its bot check to this server, so it cannot sign in automatically right now. Wait a few minutes and try once.'); }
            $last = json_decode((string)$res['body'], true); if (!is_array($last)) { throw new CpanelException('Spaceship answered HTTP ' . (int)$res['status'] . ' with something that is not JSON.'); }
            if (is_string($last['code'] ?? null) && str_starts_with($last['code'], 'business.')) { throw new CpanelException('Spaceship refused it: ' . mb_substr((string)($last['detail'] ?? $last['code']), 0, 140)); }
            $link = self::findLink($last);
        }
        if ($link === null) { throw new CpanelException('Spaceship gave no sign-in link after ' . self::POLLS . ' tries. Its last answer looked like ' . mb_substr(self::shape($last), 0, 160) . '.'); }

        $url = $link; $jar = []; $trail = [];
        for ($hop = 0; $hop < self::HOP_LIMIT; $hop++) {
            $p = parse_url($url); $h = strtolower((string)($p['host'] ?? ''));
            if (($p['scheme'] ?? '') !== 'https' || !self::allowedHost($h)) { throw new CpanelException('The sign-in link leads to ' . mb_substr($h !== '' ? $h : 'an unexpected address', 0, 80) . ', which is not a Spaceship hosting server, so it was not followed.'); }
            $port = (int)($p['port'] ?? 443); $headers = ['User-Agent: Sitewright/1 (hosting access)', 'Accept: text/html,application/json']; if ($jar) { $headers[] = 'Cookie: ' . self::jarHeader($jar); }
            try { $r = $http->withPorts([$port])->request('GET', $url, ['headers' => $headers, 'follow' => false, 'max_bytes' => 1048576, 'timeout' => 25]); }
            catch (\Throwable $e) { throw new CpanelException('Could not follow the sign-in link: ' . mb_substr($e->getMessage(), 0, 120)); }
            $jar = self::cookies((string)($r['headers']['set-cookie'] ?? '')) + $jar; $s = (int)$r['status']; $trail[] = self::bare($url) . ' ' . $s;
            if ($s < 400 && preg_match('#^(https://[^/]+)(/cpsess\d+)#', $url, $m) === 1) { return ['base' => $m[1] . $m[2], 'cookie' => self::jarHeader($jar), 'port' => $port]; }
            if ($s >= 300 && $s < 400 && !empty($r['headers']['location'])) { $next = Url::resolve($url, (string)$r['headers']['location']); if ($next !== null) { $url = $next; continue; } }
            break;
        }
        throw new CpanelException('Following the sign-in link did not reach a cPanel session (' . implode(' -> ', $trail) . ').');
    }
}
