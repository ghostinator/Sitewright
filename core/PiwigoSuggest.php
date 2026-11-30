<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Suggested titles, descriptions and tags for the photos in a connected Piwigo gallery that lack them. Azure OpenAI looks at each photo (the gallery's medium-size copy) together with
 * the album names and tags the photo already has, and writes in the style set under Settings (by default a plain description of what is shown). NOTHING is written to the gallery until a person presses Apply on a suggestion; Apply only
 * fills what is still missing at that moment (never replaces a title or description someone wrote since), and keeps what was there so it can be put back.
 * States: pending (waiting for a decision), applied, dismissed, failed (the model had nothing usable for the photo).
 */
final class PiwigoSuggest
{
    private const SECONDS = 420;

    /** @param list<int> $photoIds when given, only these photos (chosen by a person); otherwise the next photos that have an issue and no suggestion */
    public static function queueUnlessOpen(int $siteId, ?int $userId, array $photoIds = []): int
    {
        $db = Database::getInstance();
        $open = $db->fetchOne('SELECT id FROM `' . $db->t('jobs') . "` WHERE type = 'piwigo_suggest' AND status IN ('queued','running') AND payload LIKE :p", ['p' => '{"site_id":' . $siteId . '%']);
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $photoIds), static fn (int $i): bool => $i > 0))), 0, 100);
        return $open ? (int)$open['id'] : Jobs::enqueue('piwigo_suggest', ['site_id' => $siteId] + ($ids ? ['photo_ids' => $ids] : []), $userId, 0, 1);
    }

    /** Starting points for the per-gallery instruction; the owner edits them. */
    public const PRESETS = [
        'objects' => ['Objects and artifacts (museums, collections)', 'Focus on the main object only. Say what it is first: its type, and its make, model, era or use when that is recognizable from its shape or from markings, labels or placards visible in the photo. Then how it looks (colour, condition, notable parts). Do not describe the room, the lighting, the floor or the visitors unless the object cannot be understood without them.'],
        'landscape' => ['Landscape photography', 'Name the kind of landscape and its main features (mountains, canyon, river, forest, desert, coast), the light and the time of day or season when they can be seen, and the mood. Use the location given to be accurate, but do not name specific places that are not in the context.'],
        'people' => ['People and events', 'Say what is happening and the setting in one short sentence. Never name or identify anyone and do not guess ages. Keep it warm and factual.'],
        'nature' => ['Wildlife, plants and close-ups', 'Name the animal, plant or fungus when it is clearly identifiable, and what it is doing or showing; otherwise describe it generally. Mention the habitat only if it helps identify the subject.'],
    ];

    /** @return array{style:string,location:string} what the owner set for this gallery */
    public static function styleFor(int $siteId): array
    {
        $db = Database::getInstance();
        $r = $siteId > 0 ? $db->fetchOne('SELECT suggest_style, suggest_location FROM `' . $db->t('site_piwigo') . '` WHERE site_id = :s', ['s' => $siteId]) : null;
        return ['style' => trim((string)($r['suggest_style'] ?? '')), 'location' => trim((string)($r['suggest_location'] ?? ''))];
    }

    /** Saves the instruction and the location for one gallery (plain text; empty clears it). @throws JobFailedException when the gallery is not connected */
    public static function saveStyle(int $siteId, string $style, string $location): void
    {
        $clean = static fn (string $v, int $max): ?string => ($t = mb_substr(trim((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', strip_tags($v))), 0, $max)) === '' ? null : $t;
        $db = Database::getInstance();
        if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('site_piwigo') . '` WHERE site_id = :s', ['s' => $siteId])) { throw new JobFailedException('Connect the gallery first (the Piwigo key).', 409); }
        $db->query('UPDATE `' . $db->t('site_piwigo') . '` SET suggest_style = :a, suggest_location = :l WHERE site_id = :s', ['a' => $clean($style, 1000), 'l' => $clean($location, 200), 's' => $siteId]);
    }

    /** @return string the instruction every request starts with: the gallery's own instruction (else the global voice) plus fixed rules that keep the model to what it can see */
    public static function instruction(int $siteId = 0): string
    {
        $mine = self::styleFor($siteId);
        $voice = $mine['style'] !== '' ? 'For this gallery: ' . $mine['style'] : trim((string)Config::get('piwigo_ai.voice'));
        $where = $mine['location'] !== '' ? "\nThe photos in this gallery were taken at or of: " . $mine['location'] . '. You may use this to make the wording accurate (for example the right region or setting); never add place names beyond it.' : '';
        return 'You write the title, description and tags for one photo in a photo gallery. The title is a short plain label and the description simply explains what is shown. ' . $voice . $where . "\n"
            . 'Rules: describe only what is visible or given in the context; never invent place names, people\'s names, dates or events that are not in the context; do not identify people. '
            . 'Answer with one JSON object: {"title": a short title of at most 8 words, "description": one or two sentences, "tags": 3 to 6 short lowercase tags}. No markdown.';
    }

    /** What the model reads besides the photo. @param array<string,mixed> $info Piwigo's pwg.images.getInfo answer */
    public static function context(array $info): string
    {
        $albums = array_values(array_filter(array_map(static fn ($c): string => is_array($c) ? (string)SiteProfile::clean(strip_tags((string)($c['name'] ?? '')), 80) : '', (array)($info['categories'] ?? []))));
        $tags = array_values(array_filter(array_map(static fn ($t): string => is_array($t) ? (string)SiteProfile::clean((string)($t['name'] ?? ''), 40) : '', (array)($info['tags'] ?? []))));
        $name = (string)(SiteProfile::clean($info['name'] ?? null, 120) ?? '');
        $lines = [];
        if ($albums) { $lines[] = 'Albums this photo is in: ' . implode('; ', array_slice($albums, 0, 6)); }
        if ($tags) { $lines[] = 'Tags it already has: ' . implode(', ', array_slice($tags, 0, 12)); }
        if ($name !== '' && !Piwigo::titleIsFileName($name, (string)($info['file'] ?? ''))) { $lines[] = 'Its current title: ' . $name; }
        return ($lines ? implode("\n", $lines) : 'No album or tag information.') . "\nWrite the title, description and tags for the attached photo.";
    }

    /** Clean what the model returned. @return array{title:string,description:string,tags:list<string>}|null null when there is nothing usable */
    public static function clean(array $o): ?array
    {
        $t = static fn (mixed $v, int $max): string => is_string($v) ? mb_substr(trim((string)preg_replace('/\s+/u', ' ', strip_tags($v))), 0, $max) : '';
        $title = trim($t($o['title'] ?? null, 80), " \t\"'"); $desc = $t($o['description'] ?? null, 400); $tags = [];
        foreach (is_array($o['tags'] ?? null) ? array_slice($o['tags'], 0, 12) : [] as $x) {
            $g = mb_strtolower($t($x, 40)); $g = trim((string)preg_replace('/[^\p{L}\p{N} \-]+/u', '', $g));
            if (mb_strlen($g) >= 2 && !in_array($g, $tags, true)) { $tags[] = $g; }
            if (count($tags) >= 6) { break; }
        }
        return $title === '' && $desc === '' && !$tags ? null : ['title' => $title, 'description' => $desc, 'tags' => $tags];
    }

    /** Job: payload {site_id}. Suggests for the next batch of photos that have an issue and no suggestion yet. */
    public static function handleJob(array $p): array
    {
        $id = (int)($p['site_id'] ?? 0); $db = Database::getInstance();
        $site = $db->fetchOne('SELECT id, name, base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $id]);
        if (!$site) { throw new JobFailedException('Site no longer exists', 404); }
        $key = Piwigo::keyFor($id); if ($key === null) { throw new JobFailedException('No Piwigo key is stored for this site', 409); }
        if (!Azure::configured()) { throw new JobFailedException('Azure is not set up (Settings, Integrations: endpoint, deployment name and key).', 409); }
        $base = rtrim((string)$site['base_url'], '/'); $deadline = microtime(true) + self::SECONDS;
        $batch = max(1, min(50, (int)Config::get('piwigo_ai.batch'))); $ph = $db->t('piwigo_photos'); $sg = $db->t('piwigo_suggestions');
        $chosen = array_slice(array_values(array_filter(array_map('intval', (array)($p['photo_ids'] ?? [])), static fn (int $i): bool => $i > 0)), 0, 100);
        if ($chosen) {   // photos a person picked: asked about again unless already applied
            $todo = $db->fetchAll("SELECT p.photo_id FROM `$ph` p LEFT JOIN `$sg` s ON s.site_id = p.site_id AND s.photo_id = p.photo_id WHERE p.site_id = :s AND p.photo_id IN (" . implode(',', $chosen) . ") AND (s.photo_id IS NULL OR s.state <> 'applied') ORDER BY p.photo_id", ['s' => $id]);
        } else {
            $todo = $db->fetchAll("SELECT p.photo_id FROM `$ph` p LEFT JOIN `$sg` s ON s.site_id = p.site_id AND s.photo_id = p.photo_id WHERE p.site_id = :s AND p.issues <> '' AND s.photo_id IS NULL ORDER BY p.photo_id LIMIT $batch", ['s' => $id]);
        }
        $made = 0; $failed = 0; $stopped = null;
        foreach ($todo as $row) {
            if (microtime(true) > $deadline) { $stopped = 'time'; break; }
            Jobs::touch(); $pid = (int)$row['photo_id'];
            try {
                $info = Piwigo::get($base, $key, 'pwg.images.getInfo&image_id=' . $pid, $deadline);
                $info = is_array($info) ? $info : [];
                [$mime, $bytes] = self::picture($base, $key, $info);
                [$out, $err] = Azure::describe(self::instruction($id), self::context($info), $mime, $bytes);
            } catch (JobFailedException $e) { $out = null; $err = $e->getMessage(); }
            if ($out === null) {
                // a problem with Azure itself (key, deployment, quota) stops the batch; a problem with one photo is recorded and the batch goes on
                if (preg_match('/refused the key|does not know|too many requests|Could not reach Azure|not set up/', (string)$err)) { throw new JobFailedException((string)$err, 502); }
                $db->query("INSERT INTO `$sg` (site_id, photo_id, state, error, created_at) VALUES (:s, :p, 'failed', :e, :c) ON DUPLICATE KEY UPDATE state = 'failed', error = VALUES(error), created_at = VALUES(created_at)", ['s' => $id, 'p' => $pid, 'e' => mb_substr((string)$err, 0, 240), 'c' => gmdate('Y-m-d H:i:s')]);
                $failed++; continue;
            }
            $c = self::clean($out);
            if ($c === null) { $failed++; $db->query("INSERT INTO `$sg` (site_id, photo_id, state, error, created_at) VALUES (:s, :p, 'failed', 'The model gave nothing usable', :c) ON DUPLICATE KEY UPDATE state = 'failed', created_at = VALUES(created_at)", ['s' => $id, 'p' => $pid, 'c' => gmdate('Y-m-d H:i:s')]); continue; }
            $db->query("INSERT INTO `$sg` (site_id, photo_id, state, title, description, tags, model, created_at) VALUES (:s, :p, 'pending', :t, :d, :g, :m, :c) ON DUPLICATE KEY UPDATE state = 'pending', title = VALUES(title), description = VALUES(description), tags = VALUES(tags), model = VALUES(model), error = NULL, created_at = VALUES(created_at)",
                ['s' => $id, 'p' => $pid, 't' => $c['title'], 'd' => $c['description'], 'g' => json_encode($c['tags']), 'm' => mb_substr((string)Config::get('azure.deployment'), 0, 60), 'c' => gmdate('Y-m-d H:i:s')]);
            $made++;
        }
        $left = (int)($db->fetchOne("SELECT COUNT(*) n FROM `$ph` p LEFT JOIN `$sg` s ON s.site_id = p.site_id AND s.photo_id = p.photo_id WHERE p.site_id = :s AND p.issues <> '' AND s.photo_id IS NULL", ['s' => $id])['n'] ?? 0);
        return ['message' => "Wrote $made suggestions" . ($failed ? ", $failed photos had nothing usable" : '') . ($left ? "; $left photos still have none (run it again)" : ''), 'data' => ['made' => $made, 'failed' => $failed, 'left' => $left, 'stopped' => $stopped]];
    }

    /** The photo's medium-size copy. @return array{0:string,1:string} mime type and bytes @throws JobFailedException */
    private static function picture(string $base, string $key, array $info): array
    {
        $d = is_array($info['derivatives'] ?? null) ? $info['derivatives'] : [];
        $url = null;
        foreach (['medium', 'large', 'small'] as $size) { if (is_string($d[$size]['url'] ?? null)) { $url = $d[$size]['url']; break; } }
        if ($url === null || !preg_match('#^https?://#i', $url)) { throw new JobFailedException('Piwigo gave no picture for this photo', 502); }
        $same = strcasecmp((string)parse_url($url, PHP_URL_HOST), (string)parse_url($base, PHP_URL_HOST)) === 0;   // the key goes only to the gallery's own host, for private albums
        try { $r = SafeHttpClient::default()->request('GET', $url, ['headers' => $same ? ['X-Piwigo-API: ' . $key] : [], 'follow' => false, 'max_bytes' => 4194304, 'timeout' => 40, 'accept' => 'image/jpeg,image/png,image/webp']); }
        catch (FetchException $e) { throw new JobFailedException('Could not get the picture: ' . $e->getMessage(), 502); }
        $type = (string)($r['content_type'] ?? '');
        if ((int)$r['status'] !== 200 || $r['body'] === '') { throw new JobFailedException('Could not get the picture (HTTP ' . (int)$r['status'] . ')', 502); }
        if (!in_array($type, ['image/jpeg', 'image/png', 'image/webp'], true)) { throw new JobFailedException('The gallery did not return a JPEG, PNG or WebP picture', 502); }
        return [$type, (string)$r['body']];
    }

    // ------------------------------------------------------------------ reviewing

    /** @return array{counts:array<string,int>,left:int,items:list<array<string,mixed>>,azure:bool} */
    public static function view(int $siteId, string $state, int $limit, int $offset): array
    {
        $db = Database::getInstance(); $sg = $db->t('piwigo_suggestions'); $ph = $db->t('piwigo_photos');
        $counts = array_fill_keys(['pending', 'applied', 'dismissed', 'failed'], 0);
        foreach ($db->fetchAll("SELECT state, COUNT(*) n FROM `$sg` WHERE site_id = :s GROUP BY state", ['s' => $siteId]) as $r) { $counts[(string)$r['state']] = (int)$r['n']; }
        $state = isset($counts[$state]) ? $state : 'pending';
        $items = array_map(static function (array $r): array {
            return ['id' => (int)$r['id'], 'photo_id' => (int)$r['photo_id'], 'name' => $r['name'], 'file' => $r['file'], 'issues' => (string)$r['issues'], 'title' => $r['title'], 'description' => $r['description'], 'tags' => (array)json_decode((string)$r['tags'], true), 'state' => (string)$r['state'], 'error' => $r['error'], 'applied_at' => $r['applied_at']];
        }, $db->fetchAll("SELECT s.id, s.photo_id, p.name, p.file, p.issues, s.title, s.description, s.tags, s.state, s.error, s.applied_at FROM `$sg` s LEFT JOIN `$ph` p ON p.site_id = s.site_id AND p.photo_id = s.photo_id WHERE s.site_id = :s AND s.state = :t ORDER BY s.photo_id LIMIT " . max(1, min(100, $limit)) . ' OFFSET ' . max(0, $offset), ['s' => $siteId, 't' => $state]));
        $left = (int)($db->fetchOne("SELECT COUNT(*) n FROM `$ph` p LEFT JOIN `$sg` s ON s.site_id = p.site_id AND s.photo_id = p.photo_id WHERE p.site_id = :s AND p.issues <> '' AND s.photo_id IS NULL", ['s' => $siteId])['n'] ?? 0);
        return ['counts' => $counts, 'left' => $left, 'items' => $items, 'azure' => Azure::configured(), 'state' => $state, 'style' => self::styleFor($siteId) + ['presets' => array_map(static fn (array $p): array => ['label' => $p[0], 'text' => $p[1]], array_values(self::PRESETS))]];
    }

    /** The person edited a suggestion before applying it (or only fixed a word). */
    public static function edit(int $siteId, int $id, string $title, string $description, string $tags): bool
    {
        $c = self::clean(['title' => $title, 'description' => $description, 'tags' => preg_split('/\s*,\s*/', $tags) ?: []]); if ($c === null) { return false; }
        $db = Database::getInstance();
        $db->query('UPDATE `' . $db->t('piwigo_suggestions') . "` SET title = :t, description = :d, tags = :g WHERE id = :i AND site_id = :s AND state = 'pending'", ['t' => $c['title'], 'd' => $c['description'], 'g' => json_encode($c['tags']), 'i' => $id, 's' => $siteId]);
        return true;
    }

    public static function dismiss(int $siteId, array $ids): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)); if (!$ids) { return 0; }
        $db = Database::getInstance();
        return $db->query('UPDATE `' . $db->t('piwigo_suggestions') . "` SET state = 'dismissed' WHERE site_id = :s AND state = 'pending' AND id IN (" . implode(',', array_slice($ids, 0, 100)) . ')', ['s' => $siteId])->rowCount();
    }

    /**
     * Writes the chosen suggestions to the gallery. Per photo it re-reads the photo and fills only what is still missing: the title if it is still a file name, the description if it is still empty,
     * tags only if it still has none (added, never replacing). What was there is kept for Undo.
     * @return list<array{id:int,ok:bool,error:?string,set:list<string>}>
     */
    public static function apply(int $siteId, array $ids, array $states = ['pending']): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)); $ids = array_slice($ids, 0, 25);
        if (PiwigoPlugin::canWrite($siteId)) { return self::applyViaPlugin($siteId, $ids, $states); }   // the gallery's plugin writes the batch in one signed call and keeps one undo record
        $db = Database::getInstance(); $sg = $db->t('piwigo_suggestions');
        $site = $db->fetchOne('SELECT base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]); $key = Piwigo::keyFor($siteId);
        if (!$site || $key === null) { throw new JobFailedException('No Piwigo key is stored for this site', 409); }
        $base = rtrim((string)$site['base_url'], '/'); $deadline = microtime(true) + 120; $out = [];
        $status = Piwigo::get($base, $key, 'pwg.session.getStatus', $deadline); $token = is_array($status) && is_string($status['pwg_token'] ?? null) ? $status['pwg_token'] : '';
        foreach ($ids as $id) {
            $s = $db->fetchOne("SELECT * FROM `$sg` WHERE id = :i AND site_id = :s AND state IN ('" . implode("','", $states) . "')", ['i' => $id, 's' => $siteId]);
            if (!$s) { $out[] = ['id' => $id, 'ok' => false, 'error' => 'No longer waiting', 'set' => []]; continue; }
            try {
                $info = Piwigo::get($base, $key, 'pwg.images.getInfo&image_id=' . (int)$s['photo_id'], $deadline); $info = is_array($info) ? $info : [];
                $curName = (string)($info['name'] ?? ''); $curComment = trim(strip_tags((string)($info['comment'] ?? ''))); $curTags = array_values(array_filter(array_map(static fn ($t): string => is_array($t) ? (string)($t['name'] ?? '') : '', (array)($info['tags'] ?? []))));
                $form = ['image_id' => (int)$s['photo_id'], 'pwg_token' => $token, 'single_value_mode' => 'replace', 'multiple_value_mode' => 'append']; $set = [];
                if ((string)$s['title'] !== '' && Piwigo::titleIsFileName($curName, (string)($info['file'] ?? ''))) { $form['name'] = (string)$s['title']; $set[] = 'title'; }
                if ((string)$s['description'] !== '' && $curComment === '') { $form['comment'] = (string)$s['description']; $set[] = 'description'; }
                $tags = (array)json_decode((string)$s['tags'], true);
                if ($tags && !$curTags) { $form['tags'] = implode(',', array_map('strval', $tags)); $set[] = 'tags'; }
                if (!$set) { $db->query("UPDATE `$sg` SET state = 'dismissed', error = 'Already has a title, description and tags' WHERE id = :i", ['i' => $id]); $out[] = ['id' => $id, 'ok' => false, 'error' => 'The photo already has what was suggested; nothing was changed', 'set' => []]; continue; }
                Piwigo::post($base, $key, 'pwg.images.setInfo', $form, $deadline);
                $db->query("UPDATE `$sg` SET state = 'applied', applied_at = :a, previous = :p, error = NULL WHERE id = :i", ['a' => gmdate('Y-m-d H:i:s'), 'p' => json_encode(['name' => $curName, 'comment' => (string)($info['comment'] ?? ''), 'tags' => $curTags, 'set' => $set]), 'i' => $id]);
                self::refreshPhoto($siteId, (int)$s['photo_id'], $set);
                $out[] = ['id' => $id, 'ok' => true, 'error' => null, 'set' => $set];
            } catch (JobFailedException $e) { $out[] = ['id' => $id, 'ok' => false, 'error' => $e->getMessage(), 'set' => []]; }
        }
        return $out;
    }

    /**
     * The same fill-only-what-is-missing rule, through the plugin: one POST for up to 25 photos. The title is sent only for a photo whose title is still a file name as the last scan saw it
     * (the plugin replaces it only while it still has that title), the description only where there was none, tags only where there were none. Previous values live in the plugin's undo record.
     * @return list<array{id:int,ok:bool,error:?string,set:list<string>}>
     */
    private static function applyViaPlugin(int $siteId, array $ids, array $states): array
    {
        $db = Database::getInstance(); $sg = $db->t('piwigo_suggestions'); $ph = $db->t('piwigo_photos'); $out = []; $items = []; $byPhoto = [];
        foreach ($ids as $id) {
            $s = $db->fetchOne("SELECT * FROM `$sg` WHERE id = :i AND site_id = :s AND state IN ('" . implode("','", $states) . "')", ['i' => $id, 's' => $siteId]);
            if (!$s) { $out[] = ['id' => $id, 'ok' => false, 'error' => 'No longer waiting', 'set' => []]; continue; }
            $p = $db->fetchOne("SELECT name, file, has_comment, tag_count FROM `$ph` WHERE site_id = :s AND photo_id = :p", ['s' => $siteId, 'p' => (int)$s['photo_id']]);
            if (!$p) { $out[] = ['id' => $id, 'ok' => false, 'error' => 'The photo is not in the last scan; read the photos again', 'set' => []]; continue; }
            $it = ['id' => (int)$s['photo_id'], 'expect_name' => (string)$p['name']];
            if ((string)$s['title'] !== '' && Piwigo::titleIsFileName((string)$p['name'], (string)$p['file'])) { $it['title'] = (string)$s['title']; }
            if ((string)$s['description'] !== '' && (int)$p['has_comment'] === 0) { $it['description'] = (string)$s['description']; }
            $tags = (array)json_decode((string)$s['tags'], true); if ($tags && ($p['tag_count'] === null || (int)$p['tag_count'] === 0)) { $it['tags'] = array_values(array_map('strval', $tags)); }
            if (count($it) === 2) { $db->query("UPDATE `$sg` SET state = 'dismissed', error = 'Already has a title, description and tags' WHERE id = :i", ['i' => $id]); $out[] = ['id' => $id, 'ok' => false, 'error' => 'The photo already has what was suggested; nothing was changed', 'set' => []]; continue; }
            $items[] = $it; $byPhoto[(int)$s['photo_id']] = (int)$id;
        }
        if (!$items) { return $out; }
        $batch = bin2hex(random_bytes(12));
        try { $r = PiwigoPlugin::post($siteId, '/photos', ['batch' => $batch, 'items' => $items]); }
        catch (JobFailedException | JobRetryException $e) { foreach ($byPhoto as $id) { $out[] = ['id' => $id, 'ok' => false, 'error' => $e->getMessage(), 'set' => []]; } return $out; }
        $seen = [];
        foreach ((array)($r['results'] ?? []) as $x) {
            $pid = (int)($x['id'] ?? 0); if (!isset($byPhoto[$pid])) { continue; } $id = $byPhoto[$pid]; $seen[$pid] = true; $set = array_values(array_filter((array)($x['set'] ?? []), 'is_string'));
            if (is_string($x['error'] ?? null) && $x['error'] !== '') { $out[] = ['id' => $id, 'ok' => false, 'error' => mb_substr($x['error'], 0, 200), 'set' => []]; continue; }
            if (!$set) { $db->query("UPDATE `$sg` SET state = 'dismissed', error = 'Already has a title, description and tags' WHERE id = :i", ['i' => $id]); $out[] = ['id' => $id, 'ok' => false, 'error' => 'The photo changed since the last scan and already has what was suggested; nothing was changed', 'set' => []]; continue; }
            $db->query("UPDATE `$sg` SET state = 'applied', applied_at = :a, previous = :p, error = NULL WHERE id = :i", ['a' => gmdate('Y-m-d H:i:s'), 'p' => json_encode(['plugin' => true, 'batch' => $batch, 'set' => $set]), 'i' => $id]);
            self::refreshPhoto($siteId, $pid, $set); $out[] = ['id' => $id, 'ok' => true, 'error' => null, 'set' => $set];
        }
        foreach ($byPhoto as $pid => $id) { if (!isset($seen[$pid])) { $out[] = ['id' => $id, 'ok' => false, 'error' => 'The plugin did not answer for this photo', 'set' => []]; } }
        return $out;
    }

    /** After a write, the photo no longer has the issues it was fixed for. */
    private static function refreshPhoto(int $siteId, int $photoId, array $set): void
    {
        $db = Database::getInstance(); $t = $db->t('piwigo_photos');
        $r = $db->fetchOne("SELECT issues FROM `$t` WHERE site_id = :s AND photo_id = :p", ['s' => $siteId, 'p' => $photoId]); if (!$r) { return; }
        $left = array_values(array_diff(array_filter(explode(',', (string)$r['issues'])), array_intersect(['title', 'description', 'tags'], $set)));
        $db->query("UPDATE `$t` SET issues = :i" . (in_array('description', $set, true) ? ', has_comment = 1' : '') . (in_array('tags', $set, true) ? ', tag_count = 1' : '') . ' WHERE site_id = :s AND photo_id = :p', ['i' => implode(',', $left), 's' => $siteId, 'p' => $photoId]);
    }

    // ------------------------------------------------------------------ scheduled batches

    /** Approve waiting suggestions to be written on a schedule (a few per run), instead of one press per page. @param list<int> $ids chosen ones, or all waiting ones when empty. @return int approved */
    public static function approve(int $siteId, array $ids): int
    {
        $db = Database::getInstance(); $sg = $db->t('piwigo_suggestions'); $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0));
        $sql = "UPDATE `$sg` SET state = 'approved', error = NULL WHERE site_id = :s AND state = 'pending' AND (title IS NOT NULL OR description IS NOT NULL OR tags IS NOT NULL)" . ($ids ? ' AND id IN (' . implode(',', array_slice($ids, 0, 2000)) . ')' : '');
        return $db->query($sql, ['s' => $siteId])->rowCount();
    }

    /** Stop the scheduled batches for a gallery: what is approved goes back to waiting. @return int */
    public static function unapprove(int $siteId): int
    {
        $db = Database::getInstance();
        return $db->query('UPDATE `' . $db->t('piwigo_suggestions') . "` SET state = 'pending' WHERE site_id = :s AND state = 'approved'", ['s' => $siteId])->rowCount();
    }

    /** Job: payload {site_id}. One run: writes the next few approved suggestions. Something that cannot be written is marked failed and left for a person. */
    public static function handleApplyJob(array $p): array
    {
        $siteId = (int)($p['site_id'] ?? 0); $db = Database::getInstance(); $sg = $db->t('piwigo_suggestions');
        $size = max(5, min(25, (int)Config::get('piwigo.batch_size')));
        $ids = array_map('intval', array_column($db->fetchAll("SELECT id FROM `$sg` WHERE site_id = :s AND state = 'approved' ORDER BY id LIMIT $size", ['s' => $siteId]), 'id'));
        if (!$ids) { return ['message' => 'Nothing approved', 'data' => ['applied' => 0]]; }
        $res = self::apply($siteId, $ids, ['approved']); $applied = 0; $failed = 0;
        foreach ($res as $r) {
            if ($r['ok']) { $applied++; continue; }
            if ($r['error'] !== null && !str_starts_with((string)$r['error'], 'The photo already') && !str_starts_with((string)$r['error'], 'The photo changed') && $r['error'] !== 'No longer waiting') {   // left approved would be tried again for ever
                $db->query("UPDATE `$sg` SET state = 'failed', error = :e WHERE id = :i AND state = 'approved'", ['e' => mb_substr((string)$r['error'], 0, 240), 'i' => $r['id']]); $failed++;
            }
        }
        return ['message' => "Wrote $applied photo" . ($applied === 1 ? '' : 's') . ($failed ? ", $failed failed" : ''), 'data' => ['applied' => $applied, 'failed' => $failed]];
    }

    /** Queue a run for each gallery that has approved suggestions and has not had one in batch_minutes. */
    public static function scheduleDue(): int
    {
        $db = Database::getInstance(); $sg = $db->t('piwigo_suggestions'); $j = $db->t('jobs'); $every = max(1, (int)Config::get('piwigo.batch_minutes')); $n = 0;
        foreach ($db->fetchAll("SELECT DISTINCT site_id FROM `$sg` WHERE state = 'approved'") as $r) {
            $payload = (string)json_encode(['site_id' => (int)$r['site_id']]);
            $recent = $db->fetchOne("SELECT 1 x FROM `$j` WHERE type = 'piwigo_apply' AND payload = :p AND (status IN ('queued','running') OR finished_at > UTC_TIMESTAMP() - INTERVAL $every MINUTE)", ['p' => $payload]);
            if (!$recent) { Jobs::enqueue('piwigo_apply', ['site_id' => (int)$r['site_id']], null, 0, 1); $n++; }
        }
        return $n;
    }

    /** Puts back what an applied suggestion replaced (the title and description as they were; tags as they were). */
    public static function undo(int $siteId, int $id): void
    {
        $db = Database::getInstance(); $sg = $db->t('piwigo_suggestions');
        $s = $db->fetchOne("SELECT photo_id, previous FROM `$sg` WHERE id = :i AND site_id = :s AND state = 'applied'", ['i' => $id, 's' => $siteId]); $prev = $s ? json_decode((string)$s['previous'], true) : null;
        if ($s && is_array($prev) && ($prev['plugin'] ?? false) === true && is_string($prev['batch'] ?? null)) {   // written through the plugin: it holds the old values
            $r = PiwigoPlugin::post($siteId, '/photos/undo', ['batch' => $prev['batch'], 'ids' => [(int)$s['photo_id']]]);
            if (!(array)($r['results'] ?? [])) { throw new JobFailedException('The gallery no longer has the undo record for this photo', 409); }
            $db->query("UPDATE `$sg` SET state = 'pending', applied_at = NULL WHERE id = :i", ['i' => $id]);
            return;
        }
        $site = $db->fetchOne('SELECT base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]); $key = Piwigo::keyFor($siteId);
        if (!$s || !is_array($prev) || !$site || $key === null) { throw new JobFailedException('Nothing to undo for this suggestion', 409); }
        $base = rtrim((string)$site['base_url'], '/'); $deadline = microtime(true) + 60;
        $status = Piwigo::get($base, $key, 'pwg.session.getStatus', $deadline); $token = is_array($status) && is_string($status['pwg_token'] ?? null) ? $status['pwg_token'] : '';
        $form = ['image_id' => (int)$s['photo_id'], 'pwg_token' => $token, 'single_value_mode' => 'replace', 'multiple_value_mode' => 'replace'];
        $set = (array)($prev['set'] ?? []);
        if (in_array('title', $set, true)) { $form['name'] = (string)($prev['name'] ?? ''); }
        if (in_array('description', $set, true)) { $form['comment'] = (string)($prev['comment'] ?? ''); }
        if (in_array('tags', $set, true)) { $form['tags'] = implode(',', array_map('strval', (array)($prev['tags'] ?? []))); }
        Piwigo::post($base, $key, 'pwg.images.setInfo', $form, $deadline);
        $db->query("UPDATE `$sg` SET state = 'pending', applied_at = NULL WHERE id = :i", ['i' => $id]);
    }
}
