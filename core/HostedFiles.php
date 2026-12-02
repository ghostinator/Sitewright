<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Small text files Sitewright can publish through a site's hosting account besides robots.txt: llms.txt (site folder) and security.txt (the .well-known folder).
 * Same safety as every host write: the file is re-read first and must still be what the page showed (expect), then written, read back, logged and undoable while unchanged.
 */
final class HostedFiles
{
    /** name => [file, sub folder, label] */
    public const FILES = ['llms' => ['llms.txt', '', 'llms.txt'], 'security' => ['security.txt', '/.well-known', 'security.txt']];

    /** @return array{0:string,1:string} */
    private static function spec(string $name): array { $f = self::FILES[$name] ?? throw new JobFailedException('Unknown file.', 404); return [$f[0], $f[1]]; }

    private static function template(string $name, array $site): string
    {
        $base = rtrim((string)$site['base_url'], '/'); $n = (string)$site['name'];
        if ($name === 'llms') { return "# $n\n\n> One or two sentences about what this site is and who it is for.\n\n## Main pages\n\n- [Home]($base/): what the site offers\n- [Sitemap]($base/sitemap.xml): every page\n"; }
        return "Contact: mailto:security@" . (preg_replace('/^www\./', '', (string)parse_url($base, PHP_URL_HOST)) ?: 'example.com') . "\nExpires: " . gmdate('Y-m-d\TH:i:s\Z', strtotime('+1 year')) . "\nCanonical: $base/.well-known/security.txt\n";
    }

    /** @return array<string,mixed> */
    public static function view(int $siteId, string $name): array
    {
        [$file, $sub] = self::spec($name); $t = HostingFiles::target($siteId); $dir = $t['docroot'] . $sub; $db = Database::getInstance();
        $site = $db->fetchOne('SELECT name, base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]) ?? Response::notFound('Site not found');
        $cur = $sub === '' ? HostingFiles::read($t['client'], $dir, $file) : (self::dirExists($t['client'], $t['docroot']) ? HostingFiles::read($t['client'], $dir, $file) : ['exists' => false, 'content' => null]);
        $last = $db->fetchOne('SELECT id FROM `' . $db->t('hosting_changes') . '` WHERE site_id = :s AND path = :p AND undone_at IS NULL ORDER BY id DESC LIMIT 1', ['s' => $siteId, 'p' => $dir . '/' . $file]);
        return ['name' => $name, 'file' => $file, 'path' => $dir . '/' . $file, 'exists' => $cur['exists'], 'content' => $cur['content'], 'suggested' => self::template($name, $site), 'can_undo' => $last !== null];
    }

    /** Is the .well-known folder there? (list the docroot) */
    private static function dirExists(CpanelClient $c, string $docroot): bool
    {
        try { foreach ((array)($c->call('Fileman', 'list_files', ['dir' => $docroot, 'types' => 'dir'])['data'] ?? []) as $f) { if (($f['file'] ?? '') === '.well-known') { return true; } } } catch (CpanelException) { return false; }
        return false;
    }

    /** @param ?string $expect what the page showed as the file's content (null = it did not exist) @return array<string,mixed> */
    public static function save(int $siteId, string $name, string $content, ?string $expect, array $user): array
    {
        [$file, $sub] = self::spec($name); $content = str_replace("\r\n", "\n", $content);
        if (trim($content) === '' || strlen($content) > 100000) { throw new JobFailedException('The file must have some text and be under 100 KB.', 422); }
        if ($name === 'security' && !preg_match('/^Contact:\s*\S+/mi', $content)) { throw new JobFailedException('security.txt needs a "Contact:" line (RFC 9116).', 422); }
        $t = HostingFiles::target($siteId); $dir = $t['docroot'] . $sub; $c = $t['client'];
        $cur = ($sub !== '' && !self::dirExists($c, $t['docroot'])) ? ['exists' => false, 'content' => null] : HostingFiles::read($c, $dir, $file);
        if (($cur['exists'] ? str_replace("\r\n", "\n", (string)$cur['content']) : null) !== ($expect === null ? null : str_replace("\r\n", "\n", $expect))) { throw new JobFailedException('The file changed on the host since you opened it. Reopen it and try again.', 409); }
        if ($cur['exists'] && rtrim((string)$cur['content']) === rtrim($content)) { return ['message' => $file . ' on the host already says this. Nothing was written.', 'written' => false]; }
        if ($sub !== '' && !self::dirExists($c, $t['docroot'])) {
            try { $r = $c->api2('Fileman', 'mkdir', ['path' => $t['docroot'], 'name' => ltrim($sub, '/'), 'permissions' => '0755']); } catch (CpanelException $e) { throw new JobFailedException($e->getMessage(), 502); }
            if ((int)($r['data'][0]['result'] ?? 0) !== 1) { throw new JobFailedException('The host would not create the folder ' . ltrim($sub, '/') . ': ' . mb_substr((string)($r['data'][0]['reason'] ?? 'no reason given'), 0, 120), 502); }
        }
        $t['docroot'] = $dir; HostingFiles::writeLogged($siteId, $t, $file, $cur, $content, $user);
        return ['message' => $file . ' is on the host (' . strlen($content) . ' bytes). Undo keeps the old file in the log.', 'written' => true];
    }

    public static function undo(int $siteId, string $name, array $user): string { [$file, $sub] = self::spec($name); return HostingFiles::revert($siteId, $file, $user, $sub); }
}
