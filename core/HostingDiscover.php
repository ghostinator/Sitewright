<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Websites sitting on a hosting account that are not sites in Sitewright yet. For each domain of the account that no site uses, the document root is listed
 * (read only) and checked for what a website needs: an index page, or the files of WordPress or Piwigo. The owner picks which to add; each becomes a site
 * (no plugin), tied to the account with its folder kept. Its Cloudflare zone, if any, is found by its name like every other site's.
 */
final class HostingDiscover
{
    /** @param list<string> $files names in the folder; @param list<string> $dirs folders in it. @return array{kind:string,ready:bool,note:string} */
    public static function classify(array $files, array $dirs): array
    {
        $f = array_map('strtolower', $files); $d = array_map('strtolower', $dirs);
        if (in_array('wp-config.php', $f, true) || (in_array('wp-content', $d, true) && in_array('wp-includes', $d, true))) {
            return in_array('wp-content', $d, true) && in_array('wp-includes', $d, true) && in_array('index.php', $f, true)
                ? ['kind' => 'WordPress', 'ready' => true, 'note' => 'WordPress files are there.'] : ['kind' => 'WordPress', 'ready' => false, 'note' => 'Looks like WordPress, but wp-content, wp-includes or index.php is missing.'];
        }
        if (in_array('identification.php', $f, true) && in_array('picture.php', $f, true)) { return ['kind' => 'Piwigo', 'ready' => in_array('index.php', $f, true), 'note' => in_array('index.php', $f, true) ? 'Piwigo files are there.' : 'Looks like Piwigo, but index.php is missing.']; }
        foreach (['index.php', 'index.html', 'index.htm', 'default.php'] as $i) { if (in_array($i, $f, true)) { return ['kind' => $i === 'index.php' ? 'PHP site' : 'Static site', 'ready' => true, 'note' => 'It has ' . $i . '.']; } }
        return ['kind' => 'Unknown', 'ready' => false, 'note' => $files || $dirs ? 'No index page found (' . count($files) . ' files, ' . count($dirs) . ' folders).' : 'The folder is empty.'];
    }

    /**
     * The domains of the account that no site uses, each with what its folder holds (read only). At most 40 are looked at; `capped` says when there were more.
     * @param array<string,string> $roots domain => document root @return array{list:list<array{domain:string,docroot:string,kind:string,ready:bool,note:string,zone:?bool,sub:bool}>,capped:bool}
     */
    public static function scan(CpanelClient $c, array $roots): array
    {
        $used = self::usedHosts();
        $cf = CloudflareEdit::configured() ? CloudflareEdit::fromConfig() : null; $out = []; $n = 0; $capped = false;
        foreach ($roots as $dom => $root) {
            if (isset($used[$dom]) || isset($used[preg_replace('/^www\./', '', $dom) ?? $dom]) || !self::valid($dom) || str_contains($dom, 'internalonly')) { continue; }
            if (++$n > 40) { $capped = true; break; }
            $files = $dirs = [];
            try { foreach ((array)($c->call('Fileman', 'list_files', ['dir' => $root, 'include_mime' => 0])['data'] ?? []) as $e) { if (!is_array($e)) { continue; } if (($e['type'] ?? '') === 'dir') { $dirs[] = (string)($e['file'] ?? ''); } else { $files[] = (string)($e['file'] ?? ''); } } }
            catch (CpanelException) { $out[] = ['domain' => $dom, 'docroot' => $root, 'kind' => 'Unknown', 'ready' => false, 'note' => 'The folder could not be listed.', 'zone' => null, 'sub' => substr_count($dom, '.') > 1]; continue; }
            $zone = null; if ($cf !== null) { try { $zone = $cf->zoneFor($dom) !== null; } catch (CloudflareException) { $zone = null; } }
            $out[] = ['domain' => $dom, 'docroot' => $root, 'zone' => $zone, 'sub' => substr_count($dom, '.') > 1] + self::classify($files, $dirs);
        }
        return ['list' => $out, 'capped' => $capped];
    }

    /** @return array<string,true> the host names sites already use, with and without www (any scheme) */
    private static function usedHosts(): array
    {
        $db = Database::getInstance(); $used = [];
        foreach ($db->fetchAll('SELECT base_url FROM `' . $db->t('sites') . '`') as $s) { $h = strtolower((string)parse_url((string)$s['base_url'], PHP_URL_HOST)); $used[$h] = true; $used[preg_replace('/^www\./', '', $h) ?? $h] = true; }
        return $used;
    }

    private static function valid(string $d): bool { return preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/D', $d) === 1; }

    /**
     * Adds the chosen domains as sites (no plugin): each must be on the account and not yet a site. A site is tied at once only when its name is not on Cloudflare
     * and its address points at this host; the others are added untied with a Cloudflare read queued, and "Find my sites here" ties them once that is read (it
     * refuses a site whose address points elsewhere). @param list<string> $domains @return array{added:int,tied:int,names:list<string>}
     */
    public static function add(int $accountId, array $domains, array $user): array
    {
        $db = Database::getInstance(); $a = $db->fetchOne('SELECT id, name, host, port, username, kind, endpoint FROM `' . $db->t('hosting_accounts') . '` WHERE id = :i', ['i' => $accountId]) ?? Response::notFound('Hosting account not found');
        if (in_array($a['kind'], ['mcp', 'ssh'], true)) { Response::error('This kind of account does not list domains.', 409); }
        $c = CpanelClient::forAccount($a);
        try { $roots = HostingStatus::docroots($c->call('DomainInfo', 'domains_data')['data'] ?? []); } catch (CpanelException $e) { Response::error($e->getMessage(), 502); }
        $used = self::usedHosts(); $hostIps = HostingServes::hostIps($c); $cf = CloudflareEdit::configured() ? CloudflareEdit::fromConfig() : null; $names = []; $tied = 0; $uid = (int)($user['id'] ?? 0) ?: null;
        foreach (array_slice(array_unique(array_map('strtolower', $domains)), 0, 40) as $dom) {
            if (!isset($roots[$dom]) || !self::valid($dom)) { continue; }
            if (isset($used[$dom])) { continue; } $url = 'https://' . $dom;
            $id = (int)$db->insert('sites', ['name' => $dom, 'base_url' => $url, 'secret_enc' => '', 'sync_enabled' => 0]);
            Audit::log('site_added', $uid, (string)($user['username'] ?? ''), $dom . ' found on a hosting account, no plugin');
            try { $onCf = $cf !== null && $cf->zoneFor($dom) !== null; } catch (CloudflareException) { $onCf = true; }   // when unsure, leave the tie to the guarded "Find my sites here"
            if (!$onCf && HostingServes::check(0, $dom, $hostIps)['state'] === 'yes') { HostingAccounts::link($id, $accountId, $user); HostingAccounts::saveDocroot($id, $roots[$dom]); $tied++; }
            try { SiteProfile::queue($id); } catch (\Throwable) { /* the worker schedule picks it up */ }
            if ($cf !== null) { try { Jobs::enqueue('cloudflare_snapshot', ['site_id' => $id], $uid, 0, 1); } catch (\Throwable) { /* Refresh all sites does it later */ } }
            $names[] = $dom; $used[$dom] = true;
        }
        return ['added' => count($names), 'tied' => $tied, 'names' => $names];
    }
}
