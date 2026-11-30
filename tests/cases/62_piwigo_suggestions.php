<?php
use Sitewright\Core\{Azure, Config, Crypto, JobFailedException, Piwigo, PiwigoSuggest};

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

test('per-gallery wording: the gallery\'s own instruction replaces the general voice for that gallery only, the location is given to the model, and markup and long text are cleaned', function () use ($reset, $G, $ok, $info, $AZ, $azureAnswer, $db) {
    $id = $reset(); $other = (int)$db->insert('sites', ['name' => 'Other', 'base_url' => 'https://other.example', 'secret_enc' => '']); $db->query('INSERT INTO sw_site_piwigo (site_id, key_enc) VALUES (:s, :k)', ['s' => $other, 'k' => 'x']);
    eq(PiwigoSuggest::styleFor($id), ['style' => '', 'location' => '']); ok(str_contains(PiwigoSuggest::instruction($id), 'Write as me, the photographer.'), 'nothing set: the general voice');
    PiwigoSuggest::saveStyle($id, "  Focus on the <b>main object</b>; say what it is first.\x00 " . str_repeat('x', 2000), '  Pueblo, <i>Colorado</i> ');
    $st = PiwigoSuggest::styleFor($id); eq(mb_strlen($st['style']), 1000); ok(str_starts_with($st['style'], 'Focus on the main object; say what it is first.') && !str_contains($st['style'], '<b>')); eq($st['location'], 'Pueblo, Colorado');
    $ins = PiwigoSuggest::instruction($id); ok(str_contains($ins, 'For this gallery: Focus on the main object') && !str_contains($ins, 'Write as me, the photographer.')); ok(str_contains($ins, 'taken at or of: Pueblo, Colorado') && str_contains($ins, 'never invent place names'));
    ok(str_contains(PiwigoSuggest::instruction($other), 'Write as me, the photographer.') && !str_contains(PiwigoSuggest::instruction($other), 'For this gallery'), 'another gallery keeps the general voice');
    $sent = []; fakeWeb(["$G/ws.php?format=json&method=pwg.images.getInfo&image_id=1" => $ok($info(1)), "$G/i/1-me.jpg" => [200, ['Content-Type' => 'image/jpeg'], 'J'], "$G/ws.php?format=json&method=pwg.images.getInfo&image_id=2" => $ok($info(2)), "$G/i/2-me.jpg" => [200, ['Content-Type' => 'image/jpeg'], 'J'],
        $AZ => function ($r) use (&$sent, $azureAnswer) { $sent[] = json_decode($r['body'], true); return $azureAnswer(['title' => 'Amphibious vehicle', 'description' => 'A vehicle.', 'tags' => ['vehicle']]); }]);
    PiwigoSuggest::handleJob(['site_id' => $id]); ok($sent && str_contains($sent[0]['messages'][0]['content'], 'For this gallery: Focus on the main object') && str_contains($sent[0]['messages'][0]['content'], 'Pueblo, Colorado'), 'the request to the model carries it');
    PiwigoSuggest::saveStyle($id, '', ''); eq(PiwigoSuggest::styleFor($id), ['style' => '', 'location' => ''], 'empty clears it');
    $v = PiwigoSuggest::view($id, 'pending', 25, 0); eq(array_keys($v['style']), ['style', 'location', 'presets']); ok(count($v['style']['presets']) >= 3 && str_contains($v['style']['presets'][0]['text'], 'main object'));
    throws(JobFailedException::class, fn () => PiwigoSuggest::saveStyle(99999, 'x', ''));
    $routes = require __DIR__ . '/../../config/routes.php'; $m = array_values(array_filter($routes, fn ($r) => str_contains($r[1], 'suggest-style'))); eq(count($m), 1); eq($m[0][3]['role'], 'admin');
});
