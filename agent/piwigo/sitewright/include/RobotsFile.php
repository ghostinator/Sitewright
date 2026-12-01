<?php
declare(strict_types=1);

namespace SitewrightPiwigo;

/** The gallery's robots.txt, written only where a search engine looks for it (the web root). Plain PHP, no Piwigo calls. A file somebody else wrote is copied aside first and comes back on reset. */
final class RobotsFile
{
    public const MAX = 100000;
    public const BACKUP = 'robots.txt.sitewright-backup';

    /** The text as it will be written (LF line ends, no control characters), or null when it is empty or too long. */
    public static function clean(mixed $t): ?string
    {
        if (!is_string($t)) { return null; }
        $t = str_replace("\r\n", "\n", preg_replace('/[^\P{C}\n\t]+/u', '', $t) ?? '');
        return trim($t) === '' || strlen($t) > self::MAX ? null : rtrim($t, "\n") . "\n";
    }

    /** A file Sitewright wrote says so in its first line. */
    public static function ours(string $text): bool
    {
        return preg_match('/\ASitewright|\A#[^\n]*Sitewright/i', $text) === 1;
    }

    /** @return array{managed:bool,text:?string,exists:bool,at_root:bool,writable:bool,backup:bool} */
    public static function state(string $dir, string $docRoot): array
    {
        $d = realpath($dir); $r = realpath($docRoot); $f = ($d ?: $dir) . '/robots.txt';
        $text = is_file($f) ? (string)@file_get_contents($f) : null;
        return ['managed' => $text !== null && self::ours($text), 'text' => $text !== null ? substr($text, 0, self::MAX) : null, 'exists' => $text !== null,
            'at_root' => $d !== false && $r !== false && $d === $r, 'writable' => $d !== false && (is_file($f) ? is_writable($f) && is_writable($d) : is_writable($d)), 'backup' => is_file(($d ?: $dir) . '/' . self::BACKUP)];
    }

    /** @return array{ok:bool,error:?string} */
    public static function write(string $dir, string $docRoot, string $text): array
    {
        $s = self::state($dir, $docRoot); $d = (string)realpath($dir); $f = $d . '/robots.txt';
        if (!$s['at_root']) { return ['ok' => false, 'error' => 'This gallery is not at the top of the website (it lives in a sub-folder), so a robots.txt here would not be read by search engines. Put the file in the website\'s top folder instead.']; }
        if (!$s['writable']) { return ['ok' => false, 'error' => 'The gallery\'s folder is not writable by the web server, so the plugin cannot write robots.txt. Make the folder writable for the web server or upload the file yourself.']; }
        if ($s['exists'] && !$s['managed'] && !$s['backup'] && !@copy($f, $d . '/' . self::BACKUP)) { return ['ok' => false, 'error' => 'Could not keep a copy of the existing robots.txt, so it was left alone.']; }
        $tmp = $f . '.sw' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $text) !== strlen($text) || !@rename($tmp, $f)) { @unlink($tmp); return ['ok' => false, 'error' => 'Could not write robots.txt.']; }
        return ['ok' => true, 'error' => null];
    }

    /** Takes Sitewright's file away: the saved original comes back, or the file goes when there was none. A file that is not ours is never touched. @return array{ok:bool,error:?string} */
    public static function reset(string $dir, string $docRoot): array
    {
        $s = self::state($dir, $docRoot); $d = (string)realpath($dir); $f = $d . '/robots.txt'; $b = $d . '/' . self::BACKUP;
        if (!$s['exists'] && !$s['backup']) { return ['ok' => true, 'error' => null]; }
        if ($s['exists'] && !$s['managed']) { return ['ok' => true, 'error' => null]; }
        if (!$s['at_root'] || !$s['writable']) { return ['ok' => false, 'error' => 'The plugin cannot change robots.txt here.']; }
        if ($s['backup']) { return @rename($b, $f) ? ['ok' => true, 'error' => null] : ['ok' => false, 'error' => 'Could not put the original robots.txt back.']; }
        return @unlink($f) ? ['ok' => true, 'error' => null] : ['ok' => false, 'error' => 'Could not remove robots.txt.'];
    }
}
