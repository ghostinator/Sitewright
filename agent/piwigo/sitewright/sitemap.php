<?php
// The image sitemap. Public by design (it lists only public albums and photos), and silent until the administrator ticks "sitemap".
define('PHPWG_ROOT_PATH', '../../');
include_once(PHPWG_ROOT_PATH . 'include/common.inc.php');
// everything below runs in a function: this file is Piwigo's global scope, and a stray $page or $query would break Piwigo's own shutdown (session write)
(function () {
    if (!defined('SITEWRIGHT_PIWIGO_VERSION') || !sitewright_consents()['sitemap']) { http_response_code(404); exit; }
    try {
        $p = $GLOBALS['prefixeTable'];
        $absolute = 'sitewright_abs_url';
        $albums = query2array(\SitewrightPiwigo\Sitemap::publicAlbumSql($p));
        $photos = query2array(\SitewrightPiwigo\Sitemap::publicPhotoSql($p));
        $total = count($albums) + count($photos); $pages = \SitewrightPiwigo\Sitemap::pages($total);
        header('Content-Type: application/xml; charset=utf-8'); header('Cache-Control: public, max-age=3600');
        $page = isset($_GET['page']) ? (int)$_GET['page'] : 0;
        if ($pages > 1 && $page < 1) {
            $files = array(); for ($i = 1; $i <= $pages; $i++) { $files[] = sitewright_sitemap_url() . '?page=' . $i; }
            echo \SitewrightPiwigo\Sitemap::index($files, time()); exit;
        }
        $page = max(1, min($pages, $page));
        $items = array();
        foreach ($albums as $a) { $items[] = array('loc' => $absolute(make_index_url(array('category' => array('id' => $a['id'], 'name' => $a['name'], 'permalink' => $a['permalink'])))), 'lastmod' => null, 'images' => array()); }
        foreach ($photos as $ph) {
            $im = array();
            try { $im[] = array('loc' => $absolute(DerivativeImage::url(IMG_MEDIUM, $ph)), 'title' => (string)$ph['name']); } catch (\Throwable $e) { $im = array(); }
            $items[] = array('loc' => $absolute(make_picture_url(array('image_id' => $ph['id'], 'image_file' => $ph['file']))), 'lastmod' => $ph['date_available'] ? substr($ph['date_available'], 0, 10) : null, 'images' => $im);
        }
        echo \SitewrightPiwigo\Sitemap::urlset(array_slice($items, ($page - 1) * \SitewrightPiwigo\Sitemap::PER_FILE, \SitewrightPiwigo\Sitemap::PER_FILE));
    } catch (\Throwable $e) {
        error_log('sitewright plugin: ' . $e->getMessage()); http_response_code(500);
    }
})();
