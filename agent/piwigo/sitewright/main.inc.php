<?php
/*
Plugin Name: Sitewright
Version: 1.0.0
Description: Lets Sitewright (your SEO and site monitoring tool) read this gallery's 404s and counts, publish an image sitemap and add Open Graph and structured data to photo and album pages. Everything is off until you turn it on in the plugin settings.
Plugin URI: https://github.com/ghostinator/Sitewright
Author: Sitewright
Has Settings: webmaster
*/
defined('PHPWG_ROOT_PATH') or die('Hacking attempt!');

define('SITEWRIGHT_PIWIGO_VERSION', '1.0.0');
define('SITEWRIGHT_PIWIGO_DIR', dirname(__FILE__) . '/');
foreach (array('Signature', 'Consents', 'NotFoundLog', 'Api', 'Visibility') as $c) { require_once SITEWRIGHT_PIWIGO_DIR . 'include/' . $c . '.php'; }

/** @return array<string,bool> what the administrator allowed (all false until ticked) */
function sitewright_consents()
{
    global $conf;
    return \SitewrightPiwigo\Consents::normalize(isset($conf['sitewright_consents']) ? $conf['sitewright_consents'] : null);
}

function sitewright_sitemap_url()
{
    return get_absolute_root_url() . 'plugins/sitewright/sitemap.php';
}

/** One more miss for a page Piwigo answered with 404. Runs at the end of the request, so a failure here can only lose a log row. */
function sitewright_log_404()
{
    try {
        $uri = isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI'] : '';
        if (!\SitewrightPiwigo\NotFoundLog::shouldLog((int)http_response_code(), $uri)) { return; }
        $uri = \SitewrightPiwigo\NotFoundLog::clean($uri);
        $ref = isset($_SERVER['HTTP_REFERER']) ? \SitewrightPiwigo\NotFoundLog::clean((string)$_SERVER['HTTP_REFERER']) : '';
        $t = PREFIX_TABLE . 'sitewright_404'; $e = 'pwg_db_real_escape_string';
        pwg_query('INSERT INTO `' . $t . '` (uri_hash, uri, referer, hits, first_seen, last_seen, seq) VALUES (\'' . sha1($uri) . '\', \'' . $e($uri) . '\', \'' . $e($ref) . '\', 1, NOW(), NOW(), ' . (int)(microtime(true) * 1000) . ')
            ON DUPLICATE KEY UPDATE hits = hits + 1, last_seen = NOW(), seq = VALUES(seq), referer = IF(VALUES(referer) = \'\', referer, VALUES(referer))');
        if (pwg_db_changes() === 1) {   // a new row: keep the table small
            pwg_query('DELETE FROM `' . $t . '` WHERE id <= (SELECT id FROM (SELECT id FROM `' . $t . '` ORDER BY id DESC LIMIT 1 OFFSET ' . \SitewrightPiwigo\NotFoundLog::MAX_ROWS . ') x)');
        }
    } catch (\Throwable $e) {
        error_log('sitewright plugin: ' . $e->getMessage());
    }
}

$sitewright_consents = sitewright_consents();
if ($sitewright_consents['read'] && !defined('IN_ADMIN')) { register_shutdown_function('sitewright_log_404'); }
