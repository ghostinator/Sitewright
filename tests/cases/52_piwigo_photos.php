<?php
use Sitewright\Core\{Config, Crypto, JobFailedException, Piwigo, PiwigoController};

// Photos of a Piwigo gallery that need attention: a title that is only the file name, no description, no tags. Read-only.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); $appKey = Crypto::generateKey(); Config::set('app_key', $appKey);
seedAdmin('root', 'root passphrase long here', 'admin'); seedAdmin('ed', 'editor passphrase long here', 'editor');
$srv = startServer(['SW_APP_KEY' => $appKey]); $base = $srv['base'];
$G = 'https://gallery.example'; $KEY = 'pkid-20260101-abcdef0123456789abcd:abcdef0123456789abcdef0123456789abcdef01';
$ok = fn ($r) => [200, ['Content-Type' => 'application/json'], json_encode(['stat' => 'ok', 'result' => $r])];
$img = fn (int $id, ?string $name, string $file, ?string $comment = null, ?string $url = null) => ['id' => $id, 'name' => $name, 'file' => $file, 'comment' => $comment, 'page_url' => $url ?? "$G/picture.php?/$id"];
/** A fake gallery: $images (id => image array), $tags (tag id => [photo ids]) */
$gallery = function (array $images, array $tags, array $over = []) use ($G, $ok, $KEY) {
    $map = []; $all = array_values($images);
    foreach (array_chunk($all, 500) ?: [[]] as $i => $chunk) { $map["$G/ws.php?format=json&method=pwg.categories.getImages&recursive=true&order=id&per_page=500&page=$i"] = $ok(['images' => $chunk, 'paging' => ['page' => $i, 'count' => count($chunk)]]); }
    $map["$G/ws.php?format=json&method=pwg.tags.getList"] = $ok(['tags' => array_map(fn ($tid) => ['id' => $tid, 'name' => "tag$tid", 'counter' => count($tags[$tid])], array_keys($tags))]);   // Piwigo's real shape (seen on a live gallery)
    foreach ($tags as $tid => $pids) { $map["$G/ws.php?format=json&method=pwg.tags.getImages&tag_id=$tid&per_page=500&page=0"] = $ok(['images' => array_map(fn ($p) => ['id' => $p], $pids)]); }
    return fakeWeb($over + $map);
};
$reset = function () use ($db, $KEY) { foreach (['sites', 'site_piwigo', 'site_remote', 'piwigo_photos', 'jobs', 'rate_limits'] as $t) { $db->query("TRUNCATE sw_$t"); } $id = (int)$db->insert('sites', ['name' => 'Gallery', 'base_url' => 'https://gallery.example', 'secret_enc' => '', 'sync_enabled' => 0]); Piwigo::connect($id, $KEY); return $id; };
$rows = fn () => array_column($db->fetchAll('SELECT photo_id, name, issues, tag_count, has_comment, page_url FROM sw_piwigo_photos ORDER BY photo_id'), null, 'photo_id');

test('a title that is only the file name, or a camera or scanner style code, is "not a title"; a written one is; no title at all is not', function () {
    foreach ([['DSC_0042', 'DSC_0042.jpg'], ['NMMV-DuboisWY102023-0001', 'nmmv-duboiswy102023-0001.JPG'], ['IMG_1234', 'x.jpg'], ['img 20260101 123456', 'x.jpg'], ['DSCN0001', 'x.jpg'], ['PXL_20260101_123456789', 'x.jpg'], ['Screenshot 2026-01-01 at 10.00.00', 'x.png'], ['', 'x.jpg'], [null, 'x.jpg'], ['  ', 'x.jpg'], ['P1000012', 'x.jpg'], ['DJI_0042', 'x.jpg'], ['20220919 133848 HDR', 'x.jpg'], ['20220418_183801', 'x.jpg'], ['20220426-133450-PANO', 'x.jpg']] as [$n, $f]) { ok(Piwigo::titleIsFileName($n, $f), json_encode($n) . ' should be a file-name title'); }
    foreach ([['Sunset over the Spanish Peaks', 'x.jpg'], ['Mural, 2024', 'mural.jpg'], ['Photo of grandmother', 'x.jpg'], ['Image of a bridge', 'x.jpg'], ['2022 harvest at the farm', 'x.jpg'], ['19 September 2022', 'x.jpg']] as [$n, $f]) { ok(!Piwigo::titleIsFileName($n, $f), "$n is a real title"); }
});

test('scan: every photo is read page by page; each is classified; tags are counted per photo; a photo with nothing wrong has no issues', function () use ($reset, $gallery, $img, $rows, $db) {
    $id = $reset();
    $gallery([1 => $img(1, 'DSC_0001', 'DSC_0001.jpg'), 2 => $img(2, 'Sunset over the peaks', 'a.jpg', 'A long evening'), 3 => $img(3, 'Mural', 'b.jpg', '<p> </p>'), 4 => $img(4, 'Bridge', 'c.jpg', 'A bridge'), 5 => $img(5, '', 'd.jpg', null)], [10 => [2, 4], 11 => [2]]);
    $r = Piwigo::handleScanJob(['site_id' => $id]); eq($r['data'], ['photos' => 5, 'complete' => true, 'tags_known' => true]); $x = $rows();
    eq($x[1]['issues'], 'title,description,tags'); eq($x[2]['issues'], ''); eq([(int)$x[2]['tag_count'], (int)$x[2]['has_comment']], [2, 1]); eq($x[3]['issues'], 'description,tags', 'html-only comment is empty'); eq($x[4]['issues'], '', 'a real title, a description and a tag: nothing wrong'); eq($x[5]['issues'], 'title,description,tags');
    $s = Piwigo::photoSummary($id); eq([$s['total'], $s['title'], $s['description'], $s['tags'], $s['tags_known']], [5, 2, 3, 3, true]); ok($s['scanned_at'] !== null);
    eq(array_column(Piwigo::photos($id, 'tags', 50, 0), 'id'), [1, 3, 5]); eq(array_column(Piwigo::photos($id, 'title', 50, 0), 'id'), [1, 5]); eq(array_column(Piwigo::photos($id, 'any', 50, 0), 'id'), [1, 3, 5]); eq(array_column(Piwigo::photos($id, 'bogus', 50, 0), 'id'), [1, 3, 5], 'an unknown filter means "any issue"');
    eq(array_column(Piwigo::photos($id, 'any', 2, 1), 'id'), [3, 5], 'paged');
});

test('scan: more than one page of photos is followed; photos that left the gallery are dropped on the next full scan; a photo found again keeps one row', function () use ($reset, $gallery, $img, $rows, $db) {
    $id = $reset(); $many = []; foreach (range(1, 1001) as $i) { $many[$i] = $img($i, "Title $i", "f$i.jpg", "desc $i"); }
    $gallery($many, [1 => range(1, 1001)]); $r = Piwigo::handleScanJob(['site_id' => $id]); eq([$r['data']['photos'], $r['data']['complete']], [1001, true]); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_piwigo_photos')['n'], 1001); eq(Piwigo::photoSummary($id)['title'], 0);
    unset($many[1], $many[1001]); $gallery($many, [1 => range(2, 1000)]); Piwigo::handleScanJob(['site_id' => $id]); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_piwigo_photos')['n'], 999, 'the two that are gone are removed');
});

test('scan: if the tags cannot be read, photos are not wrongly listed as "no tags"; the answer says so', function () use ($reset, $gallery, $img, $rows, $G) {
    $id = $reset();
    $gallery([1 => $img(1, 'Real title', 'a.jpg', 'desc')], [10 => [1]], ["$G/ws.php?format=json&method=pwg.tags.getImages&tag_id=10&per_page=500&page=0" => [500, [], 'down']]); $r = Piwigo::handleScanJob(['site_id' => $id]);
    eq($r['data']['tags_known'], false); ok(str_contains($r['message'], 'tags could not be read'), $r['message']); $x = $rows(); eq([$x[1]['issues'], $x[1]['tag_count']], ['', null]); $s = Piwigo::photoSummary($id); eq([$s['tags'], $s['tags_known']], [null, false]);
    $gallery([1 => $img(1, 'Real title', 'a.jpg', 'desc')], [], ["$G/ws.php?format=json&method=pwg.tags.getList" => [403, [], 'no']]); Piwigo::handleScanJob(['site_id' => $id]); eq(Piwigo::photoSummary($id)['tags_known'], false);
});

test('scan: what the gallery sends is cleaned (markup, long text, a page address on another host); the key never appears in an error; a refused key or a missing key fails the job plainly', function () use ($reset, $gallery, $img, $rows, $G, $KEY, $db) {
    $id = $reset(); $evil = '<img src=x onerror=alert(1)>' . str_repeat('x', 400);
    $gallery([1 => $img(1, $evil, 'a.jpg', '<b>bold</b>', 'https://evil.example/p/1'), 2 => $img(2, 'Ok', 'b.jpg', 'd', "$G/picture.php?/2"), ['id' => 'junk'], 'junk', ['id' => -5, 'name' => 'neg']], []); Piwigo::handleScanJob(['site_id' => $id]); $x = $rows();
    eq(count($x), 2); ok(!str_contains((string)$x[1]['name'], '<') && mb_strlen((string)$x[1]['name']) <= 200, (string)$x[1]['name']); eq($x[1]['page_url'], null, 'a page address on another host is not kept'); eq($x[2]['page_url'], "$G/picture.php?/2");
    $gallery([], [], ["$G/ws.php?format=json&method=pwg.categories.getImages&recursive=true&order=id&per_page=500&page=0" => [200, [], json_encode(['stat' => 'fail', 'err' => 401, 'message' => 'Access denied ' . $KEY])]]);
    $e = throws(JobFailedException::class, fn () => Piwigo::handleScanJob(['site_id' => $id])); ok(!str_contains($e->getMessage(), $KEY) && str_contains($e->getMessage(), 'administrator access'), $e->getMessage());
    Piwigo::disconnect($id); throws(JobFailedException::class, fn () => Piwigo::handleScanJob(['site_id' => $id])); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_piwigo_photos')['n'], 0, 'disconnecting deletes what was read');
});

test('API: administrators only; scan queues once; the list is paged and filtered; removing the site removes its photos', function () use ($reset, $gallery, $img, $db, $base) {
    $id = $reset(); $ed = new TestHttp($base); eq($ed->login('ed', 'editor passphrase long here')['status'], 200);
    eq($ed->api('GET', "/api/sites/$id/piwigo/photos")['status'], 403); eq($ed->api('POST', "/api/sites/$id/piwigo/scan", [])['status'], 403);
    $c = PiwigoController::class; $a = call($c, 'scan', [], ['id' => (string)$id]); eq($a['status'], 202); eq(call($c, 'scan', [], ['id' => (string)$id])['json']['data']['job_id'], $a['json']['data']['job_id'], 'not queued twice'); eq(call($c, 'scan', [], ['id' => '99999'])['status'], 404);
    $gallery([1 => $img(1, 'DSC_1', 'a.jpg'), 2 => $img(2, 'Fine title', 'b.jpg', 'ok')], [5 => [2]]); Piwigo::handleScanJob(['site_id' => $id]);
    $l = call($c, 'photos', [], ['id' => (string)$id]); eq([$l['json']['data']['summary']['total'], count($l['json']['data']['items'])], [2, 1], 'two photos, one with something wrong'); eq($l['json']['data']['items'][0]['id'], 1);
    $db->query("TRUNCATE sw_site_piwigo"); eq(call($c, 'scan', [], ['id' => (string)$id])['status'], 409, 'nothing connected');
    $res = resp(fn () => (new Sitewright\Core\SiteController())->delete(['id' => (string)$id])); eq($res['status'], 200); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_piwigo_photos')['n'], 0);
});

test('scan: a gallery that answers the tag list as a bare list (older versions) works too', function () use ($reset, $gallery, $img, $rows, $G, $ok) {
    $id = $reset();
    $gallery([1 => $img(1, 'Real title', 'a.jpg', 'desc'), 2 => $img(2, 'Other', 'b.jpg', 'desc')], [10 => [1]], ["$G/ws.php?format=json&method=pwg.tags.getList" => $ok([['id' => 10, 'name' => 't', 'counter' => 1]])]);
    $r = Piwigo::handleScanJob(['site_id' => $id]); eq($r['data']['tags_known'], true); $x = $rows(); eq([$x[1]['issues'], $x[2]['issues']], ['', 'tags']);
});

test('scan: the albums (with where they sit) and which albums each photo is in are kept; the owner\'s wording on an album survives the next scan; an album that left the gallery goes; the worklist can be narrowed to an album and the albums below it', function () use ($reset, $gallery, $img, $G, $ok, $db) {
    $id = $reset(); foreach (['piwigo_albums', 'piwigo_photo_album'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $in = fn (int $a) => ['categories' => [['id' => $a, 'url' => "$G/index.php?/category/$a"]]];
    $images = [1 => $img(1, 'DSC_0001', 'DSC_0001.jpg') + $in(9), 2 => $img(2, 'DSC_0002', 'DSC_0002.jpg') + $in(20), 3 => $img(3, 'DSC_0003', 'DSC_0003.jpg') + ['categories' => [['id' => 8], ['id' => 20]]]];
    $cats = [['id' => 1, 'name' => 'Museums', 'uppercats' => '1', 'total_nb_images' => 2], ['id' => 8, 'name' => 'Museums / Vehicles', 'uppercats' => '1,8', 'total_nb_images' => 2, 'nb_images' => 1], ['id' => 9, 'name' => 'Museums / Vehicles / Hall A', 'uppercats' => '1,8,9', 'total_nb_images' => 1], ['id' => 20, 'name' => 'Parks', 'uppercats' => '20', 'total_nb_images' => 2]];
    $list = "$G/ws.php?format=json&method=pwg.categories.getList&recursive=true&fullname=true";
    $gallery($images, [], [$list => $ok(['categories' => $cats])]); Piwigo::handleScanJob(['site_id' => $id]);
    eq(array_column($db->fetchAll('SELECT album_id FROM sw_piwigo_albums ORDER BY album_id'), 'album_id'), [1, 8, 9, 20]); eq($db->fetchOne('SELECT uppercats, nb_images FROM sw_piwigo_albums WHERE album_id = 9'), ['uppercats' => '1,8,9', 'nb_images' => 1]);
    eq($db->fetchAll('SELECT photo_id, album_id FROM sw_piwigo_photo_album ORDER BY photo_id, album_id'), [['photo_id' => 1, 'album_id' => 9], ['photo_id' => 2, 'album_id' => 20], ['photo_id' => 3, 'album_id' => 8], ['photo_id' => 3, 'album_id' => 20]]);
    eq(array_column(Piwigo::photos($id, 'any', 50, 0, 8), 'id'), [1, 3], 'album 8 includes Hall A below it'); eq(array_column(Piwigo::photos($id, 'any', 50, 0, 20), 'id'), [2, 3]); eq(array_column(Piwigo::photos($id, 'any', 50, 0, 9), 'id'), [1]); eq(count(Piwigo::photos($id, 'any', 50, 0, 0)), 3);
    $db->query("UPDATE sw_piwigo_albums SET style = 'Name the object.', location = 'Dubois, Wyoming' WHERE album_id = 8");
    array_pop($cats); $images[3]['categories'] = [['id' => 8]]; $gallery($images, [], [$list => $ok(['categories' => $cats])]); Piwigo::handleScanJob(['site_id' => $id]);
    eq($db->fetchOne('SELECT style, location FROM sw_piwigo_albums WHERE album_id = 8'), ['style' => 'Name the object.', 'location' => 'Dubois, Wyoming'], 'the wording survives a scan'); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_piwigo_albums WHERE album_id = 20')['n'], 0, 'an album that left the gallery is dropped');
    eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_piwigo_photo_album WHERE album_id = 20')['n'], 1, 'photo 2 still says album 20 in this fake (its own listing), the album row is what went');
    $gallery($images, [], [$list => [500, [], 'down']]); Piwigo::handleScanJob(['site_id' => $id]); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_piwigo_albums')['n'], 3, 'a failed album list changes nothing');
});
