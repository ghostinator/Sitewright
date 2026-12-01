<?php
/*
Plugin Name: Sitewright
Version: 1.4.0
Description: Needs PHP 8.0 or newer. Lets Sitewright (your SEO and site monitoring tool) read this gallery's 404s and counts, publish an image sitemap and add Open Graph and structured data to photo and album pages. Everything is off until you turn it on in the plugin settings.
Plugin URI: https://github.com/ghostinator/Sitewright
Author: Sitewright
Has Settings: webmaster
*/
defined('PHPWG_ROOT_PATH') or die('Hacking attempt!');
// Piwigo 16 runs on PHP 7.4, this plugin needs 8.0: on an older PHP it does nothing at all (no hooks, api.php and sitemap.php answer 404) rather than breaking every page
if (PHP_VERSION_ID < 80000) { return; }

define('SITEWRIGHT_PIWIGO_VERSION', '1.4.0');
define('SITEWRIGHT_PIWIGO_DIR', dirname(__FILE__) . '/');
foreach (array('Signature', 'Consents', 'NotFoundLog', 'Api', 'Visibility', 'Sitemap', 'Tags', 'Redirects', 'PhotoWrite', 'Noindex', 'RobotsFile') as $c) { require_once SITEWRIGHT_PIWIGO_DIR . 'include/' . $c . '.php'; }

/** @return array<string,bool> what the administrator allowed (all false until ticked) */
function sitewright_consents()
{
    global $conf;
    return \SitewrightPiwigo\Consents::normalize(isset($conf['sitewright_consents']) ? $conf['sitewright_consents'] : null);
}

/** A Piwigo address (made relative to wherever the current script runs) as an absolute address on the gallery. */
function sitewright_abs_url($rel)
{
    $root = get_root_url();
    if (preg_match('#^https?://#i', $rel)) { return $rel; }
    return get_absolute_root_url() . ltrim(substr($rel, 0, strlen($root)) === $root ? substr($rel, strlen($root)) : $rel, '/');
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
        $t = $GLOBALS['prefixeTable'] . 'sitewright_404'; $e = 'pwg_db_real_escape_string';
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

// ---- seo_tags: the block is worked out when the page header is built (the database is open then) and added to the finished page only where the page lacks it.
function sitewright_tags_begin()
{
    try { ob_start('sitewright_tags_flush'); } catch (\Throwable $e) { error_log('sitewright plugin: ' . $e->getMessage()); }
}

function sitewright_tags_prepare()
{
    global $page, $conf;
    $GLOBALS['sitewright_block'] = '';
    try {
        $p = $GLOBALS['prefixeTable']; $site = isset($conf['gallery_title']) ? (string)$conf['gallery_title'] : '';
        if (!empty($page['image_id'])) {
            $r = query2array('SELECT i.* FROM `' . $p . 'images` i WHERE i.id = ' . (int)$page['image_id'] . ' AND ' . \SitewrightPiwigo\Visibility::publicPhotoCondition($p));
            if (!$r) { return; }
            $row = $r[0]; $img = ''; $w = 0; $h = 0;
            try { $d = new DerivativeImage(IMG_MEDIUM, new SrcImage($row)); $img = sitewright_abs_url($d->get_url()); $s = $d->get_size(); $w = (int)$s[0]; $h = (int)$s[1]; } catch (\Throwable $e) { $img = ''; }
            $title = (string)($row['name'] !== null && $row['name'] !== '' ? $row['name'] : $row['file']);
            $GLOBALS['sitewright_block'] = \SitewrightPiwigo\Tags::forPhoto(array('url' => sitewright_abs_url(make_picture_url(array('image_id' => $row['id'], 'image_file' => $row['file']))), 'title' => $title,
                'description' => (string)$row['comment'], 'image' => $img, 'image_w' => $w, 'image_h' => $h, 'site_name' => $site));
        } elseif (!empty($page['category']['id']) && isset($page['section']) && $page['section'] === 'categories') {
            $r = query2array('SELECT c.* FROM `' . $p . 'categories` c WHERE c.id = ' . (int)$page['category']['id'] . ' AND ' . \SitewrightPiwigo\Visibility::publicAlbumCondition($p, 'c'));
            if (!$r) { return; }
            $c = $r[0]; $img = ''; $w = 0; $h = 0;
            try {   // the album's picture: its chosen one if it is public, else the newest public photo in it or below it (never a private one)
                $pic = query2array('SELECT i.* FROM `' . $p . 'images` i JOIN `' . $p . 'image_category` ic ON ic.image_id = i.id JOIN `' . $p . 'categories` c2 ON c2.id = ic.category_id WHERE FIND_IN_SET(' . (int)$c['id'] . ', c2.uppercats) > 0 AND '
                    . \SitewrightPiwigo\Visibility::publicPhotoCondition($p) . ' ORDER BY (i.id = ' . (int)$c['representative_picture_id'] . ') DESC, i.date_available DESC, i.id DESC LIMIT 1');
                if ($pic) { $d = new DerivativeImage(IMG_MEDIUM, new SrcImage($pic[0])); $img = sitewright_abs_url($d->get_url()); $s = $d->get_size(); $w = (int)$s[0]; $h = (int)$s[1]; }
            } catch (\Throwable $e) { $img = ''; }
            $GLOBALS['sitewright_block'] = \SitewrightPiwigo\Tags::forAlbum(array('url' => sitewright_abs_url(make_index_url(array('category' => array('id' => $c['id'], 'name' => $c['name'], 'permalink' => $c['permalink'])))),
                'title' => (string)$c['name'], 'description' => (string)$c['comment'], 'image' => $img, 'image_w' => $w, 'image_h' => $h, 'site_name' => $site));
        }
    } catch (\Throwable $e) {
        $GLOBALS['sitewright_block'] = ''; error_log('sitewright plugin: ' . $e->getMessage());
    }
}

function sitewright_tags_flush($buffer)
{
    try {
        $b = isset($GLOBALS['sitewright_block']) ? (string)$GLOBALS['sitewright_block'] : '';
        if ($b === '') { return $buffer; }
        if (getenv('SITEWRIGHT_TEST_FAULT') === 'tags') { throw new \RuntimeException('test fault'); }   // only the end-to-end run sets this, to prove a fault leaves the page alone
        return \SitewrightPiwigo\Tags::inject($buffer, \SitewrightPiwigo\Tags::missingOnly($buffer, $b));
    } catch (\Throwable $e) {
        error_log('sitewright plugin: ' . $e->getMessage());
        return $buffer;   // a fault never costs the visitor the page
    }
}

if ($sitewright_consents['seo_tags'] && !defined('IN_ADMIN')) {
    add_event_handler('loc_begin_page_header', 'sitewright_tags_begin');
    add_event_handler('loc_end_page_header', 'sitewright_tags_prepare');
}

// ---- redirects: one indexed lookup per page request, before Piwigo works out the page. Rules are only what Sitewright pushed and the plugin kept (same gallery only).
function sitewright_redirect()
{
    try {
        $m = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
        $uri = isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI'] : '';
        if (($m !== 'GET' && $m !== 'HEAD') || $uri === '' || !\SitewrightPiwigo\NotFoundLog::shouldLog(404, $uri)) { return; }   // never the web service, admin or plugin files
        $r = query2array('SELECT target, type FROM `' . $GLOBALS['prefixeTable'] . 'sitewright_redirect` WHERE key_hash = \'' . \SitewrightPiwigo\Redirects::key($uri) . '\' LIMIT 1');
        if (!$r) { return; }
        $type = (int)$r[0]['type']; $to = (string)$r[0]['target'];
        if ($type === 410) { http_response_code(410); header('Content-Type: text/plain; charset=utf-8'); echo 'Gone'; exit; }
        if ($to === '' || preg_match('/[\x00-\x1F\x7F]/', $to)) { return; }
        header('Location: ' . $to, true, $type === 308 ? 308 : 301);
        exit;
    } catch (\Throwable $e) {
        error_log('sitewright plugin: ' . $e->getMessage());   // a fault never costs the visitor the page
    }
}
if ($sitewright_consents['redirects'] && !defined('IN_ADMIN')) { add_event_handler('init', 'sitewright_redirect'); }

// ---- noindex: a header on the pages Sitewright listed (the visitor still sees the page; search engines are asked to leave it out)
function sitewright_noindex()
{
    try {
        $m = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
        $uri = isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI'] : '';
        if (($m !== 'GET' && $m !== 'HEAD') || $uri === '' || !\SitewrightPiwigo\NotFoundLog::shouldLog(404, $uri)) { return; }   // never the web service, admin or plugin files
        $rows = query2array('SELECT pattern FROM `' . $GLOBALS['prefixeTable'] . 'sitewright_noindex`');
        if ($rows && \SitewrightPiwigo\Noindex::matches($uri, array_map(function ($r) { return $r['pattern']; }, $rows))) { header('X-Robots-Tag: noindex, follow'); }
    } catch (\Throwable $e) {
        error_log('sitewright plugin: ' . $e->getMessage());   // a fault never costs the visitor the page
    }
}
if ($sitewright_consents['noindex'] && !defined('IN_ADMIN')) { add_event_handler('init', 'sitewright_noindex'); }
