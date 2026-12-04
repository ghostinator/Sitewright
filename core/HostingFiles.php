<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Files on a site's host, through the hosting account the site is tied to (cPanel or Spaceship): read a file, write one, and take a write back.
 * Every write keeps what it replaced in hosting_changes; an undo is refused when the file changed since Sitewright wrote it.
 * Calls (all documented, cPanel UAPI Fileman): get_file_content (dir, file), save_file_content (dir, file, content, from_charset, to_charset), and, to take a new file away again, API 2 Fileman::fileop with op=trash.
 */
final class HostingFiles
{
    /** @return array{account:array<string,mixed>,client:CpanelClient,docroot:string} @throws JobFailedException */
    public static function target(int $siteId): array
    {
        $a = HostingAccounts::forSite($siteId);
        if ($a === null || in_array($a['kind'] ?? '', ['mcp', 'ssh'], true)) { throw new JobFailedException('This site is not tied to a cPanel or Spaceship hosting account (Hosting page).', 409); }
        $db = Database::getInstance(); $host = strtolower((string)parse_url((string)($db->fetchOne('SELECT base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId])['base_url'] ?? ''), PHP_URL_HOST)); $bare = preg_replace('/^www\./', '', $host) ?? $host;
        try { $client = CpanelClient::forAccount($a); $roots = HostingStatus::docroots($client->call('DomainInfo', 'domains_data')['data'] ?? []); }
        catch (CpanelException $e) { throw new JobFailedException($e->getMessage(), 502); }
        $root = $roots[$host] ?? $roots[$bare] ?? $roots['www.' . $bare] ?? null;
        HostingAccounts::saveDomains((int)$a['id'], $roots); HostingAccounts::saveDocroot($siteId, $root);   // whatever is read is kept
        if ($root === null) { throw new JobFailedException('This site\'s domain is not on that hosting account.', 409); }
        return ['account' => $a, 'client' => $client, 'docroot' => $root];
    }

    /** @return array{exists:bool,content:?string} */
    public static function read(CpanelClient $c, string $dir, string $file): array
    {
        try { $d = $c->call('Fileman', 'get_file_content', ['dir' => $dir, 'file' => $file])['data'] ?? []; return ['exists' => true, 'content' => (string)($d['content'] ?? '')]; }
        catch (CpanelException $e) { if (stripos($e->getMessage(), 'does not exist') !== false) { return ['exists' => false, 'content' => null]; } throw new JobFailedException($e->getMessage(), 502); }
    }

    public static function write(CpanelClient $c, string $dir, string $file, string $content): void
    {
        try { $c->post('Fileman', 'save_file_content', ['dir' => $dir, 'file' => $file, 'content' => $content, 'from_charset' => 'utf-8', 'to_charset' => 'utf-8']); }
        catch (CpanelException $e) { throw new JobFailedException($e->getMessage(), 502); }
    }

    /**
     * Moves one file to the host's trash (reversible; never a permanent delete). Newer cPanel has UAPI Fileman::trash_file; an older one only API 2 Fileman::fileop with op=trash, so that is what is used
     * (then checked: the file must be gone).
     */
    public static function trash(CpanelClient $c, string $dir, string $file): void
    {
        if (preg_match('#^/[A-Za-z0-9._/-]+$#', $dir) !== 1 || preg_match('/^[A-Za-z0-9._-]+$/', $file) !== 1) { throw new JobFailedException('That path is not safe to remove.', 400); }
        $path = rtrim($dir, '/') . '/' . $file;
        try {
            $r = $c->api2('Fileman', 'fileop', ['op' => 'trash', 'sourcefiles' => $path, 'doubledecode' => 0]);
            $d = is_array($r['data'][0] ?? null) ? $r['data'][0] : [];
            if ((int)($d['result'] ?? 0) !== 1) { throw new JobFailedException('The host would not move the file to the trash: ' . mb_substr((string)($d['reason'] ?? 'no reason given'), 0, 120), 502); }
        } catch (CpanelException $e) { throw new JobFailedException($e->getMessage(), 502); }
        if (self::read($c, $dir, $file)['exists']) { throw new JobFailedException('The host said it moved the file to the trash, but the file is still there.', 502); }
    }

    private static function norm(?string $t): string { return str_replace("\r\n", "\n", (string)$t); }

    /**
     * Writes a file, keeping the old one. Refuses nothing about the content (the caller checked it); after the write the file is read back and must say what was written.
     * @param array{exists:bool,content:?string} $before what read() found just now
     */
    public static function writeLogged(int $siteId, array $t, string $file, array $before, string $text, array $user): void
    {
        self::write($t['client'], $t['docroot'], $file, $text);
        $back = self::read($t['client'], $t['docroot'], $file);
        if (!$back['exists'] || rtrim(self::norm($back['content'])) !== rtrim(self::norm($text))) { throw new JobFailedException('The host accepted the write, but the file does not say what was written. Check the file in the host\'s file manager.', 502); }
        $db = Database::getInstance();
        $db->insert('hosting_changes', ['site_id' => $siteId, 'account_id' => (int)$t['account']['id'], 'path' => mb_substr($t['docroot'] . '/' . $file, 0, 500), 'before_text' => $before['content'], 'before_existed' => $before['exists'] ? 1 : 0, 'after_text' => $text,
            'user_id' => isset($user['id']) ? (int)$user['id'] : null, 'username' => mb_substr((string)($user['username'] ?? ''), 0, 100)]);
        Audit::log('hosting_write', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), 'site #' . $siteId . ', ' . $file . ' (' . strlen($text) . ' bytes)' . ($before['exists'] ? ', replaced a file of ' . strlen((string)$before['content']) . ' bytes' : ', new file'));
    }

    /** Takes the last write for the file back: the old content returns (a file that did not exist is moved to the host's trash). @return string a sentence */
    public static function revert(int $siteId, string $file, array $user, string $sub = ''): string
    {
        $db = Database::getInstance();
        $c = $db->fetchOne('SELECT * FROM `' . $db->t('hosting_changes') . '` WHERE site_id = :s AND path LIKE :p AND undone_at IS NULL ORDER BY id DESC LIMIT 1', ['s' => $siteId, 'p' => '%/' . $file]) ?? throw new JobFailedException('Sitewright has not written ' . $file . ' on this site through hosting.', 409);
        $t = self::target($siteId); $t['docroot'] .= $sub; $now = self::read($t['client'], $t['docroot'], $file);
        if (!$now['exists'] || rtrim(self::norm($now['content'])) !== rtrim(self::norm((string)$c['after_text']))) { throw new JobFailedException('The file was changed on the host since Sitewright wrote it, so it is left as it is now.', 409); }
        if ($c['before_existed']) { self::write($t['client'], $t['docroot'], $file, (string)$c['before_text']); } else { self::trash($t['client'], $t['docroot'], $file); }
        $db->update('hosting_changes', ['undone_at' => gmdate('Y-m-d H:i:s')], ['id' => (int)$c['id']]);
        Audit::log('hosting_undo', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), 'site #' . $siteId . ', ' . $file);
        return $c['before_existed'] ? 'The earlier ' . $file . ' is back on the host.' : $file . ' is removed from the host (it is in the host\'s trash), as it was before Sitewright wrote it.';
    }
}
