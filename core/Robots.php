<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** robots.txt reader: rules of "User-agent: *", Allow/Disallow with * and $ wildcards, longest match wins (Allow on a tie). */
final class Robots
{
    public const EMPTY = ['disallow' => [], 'allow' => [], 'sitemaps' => []];
    /** Every rule is matched against every crawled and sitemap URL: a huge (broken or hostile) robots.txt must not hold a worker. */
    private const MAX_RULES = 2000;

    /** @return array{disallow:list<string>, allow:list<string>, sitemaps:list<string>} */
    public static function parse(string $body): array
    {
        $out = self::EMPTY;
        $applies = false; $prevAgent = false;
        foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
            $line = trim(preg_replace('/#.*$/', '', $line) ?? '');
            if (preg_match('/^user-agent:\s*(.*)$/i', $line, $m)) {
                $applies = ($prevAgent ? $applies : false) || trim($m[1]) === '*';   // consecutive agent lines share one group
                $prevAgent = true;
                continue;
            }
            $prevAgent = false;
            if (preg_match('/^sitemap:\s*(\S+)$/i', $line, $m)) { $out['sitemaps'][] = $m[1]; }
            elseif ($applies && count($out['disallow']) + count($out['allow']) < self::MAX_RULES && preg_match('/^(allow|disallow):\s*(\S+)$/i', $line, $m)) { $out[strtolower($m[1])][] = $m[2]; }   // an empty value matches nothing
        }
        return $out;
    }

    /** @param array{disallow?:list<string>, allow?:list<string>} $rules */
    public static function blocks(array $rules, string $pathAndQuery): bool
    {
        $best = -1; $blocked = false;
        foreach (['disallow' => true, 'allow' => false] as $kind => $blocks) {
            foreach ($rules[$kind] ?? [] as $rule) {
                $len = strlen($rule);
                if ($len > $best || ($len === $best && !$blocks)) {
                    if (self::matches($rule, $pathAndQuery)) { $best = $len; $blocked = $blocks; }
                }
            }
        }
        return $blocked;
    }

    /** @return array{rules:array{disallow:list<string>, allow:list<string>, sitemaps:list<string>}, status:int} status 0 = unreachable; anything but 200 means no rules */
    public static function fetch(SafeHttpClient $c, string $origin, float $deadline): array
    {
        try {
            $r = $c->get($origin . '/robots.txt', ['max_bytes' => 262144, 'timeout' => 5, 'deadline' => $deadline, 'accept' => 'text/plain,*/*;q=0.5']);
        } catch (FetchException) {
            return ['rules' => self::EMPTY, 'status' => 0];
        }
        return ['rules' => $r['status'] === 200 ? self::parse($r['body']) : self::EMPTY, 'status' => $r['status']];
    }

    private static function matches(string $rule, string $path): bool
    {
        $re = '/^' . str_replace(['\*', '\$'], ['.*', '$'], preg_quote($rule, '/'));
        // "$" only means end-of-URL as the last character; elsewhere it is literal
        $re = preg_replace('/\$(?!$)/', '\\\$', $re) . '/s';
        return preg_match($re, $path) === 1;
    }
}
