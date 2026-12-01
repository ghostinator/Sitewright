<?php
// The one door Sitewright uses: signed GET requests, JSON answers. Piwigo's own web service (ws.php) needs a login or key; this needs the shared secret instead.
define('PHPWG_ROOT_PATH', '../../');
include_once(PHPWG_ROOT_PATH . 'include/common.inc.php');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (!defined('SITEWRIGHT_PIWIGO_VERSION')) { http_response_code(404); echo '{"code":"sitewright_inactive","message":"The plugin is not active."}'; exit; }
// in a function: this file is Piwigo's global scope (a stray variable of ours must not replace one of Piwigo's)
(function () {

    global $conf;
    $secret = isset($conf['sitewright_secret']) ? (string)$conf['sitewright_secret'] : '';
    $p = $GLOBALS['prefixeTable'];
    $seen = function ($k) use ($p) {
        pwg_query('DELETE FROM `' . $p . 'sitewright_nonce` WHERE expires < ' . time());
        pwg_query('INSERT IGNORE INTO `' . $p . 'sitewright_nonce` (k, expires) VALUES (\'' . pwg_db_real_escape_string($k) . '\', ' . (time() + 2 * \SitewrightPiwigo\Signature::MAX_SKEW) . ')');
        return pwg_db_changes() === 0;
    };
    $deps = array(
        'secret' => $secret, 'consents' => sitewright_consents(), 'seen' => $seen, 'host' => (string)parse_url(get_absolute_root_url(), PHP_URL_HOST),
        'robots' => function ($text) {
            $dir = PHPWG_ROOT_PATH; $doc = isset($_SERVER['DOCUMENT_ROOT']) ? (string)$_SERVER['DOCUMENT_ROOT'] : '';
            return $text === null ? \SitewrightPiwigo\RobotsFile::reset($dir, $doc) : \SitewrightPiwigo\RobotsFile::write($dir, $doc, $text);
        },
        'robotsState' => function () {
            return \SitewrightPiwigo\RobotsFile::state(PHPWG_ROOT_PATH, isset($_SERVER['DOCUMENT_ROOT']) ? (string)$_SERVER['DOCUMENT_ROOT'] : '');
        },
        'storeNoindex' => function ($rules) use ($p) {
            $e = 'pwg_db_real_escape_string';
            pwg_query('CREATE TABLE IF NOT EXISTS `' . $p . 'sitewright_noindex` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `pattern` VARCHAR(300) NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');   // a plugin copied over an older version never ran install
            pwg_query('DELETE FROM `' . $p . 'sitewright_noindex`');
            foreach ($rules as $r) { pwg_query('INSERT INTO `' . $p . 'sitewright_noindex` (pattern) VALUES (\'' . $e($r) . '\')'); }
        },
        'storeRedirects' => function ($rules) use ($p) {
            $e = 'pwg_db_real_escape_string';
            pwg_query('CREATE TABLE IF NOT EXISTS `' . $p . 'sitewright_redirect` (`key_hash` CHAR(40) NOT NULL, `source` VARCHAR(1000) NOT NULL, `target` VARCHAR(1000) NOT NULL, `type` SMALLINT UNSIGNED NOT NULL, PRIMARY KEY (`key_hash`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');   // a plugin copied over an older version never ran install
            pwg_query('DELETE FROM `' . $p . 'sitewright_redirect`');   // the pushed list replaces the old one
            foreach (array_chunk($rules, 100) as $chunk) {
                $v = array(); foreach ($chunk as $r) { $v[] = '(\'' . sha1($r['source']) . '\', \'' . $e($r['source']) . '\', \'' . $e($r['target']) . '\', ' . (int)$r['type'] . ')'; }
                pwg_query('INSERT IGNORE INTO `' . $p . 'sitewright_redirect` (key_hash, source, target, type) VALUES ' . implode(',', $v));
            }
        },
        'writePhotos' => function ($items, $batch) use ($p) {
            $e = 'pwg_db_real_escape_string'; $out = array();
            foreach ($items as $it) {
                $r = query2array('SELECT id, name, comment FROM `' . $p . 'images` WHERE id = ' . (int)$it['id']);
                if (!$r) { $out[] = array('id' => $it['id'], 'set' => array(), 'error' => 'No such photo'); continue; }
                $row = $r[0]; $set = array(); $ch = array(); $upd = array();
                if ($it['title'] !== null && (string)$row['name'] === (string)$it['expect_name']) { $upd[] = '`name` = \'' . $e($it['title']) . '\''; $ch['name'] = array((string)$row['name'], $it['title']); $set[] = 'title'; }
                if ($it['description'] !== null && trim(strip_tags((string)$row['comment'])) === '') { $upd[] = '`comment` = \'' . $e($it['description']) . '\''; $ch['comment'] = array((string)$row['comment'], $it['description']); $set[] = 'description'; }
                if ($it['tags']) {
                    $have = query2array('SELECT COUNT(*) n FROM `' . $p . 'image_tag` WHERE image_id = ' . (int)$it['id']);
                    if ((int)$have[0]['n'] === 0) {
                        include_once(PHPWG_ROOT_PATH . 'admin/include/functions.php');
                        $ids = get_tag_ids(implode(',', $it['tags']), true);
                        if ($ids) { add_tags($ids, array((int)$it['id'])); $ch['tags'] = array_map('intval', $ids); $set[] = 'tags'; }
                    }
                }
                if (!$set) { $out[] = array('id' => $it['id'], 'set' => array(), 'error' => null, 'skipped' => 'The photo already has what was suggested'); continue; }
                if ($upd) { pwg_query('UPDATE `' . $p . 'images` SET ' . implode(', ', $upd) . ', `lastmodified` = NOW() WHERE id = ' . (int)$it['id']); }
                pwg_query('INSERT INTO `' . $p . 'sitewright_undo` (batch, image_id, changes, created) VALUES (\'' . $e($batch) . '\', ' . (int)$it['id'] . ', \'' . $e(json_encode($ch, JSON_UNESCAPED_UNICODE)) . '\', NOW())');
                $out[] = array('id' => $it['id'], 'set' => $set, 'error' => null);
            }
            pwg_query('DELETE FROM `' . $p . 'sitewright_undo` WHERE id <= (SELECT id FROM (SELECT id FROM `' . $p . 'sitewright_undo` ORDER BY id DESC LIMIT 1 OFFSET ' . \SitewrightPiwigo\PhotoWrite::MAX_UNDO_ROWS . ') x)');
            return $out;
        },
        'undoPhotos' => function ($batch, $ids) use ($p) {
            $e = 'pwg_db_real_escape_string'; $out = array();
            $rows = query2array('SELECT id, image_id, changes FROM `' . $p . 'sitewright_undo` WHERE batch = \'' . $e($batch) . '\'' . ($ids ? ' AND image_id IN (' . implode(',', array_map('intval', $ids)) . ')' : '') . ' ORDER BY id DESC');
            foreach ($rows as $row) {
                $ch = json_decode($row['changes'], true); if (!is_array($ch)) { continue; }
                $img = query2array('SELECT name, comment FROM `' . $p . 'images` WHERE id = ' . (int)$row['image_id']); $done = array(); $kept = array(); $upd = array();
                foreach (array('name' => 'title', 'comment' => 'description') as $col => $label) {
                    if (!isset($ch[$col])) { continue; }
                    if ($img && (string)$img[0][$col] === (string)$ch[$col][1]) { $upd[] = '`' . $col . '` = \'' . $e((string)$ch[$col][0]) . '\''; $done[] = $label; } else { $kept[] = $label; }
                }
                if ($upd) { pwg_query('UPDATE `' . $p . 'images` SET ' . implode(', ', $upd) . ', `lastmodified` = NOW() WHERE id = ' . (int)$row['image_id']); }
                if (isset($ch['tags']) && is_array($ch['tags']) && $ch['tags']) { pwg_query('DELETE FROM `' . $p . 'image_tag` WHERE image_id = ' . (int)$row['image_id'] . ' AND tag_id IN (' . implode(',', array_map('intval', $ch['tags'])) . ')'); $done[] = 'tags'; }
                pwg_query('DELETE FROM `' . $p . 'sitewright_undo` WHERE id = ' . (int)$row['id']);
                $out[] = array('id' => (int)$row['image_id'], 'undone' => $done, 'kept' => $kept);
            }
            return $out;
        },
        'version' => SITEWRIGHT_PIWIGO_VERSION, 'piwigo_version' => PHPWG_VERSION, 'sitemap_url' => sitewright_sitemap_url(),
        'notFounds' => function ($since, $limit) use ($p) {
            $rows = query2array('SELECT seq, uri, referer, hits, last_seen FROM `' . $p . 'sitewright_404` WHERE seq > ' . (int)$since . ' ORDER BY seq ASC LIMIT ' . (int)$limit);
            $max = 0; foreach ($rows as &$r) { $r['seq'] = (int)$r['seq']; $r['hits'] = (int)$r['hits']; $max = max($max, $r['seq']); } unset($r);
            return array('items' => $rows, 'max_seq' => $max);
        },
        'inventory' => function () {
            $public = \SitewrightPiwigo\Visibility::publicPhotoCondition($GLOBALS['prefixeTable']);
            $one = function ($sql) { $r = query2array($sql); return (int)$r[0]['n']; };
            $photos = $one('SELECT COUNT(*) n FROM `' . $GLOBALS['prefixeTable'] . 'images`');
            $pub = $one('SELECT COUNT(*) n FROM `' . $GLOBALS['prefixeTable'] . 'images` i WHERE ' . $public);
            return array('albums' => $one('SELECT COUNT(*) n FROM `' . $GLOBALS['prefixeTable'] . 'categories`'), 'photos' => $photos, 'photos_public' => $pub, 'photos_private' => $photos - $pub,
                'photos_without_comment' => $one('SELECT COUNT(*) n FROM `' . $GLOBALS['prefixeTable'] . 'images` WHERE comment IS NULL OR comment = \'\''));
        },
    );
    $query = $_GET; unset($query['route'], $query['_sw']);
    $headers = function_exists('getallheaders') ? array_change_key_case(getallheaders(), CASE_LOWER) : array();
    $sig = isset($headers['x-sitewright-signature']) ? (string)$headers['x-sitewright-signature'] : (isset($_SERVER['HTTP_X_SITEWRIGHT_SIGNATURE']) ? (string)$_SERVER['HTTP_X_SITEWRIGHT_SIGNATURE'] : '');
    $r = \SitewrightPiwigo\Api::handle(array('method' => $_SERVER['REQUEST_METHOD'], 'route' => isset($_GET['route']) ? (string)$_GET['route'] : '', 'signature' => $sig, 'body' => (string)file_get_contents('php://input'), 'now' => time(), 'query' => $query), $deps);
    http_response_code($r['status']);
    echo json_encode($r['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
})();
