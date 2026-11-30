<?php
declare(strict_types=1);

namespace SitewrightPiwigo;

/** Checks the signature Sitewright puts on every request: HMAC-SHA256(secret, METHOD \n route \n t \n nonce \n sha256(body)). Plain PHP, no Piwigo calls. */
final class Signature
{
    public const MAX_SKEW = 300;

    /**
     * @param callable(string):bool $seen true when this signature was already used; must record it when it was not
     * @return ?string null when valid, else the reason: "Bad signature", "Stale signature" or "Replay"
     */
    public static function verify(string $secret, string $method, string $route, string $header, string $body, int $now, callable $seen): ?string
    {
        if ($secret === '' || !preg_match('/^t=(\d{9,12}),n=([a-f0-9]{16,32}),s=([a-f0-9]{64})$/D', $header, $m)) { return 'Bad signature'; }
        $t = (int)$m[1];
        if (abs($now - $t) > self::MAX_SKEW) { return 'Stale signature'; }
        $expect = hash_hmac('sha256', strtoupper($method) . "\n" . $route . "\n" . $t . "\n" . $m[2] . "\n" . hash('sha256', $body), $secret);
        if (!hash_equals($expect, $m[3])) { return 'Bad signature'; }
        return $seen('sw' . substr($m[3], 0, 38)) ? 'Replay' : null;
    }
}
