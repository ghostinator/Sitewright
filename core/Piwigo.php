<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * A Piwigo gallery, read through its web service with a per-user API key (Piwigo 14 or newer; Profile, API keys) sent in the X-Piwigo-API header as "<key ID>:<secret>" (Piwigo shows the two parts separately).
 * Only read-only methods are called: pwg.getVersion, pwg.getInfos (counts), pwg.extensions.checkUpdates (does Piwigo or an extension need an update)
 * and pwg.plugins.getList. Piwigo itself refuses write methods that change users, plugins and themes to API keys, and Sitewright never calls one.
 * What the gallery sends is untrusted: cleaned, shortened and shape-checked before it is stored. The key is encrypted at rest and never returned.
 */
final class Piwigo
{
    public const KIND = 'piwigo';
    private const BUDGET_SECONDS = 60;
    private const COUNTS = ['nb_elements' => 'photos', 'nb_categories' => 'albums', 'nb_tags' => 'tags', 'nb_users' => 'users', 'nb_comments' => 'comments', 'nb_unvalidated_comments' => 'comments_waiting'];

    // ------------------------------------------------------------------ connecting

    /** @throws ResponseException */
    public static function connect(int $siteId, string $key): void
    {
        if (!Crypto::configured()) { Response::error('Set app_key first (php bin/gen-key.php); it encrypts the key', 409); }
        $key = trim($key);
        if (preg_match('/^pkid-\d{8}-[a-z0-9]{20}:[a-z0-9]{40}$/i', $key) !== 1) { Validator::fail('api_key', 'needs both parts Piwigo shows when it creates a key: the ID (pkid-, a date and 20 characters) and the secret (40 characters), joined with a colon, like pkid-20260101-aaaaaaaaaaaaaaaaaaaa:bbbb… The secret alone is not accepted by Piwigo'); }
        $db = Database::getInstance();
        $db->query('INSERT INTO `' . $db->t('site_piwigo') . '` (site_id, key_enc) VALUES (:s, :k) ON DUPLICATE KEY UPDATE key_enc = VALUES(key_enc)', ['s' => $siteId, 'k' => Crypto::encrypt($key, 'piwigo:' . $siteId)]);
        $db->query('DELETE FROM `' . $db->t('site_remote') . '` WHERE site_id = :s AND kind = :k', ['s' => $siteId, 'k' => self::KIND]);
    }

    public static function disconnect(int $siteId): void
    {
        $db = Database::getInstance();
        $db->query('DELETE FROM `' . $db->t('site_piwigo') . '` WHERE site_id = :s', ['s' => $siteId]);
        $db->query('DELETE FROM `' . $db->t('piwigo_photos') . '` WHERE site_id = :s', ['s' => $siteId]);
        $db->query('DELETE FROM `' . $db->t('site_remote') . '` WHERE site_id = :s AND kind = :k', ['s' => $siteId, 'k' => self::KIND]);
    }

    /** For PiwigoSuggest: one required read, one required write (a form POST), and the stored key. */
    public static function get(string $base, string $key, string $method, float $deadline): mixed { return self::api($base, $key, $method, $deadline, true); }
    public static function post(string $base, string $key, string $method, array $form, float $deadline): mixed { return self::api($base, $key, $method, $deadline, true, $form); }
    public static function keyFor(int $siteId): ?string { return self::key($siteId); }

    private static function key(int $siteId): ?string
    {
        $db = Database::getInstance();
        $r = $db->fetchOne('SELECT key_enc FROM `' . $db->t('site_piwigo') . '` WHERE site_id = :s', ['s' => $siteId]);
        if (!$r) { return null; }
        try { return Crypto::decrypt((string)$r['key_enc'], 'piwigo:' . $siteId); } catch (\Throwable) { return null; }
    }

    /** @return array{connected:bool,state:?string,error:?string,fetched_at:?string,data:?array} what the page shows (never the key) */
    public static function status(int $siteId): array
    {
        $db = Database::getInstance();
        if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('site_piwigo') . '` WHERE site_id = :s', ['s' => $siteId])) { return ['connected' => false, 'state' => null, 'error' => null, 'fetched_at' => null, 'data' => null]; }
        $r = $db->fetchOne('SELECT state, data, error, fetched_at FROM `' . $db->t('site_remote') . '` WHERE site_id = :s AND kind = :k', ['s' => $siteId, 'k' => self::KIND]);
        $data = $r && $r['data'] !== null ? json_decode((string)$r['data'], true) : null;   // after a failed check this is still the last good picture
        return ['connected' => true, 'state' => $r['state'] ?? 'unknown', 'error' => $r['error'] ?? null, 'fetched_at' => $r['fetched_at'] ?? null, 'data' => is_array($data) ? $data : null];
    }

    // ------------------------------------------------------------------ reading

    /** Job: payload {site_id}. */
    public static function handleJob(array $p): array
    {
        $id = (int)($p['site_id'] ?? 0);
        $db = Database::getInstance();
        $site = $db->fetchOne('SELECT id, name, base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $id]);
        if (!$site) { throw new JobFailedException('Site no longer exists', 404); }
        $key = self::key($id);
        if ($key === null) { return ['message' => 'No Piwigo key is stored for this site', 'data' => ['skipped' => true]]; }
        $before = self::status($id)['data'] ?? [];
        try {
            $data = self::read((string)$site['base_url'], $key);
        } catch (JobFailedException $e) {
            $msg = mb_substr(str_replace($key, '[hidden]', $e->getMessage()), 0, 240);
            self::save($id, 'error', null, $msg);
            Alerts::notify('site_sync_failed', 'The Piwigo check for ' . $site['name'] . ' failed: ' . $msg, 'warning', 'pwg' . $id, $id);
            throw new JobFailedException($msg, $e->httpStatus);
        }
        self::save($id, 'ok', $data, null);
        self::warn($site, $before, $data);
        return ['message' => 'Read Piwigo ' . ($data['version'] ?? '?'), 'data' => ['version' => $data['version'] ?? null, 'need_update' => $data['need_update'] ?? null]];
    }

    /**
     * @return array<string,mixed> the cleaned picture of the gallery
     * @throws JobFailedException when the gallery is unreachable, is not Piwigo, or refuses the key
     */
    public static function read(string $baseUrl, string $key): array
    {
        $deadline = microtime(true) + self::BUDGET_SECONDS;
        $base = rtrim($baseUrl, '/');
        $call = static fn (string $method, bool $required): mixed => self::api($base, $key, $method, $deadline, $required);

        $v = $call('pwg.getVersion', true);
        $version = is_string($v) && preg_match('/^[0-9][0-9A-Za-z.+-]{0,29}$/', $v) === 1 ? $v : null;
        if ($version === null) { throw new JobFailedException('The gallery answered, but not like Piwigo\'s version call', 502); }
        $infos = self::named($call('pwg.getInfos', true));   // needs an administrator: the first call that proves the key works
        $out = ['version' => $version, 'need_update' => null, 'extensions_need_update' => null, 'plugins' => [], 'counts' => [], 'first_date' => null];
        foreach (self::COUNTS as $from => $to) { if (isset($infos[$from]) && is_numeric($infos[$from])) { $out['counts'][$to] = max(0, min(2000000000, (int)$infos[$from])); } }
        $fd = $infos['first_date'] ?? null;
        $out['first_date'] = is_string($fd) && preg_match('/^\d{4}-\d{2}-\d{2}/', $fd) === 1 ? substr($fd, 0, 10) : null;

        $u = $call('pwg.extensions.checkUpdates', false);
        if (is_array($u)) {
            foreach (['piwigo_need_update' => 'need_update', 'ext_need_update' => 'extensions_need_update'] as $from => $to) { $out[$to] = is_bool($u[$from] ?? null) ? $u[$from] : null; }
        }
        $pl = $call('pwg.plugins.getList', false);
        foreach (is_array($pl) ? array_slice(array_is_list($pl) ? $pl : [], 0, 200) : [] as $p) {
            if (!is_array($p)) { continue; }
            $name = SiteProfile::clean($p['name'] ?? $p['id'] ?? null, 80);
            if ($name !== null && $name !== '') { $out['plugins'][] = ['name' => $name, 'version' => SiteProfile::clean($p['version'] ?? null, 30), 'state' => in_array($p['state'] ?? '', ['active', 'inactive', 'uninstalled'], true) ? $p['state'] : 'inactive']; }
        }
        return $out;
    }

    /**
     * One read-only call to the gallery's web service: the key goes in a header, the answer is checked, and a failure says what to check (never the key).
     * @param string $method e.g. "pwg.getInfos", or with query parameters "pwg.categories.getImages&recursive=true&per_page=500"
     * @return mixed the "result" of the answer, or null for an optional call that failed
     * @throws JobFailedException when the call is required and fails
     */
    private static function api(string $base, string $key, string $method, float $deadline, bool $required, ?array $form = null): mixed
    {

        $fail = static function (string $m, int $s) use ($required, $key): mixed { if ($required) { throw new JobFailedException(str_replace($key, '[hidden]', $m), $s); } return null; };   // the gallery's own words can repeat the key
        if (microtime(true) > $deadline) { return $fail('The gallery took too long to answer', 504); }
        try {
            $res = SafeHttpClient::default()->request($form === null ? 'GET' : 'POST', $base . '/ws.php?format=json&method=' . $method, ['headers' => array_merge(['Accept: application/json', 'X-Piwigo-API: ' . $key], $form === null ? [] : ['Content-Type: application/x-www-form-urlencoded']), 'body' => $form === null ? null : http_build_query($form), 'follow' => false, 'max_bytes' => 4194304, 'timeout' => 25, 'accept' => 'application/json']);
        } catch (FetchException $e) { return $fail('Could not reach the gallery: ' . $e->getMessage(), 502); }
        $s = (int)$res['status'];
        if ($s >= 300 && $s < 400) { return $fail('The gallery redirected the API call (check the site address: http vs https, www, a sub-folder)', 502); }
        $j = json_decode((string)$res['body'], true);
        if ($s === 404 || !is_array($j)) { return $fail($s === 404 ? 'This address does not look like a Piwigo gallery (ws.php was not found)' : 'The gallery returned something that is not Piwigo\'s JSON (HTTP ' . $s . ')', 502); }
        if (($j['stat'] ?? '') !== 'ok') {
            $code = (int)($j['err'] ?? 0);
            if ($code === 401 || $code === 403 || $s === 401 || $s === 403) { return $fail('The gallery did not accept the key for administrator access. Check that the key is current and belongs to an administrator (Piwigo: Profile, API keys), and that it has not expired.', 403); }
            return $fail('Piwigo said: ' . (SiteProfile::clean($j['message'] ?? null, 120) ?? 'an error') . ' (' . $method . ')', 502);
        }
        return $j['result'] ?? null;
    }

    /** Piwigo's JSON for a named list is {"infos":[{"name":..,"value":..}]} (some versions nest it under "item"). @return array<string,mixed> */
    private static function named(mixed $result): array
    {
        $list = is_array($result) ? ($result['infos'] ?? $result) : [];
        if (is_array($list) && isset($list['item']) && is_array($list['item'])) { $list = $list['item']; }
        $out = [];
        foreach (is_array($list) ? $list : [] as $row) { if (is_array($row) && is_string($row['name'] ?? null) && array_key_exists('value', $row)) { $out[$row['name']] = $row['value']; } }
        return $out;
    }

    private static function save(int $siteId, string $state, ?array $data, ?string $error): void
    {
        $db = Database::getInstance();
        $db->query('INSERT INTO `' . $db->t('site_remote') . '` (site_id, kind, state, data, items, fetched_at, error) VALUES (:s, :k, :st, :d, :i, :f, :e)
            ON DUPLICATE KEY UPDATE state = VALUES(state), data = IF(VALUES(state) = \'ok\', VALUES(data), data), items = VALUES(items), fetched_at = VALUES(fetched_at), error = VALUES(error)',
            ['s' => $siteId, 'k' => self::KIND, 'st' => $state, 'd' => $data === null ? null : (string)json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'i' => count($data['plugins'] ?? []), 'f' => gmdate('Y-m-d H:i:s'), 'e' => $error]);
    }

    /** Tell the owner when Piwigo or one of its extensions newly needs an update (not at every check). */
    private static function warn(array $site, array $before, array $now): void
    {
        $parts = [];
        if (($now['need_update'] ?? null) === true && ($before['need_update'] ?? null) !== true) { $parts[] = 'a Piwigo update (installed: ' . $now['version'] . ')'; }
        if (($now['extensions_need_update'] ?? null) === true && ($before['extensions_need_update'] ?? null) !== true) { $parts[] = 'plugin, theme or language updates'; }
        if ($parts) { Alerts::notify('updates_waiting', $site['name'] . ' has ' . implode(' and ', $parts) . ' waiting. Updates fix security problems; install them in Piwigo (Administration, Updates).', 'warning', 'upd' . (int)$site['id'], (int)$site['id']); }
    }

    // ------------------------------------------------------------------ photos that need attention (read-only)

    private const SCAN_SECONDS = 420; private const SCAN_PAGE = 500; private const SCAN_MAX_PHOTOS = 20000; private const SCAN_MAX_REQUESTS = 1500;

    /** True when a title is only the file name or a camera / scanner / screenshot style code, not something a person wrote. */
    public static function titleIsFileName(?string $name, ?string $file): bool
    {
        $n = strtolower(trim((string)$name));
        if ($n === '') { return true; }
        $stem = strtolower(preg_replace('/\.[A-Za-z0-9]{2,5}$/', '', trim((string)$file)) ?? '');
        return ($stem !== '' && $n === $stem) || preg_match('/^(img|dsc[nf]?|pxl|photo|image|scan|dji|gopr|mvi|p)[-_ ]?[0-9][0-9_ -]*$/i', $n) === 1 || preg_match('/^screen ?shot\\b/i', $n) === 1 || preg_match('/^\\d{8}[-_ ]?\\d{6}\\b[a-z0-9 _-]*$/i', $n) === 1;   // 20220919 133848 HDR: a phone's timestamp
    }

    /** Job: payload {site_id}. Lists the gallery's photos and records which lack a real title, a description or tags. */
    public static function handleScanJob(array $p): array
    {
        $id = (int)($p['site_id'] ?? 0);
        $db = Database::getInstance();
        $site = $db->fetchOne('SELECT id, name, base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $id]);
        if (!$site) { throw new JobFailedException('Site no longer exists', 404); }
        $key = self::key($id);
        if ($key === null) { throw new JobFailedException('No Piwigo key is stored for this site', 409); }
        $base = rtrim((string)$site['base_url'], '/'); $host = preg_replace('/^www\./', '', strtolower((string)parse_url($base, PHP_URL_HOST)));
        $deadline = microtime(true) + self::SCAN_SECONDS; $requests = 0;
        $get = static function (string $m, bool $required) use ($base, $key, $deadline, &$requests): mixed { $requests++; Jobs::touch(); return self::api($base, $key, $m, $deadline, $required); };
        $photos = []; $links = []; $complete = false;
        try {
            for ($page = 0; $requests < self::SCAN_MAX_REQUESTS && count($photos) < self::SCAN_MAX_PHOTOS; $page++) {
                $r = $get('pwg.categories.getImages&recursive=true&order=id&per_page=' . self::SCAN_PAGE . '&page=' . $page, true);
                $list = is_array($r['images'] ?? null) ? $r['images'] : [];
                foreach ($list as $im) {
                    if (!is_array($im) || !is_int($im['id'] ?? null) || $im['id'] <= 0) { continue; }
                    foreach ((array)($im['categories'] ?? []) as $cat) { if (is_array($cat) && is_numeric($cat['id'] ?? null) && (int)$cat['id'] > 0) { $links[$im['id']][(int)$cat['id']] = true; } }
                    $pu = is_string($im['page_url'] ?? null) ? Url::normalize($im['page_url']) : null;
                    $d = is_array($im['derivatives'] ?? null) ? $im['derivatives'] : []; $tu = null;
                    foreach (['small', 'medium', 'thumb', 'square', 'xsmall'] as $sz) { $c = is_array($d[$sz] ?? null) && is_string($d[$sz]['url'] ?? null) ? $d[$sz]['url'] : null; if ($c !== null && preg_match('#^https?://#i', $c) === 1 && strlen($c) <= 500 && preg_replace('/^www\./', '', strtolower((string)parse_url($c, PHP_URL_HOST))) === $host) { $tu = $c; break; } }   // the gallery's own picture only
                    $photos[$im['id']] = ['name' => SiteProfile::clean($im['name'] ?? null, 200), 'file' => SiteProfile::clean($im['file'] ?? null, 200), 'comment' => trim((string)(SiteProfile::clean(strip_tags((string)($im['comment'] ?? '')), 500) ?? '')) !== '',
                        'thumb' => $tu,
                        'url' => $pu !== null && strlen($pu) <= 500 && preg_replace('/^www\./', '', strtolower((string)parse_url($pu, PHP_URL_HOST))) === $host ? $pu : null];
                }
                if (count($list) < self::SCAN_PAGE) { $complete = true; break; }
            }
        } catch (JobFailedException $e) { throw new JobFailedException(str_replace($key, '[hidden]', $e->getMessage()), $e->httpStatus); }
        // tags: a photo's tag list is not in the photo listing, so read each tag's photos (tags known only if every tag could be read)
        $tagCount = array_fill_keys(array_keys($photos), 0); $tagsKnown = false;
        $tags = $get('pwg.tags.getList', false);
        if (is_array($tags) && isset($tags['tags']) && is_array($tags['tags'])) { $tags = $tags['tags']; }   // the real answer is {"tags": [...]}
        if (is_array($tags) && array_is_list($tags)) {
            $tagsKnown = true;
            foreach (array_slice($tags, 0, 1000) as $t) {
                $tid = is_array($t) && is_numeric($t['id'] ?? null) ? (int)$t['id'] : 0;
                if ($tid <= 0 || (int)($t['counter'] ?? 1) === 0) { continue; }
                for ($pg = 0; $pg < 40; $pg++) {
                    $r = $get('pwg.tags.getImages&tag_id=' . $tid . '&per_page=' . self::SCAN_PAGE . '&page=' . $pg, false);
                    if (!is_array($r)) { $tagsKnown = false; break 2; }
                    $imgs = is_array($r['images'] ?? null) ? $r['images'] : [];
                    foreach ($imgs as $im) { if (is_array($im) && isset($tagCount[$im['id'] ?? 0])) { $tagCount[$im['id']]++; } }
                    if (count($imgs) < self::SCAN_PAGE) { break; }
                }
                if ($requests >= self::SCAN_MAX_REQUESTS || microtime(true) > $deadline) { $tagsKnown = false; break; }
            }
        }
        $now = gmdate('Y-m-d H:i:s'); $t = $db->t('piwigo_photos'); $rows = [];
        foreach ($photos as $pid => $ph) {
            $issues = [];
            if (self::titleIsFileName($ph['name'], $ph['file'])) { $issues[] = 'title'; }
            if (!$ph['comment']) { $issues[] = 'description'; }
            if ($tagsKnown && $tagCount[$pid] === 0) { $issues[] = 'tags'; }
            $rows[] = [$pid, $ph['name'], $ph['file'], $ph['comment'] ? 1 : 0, $tagsKnown ? $tagCount[$pid] : null, implode(',', $issues), $ph['url'], $ph['thumb']];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            $ph = []; $bind = [];
            foreach ($chunk as $n => [$pid, $name, $file, $hc, $tc, $iss, $url, $thumb]) { $ph[] = "(:s$n, :p$n, :n$n, :f$n, :h$n, :t$n, :i$n, :u$n, :th$n, :d$n)"; $bind += ["th$n" => $thumb, "s$n" => $id, "p$n" => $pid, "n$n" => $name, "f$n" => $file, "h$n" => $hc, "t$n" => $tc, "i$n" => $iss, "u$n" => $url, "d$n" => $now]; }
            $db->query("INSERT INTO `$t` (site_id, photo_id, name, file, has_comment, tag_count, issues, page_url, thumb_url, scanned_at) VALUES " . implode(',', $ph)
                . ' ON DUPLICATE KEY UPDATE name = VALUES(name), file = VALUES(file), has_comment = VALUES(has_comment), tag_count = VALUES(tag_count), issues = VALUES(issues), page_url = VALUES(page_url), thumb_url = VALUES(thumb_url), scanned_at = VALUES(scanned_at)', $bind);
        }
        // albums and which albums each photo is in (for the per-album wording and the album filter); the owner's wording survives every scan
        $am = $db->t('piwigo_albums'); $pa = $db->t('piwigo_photo_album'); $cats = $get('pwg.categories.getList&recursive=true&fullname=true', false); $cats = is_array($cats) && isset($cats['categories']) ? $cats['categories'] : $cats;
        if (is_array($cats) && array_is_list($cats)) {
            $seenAlbums = [];
            foreach (array_slice($cats, 0, 3000) as $c) {
                if (!is_array($c) || !is_numeric($c['id'] ?? null) || (int)$c['id'] <= 0) { continue; } $aid = (int)$c['id']; $seenAlbums[] = $aid;
                $up = preg_match('/^[0-9,]{1,200}$/D', (string)($c['uppercats'] ?? '')) === 1 ? (string)$c['uppercats'] : (string)$aid;
                $db->query("INSERT INTO `$am` (site_id, album_id, name, uppercats, nb_images, scanned_at) VALUES (:s, :a, :n, :u, :c, :t) ON DUPLICATE KEY UPDATE name = VALUES(name), uppercats = VALUES(uppercats), nb_images = VALUES(nb_images), scanned_at = VALUES(scanned_at)",
                    ['s' => $id, 'a' => $aid, 'n' => (string)(SiteProfile::clean(strip_tags((string)($c['name'] ?? '')), 250) ?? ''), 'u' => $up, 'c' => max(0, min(2000000000, (int)($c['total_nb_images'] ?? $c['nb_images'] ?? 0))), 't' => $now]);
            }
            if ($seenAlbums) { $db->query("DELETE FROM `$am` WHERE site_id = :s AND album_id NOT IN (" . implode(',', $seenAlbums) . ')', ['s' => $id]); }
        }
        if ($complete) { $db->query("DELETE FROM `$pa` WHERE site_id = :s", ['s' => $id]); }
        $linkRows = []; foreach ($links as $pid => $set) { foreach (array_keys($set) as $aid) { $linkRows[] = [$pid, $aid]; } }
        foreach (array_chunk($linkRows, 400) as $chunk) {
            $ph = []; $bind = []; foreach ($chunk as $n => [$pid, $aid]) { $ph[] = "(:s$n, :p$n, :a$n)"; $bind += ["s$n" => $id, "p$n" => $pid, "a$n" => $aid]; }
            $db->query("INSERT IGNORE INTO `$pa` (site_id, photo_id, album_id) VALUES " . implode(',', $ph), $bind);
        }
        if ($complete) {   // photos that are gone from the gallery
            $gone = array_values(array_filter(array_map('intval', array_column($db->fetchAll("SELECT photo_id FROM `$t` WHERE site_id = :s", ['s' => $id]), 'photo_id')), static fn (int $i): bool => !isset($photos[$i])));
            foreach (array_chunk($gone, 500) as $chunk) { $db->query("DELETE FROM `$t` WHERE site_id = :s AND photo_id IN (" . implode(',', $chunk) . ')', ['s' => $id]); }
        }
        return ['message' => 'Read ' . count($photos) . ' photos' . ($complete ? '' : ' (stopped early; scan again)') . ($tagsKnown ? '' : '; tags could not be read, so photos without tags are not listed'), 'data' => ['photos' => count($photos), 'complete' => $complete, 'tags_known' => $tagsKnown]];
    }

    /** @return array{total:int,title:int,description:int,tags:?int,tags_known:bool,scanned_at:?string} */
    public static function photoSummary(int $siteId): array
    {
        $db = Database::getInstance();
        $r = $db->fetchOne('SELECT COUNT(*) n, SUM(FIND_IN_SET(\'title\', issues) > 0) t, SUM(FIND_IN_SET(\'description\', issues) > 0) d, SUM(FIND_IN_SET(\'tags\', issues) > 0) g, SUM(tag_count IS NOT NULL) known, MAX(scanned_at) at FROM `' . $db->t('piwigo_photos') . '` WHERE site_id = :s', ['s' => $siteId]) ?? [];
        $n = (int)($r['n'] ?? 0); $known = $n > 0 && (int)($r['known'] ?? 0) === $n;
        return ['total' => $n, 'title' => (int)($r['t'] ?? 0), 'description' => (int)($r['d'] ?? 0), 'tags' => $known ? (int)($r['g'] ?? 0) : null, 'tags_known' => $known, 'scanned_at' => $r['at'] ?? null];
    }

    /** @return list<array<string,mixed>> photos with a given issue (or any issue), lowest id first */
    /** WHERE and values for a gallery's photos with a problem, an album and a search text (name, file). @return array{0:string,1:array<string,mixed>} */
    private static function photoFilter(int $siteId, string $issue, int $albumId, string $text): array
    {
        $w = in_array($issue, ['title', 'description', 'tags'], true) ? ' AND FIND_IN_SET(:i, p.issues) > 0' : " AND p.issues <> ''";
        $q = ['s' => $siteId] + ($w !== " AND p.issues <> ''" ? ['i' => $issue] : []);
        $w .= self::inAlbum($siteId, $albumId, 'p.photo_id');
        $text = trim($text); if ($text !== '') { $w .= ' AND (p.name LIKE :t1 OR p.file LIKE :t2)'; $q += ['t1' => Validator::like(mb_substr($text, 0, 200)), 't2' => Validator::like(mb_substr($text, 0, 200))]; }
        return [$w, $q];
    }

    /** How many photos match (paging with a search on). */
    public static function photosMatched(int $siteId, string $issue, int $albumId = 0, string $text = ''): int
    {
        $db = Database::getInstance(); [$w, $q] = self::photoFilter($siteId, $issue, $albumId, $text);
        return (int)($db->fetchOne('SELECT COUNT(*) n FROM `' . $db->t('piwigo_photos') . "` p WHERE p.site_id = :s$w", $q)['n'] ?? 0);
    }

    public static function photos(int $siteId, string $issue, int $limit, int $offset, int $albumId = 0, string $text = '', string $sort = '', string $dir = 'asc'): array
    {
        $db = Database::getInstance();
        [$w, $q] = self::photoFilter($siteId, $issue, $albumId, $text);
        $cols = ['photo_id' => 'p.photo_id', 'name' => 'p.name', 'file' => 'p.file', 'issues' => 'p.issues']; $order = (isset($cols[$sort]) ? $cols[$sort] . ' ' . (strtolower($dir) === 'desc' ? 'DESC' : 'ASC') . ', ' : '') . 'p.photo_id';
        return $db->fetchAll('SELECT p.photo_id id, p.name, p.file, p.issues, p.page_url, p.thumb_url FROM `' . $db->t('piwigo_photos') . "` p WHERE p.site_id = :s$w ORDER BY $order LIMIT " . max(1, min(200, $limit)) . ' OFFSET ' . max(0, $offset), $q);
    }

    /** SQL that keeps only photos in an album or below it (an album id of 0 keeps all). The column is the photo id column of the statement's table. */
    public static function inAlbum(int $siteId, int $albumId, string $photoCol): string
    {
        if ($albumId <= 0) { return ''; }
        $db = Database::getInstance(); $a = (int)$albumId; $s = (int)$siteId;
        return " AND EXISTS (SELECT 1 FROM `" . $db->t('piwigo_photo_album') . "` pa JOIN `" . $db->t('piwigo_albums') . "` al ON al.site_id = pa.site_id AND al.album_id = pa.album_id WHERE pa.site_id = $s AND pa.photo_id = $photoCol AND FIND_IN_SET($a, al.uppercats) > 0)";
    }

    public static function queueScanUnlessOpen(int $siteId, ?int $userId): int
    {
        $db = Database::getInstance();
        $open = $db->fetchOne('SELECT id FROM `' . $db->t('jobs') . "` WHERE type = 'piwigo_scan' AND status IN ('queued','running') AND payload = :p", ['p' => (string)json_encode(['site_id' => $siteId])]);
        return $open ? (int)$open['id'] : Jobs::enqueue('piwigo_scan', ['site_id' => $siteId], $userId, 0, 1);
    }

    // ------------------------------------------------------------------ scheduling

    /** Hours between automatic refreshes of a gallery's photo list that the owner can choose; 0 is "only when asked". */
    public const SCAN_CHOICES = [0, 6, 12, 24, 72, 168];

    public static function setScanHours(int $siteId, int $hours): void
    {
        if (!in_array($hours, self::SCAN_CHOICES, true)) { Validator::fail('hours', 'must be one of ' . implode(', ', self::SCAN_CHOICES)); }
        $db = Database::getInstance();
        if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('site_piwigo') . '` WHERE site_id = :s', ['s' => $siteId])) { throw new JobFailedException('Connect the gallery first (the Piwigo key).', 409); }
        $db->query('UPDATE `' . $db->t('site_piwigo') . '` SET scan_hours = :h WHERE site_id = :s', ['h' => $hours, 's' => $siteId]);
    }

    public static function scanHours(int $siteId): int
    {
        $db = Database::getInstance();
        return (int)($db->fetchOne('SELECT scan_hours FROM `' . $db->t('site_piwigo') . '` WHERE site_id = :s', ['s' => $siteId])['scan_hours'] ?? 0);
    }

    /** Queues a photo-list refresh for each gallery whose timer says it is due (the last scan is older than its hours). */
    public static function scheduleScans(): int
    {
        $db = Database::getInstance(); $n = 0;
        foreach ($db->fetchAll('SELECT d.site_id, d.scan_hours, (SELECT MAX(p.scanned_at) FROM `' . $db->t('piwigo_photos') . '` p WHERE p.site_id = d.site_id) last_scan FROM `' . $db->t('site_piwigo') . '` d WHERE d.scan_hours > 0') as $r) {
            $due = $r['last_scan'] === null || strtotime((string)$r['last_scan'] . ' UTC') < time() - (int)$r['scan_hours'] * 3600;
            if ($due && self::queueScanUnlessOpen((int)$r['site_id'], null) > 0) { $n++; }
        }
        return $n;
    }

    public static function scheduleDue(): int
    {
        $db = Database::getInstance();
        $every = max(10, (int)Config::get('sites.piwigo_minutes'));
        $n = 0;
        $due = $db->fetchAll('SELECT d.site_id FROM `' . $db->t('site_piwigo') . '` d LEFT JOIN `' . $db->t('site_remote') . "` r ON r.site_id = d.site_id AND r.kind = 'piwigo'
            WHERE r.fetched_at IS NULL OR r.fetched_at < UTC_TIMESTAMP() - INTERVAL $every MINUTE");
        foreach ($due as $row) { if (self::openJob((int)$row['site_id']) === null) { Jobs::enqueue('piwigo_sync', ['site_id' => (int)$row['site_id']], null, 0, 1); $n++; } }
        return $n + self::scheduleScans();
    }

    private static function openJob(int $siteId): ?int
    {
        $db = Database::getInstance();
        $open = $db->fetchOne('SELECT id FROM `' . $db->t('jobs') . "` WHERE type = 'piwigo_sync' AND status IN ('queued','running') AND payload = :p", ['p' => (string)json_encode(['site_id' => $siteId])]);
        return $open ? (int)$open['id'] : null;
    }

    public static function queueUnlessOpen(int $siteId, ?int $userId): int
    {
        return self::openJob($siteId) ?? Jobs::enqueue('piwigo_sync', ['site_id' => $siteId], $userId, 0, 1);
    }
}
