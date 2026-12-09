<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Keeps a Sitewright certificate installed on a site's cPanel host. Sitewright already issues and renews certificates (DNS proof, Certificates); this pushes each new one
 * into the host with UAPI SSL::install_ssl (domain, cert, key, cabundle) and checks with SSL::installed_hosts that the host now serves it. The private key is only in the
 * request body, never in a log, an answer or an error message.
 */
final class HostingCerts
{
    private const RETRY_SECONDS = 3600;
    /** seconds between the checks that the host lists the installed certificate (0 in tests) */
    public static int $verifyWait = 3;

    private static function host(int $siteId): string
    {
        $db = Database::getInstance(); return strtolower((string)parse_url((string)($db->fetchOne('SELECT base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId])['base_url'] ?? ''), PHP_URL_HOST));
    }

    /** The names a certificate for this site should cover: the bare name and www for a site's main address, just the name for a sub domain. @return list<string> */
    public static function names(string $host): array
    {
        $bare = preg_replace('/^www\./', '', $host) ?? $host; $dots = substr_count($bare, '.');
        $apex = $dots === 1 || ($dots === 2 && preg_match('/\.(co|com|org|net|ac|gov|edu)\.[a-z]{2}$/', $bare) === 1);
        return $apex ? [$bare, 'www.' . $bare] : [$host];
    }

    /** @return array<string,mixed> the certificate Sitewright keeps for the site (or null) and the DNS accounts that could prove its names */
    public static function status(int $siteId): array
    {
        $db = Database::getInstance(); $host = self::host($siteId); $names = self::names($host);
        $c = $db->fetchOne('SELECT id, name, state, not_before, not_after, hosting_install, host_installed_at, host_error, fingerprint, host_fp FROM `' . $db->t('certificates') . '` WHERE site_id = :s ORDER BY id DESC LIMIT 1', ['s' => $siteId]);
        $prov = [];
        if ($c === null) { foreach ($db->fetchAll('SELECT id, name, type FROM `' . $db->t('dns_providers') . '` ORDER BY name') as $p) { if (DnsProvider::editsDns((string)$p['type']) && !Certificates::coverage($names, (int)$p['id'])) { $prov[] = ['id' => (int)$p['id'], 'name' => (string)$p['name'], 'type' => (string)$p['type']]; } } }
        return ['names' => $names, 'certificate' => $c === null ? null : ['id' => (int)$c['id'], 'name' => $c['name'], 'state' => $c['state'], 'not_after' => $c['not_after'], 'renew_from' => self::renewFrom($c), 'auto' => (int)$c['hosting_install'] === 1, 'host_installed_at' => $c['host_installed_at'], 'host_error' => $c['host_error'],
            'on_host' => $c['fingerprint'] !== null && $c['fingerprint'] === $c['host_fp']], 'providers' => $prov];
    }

    /** The date from which the scheduler renews this certificate (the configured days before the end, at most a third of its life), or null. @param array<string,mixed> $c */
    public static function renewFrom(array $c): ?string
    {
        if (empty($c['not_after']) || empty($c['not_before'])) { return null; }
        $end = strtotime($c['not_after'] . ' UTC'); $life = $end - strtotime($c['not_before'] . ' UTC');
        return gmdate('Y-m-d', $end - min(max(7, (int)Config::get('acme.renew_days')) * 86400, intdiv($life, 3)));
    }

    /** Sets up a certificate for the site, kept installed on its host: issued now, renewed and pushed again by itself. @return array{id:int,message:string} */
    public static function import(int $siteId, int $providerId, array $user): array
    {
        $db = Database::getInstance(); $a = HostingAccounts::forSite($siteId);
        if ($a === null || in_array($a['kind'] ?? '', ['mcp', 'ssh'], true)) { throw new JobFailedException('This site is not tied to a cPanel or Spaceship hosting account.', 409); }
        if ($db->fetchOne('SELECT 1 x FROM `' . $db->t('certificates') . '` WHERE site_id = :s', ['s' => $siteId])) { throw new JobFailedException('This site already has a certificate in Sitewright (Certificates page).', 409); }
        $host = self::host($siteId); $names = self::names($host);
        if (CloudflareSnapshot::get($siteId)['areas'] !== [] && HostingServes::viaTunnel($siteId, $host)) { throw new JobFailedException('This site is reached through a Cloudflare Tunnel, not through this hosting account. Untie it first.', 409); }
        $name = preg_replace('/[^A-Za-z0-9 ._-]/', '', $host) ?: 'site-' . $siteId;
        try { $id = Certificates::create($name, $names, $providerId, $siteId); } catch (ResponseException $e) { throw new JobFailedException((string)((json_decode($e->body, true)['message'] ?? null) ?: 'The certificate could not be set up.'), 422); }
        $db->update('certificates', ['hosting_install' => 1], ['id' => $id]); Certificates::queueUnlessOpen($id);
        Audit::log('hosting_cert_import', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), 'site #' . $siteId . ', certificate #' . $id . ' (' . implode(', ', $names) . ')');
        return ['id' => $id, 'message' => 'Certificate set up for ' . implode(' and ', $names) . '. It is being issued now, then installed on the host, and renewed and installed again automatically.'];
    }

    /** Pushes the certificate's newest version into the host now. @return string a sentence @throws JobFailedException */
    public static function install(int $certId, ?array $user = null): string
    {
        $db = Database::getInstance(); $c = $db->fetchOne('SELECT * FROM `' . $db->t('certificates') . '` WHERE id = :i', ['i' => $certId]) ?? throw new JobFailedException('Unknown certificate.', 404);
        $siteId = (int)$c['site_id']; $b = Certificates::bundle($certId);
        if ($b === null || $siteId === 0) { throw new JobFailedException('This certificate is not issued yet, or is not tied to a site.', 409); }
        if (str_contains((string)$c['directory'], 'staging')) { throw new JobFailedException('This is a TEST certificate (Let\'s Encrypt staging): browsers do not trust it, so it is not installed on a host. Set the certificate service to production first.', 409); }
        $db->update('certificates', ['host_attempt_at' => gmdate('Y-m-d H:i:s')], ['id' => $certId]);
        try {
            $t = HostingFiles::target($siteId); $client = $t['client']; $host = self::host($siteId); $bare = preg_replace('/^www\./', '', $host) ?? $host;
            preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $b['chain'], $m); $pems = $m[0] ?? []; if (!$pems) { throw new JobFailedException('The stored certificate cannot be read.', 500); }
            $leaf = array_shift($pems) . "\n"; $bundle = $pems ? implode("\n", $pems) . "\n" : '';
            // the name to install for: the site's own name from the host's list (Spaceship's web hosts are named internally, so the servername is not the site)
            $domain = $host; $mine = static fn (array $h): bool => (bool)array_intersect(array_map('strtolower', (array)($h['domains'] ?? [])), [$host, $bare, 'www.' . $bare]);
            foreach ((array)($client->call('SSL', 'installed_hosts')['data'] ?? []) as $h) { if ($mine($h)) { $names = array_map('strtolower', (array)$h['domains']); $domain = in_array($bare, $names, true) ? $bare : (in_array($host, $names, true) ? $host : (string)reset($names)); break; } }
            $client->post('SSL', 'install_ssl', ['domain' => $domain, 'cert' => $leaf, 'key' => $b['key'], 'cabundle' => $bundle]);
            $end = strtotime((string)$c['not_after'] . ' UTC'); $seen = false;
            for ($try = 0; $try < 4 && !$seen; $try++) {   // the host's list can lag a moment behind the install
                if ($try > 0 && self::$verifyWait > 0) { sleep(self::$verifyWait); }
                foreach ((array)($client->call('SSL', 'installed_hosts')['data'] ?? []) as $h) { if ($mine($h) && abs((int)($h['certificate']['not_after'] ?? 0) - $end) <= 5) { $seen = true; } }
            }
            if (!$seen) { throw new JobFailedException('The host accepted the certificate, but its list does not show it yet. Press Read certificate in a minute to check; if it shows the new date, nothing more is needed.', 502); }
        } catch (JobFailedException | CpanelException $e) {
            $msg = mb_substr(preg_replace('/-----BEGIN [A-Z ]+-----.*/s', '[key removed]', $e->getMessage()) ?? '', 0, 280);
            $db->update('certificates', ['host_error' => $msg], ['id' => $certId]); throw new JobFailedException($msg, 502);
        }
        $db->update('certificates', ['host_fp' => $c['fingerprint'], 'host_installed_at' => gmdate('Y-m-d H:i:s'), 'host_error' => null], ['id' => $certId]);
        Audit::log('hosting_cert_install', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? 'worker'), 'site #' . $siteId . ', certificate #' . $certId . ', until ' . substr((string)$c['not_after'], 0, 10));
        return 'Installed on the host for ' . $domain . '; valid until ' . substr((string)$c['not_after'], 0, 10) . '.';
    }

    /** A certificate that is not tied to a site but covers every name of exactly one site on a cPanel or Spaceship plan (one that has no certificate of its own yet) is tied to that site, so it is installed there now and after each renewal. A wildcard that fits several sites is left alone. Never throws. */
    public static function autoLink(int $certId): void
    {
        try {
            $db = Database::getInstance(); $c = $db->fetchOne('SELECT names, site_id FROM `' . $db->t('certificates') . '` WHERE id = :i', ['i' => $certId]);
            if ($c === null || (int)$c['site_id'] !== 0) { return; }
            $cn = (array)json_decode((string)$c['names'], true); $fit = [];
            foreach ($db->fetchAll('SELECT s.id FROM `' . $db->t('sites') . '` s JOIN `' . $db->t('hosting_accounts') . "` a ON a.id = s.hosting_account_id WHERE a.kind IN ('cpanel', 'spaceship') AND NOT EXISTS (SELECT 1 FROM `" . $db->t('certificates') . '` x WHERE x.site_id = s.id)') as $r) {
                $n = self::names(self::host((int)$r['id']));
                if ($n !== [] && array_reduce($n, static fn (bool $ok, string $x): bool => $ok && Certificates::covers($cn, $x), true) && !(CloudflareSnapshot::get((int)$r['id'])['areas'] !== [] && HostingServes::viaTunnel((int)$r['id'], self::host((int)$r['id'])))) { $fit[] = (int)$r['id']; }
            }
            if (count($fit) === 1) { $db->update('certificates', ['site_id' => $fit[0], 'hosting_install' => 1], ['id' => $certId]); Audit::log('hosting_cert_link', null, 'worker', 'certificate #' . $certId . ' tied to site #' . $fit[0]); }
        } catch (\Throwable) { }
    }

    /** After an issue or a renewal: push when the certificate is kept on a host. Never throws. */
    public static function autoPush(int $certId): void
    {
        $db = Database::getInstance();
        if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('certificates') . '` WHERE id = :i AND hosting_install = 1', ['i' => $certId])) { return; }
        try { self::install($certId); } catch (\Throwable) { /* the reason is kept in host_error and shown on the Hosting page; retryDue tries again */ }
    }

    /** Worker tick: certificates whose newest version the host does not have yet (a failed push, a host that was down), tried again at most once an hour. @return int pushed */
    public static function retryDue(?int $now = null): int
    {
        $now ??= time(); $db = Database::getInstance(); $n = 0;
        foreach ($db->fetchAll('SELECT id FROM `' . $db->t('certificates') . "` WHERE site_id = 0 AND state = 'issued'") as $r) { self::autoLink((int)$r['id']); } $cut = gmdate('Y-m-d H:i:s', $now - self::RETRY_SECONDS);
        foreach ($db->fetchAll('SELECT id FROM `' . $db->t('certificates') . "` WHERE hosting_install = 1 AND state = 'issued' AND fingerprint IS NOT NULL AND (host_fp IS NULL OR host_fp <> fingerprint) AND (host_attempt_at IS NULL OR host_attempt_at < :c)", ['c' => $cut]) as $r) {
            try { self::install((int)$r['id']); $n++; } catch (\Throwable) { }
        }
        return $n;
    }
}
