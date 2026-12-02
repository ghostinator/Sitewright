<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Read-only facts from a site's host (cPanel or Spaceship), kept as small summaries with the time they were read: one reader per kind.
 * Nothing here writes to the host. Never keeps raw log lines, visitor addresses or secrets.
 */
final class HostingFacts
{
    public const KINDS = ['ssl'];

    /** Reads one kind from the host now and keeps it. @return array{kind:string,data:array<string,mixed>,read_at:string} @throws JobFailedException */
    public static function read(int $siteId, string $kind): array
    {
        if (!in_array($kind, self::KINDS, true)) { throw new JobFailedException('Unknown kind of host information.', 404); }
        $t = HostingFiles::target($siteId); $db = Database::getInstance();
        $host = strtolower((string)parse_url((string)($db->fetchOne('SELECT base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId])['base_url'] ?? ''), PHP_URL_HOST));
        $data = match ($kind) { 'ssl' => self::ssl($t['client'], $host) };
        $at = gmdate('Y-m-d H:i:s');
        $db->query('INSERT INTO `' . $db->t('site_hosting_facts') . '` (site_id, kind, data_json, read_at) VALUES (:s, :k, :d, :a) ON DUPLICATE KEY UPDATE data_json = VALUES(data_json), read_at = VALUES(read_at)', ['s' => $siteId, 'k' => $kind, 'd' => json_encode($data, JSON_UNESCAPED_SLASHES), 'a' => $at]);
        return ['kind' => $kind, 'data' => $data, 'read_at' => $at];
    }

    /** What was last read, per kind (no call to the host). @return array<string,array{data:array<string,mixed>,read_at:string}> */
    public static function saved(int $siteId): array
    {
        $db = Database::getInstance(); $out = [];
        foreach ($db->fetchAll('SELECT kind, data_json, read_at FROM `' . $db->t('site_hosting_facts') . '` WHERE site_id = :s', ['s' => $siteId]) as $r) { $out[(string)$r['kind']] = ['data' => (array)json_decode((string)$r['data_json'], true), 'read_at' => (string)$r['read_at']]; }
        return $out;
    }

    /**
     * Certificate for the site's own host name. cPanel UAPI SSL::installed_hosts lists each web host with its domains and the certificate it serves
     * (certificate.not_after as a Unix time, is_self_signed, issuer.organizationName, auto_ssl_provider_display_name, is_autossl).
     * @return array<string,mixed>
     */
    public static function ssl(CpanelClient $c, string $host, ?int $now = null): array
    {
        $now ??= time(); $bare = preg_replace('/^www\./', '', $host) ?? $host;
        try { $hosts = $c->call('SSL', 'installed_hosts')['data'] ?? []; } catch (CpanelException $e) { throw new JobFailedException($e->getMessage(), 502); }
        foreach ((array)$hosts as $h) {
            $names = array_map('strtolower', array_merge((array)($h['domains'] ?? []), [(string)($h['servername'] ?? '')]));
            if (!array_intersect($names, [$host, $bare, 'www.' . $bare])) { continue; }
            $cert = $h['certificate'] ?? null;
            if (!is_array($cert) || !isset($cert['not_after'])) { return ['found' => true, 'has_cert' => false, 'note' => 'The host has this site but serves no certificate for it.']; }
            $end = (int)$cert['not_after'];
            return ['found' => true, 'has_cert' => true, 'not_after' => gmdate('Y-m-d', $end), 'days_left' => (int)floor(($end - $now) / 86400), 'self_signed' => (string)($cert['is_self_signed'] ?? '0') === '1',
                'issuer' => mb_substr((string)($cert['issuer.organizationName'] ?? $cert['issuer.commonName'] ?? ''), 0, 80), 'auto' => !empty($cert['is_autossl']),
                'provider' => mb_substr((string)($cert['auto_ssl_provider_display_name'] ?? ''), 0, 40), 'names' => array_slice(array_map(static fn ($d): string => mb_substr((string)$d, 0, 100), (array)($cert['domains'] ?? [])), 0, 10)];
        }
        return ['found' => false, 'note' => 'The host lists no installed certificate for this site\'s address (cPanel lists at most 10). If the site is behind Cloudflare, visitors see Cloudflare\'s certificate, not the host\'s.'];
    }
}
