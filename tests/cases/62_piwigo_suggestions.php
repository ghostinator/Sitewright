<?php
use Sitewright\Core\{Azure, Config, Crypto, Geocode, JobFailedException, Piwigo, PiwigoSuggest};

// Suggested titles, descriptions and tags for gallery photos: Azure writes them, a person applies them; nothing reaches the gallery before that.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey());
$G = 'https://gallery.example'; $KEY = 'pkid-20260101-abcdef0123456789abcd:abcdef0123456789abcdef0123456789abcdef01'; $AZ = 'https://res.openai.azure.com/openai/deployments/gpt4o/chat/completions?api-version=2024-10-21';
$ok = fn ($r) => [200, ['Content-Type' => 'application/json'], json_encode(['stat' => 'ok', 'result' => $r])];
$reset = function () use ($db, $KEY) {
    foreach (['sites', 'site_piwigo', 'piwigo_photos', 'piwigo_suggestions', 'jobs'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $id = (int)$db->insert('sites', ['name' => 'Gallery', 'base_url' => 'https://gallery.example', 'secret_enc' => '']);
    $db->query('INSERT INTO sw_site_piwigo (site_id, key_enc) VALUES (:s, :k)', ['s' => $id, 'k' => Crypto::encrypt($KEY, "piwigo:$id")]);
    Config::set('azure', ['endpoint' => 'https://res.openai.azure.com', 'deployment' => 'gpt4o', 'api_key' => 'azure-secret-key', 'api_version' => '2024-10-21']);
    Config::set('piwigo_ai', ['voice' => 'Write as me, the photographer.', 'batch' => 20]);
    foreach ([[1, 'IMG_0001', 'IMG_0001.jpg', 0, 0, 'title,description,tags'], [2, 'IMG_0002', 'IMG_0002.jpg', 0, 0, 'title,description,tags'], [3, 'Fine', 'c.jpg', 1, 1, '']] as [$p, $n, $f, $c, $t, $i]) {
        $db->query('INSERT INTO sw_piwigo_photos (site_id, photo_id, name, file, has_comment, tag_count, issues, scanned_at) VALUES (:s, :p, :n, :f, :c, :t, :i, NOW())', ['s' => $id, 'p' => $p, 'n' => $n, 'f' => $f, 'c' => $c, 't' => $t, 'i' => $i]);
    }
    return $id;
};
$info = fn (int $id, string $name = 'IMG_000', string $comment = '', array $tags = []) => ['id' => $id, 'name' => $name . $id, 'file' => "$name$id.jpg", 'comment' => $comment, 'tags' => $tags, 'categories' => [['id' => 5, 'name' => 'Spanish Peaks <b>trip</b>']], 'derivatives' => ['medium' => ['url' => "https://gallery.example/i/$id-me.jpg"]]];
$azureAnswer = fn (array $o) => [200, ['Content-Type' => 'application/json'], json_encode(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode($o)]]]])];

test('suggest: each photo with an issue and no suggestion is looked at once, with its album and tag names; the answer is cleaned and stored as waiting; nothing is written to the gallery', function () use ($reset, $G, $ok, $info, $AZ, $azureAnswer, $db) {
    $id = $reset(); $sent = [];
    fakeWeb([
        "$G/ws.php?format=json&method=pwg.images.getInfo&image_id=1" => $ok($info(1, 'IMG_000', '', [['id' => 7, 'name' => 'peaks']])), "$G/i/1-me.jpg" => [200, ['Content-Type' => 'image/jpeg'], 'JPEGBYTES1'],
        "$G/ws.php?format=json&method=pwg.images.getInfo&image_id=2" => $ok($info(2)), "$G/i/2-me.jpg" => [200, ['Content-Type' => 'image/jpeg'], 'JPEGBYTES2'],
        $AZ => function (array $r) use (&$sent, $azureAnswer) {
            $sent[] = $r; $n = count($sent);
            return $n === 1 ? $azureAnswer(['title' => '  "Dawn on the <i>ridge</i>"  ', 'description' => "I stood here\n\n before sunrise.   <script>x</script>", 'tags' => ['Sunrise', 'sunrise', 'Ridge Line!', 'a', str_repeat('x', 80), 'two', 'three', 'four', 'five']]) : $azureAnswer(['title' => '', 'description' => '', 'tags' => []]);
        },
    ]);
    $r = PiwigoSuggest::handleJob(['site_id' => $id]);
    eq([$r['data']['made'], $r['data']['failed'], $r['data']['left']], [1, 1, 0]);
    $row = $db->fetchOne('SELECT * FROM sw_piwigo_suggestions WHERE photo_id = 1');
    eq([$row['state'], $row['title'], $row['description']], ['pending', 'Dawn on the ridge', 'I stood here before sunrise. x'], 'markup and extra spaces removed, quotes trimmed');
    eq(json_decode($row['tags'], true), ['sunrise', 'ridge line', str_repeat('x', 40), 'two', 'three', 'four'], 'lowercase, no duplicates, symbols removed, one letter dropped, at most 6');
    eq($db->fetchOne('SELECT state s FROM sw_piwigo_suggestions WHERE photo_id = 2')['s'], 'failed', 'a photo the model had nothing for is recorded, the batch goes on');
    eq($db->fetchOne('SELECT COUNT(*) n FROM sw_piwigo_suggestions WHERE photo_id = 3')['n'], 0, 'a photo with no issue is left alone');
    $req = $sent[0]; $b = json_decode($req['body'], true); $user = $b['messages'][1]['content'];
    ok(in_array('api-key: azure-secret-key', $req['headers'], true), 'the key goes in a header'); ok(!str_contains($req['url'], 'azure-secret-key'));
    ok(str_contains($b['messages'][0]['content'], 'Write as me, the photographer.'), 'the owner\'s voice is part of the instruction');
    ok(str_contains($user[0]['text'], 'Spanish Peaks trip') && str_contains($user[0]['text'], 'peaks') && !str_contains($user[0]['text'], '<b>'), $user[0]['text']);
    eq($user[1]['image_url']['url'], 'data:image/jpeg;base64,' . base64_encode('JPEGBYTES1'));
    ok(!array_filter($GLOBALS['__calls'], fn ($c) => $c['method'] !== 'GET' && str_contains($c['url'], 'gallery.example')), 'no write call was made to the gallery');
    $again = PiwigoSuggest::handleJob(['site_id' => $id]); eq($again['data']['made'], 0, 'photos that already have a suggestion are not asked about again');
});

test('suggest: Azure problems stop the batch with a sentence that says what to fix and never the key; no Azure setup, no job', function () use ($reset, $G, $ok, $info, $AZ, $db) {
    $id = $reset();
    fakeWeb(["$G/ws.php?format=json&method=pwg.images.getInfo&image_id=1" => $ok($info(1)), "$G/i/1-me.jpg" => [200, ['Content-Type' => 'image/jpeg'], 'J'], $AZ => [401, [], json_encode(['error' => ['message' => 'bad azure-secret-key']])]]);
    try { PiwigoSuggest::handleJob(['site_id' => $id]); ok(false, 'should stop'); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'refused the key') && !str_contains($e->getMessage(), 'azure-secret-key'), $e->getMessage()); }
    eq($db->fetchOne('SELECT COUNT(*) n FROM sw_piwigo_suggestions')['n'], 0, 'nothing is recorded as failed for a problem that is not the photo\'s');
    fakeWeb(["$G/ws.php?format=json&method=pwg.images.getInfo&image_id=1" => $ok($info(1)), "$G/i/1-me.jpg" => [200, ['Content-Type' => 'image/jpeg'], 'J'], $AZ => [404, [], '{}']]);
    try { PiwigoSuggest::handleJob(['site_id' => $id]); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'deployment'), $e->getMessage()); }
    Config::set('azure', ['endpoint' => '', 'deployment' => '', 'api_key' => '', 'api_version' => '2024-10-21']); ok(!Azure::configured());
    try { PiwigoSuggest::handleJob(['site_id' => $id]); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'not set up'), $e->getMessage()); }
});

test('apply: only what is still missing is written (a title that is still a file name, an empty description, tags on an untagged photo); what was there is kept; the photo leaves the problem list', function () use ($reset, $G, $ok, $info, $db) {
    $id = $reset();
    $db->query("INSERT INTO sw_piwigo_suggestions (site_id, photo_id, state, title, description, tags, created_at) VALUES ($id, 1, 'pending', 'Dawn on the ridge', 'I stood here.', '[\"sunrise\",\"ridge\"]', NOW()), ($id, 2, 'pending', 'New title', 'New description', '[\"x\"]', NOW())");
    $posts = [];
    $post = function (array $r) use (&$posts, $ok) { parse_str((string)$r['body'], $f); $posts[] = $f; return $ok(true); };
    fakeWeb([
        "$G/ws.php?format=json&method=pwg.session.getStatus" => $ok(['pwg_token' => 'tok123']),
        "$G/ws.php?format=json&method=pwg.images.getInfo&image_id=1" => $ok($info(1)),
        "$G/ws.php?format=json&method=pwg.images.getInfo&image_id=2" => $ok(['id' => 2, 'name' => 'Written by hand', 'file' => 'IMG_0002.jpg', 'comment' => '<p>My own words</p>', 'tags' => [['id' => 1, 'name' => 'mine']]]),
        "$G/ws.php?format=json&method=pwg.images.setInfo" => $post,
    ]);
    $res = PiwigoSuggest::apply($id, [1, 2, 99]);
    eq([$res[0]['ok'], $res[0]['set']], [true, ['title', 'description', 'tags']]); eq($res[1]['ok'], false); ok(str_contains((string)$res[1]['error'], 'already has'), (string)$res[1]['error']); eq($res[2]['error'], 'No longer waiting');
    eq(count($posts), 1, 'one write: photo 2 already has everything so nothing is sent for it');
    eq([$posts[0]['image_id'], $posts[0]['pwg_token'], $posts[0]['name'], $posts[0]['comment'], $posts[0]['tags'], $posts[0]['single_value_mode'], $posts[0]['multiple_value_mode']], ['1', 'tok123', 'Dawn on the ridge', 'I stood here.', 'sunrise,ridge', 'replace', 'append']);
    eq($db->fetchOne('SELECT state s FROM sw_piwigo_suggestions WHERE photo_id = 1')['s'], 'applied'); eq($db->fetchOne('SELECT state s FROM sw_piwigo_suggestions WHERE photo_id = 2')['s'], 'dismissed');
    eq(json_decode($db->fetchOne('SELECT previous p FROM sw_piwigo_suggestions WHERE photo_id = 1')['p'], true)['name'], 'IMG_0001', 'the old title is kept for Undo');
    $p = $db->fetchOne('SELECT issues, has_comment, tag_count FROM sw_piwigo_photos WHERE photo_id = 1'); eq([$p['issues'], (int)$p['has_comment'], (int)$p['tag_count']], ['', 1, 1]);
});

test('undo puts back the old title and description and replaces the tags with what was there; edit changes a waiting suggestion; skip hides it', function () use ($reset, $G, $ok, $info, $db) {
    $id = $reset();
    $db->query("INSERT INTO sw_piwigo_suggestions (site_id, photo_id, state, title, description, tags, previous, applied_at, created_at) VALUES ($id, 1, 'applied', 'T', 'D', '[]', '" . json_encode(['name' => 'IMG_0001', 'comment' => '', 'tags' => [], 'set' => ['title', 'description']]) . "', NOW(), NOW())");
    $posts = []; fakeWeb(["$G/ws.php?format=json&method=pwg.session.getStatus" => $ok(['pwg_token' => 't']), "$G/ws.php?format=json&method=pwg.images.setInfo" => function (array $r) use (&$posts, $ok) { parse_str((string)$r['body'], $f); $posts[] = $f; return $ok(true); }]);
    $sid = (int)$db->fetchOne('SELECT id FROM sw_piwigo_suggestions')['id']; PiwigoSuggest::undo($id, $sid);
    eq([$posts[0]['name'], $posts[0]['comment'], $posts[0]['multiple_value_mode'], isset($posts[0]['tags'])], ['IMG_0001', '', 'replace', false], 'tags were not part of what was applied, so they are not touched');
    eq($db->fetchOne('SELECT state s FROM sw_piwigo_suggestions')['s'], 'pending');
    ok(PiwigoSuggest::edit($id, $sid, ' New <b>title</b> ', 'Better text', 'Alpine, lake , '), 'edit'); $r = $db->fetchOne('SELECT title, description, tags FROM sw_piwigo_suggestions');
    eq([$r['title'], $r['description'], json_decode($r['tags'], true)], ['New title', 'Better text', ['alpine', 'lake']]); ok(!PiwigoSuggest::edit($id, $sid, '', '', ''), 'nothing usable is refused');
    eq(PiwigoSuggest::dismiss($id, [$sid, 12345]), 1); $v = PiwigoSuggest::view($id, 'pending', 25, 0); eq([$v['counts']['dismissed'], count($v['items']), $v['azure']], [1, 0, true]);
});

test('Azure: the current "v1" route puts the deployment name in the body; a dated version uses the per-deployment route; Foundry host names are accepted for the endpoint', function () use ($azureAnswer) {
    $sent = [];
    $cap = function (array $r) use (&$sent, $azureAnswer) { $sent[] = $r; return $azureAnswer(['title' => 'T', 'description' => 'D', 'tags' => ['x']]); };
    fakeWeb(['https://res.services.ai.azure.com/openai/v1/chat/completions' => $cap, 'https://res.openai.azure.com/openai/deployments/gpt-5.4-mini/chat/completions?api-version=2025-04-01-preview' => $cap]);
    Config::set('azure', ['endpoint' => 'https://res.services.ai.azure.com/', 'deployment' => 'gpt-5.4-mini', 'api_key' => 'k', 'api_version' => 'v1']);
    [$o, $e] = Azure::describe('sys', 'txt', 'image/jpeg', 'J'); eq([$o['title'], $e], ['T', null]); $b = json_decode($sent[0]['body'], true); eq($b['model'], 'gpt-5.4-mini'); ok(!str_contains($sent[0]['url'], 'api-version'));
    Config::set('azure', ['endpoint' => 'https://res.services.ai.azure.com/openai/v1/responses', 'deployment' => 'gpt-5.4-mini', 'api_key' => 'k', 'api_version' => 'v1']); $before = count($sent);
    [$o, $e] = Azure::describe('sys', 'txt', 'image/jpeg', 'J'); eq([$e, count($sent)], [null, $before + 1], 'an endpoint pasted with the sample\'s path is reduced to its host');
    foreach (['https://ai-brandoncook4097ai177344797028.services.ai.azure.com/openai/v1/responses', 'https://res.openai.azure.com', 'https://res.cognitiveservices.azure.com/', ''] as $good) { ok(Sitewright\Core\Settings::coerce('azure.endpoint', $good) === $good, $good); }
    foreach (['http://res.openai.azure.com', 'https://evil.example/openai/v1', 'https://res.openai.azure.com.evil.example', 'https://res.openai.azure.com/a b'] as $bad) { try { Sitewright\Core\Settings::coerce('azure.endpoint', $bad); ok(false, "accepted $bad"); } catch (Throwable $e2) { ok(true); } }
    Config::set('azure', ['endpoint' => 'https://res.openai.azure.com', 'deployment' => 'gpt-5.4-mini', 'api_key' => 'k', 'api_version' => '2025-04-01-preview']);
    [$o, $e] = Azure::describe('sys', 'txt', 'image/jpeg', 'J'); eq($e, null); ok(!isset(json_decode(end($sent)['body'], true)['model']), 'the older route names the deployment in the address, not the body');
});

test('suggest for chosen photos: only those are looked at (even ones skipped or failed before), applied ones are left alone, and the job is keyed to the site so two cannot run at once', function () use ($reset, $G, $ok, $info, $AZ, $azureAnswer, $db) {
    $id = $reset(); $asked = [];
    $db->query("INSERT INTO sw_piwigo_suggestions (site_id, photo_id, state, title, created_at) VALUES ($id, 1, 'dismissed', 'old', NOW()), ($id, 2, 'applied', 'done', NOW())");
    $db->query("INSERT INTO sw_piwigo_photos (site_id, photo_id, name, file, has_comment, tag_count, issues, scanned_at) VALUES ($id, 4, 'IMG_0004', 'IMG_0004.jpg', 0, 0, 'title', NOW())");
    $pages = [$AZ => function (array $r) use ($azureAnswer) { return $azureAnswer(['title' => 'Chosen', 'description' => 'D', 'tags' => ['x']]); }];
    foreach ([1, 2, 4] as $n) { $pages["$G/ws.php?format=json&method=pwg.images.getInfo&image_id=$n"] = $ok($info($n)); $pages["$G/i/$n-me.jpg"] = [200, ['Content-Type' => 'image/jpeg'], 'J']; }
    fakeWeb($pages);
    $r = PiwigoSuggest::handleJob(['site_id' => $id, 'photo_ids' => [1, 2, 4, 999]]);
    eq($r['data']['made'], 2, 'photo 1 (skipped before) and 4 (never asked); 2 is applied and 999 is not in the gallery'); eq($db->fetchOne('SELECT state s FROM sw_piwigo_suggestions WHERE photo_id = 1')['s'], 'pending'); eq($db->fetchOne('SELECT title t FROM sw_piwigo_suggestions WHERE photo_id = 2')['t'], 'done');
    $a = PiwigoSuggest::queueUnlessOpen($id, null, [4]); $b = PiwigoSuggest::queueUnlessOpen($id, null); eq($a, $b, 'a second press while one is waiting joins it');
});

test('per-album wording: an album\'s own instruction and location win for its photos, an album inherits from the nearest album above it, then the gallery default, then the general voice; markup and long text are cleaned', function () use ($reset, $G, $ok, $info, $AZ, $azureAnswer, $db) {
    $id = $reset(); foreach (['piwigo_albums', 'piwigo_photo_album'] as $t) { $db->query("TRUNCATE sw_$t"); } $other = (int)$db->insert('sites', ['name' => 'Other', 'base_url' => 'https://other.example', 'secret_enc' => '']); $db->query('INSERT INTO sw_site_piwigo (site_id, key_enc) VALUES (:s, :k)', ['s' => $other, 'k' => 'x']);
    foreach ([[1, 'Museums', '1'], [8, 'Museums / Vehicles', '1,8'], [9, 'Museums / Vehicles / Hall A', '1,8,9'], [20, 'Parks', '20']] as [$a, $n, $u]) { $db->query('INSERT INTO sw_piwigo_albums (site_id, album_id, name, uppercats, nb_images, scanned_at) VALUES (:s, :a, :n, :u, 5, NOW())', ['s' => $id, 'a' => $a, 'n' => $n, 'u' => $u]); }
    foreach ([[1, 9], [2, 20], [3, 8]] as [$p, $a]) { $db->query('INSERT INTO sw_piwigo_photo_album (site_id, photo_id, album_id) VALUES (:s, :p, :a)', ['s' => $id, 'p' => $p, 'a' => $a]); }
    ok(str_contains(PiwigoSuggest::instruction($id, 1), 'Write as me, the photographer.'), 'nothing set anywhere: the general voice');
    PiwigoSuggest::saveStyle($id, 8, "  Focus on the <b>main object</b>; say what it is first.\x00 " . str_repeat('x', 2000), '  Dubois, <i>Wyoming</i> ');
    $row = $db->fetchOne('SELECT style, location FROM sw_piwigo_albums WHERE album_id = 8'); eq(mb_strlen($row['style']), 2048); ok(str_starts_with($row['style'], 'Focus on the main object; say what it is first.') && !str_contains($row['style'], '<b>')); eq($row['location'], 'Dubois, Wyoming');
    $a = PiwigoSuggest::styleForPhoto($id, 1); eq([$a['style_from'], $a['location_from']], ['Museums / Vehicles', 'Museums / Vehicles'], 'a photo in Hall A inherits from the album above it'); ok(str_contains($a['style'], 'main object'));
    $ins = PiwigoSuggest::instruction($id, 1); ok(str_contains($ins, 'For these photos: Focus on the main object') && !str_contains($ins, 'Write as me, the photographer.') && str_contains($ins, 'taken at or of: Dubois, Wyoming') && str_contains($ins, 'never invent place names'));
    ok(str_contains(PiwigoSuggest::instruction($id, 2), 'Write as me, the photographer.') && !str_contains(PiwigoSuggest::instruction($id, 2), 'For these photos'), 'a photo in another album keeps the general voice');
    PiwigoSuggest::saveStyle($id, 9, 'Describe the display case.', ''); $a = PiwigoSuggest::styleForPhoto($id, 1); eq([$a['style'], $a['style_from'], $a['location'], $a['location_from']], ['Describe the display case.', 'Museums / Vehicles / Hall A', 'Dubois, Wyoming', 'Museums / Vehicles'], 'the deepest album wins, each field on its own');
    PiwigoSuggest::saveStyle($id, 0, 'Gallery wide wording.', 'Colorado'); $a = PiwigoSuggest::styleForPhoto($id, 2); eq([$a['style'], $a['style_from'], $a['location_from']], ['Gallery wide wording.', 'the gallery', 'the gallery'], 'an album with nothing of its own gets the gallery default'); eq(PiwigoSuggest::styleForPhoto($id, 999)['style'], 'Gallery wide wording.', 'a photo in no known album too');
    ok(!str_contains(PiwigoSuggest::instruction($other, 1), 'Gallery wide'), 'another gallery is not affected');
    $sent = []; fakeWeb(["$G/ws.php?format=json&method=pwg.images.getInfo&image_id=1" => $ok($info(1)), "$G/i/1-me.jpg" => [200, ['Content-Type' => 'image/jpeg'], 'J'], "$G/ws.php?format=json&method=pwg.images.getInfo&image_id=2" => $ok($info(2)), "$G/i/2-me.jpg" => [200, ['Content-Type' => 'image/jpeg'], 'J'],
        $AZ => function ($r) use (&$sent, $azureAnswer) { $sent[] = json_decode($r['body'], true); return $azureAnswer(['title' => 'Amphibious vehicle', 'description' => 'A vehicle.', 'tags' => ['vehicle']]); }]);
    PiwigoSuggest::handleJob(['site_id' => $id, 'album_id' => 9]); eq(count($sent), 1, 'only photos in the chosen album (or below) are suggested for'); ok(str_contains($sent[0]['messages'][0]['content'], 'Describe the display case.') && str_contains($sent[0]['messages'][0]['content'], 'Dubois, Wyoming'), 'the request to the model carries the album wording');
    PiwigoSuggest::saveStyle($id, 8, '', ''); PiwigoSuggest::saveStyle($id, 9, '', ''); PiwigoSuggest::saveStyle($id, 0, '', ''); eq(PiwigoSuggest::styleForPhoto($id, 1)['style'], '', 'empty clears it');
    $v = PiwigoSuggest::view($id, 'pending', 25, 0, 20); eq([$v['album'], count($v['albums']), $v['left']], [20, 4, 1], 'the list and the count follow the chosen album'); eq(array_keys($v['style']), ['style', 'location', 'from', 'presets']); ok(count($v['style']['presets']) >= 3 && str_contains(implode(' ', array_column($v['style']['presets'], 'text')), 'main object'));
    eq(PiwigoSuggest::view($id, 'pending', 25, 0, 8)['counts']['pending'], 1, 'an album includes the albums below it (photo 1 sits in Hall A)'); eq(PiwigoSuggest::view($id, 'pending', 25, 0)['left'], 1, 'no album: every photo that needs attention and has no suggestion yet');
    throws(JobFailedException::class, fn () => PiwigoSuggest::saveStyle($id, 4242, 'x', '')); throws(JobFailedException::class, fn () => PiwigoSuggest::saveStyle(99999, 0, 'x', ''));
    $routes = require __DIR__ . '/../../config/routes.php'; foreach (['suggest-style', 'suggest-location'] as $r) { $m = array_values(array_filter($routes, fn ($x) => str_contains($x[1], $r))); eq(count($m), 1); eq($m[0][3]['role'], 'admin'); }
});
test('location from the album name: a text-only request, offered only when the model is sure it is a named place, never saved by itself; the album list for the picker and the worklist filter', function () use ($reset, $AZ, $azureAnswer, $db) {
    $id = $reset(); foreach (['piwigo_albums', 'piwigo_photo_album'] as $t) { $db->query("TRUNCATE sw_$t"); } $db->query("INSERT INTO sw_piwigo_albums (site_id, album_id, name, uppercats, nb_images, scanned_at) VALUES (:s, 8, 'Museums / National Museum of Military Vehicles 10.2023', '1,8', 80, NOW()), (:t, 9, 'Misc', '9', 1, NOW())", ['s' => $id, 't' => $id]);
    $sent = []; fakeWeb([$AZ => function ($r) use (&$sent, $azureAnswer) { $sent[] = json_decode($r['body'], true); return $azureAnswer(['location' => ' Dubois, <b>Wyoming</b>, USA ', 'confidence' => 'high']); }]);
    $r = PiwigoSuggest::lookupLocation($id, 8); eq($r['location'], 'Dubois, Wyoming, USA'); ok(str_contains($r['note'], 'Check it')); ok(is_string($sent[0]['messages'][1]['content']) && str_contains($sent[0]['messages'][1]['content'], 'National Museum of Military Vehicles'), 'text only: no photo is sent');
    eq($db->fetchOne('SELECT location FROM sw_piwigo_albums WHERE album_id = 8')['location'], null, 'nothing was saved');
    fakeWeb([$AZ => $azureAnswer(['location' => 'Somewhere', 'confidence' => 'low'])]); $r = PiwigoSuggest::lookupLocation($id, 9); eq($r['location'], ''); ok(str_contains($r['note'], 'nothing was guessed'));
    throws(JobFailedException::class, fn () => PiwigoSuggest::lookupLocation($id, 777)); Config::set('azure', ['endpoint' => '', 'deployment' => '', 'api_key' => '', 'api_version' => 'v1']); throws(JobFailedException::class, fn () => PiwigoSuggest::lookupLocation($id, 8));
    $al = PiwigoSuggest::albums($id); eq(array_column($al, 'id'), [9, 8], 'by name'); eq($al[1]['count'], 80);
});

test('photo GPS: with "osm" chosen the rounded position (nothing else) is looked up once, the place goes to the model as part of the photo\'s context and is kept for the same spot; with "off" nothing is sent anywhere', function () use ($reset, $G, $ok, $info, $AZ, $azureAnswer, $db) {
    $id = $reset(); $db->query('TRUNCATE sw_geocode_cache'); $nom = 'https://nominatim.openstreetmap.org/reverse?format=jsonv2&addressdetails=1&zoom=16&accept-language=en&lat=44.628&lon=-110.549'; $asked = 0; $sent = [];
    $web = function () use ($G, $ok, $info, $nom, $AZ, $azureAnswer, &$asked, &$sent) { fakeWeb(["$G/ws.php?format=json&method=pwg.images.getInfo&image_id=1" => $ok($info(1) + ['latitude' => 44.62812, 'longitude' => -110.54871]), "$G/i/1-me.jpg" => [200, ['Content-Type' => 'image/jpeg'], 'J'],
        "$G/ws.php?format=json&method=pwg.images.getInfo&image_id=2" => $ok($info(2) + ['latitude' => 44.62799, 'longitude' => -110.54901]), "$G/i/2-me.jpg" => [200, ['Content-Type' => 'image/jpeg'], 'J'],
        $nom => function () use (&$asked) { $asked++; return [200, ['Content-Type' => 'application/json'], json_encode(['address' => ['natural' => 'Lamar <b>Valley</b>', 'county' => 'Park County', 'state' => 'Wyoming', 'country' => 'United States', 'road' => 'x']])]; },
        $AZ => function ($r) use (&$sent, $azureAnswer) { $sent[] = json_decode($r['body'], true); return $azureAnswer(['title' => 'Valley', 'description' => 'A valley.', 'tags' => ['valley']]); }]); };
    Config::set('piwigo_ai', ['voice' => 'Plain.', 'batch' => 20, 'geocode' => 'off']); $web(); PiwigoSuggest::handleJob(['site_id' => $id]); eq($asked, 0, 'off: no lookup'); ok(!str_contains((string)$sent[0]['messages'][1]['content'][0]['text'], 'GPS'));
    $db->query('TRUNCATE sw_piwigo_suggestions'); $sent = []; Config::set('piwigo_ai', ['voice' => 'Plain.', 'batch' => 20, 'geocode' => 'osm']); $web(); PiwigoSuggest::handleJob(['site_id' => $id]);
    eq($asked, 1, 'two photos 15 m apart: one lookup'); $txt = (string)$sent[0]['messages'][1]['content'][0]['text']; ok(str_contains($txt, 'from its GPS position') && str_contains($txt, 'Lamar Valley, Park County, Wyoming, United States') && !str_contains($txt, '<b>'));
    ok(str_contains((string)$sent[0]['messages'][0]['content'], 'GPS position is in the context'), 'the rule allows using it'); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_geocode_cache')['n'], 1);
    $u = array_values(array_filter($GLOBALS['__calls'], fn ($c) => str_contains($c['url'], 'nominatim'))); ok(count($u) === 1 && !str_contains($u[0]['url'], '44.62812'), 'only the rounded position is sent');
    Config::set('piwigo_ai', ['voice' => 'Plain.', 'batch' => 20, 'geocode' => 'osm']); eq(Geocode::reverse(0.0, 0.0), null); eq(Geocode::reverse(95.0, 10.0), null);
    eq(Geocode::compose(['address' => ['tourism' => 'Old Faithful', 'county' => 'Teton County', 'state' => 'Wyoming', 'country' => 'United States']]), 'Old Faithful, Teton County, Wyoming, United States'); eq(Geocode::compose([]), '');
    Config::set('piwigo_ai', ['voice' => 'Plain.', 'batch' => 20, 'geocode' => 'off']);
});

test('picture sent to the model: the size is the owner\'s choice (xlarge by default, never the smallest when a bigger one exists, the next smaller one when the chosen size is missing) and the model is asked to look closely', function () use ($reset, $G, $ok, $info, $AZ, $azureAnswer, $db) {
    $id = $reset(); $got = []; $der = fn (array $sizes) => ['derivatives' => array_combine($sizes, array_map(fn ($z) => ['url' => "$G/i/1-$z.jpg"], $sizes))];
    $web = function (array $sizes) use (&$got, $G, $ok, $info, $AZ, $azureAnswer, $der, $db) { $db->query('TRUNCATE sw_piwigo_suggestions'); $got = ['asked' => [], 'detail' => null];
        $pages = ["$G/ws.php?format=json&method=pwg.images.getInfo&image_id=1" => $ok($der($sizes) + $info(1)), "$G/ws.php?format=json&method=pwg.images.getInfo&image_id=2" => $ok($der($sizes) + $info(2)), $AZ => function ($r) use (&$got, $azureAnswer) { $b = json_decode($r['body'], true); $got['detail'] = $b['messages'][1]['content'][1]['image_url']['detail']; return $azureAnswer(['title' => 'T', 'description' => 'D', 'tags' => ['t']]); }];
        foreach (['small', 'medium', 'large', 'xlarge', 'xxlarge'] as $z) { $pages["$G/i/1-$z.jpg"] = function () use (&$got, $z) { $got['asked'][] = $z; return [200, ['Content-Type' => 'image/jpeg'], 'J']; }; }
        fakeWeb($pages); };
    Config::set('piwigo_ai', ['voice' => 'Plain.', 'batch' => 1]); $web(['small', 'medium', 'large', 'xlarge']); PiwigoSuggest::handleJob(['site_id' => $id]); eq([$got['asked'], $got['detail']], [['xlarge'], 'high'], 'default: xlarge, high');
    Config::set('piwigo_ai', ['voice' => 'Plain.', 'batch' => 1, 'picture_size' => 'xxlarge', 'detail' => 'low']); $web(['small', 'medium', 'large']); PiwigoSuggest::handleJob(['site_id' => $id]); eq([$got['asked'], $got['detail']], [['large'], 'low'], 'xxlarge chosen but missing: the next smaller');
    Config::set('piwigo_ai', ['voice' => 'Plain.', 'batch' => 1, 'picture_size' => 'medium']); $web(['small', 'medium', 'large']); PiwigoSuggest::handleJob(['site_id' => $id]); eq($got['asked'], ['medium']);
    $web(['small']); $db->query('TRUNCATE sw_piwigo_suggestions'); PiwigoSuggest::handleJob(['site_id' => $id]); eq($got['asked'], ['small'], 'only when it is all there is');
});
test('clearing suggestions: the chosen state only (never applied ones), for an album or all, so they can be written again; undo all puts applied ones back, 25 at a time', function () use ($reset, $db) {
    $id = $reset(); foreach (['piwigo_albums', 'piwigo_photo_album'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $db->query("INSERT INTO sw_piwigo_albums (site_id, album_id, name, uppercats, nb_images, scanned_at) VALUES (:s, 8, 'A', '8', 1, NOW()), (:t, 9, 'B', '9', 1, NOW())", ['s' => $id, 't' => $id]);
    foreach ([[1, 'pending', 8], [2, 'pending', 9], [3, 'dismissed', 8], [4, 'failed', 8], [5, 'applied', 8]] as [$p, $st, $a]) {
        $db->query('INSERT INTO sw_piwigo_suggestions (site_id, photo_id, state, title, created_at) VALUES (:s, :p, :t, \'x\', NOW())', ['s' => $id, 'p' => $p, 't' => $st]); $db->query('INSERT INTO sw_piwigo_photo_album (site_id, photo_id, album_id) VALUES (:s, :p, :a)', ['s' => $id, 'p' => $p, 'a' => $a]); }
    eq(PiwigoSuggest::clear($id, 'pending', 8), 1, 'only the album\'s'); eq((int)$db->fetchOne("SELECT COUNT(*) n FROM sw_piwigo_suggestions WHERE state = 'pending'")['n'], 1);
    eq(PiwigoSuggest::clear($id, 'dismissed'), 1); eq(PiwigoSuggest::clear($id, 'failed'), 1); eq(PiwigoSuggest::clear($id, 'pending'), 1);
    throws(JobFailedException::class, fn () => PiwigoSuggest::clear($id, 'applied')); eq((int)$db->fetchOne("SELECT COUNT(*) n FROM sw_piwigo_suggestions WHERE state = 'applied'")['n'], 1, 'applied ones stay');
    $r = PiwigoSuggest::undoAll($id); eq([$r['undone'] + $r['failed'], $r['left']], [1, 1], 'nothing stored to put back: counted as failed, still there');
    $routes = require __DIR__ . '/../../config/routes.php'; foreach (['suggestions/clear', 'suggestions/undo-all'] as $x) { $m = array_values(array_filter($routes, fn ($r) => str_contains($r[1], $x))); eq(count($m), 1); eq($m[0][3]['role'], 'admin'); }
    foreach (['suggestions/apply', 'suggestions/undo', 'suggestions/undo-all'] as $x) { $m = array_values(array_filter($routes, fn ($r) => str_ends_with($r[1], '/piwigo/' . $x))); eq(count($m), 1); eq(isset($m[0][3]['limit']), false, "$x is not rate limited: one click at a time must never be throttled"); }
    eq(array_values(array_filter($routes, fn ($r) => str_ends_with($r[1], '/piwigo/suggest')))[0][3]['limit'], 'media', 'the AI call itself stays limited');
});

test('wording templates: saved by name (the same name replaces the text), listed after the built-in examples, deleted, and long instructions are kept', function () use ($reset, $db) {
    $id = $reset(); ok(in_array('Landscape photography', array_column(PiwigoSuggest::templates(), 'name'), true), 'the built-in examples are ordinary templates'); $db->query('TRUNCATE sw_piwigo_templates');
    PiwigoSuggest::saveTemplate('  Museums <b>v2</b> ', str_repeat('a', 7000)); PiwigoSuggest::saveTemplate('Museums v2', 'Shorter now.'); PiwigoSuggest::saveTemplate('Birds', 'Name the bird.');
    $t = PiwigoSuggest::templates(); eq(array_column($t, 'name'), ['Birds', 'Museums v2']); eq($t[1]['text'], 'Shorter now.');
    $threw = false; try { PiwigoSuggest::saveTemplate('', 'x'); } catch (JobFailedException $e) { $threw = true; } ok($threw, 'a name is required');
    $view = PiwigoSuggest::view($id, 'pending', 25, 0, 0, '', '', 'asc'); $last = end($view['style']['presets']); eq($last['label'], 'Museums v2'); ok(isset($last['id']));
    PiwigoSuggest::saveStyle($id, 0, str_repeat('y', 9000), ''); eq(mb_strlen(PiwigoSuggest::galleryStyle($id)['style']), PiwigoSuggest::STYLE_MAX);
    PiwigoSuggest::deleteTemplate($t[0]['id']); eq(count(PiwigoSuggest::templates()), 1);
});
