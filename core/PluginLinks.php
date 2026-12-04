<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** Links to the Sitewright plugins on GitHub, built from the version written in this copy's plugin files, so they follow the code instead of being typed in the page. */
final class PluginLinks
{
    private const REPO = 'https://github.com/ghostinator/Sitewright/releases';

    /** @return array<string,array{name:string,version:?string,zip:?string,page:string,install:string}> */
    public static function all(): array
    {
        $root = dirname(__DIR__) . '/agent';
        return [
            'wordpress' => self::one('Sitewright Agent for WordPress', $root . '/wordpress/sitewright-agent.php', 'plugin-v', 'sitewright-agent.zip', 'plugin-v', 'Upload it in Plugins, Add New, Upload Plugin (or put the file in wp-content/mu-plugins/), then add the site here.'),
            'piwigo' => self::one('Sitewright for Piwigo', $root . '/piwigo/sitewright/main.inc.php', 'piwigo-plugin-v', 'sitewright-piwigo-plugin.zip', 'piwigo-plugin-v', 'Unzip it and copy the sitewright folder into the gallery\'s plugins folder (PHP 8.0 or newer), switch it on in the gallery\'s admin, then pair it from the Piwigo panel.'),
        ];
    }

    public static function version(string $file): ?string
    {
        $head = is_file($file) ? (string)file_get_contents($file, false, null, 0, 4096) : '';
        return preg_match('/^\s*\*?\s*Version:\s*([0-9]+\.[0-9]+\.[0-9]+)\s*$/mi', $head, $m) === 1 ? $m[1] : null;
    }

    private static function one(string $name, string $file, string $tag, string $zip, string $query, string $install): array
    {
        $v = self::version($file);
        return ['name' => $name, 'version' => $v, 'zip' => $v === null ? null : self::REPO . '/download/' . $tag . $v . '/' . $zip, 'page' => self::REPO . '?q=' . rawurlencode($query), 'install' => $install];
    }
}
