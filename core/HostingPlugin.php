<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Puts the Sitewright plugin's files on a WordPress or Piwigo site through its hosting account, and takes them away again.
 * Only writes files (cPanel UAPI Fileman::save_file_content) and makes folders (API 2 Fileman::mkdir, trash: API 2 Fileman::fileop), so it needs a session account (Spaceship);
 * a token account cannot make folders or trash, and an install that cannot be taken back is never offered. It cannot activate the plugin or pair it: that is the site owner's step.
 * Never overwrites: if any Sitewright plugin folder or file is already there, nothing is written. Every file is read back and logged in hosting_changes.
 */
final class HostingPlugin
{
    /** kind => [plugins folder under the docroot, plugin folder name, source folder, needs wp-content] */
    private const KINDS = [
        'WordPress' => ['/wp-content/plugins', 'sitewright-agent', 'agent/wordpress', 'sitewright-agent.php'],
        'Piwigo'    => ['/plugins',            'sitewright',       'agent/piwigo/sitewright', null],
    ];
    /** Account kinds that sign in with a session, the only ones that can use API 2 (folders, trash). A test may change this. @var list<string> */
    public static array $sessionKinds = ['spaceship'];
    private const TEXT = ['php', 'tpl', 'inc', 'txt', 'md', 'css', 'js', 'json'];

    /** @return array<string,string> relative path => file text, from the copy of the plugin this Sitewright ships */
    public static function files(string $kind): array
    {
        $spec = self::KINDS[$kind] ?? throw new JobFailedException('No Sitewright plugin for this kind of site.', 422);
        $root = dirname(__DIR__) . '/' . $spec[2]; $out = [];
        if ($spec[3] !== null) { $out[$spec[3]] = self::text($root . '/' . $spec[3]); return $out; }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile() || !in_array(strtolower($f->getExtension()), self::TEXT, true)) { continue; }
            $out[substr($f->getPathname(), strlen($root) + 1)] = self::text($f->getPathname());
        }
        ksort($out);
        return $out;
    }

    private static function text(string $path): string
    {
        $t = @file_get_contents($path);
        if (!is_string($t) || $t === '' || str_contains($t, "\0")) { throw new JobFailedException('The plugin files on this Sitewright server could not be read.', 500); }
        return $t;
    }

    /** @return array{dirs:list<string>,files:list<string>} what is in a folder (the host's own error if it cannot be listed) */
    private static function ls(CpanelClient $c, string $dir): array
    {
        try { $rows = (array)($c->call('Fileman', 'list_files', ['dir' => $dir, 'include_mime' => 0])['data'] ?? []); } catch (CpanelException $e) { throw new JobFailedException($e->getMessage(), 502); }
        $d = []; $f = [];
        foreach ($rows as $r) { if (!isset($r['file'])) { continue; } if (($r['type'] ?? '') === 'dir') { $d[] = (string)$r['file']; } else { $f[] = (string)$r['file']; } }
        return ['dirs' => $d, 'files' => $f];
    }

    /** Like ls(), but a folder that is not there lists as empty: the parent is listed first, so no guess about the host's error wording is needed. */
    private static function lsIf(CpanelClient $c, string $dir): array
    {
        return in_array(basename($dir), self::ls($c, dirname($dir))['dirs'], true) ? self::ls($c, $dir) : ['dirs' => [], 'files' => []];
    }

    /**
     * What the host says about this site and the plugin. can_install / can_remove say what the buttons may do; reason says why not.
     * @return array<string,mixed>
     */
    public static function check(int $siteId, ?array $t = null): array
    {
        $t ??= HostingFiles::target($siteId); $c = $t['client']; $root = self::ls($c, $t['docroot']);
        $cls = HostingDiscover::classify($root['files'], $root['dirs']); $kind = (string)$cls['kind'];
        $out = ['kind' => $kind, 'installed' => false, 'can_install' => false, 'can_remove' => false, 'folder' => null, 'files' => 0, 'reason' => ''];
        if (!isset(self::KINDS[$kind])) { $out['reason'] = 'This site is not WordPress or Piwigo (the host shows: ' . $kind . ').'; return $out; }
        [$sub, $name] = self::KINDS[$kind]; $folder = $t['docroot'] . $sub . '/' . $name; $out['folder'] = $folder; $out['files'] = count(self::files($kind));
        if (!$cls['ready']) { $out['reason'] = $cls['note']; return $out; }
        $db = Database::getInstance();
        $mine = (int)($db->fetchOne('SELECT COUNT(*) n FROM `' . $db->t('hosting_changes') . '` WHERE site_id = :s AND undone_at IS NULL AND path LIKE BINARY :p', ['s' => $siteId, 'p' => self::like($folder . '/')])['n'] ?? 0);
        $out['can_remove'] = $mine > 0 && in_array($t['account']['kind'] ?? '', self::$sessionKinds, true);
        $have = self::existing($c, $t['docroot'], $kind);
        if ($mine > 0 || $have !== null) { $out['installed'] = true; $out['reason'] = $mine > 0 ? 'Sitewright put these files there.' : 'A Sitewright plugin is already on the site (' . $have . ').'; return $out; }
        if (!in_array($t['account']['kind'] ?? '', self::$sessionKinds, true)) { $out['reason'] = 'This host account (a token account) cannot make folders or move them to the trash, so the install could not be taken back. Use the plugin zip instead.'; return $out; }
        $out['can_install'] = true;
        return $out;
    }

    private static function like(string $s): string { return addcslashes($s, '%_\\') . '%'; }

    /** Name of any Sitewright plugin already on the site, or null. */
    private static function existing(CpanelClient $c, string $docroot, string $kind): ?string
    {
        [$sub] = self::KINDS[$kind]; $p = self::lsIf($c, $docroot . $sub);
        foreach ($p['dirs'] as $d) { if (stripos($d, 'sitewright') !== false) { return $sub . '/' . $d; } }
        foreach ($p['files'] as $f) { if (stripos($f, 'sitewright') !== false) { return $sub . '/' . $f; } }
        if ($kind === 'WordPress') { foreach (self::lsIf($c, $docroot . '/wp-content/mu-plugins')['files'] as $f) { if (stripos($f, 'sitewright') !== false) { return '/wp-content/mu-plugins/' . $f; } } }
        return null;
    }

    private static function mkdir(CpanelClient $c, string $path, string $name): void
    {
        try { $r = $c->api2('Fileman', 'mkdir', ['path' => $path, 'name' => $name, 'permissions' => '0755']); } catch (CpanelException $e) { throw new JobFailedException($e->getMessage(), 502); }
        if ((int)($r['data'][0]['result'] ?? 0) !== 1) { throw new JobFailedException('The host would not create the folder ' . $name . ': ' . mb_substr((string)($r['data'][0]['reason'] ?? 'no reason given'), 0, 120), 502); }
    }

    private static function trashDir(CpanelClient $c, string $parent, string $name): void
    {
        try { $r = $c->api2('Fileman', 'fileop', ['op' => 'trash', 'sourcefiles' => $parent . '/' . $name, 'doubledecode' => 0]); } catch (CpanelException $e) { throw new JobFailedException($e->getMessage(), 502); }
        if ((int)($r['data'][0]['result'] ?? 0) !== 1) { throw new JobFailedException('The host would not move the folder to the trash: ' . mb_substr((string)($r['data'][0]['reason'] ?? 'no reason given'), 0, 120), 502); }
        if (in_array($name, self::ls($c, $parent)['dirs'], true)) { throw new JobFailedException('The host said it moved the folder to the trash, but it is still there.', 502); }
    }

    /** @return array<string,mixed> */
    public static function install(int $siteId, array $user): array
    {
        ignore_user_abort(true); @set_time_limit(300);   // a Piwigo install is about 40 calls to the host: if the browser or the web server gives up, it still finishes or rolls back
        $t = HostingFiles::target($siteId); $chk = self::check($siteId, $t);
        if (!$chk['can_install']) { throw new JobFailedException((string)($chk['reason'] ?: 'The plugin cannot be installed here.'), 409); }
        $c = $t['client']; $kind = (string)$chk['kind']; [$sub, $name] = self::KINDS[$kind]; $parent = $t['docroot'] . $sub; $files = self::files($kind);
        if (!in_array($name, self::lsIf($c, $parent)['dirs'], true)) { self::mkdir($c, $parent, $name); }
        $made = [];
        try {
            foreach ($files as $rel => $text) {
                $dir = $parent . '/' . $name . (str_contains($rel, '/') ? '/' . dirname($rel) : '');
                if (str_contains($rel, '/') && !in_array(dirname($rel), $made, true)) { self::mkdir($c, $parent . '/' . $name, dirname($rel)); $made[] = dirname($rel); }
                HostingFiles::writeLogged($siteId, ['account' => $t['account'], 'client' => $c, 'docroot' => $dir], basename($rel), ['exists' => false, 'content' => null], $text, $user);
            }
        } catch (JobFailedException $e) {
            $undone = 'The folder was moved to the host\'s trash again.';
            try { self::trashDir($c, $parent, $name); self::markUndone($siteId, $parent . '/' . $name . '/'); } catch (JobFailedException) { $undone = 'The folder ' . $sub . '/' . $name . ' could not be removed; remove it in the host\'s file manager.'; }
            throw new JobFailedException('The install stopped: ' . $e->getMessage() . ' ' . $undone, $e->getCode() ?: 502);
        }
        Audit::log('hosting_plugin_install', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), 'site #' . $siteId . ', ' . $kind . ' plugin, ' . count($files) . ' files');
        return ['message' => count($files) . ' plugin files are on the site in ' . $sub . '/' . $name . '. Next, in the site\'s own admin: ' . ($kind === 'WordPress' ? 'Plugins, activate Sitewright' : 'Administration, Plugins, Install then Activate Sitewright') . ', then make the secret and paste it into Sitewright to pair.', 'files' => count($files), 'folder' => $parent . '/' . $name];
    }

    private static function markUndone(int $siteId, string $prefix): void
    {
        $db = Database::getInstance();
        $db->query('UPDATE `' . $db->t('hosting_changes') . '` SET undone_at = :n WHERE site_id = :s AND undone_at IS NULL AND path LIKE BINARY :p', ['n' => gmdate('Y-m-d H:i:s'), 's' => $siteId, 'p' => self::like($prefix)]);
    }

    /** Takes the plugin folder away again, but only when every file is still exactly what Sitewright wrote and nothing else is in it. @return array<string,mixed> */
    public static function remove(int $siteId, array $user): array
    {
        ignore_user_abort(true); @set_time_limit(300);
        $t = HostingFiles::target($siteId); $chk = self::check($siteId, $t);
        if (!$chk['can_remove']) { throw new JobFailedException('Sitewright did not put a plugin on this site (or this host cannot take it back).', 409); }
        $c = $t['client']; $kind = (string)$chk['kind']; [$sub, $name] = self::KINDS[$kind]; $parent = $t['docroot'] . $sub; $folder = $parent . '/' . $name;
        $db = Database::getInstance();
        $rows = $db->fetchAll('SELECT path, after_text FROM `' . $db->t('hosting_changes') . '` WHERE site_id = :s AND undone_at IS NULL AND before_existed = 0 AND path LIKE BINARY :p', ['s' => $siteId, 'p' => self::like($folder . '/')]);
        $ours = [];
        foreach ($rows as $r) {
            $path = (string)$r['path']; $ours[$path] = true; $now = HostingFiles::read($c, dirname($path), basename($path));
            if (!$now['exists'] || rtrim(str_replace("\r\n", "\n", (string)$now['content'])) !== rtrim(str_replace("\r\n", "\n", (string)$r['after_text']))) { throw new JobFailedException(basename($path) . ' was changed on the host since Sitewright wrote it, so the folder is left alone.', 409); }
        }
        foreach (array_merge([''], self::ls($c, $folder)['dirs']) as $d) {
            $in = self::ls($c, $folder . ($d === '' ? '' : '/' . $d));
            foreach ($in['files'] as $f) { if (!isset($ours[$folder . ($d === '' ? '' : '/' . $d) . '/' . $f])) { throw new JobFailedException($f . ' is in the plugin folder but Sitewright did not put it there, so the folder is left alone.', 409); } }
        }
        self::trashDir($c, $parent, $name); self::markUndone($siteId, $folder . '/');
        Audit::log('hosting_plugin_remove', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), 'site #' . $siteId . ', ' . $kind . ' plugin folder');
        return ['message' => 'The plugin folder is in the host\'s trash. WordPress and Piwigo stop using it once the folder is gone.'];
    }
}
