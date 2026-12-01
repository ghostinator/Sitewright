<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * What Sitewright can change on a Discourse forum through its admin API: a curated list of search-related site settings, robots.txt and permalinks (the forum's own redirects).
 * Each change is previewed by the person pressing the button, logged with the previous value in the Audit Log and in discourse_changes, and can be undone.
 */
final class DiscourseSeo
{
    /** Site settings that matter for search; only those the forum really has are shown. */
    public const SETTINGS = ['title', 'site_description', 'short_site_description', 'allow_index_in_robots_txt', 'login_required', 'slug_generation_method', 'add_rel_nofollow_to_user_content', 'exclude_rel_nofollow_domains', 'tagging_enabled', 'default_locale', 'top_menu', 'enable_sitemap'];
    public const PERMALINK_TYPES = ['topic_id', 'post_id', 'category_id', 'tag_name', 'user_id', 'external_url'];

    private static function clean(mixed $v, int $max): string { return is_scalar($v) ? mb_substr(trim((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', strip_tags((string)$v))), 0, $max) : ''; }

    // ------------------------------------------------------------------ site settings

    /** @return list<array{name:string,value:string,default:string,description:string,type:string,changed:bool}> @throws JobFailedException */
    public static function settings(int $siteId): array
    {
        $r = DiscourseApi::call($siteId, 'GET', '/admin/site_settings.json')['data']; $list = is_array($r['site_settings'] ?? null) ? $r['site_settings'] : [];
        $by = []; foreach ($list as $x) { if (is_array($x) && is_string($x['setting'] ?? null)) { $by[$x['setting']] = $x; } }
        $out = [];
        foreach (self::SETTINGS as $name) {
            if (!isset($by[$name]) || ($by[$name]['secret'] ?? false) === true) { continue; }
            $x = $by[$name]; $v = is_bool($x['value'] ?? null) ? ($x['value'] ? 'true' : 'false') : self::clean($x['value'] ?? '', 500); $d = is_bool($x['default'] ?? null) ? ($x['default'] ? 'true' : 'false') : self::clean($x['default'] ?? '', 500);
            $out[] = ['name' => $name, 'value' => $v, 'default' => $d, 'description' => self::clean($x['description'] ?? '', 400), 'type' => in_array((string)($x['type'] ?? ''), ['bool', 'integer', 'enum', 'string', 'list', 'url'], true) ? (string)$x['type'] : 'string', 'changed' => $v !== $d];
        }
        return $out;
    }

    /** @return array{message:string} @throws JobFailedException @throws ResponseException */
    public static function setSetting(int $siteId, string $name, string $value, array $user): array
    {
        if (!in_array($name, self::SETTINGS, true)) { Validator::fail('name', 'is not one of the search settings Sitewright manages'); }
        $value = self::clean($value, 500); $cur = null;
        foreach (self::settings($siteId) as $s) { if ($s['name'] === $name) { $cur = $s; } }
        if ($cur === null) { throw new JobFailedException('This forum does not have the setting "' . $name . '".', 404); }
        if ($cur['type'] === 'bool' && !in_array($value, ['true', 'false'], true)) { Validator::fail('value', 'must be true or false'); }
        if ($cur['type'] === 'integer' && preg_match('/^-?\d{1,9}$/', $value) !== 1) { Validator::fail('value', 'must be a whole number'); }
        if ($value === $cur['value']) { throw new JobFailedException('It is already set to that.', 409); }
        DiscourseApi::call($siteId, 'PUT', '/admin/site_settings/' . rawurlencode($name) . '.json', [$name => $value]);
        $now = null; foreach (self::settings($siteId) as $s) { if ($s['name'] === $name) { $now = $s['value']; } }
        if ($now !== $value) { throw new JobFailedException('The forum did not keep the change (it answered, but the setting is still "' . (string)$now . '").', 502); }
        self::record($siteId, 'setting', $name, json_encode($cur['value']), json_encode($value), $user);
        return ['message' => $name . ' is now "' . mb_substr($value, 0, 80) . '". You can undo it from the list of changes.'];
    }

    // ------------------------------------------------------------------ robots.txt

    /** @return array{text:string,overridden:bool} @throws JobFailedException */
    public static function robots(int $siteId): array
    {
        $r = DiscourseApi::call($siteId, 'GET', '/admin/customize/robots.json')['data'];
        return ['text' => is_array($r) ? mb_substr((string)($r['robots_txt'] ?? ''), 0, 100000) : '', 'overridden' => is_array($r) && ($r['overridden'] ?? false) === true];
    }

    /** True when a robots.txt tells every crawler to stay away from the whole site. */
    public static function blocksEverything(string $text): bool
    {
        $all = false;
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim(preg_replace('/#.*$/', '', $line) ?? '');
            if (preg_match('/^user-agent:\s*(.*)$/i', $line, $m)) { $all = trim($m[1]) === '*'; }
            elseif ($all && preg_match('/^disallow:\s*\/\s*$/i', $line)) { return true; }
        }
        return false;
    }

    /** @return array{message:string} @throws JobFailedException */
    public static function saveRobots(int $siteId, string $text, bool $confirm, array $user): array
    {
        $text = str_replace("\r\n", "\n", $text);
        if (strlen($text) > 100000 || trim($text) === '') { throw new JobFailedException('Write the robots.txt text (up to 100 KB), or reset to Discourse\'s own.', 422); }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text) === 1) { throw new JobFailedException('The text has control characters.', 422); }
        if (self::blocksEverything($text) && !$confirm) { throw new JobFailedException('This robots.txt tells every crawler to stay away from the whole forum, which removes it from search. Confirm if that is what you want.', 409); }
        $before = self::robots($siteId);
        DiscourseApi::call($siteId, 'PUT', '/admin/customize/robots.json', ['robots_txt' => $text]);
        $now = self::robots($siteId);
        if (trim($now['text']) !== trim($text)) { throw new JobFailedException('The forum did not keep the change.', 502); }
        self::record($siteId, 'robots', 'robots.txt', json_encode($before), json_encode(['text' => $text, 'overridden' => true]), $user);
        return ['message' => 'robots.txt saved. You can undo it from the list of changes.'];
    }

    /** Back to Discourse's own robots.txt. */
    public static function resetRobots(int $siteId, array $user): array
    {
        $before = self::robots($siteId);
        if (!$before['overridden']) { throw new JobFailedException('The forum already uses Discourse\'s own robots.txt.', 409); }
        DiscourseApi::call($siteId, 'DELETE', '/admin/customize/robots.json');
        self::record($siteId, 'robots', 'robots.txt', json_encode($before), json_encode(['text' => '', 'overridden' => false]), $user);
        return ['message' => 'The forum uses Discourse\'s own robots.txt again.'];
    }

    // ------------------------------------------------------------------ permalinks

    /** @return list<array{id:int,url:string,kind:string,target:string}> @throws JobFailedException */
    public static function permalinks(int $siteId): array
    {
        $r = DiscourseApi::call($siteId, 'GET', '/admin/permalinks.json')['data']; $list = is_array($r) && array_is_list($r) ? $r : (is_array($r['permalinks'] ?? null) ? $r['permalinks'] : []);
        $out = [];
        foreach (array_slice($list, 0, 1000) as $p) {
            if (!is_array($p) || !is_numeric($p['id'] ?? null)) { continue; }
            $kind = ''; $target = '';
            foreach (['topic_id' => 'topic', 'post_id' => 'post', 'category_id' => 'category', 'tag_id' => 'tag', 'user_id' => 'user', 'external_url' => 'address'] as $k => $label) { if (!empty($p[$k])) { $kind = $label; $target = self::clean($p[$k], 300); break; } }
            $out[] = ['id' => (int)$p['id'], 'url' => self::clean($p['url'] ?? '', 300), 'kind' => $kind, 'target' => $target];
        }
        return $out;
    }

    /** @return array{message:string} @throws JobFailedException @throws ResponseException */
    public static function addPermalink(int $siteId, string $url, string $type, string $value, array $user): array
    {
        $url = trim($url); $value = trim($value);
        if ($url === '' || $url[0] !== '/' || strlen($url) > 300 || preg_match('/[\s\x00-\x1F\x7F#<>"]/', $url) === 1) { Validator::fail('url', 'must be the old path on the forum, starting with / (no spaces)'); }
        if (!in_array($type, self::PERMALINK_TYPES, true)) { Validator::fail('type', 'must be one of ' . implode(', ', self::PERMALINK_TYPES)); }
        $ok = match ($type) { 'external_url' => preg_match('#^https?://[^\s<>"]{3,500}$#i', $value) === 1, 'tag_name' => preg_match('/^[\p{L}\p{N}_\-]{1,60}$/u', $value) === 1, default => preg_match('/^\d{1,10}$/', $value) === 1 };
        if (!$ok) { Validator::fail('value', $type === 'external_url' ? 'must be a web address starting with http:// or https://' : ($type === 'tag_name' ? 'must be a tag name' : 'must be the number of the ' . str_replace('_id', '', $type))); }
        foreach (self::permalinks($siteId) as $p) { if (strcasecmp(rtrim($p['url'], '/'), rtrim($url, '/')) === 0) { throw new JobFailedException('There is already a permalink for ' . $p['url'] . '.', 409); } }
        $r = DiscourseApi::call($siteId, 'POST', '/admin/permalinks.json', ['url' => $url, 'permalink_type' => $type, 'permalink_type_value' => $value])['data'];
        $id = is_array($r) && is_array($r['permalink'] ?? null) ? (int)($r['permalink']['id'] ?? 0) : (is_array($r) ? (int)($r['id'] ?? 0) : 0);
        if ($id <= 0) { foreach (self::permalinks($siteId) as $p) { if ($p['url'] === $url) { $id = $p['id']; } } }
        if ($id <= 0) { throw new JobFailedException('The forum answered but the permalink is not in its list.', 502); }
        self::record($siteId, 'permalink', $url, null, json_encode(['id' => $id, 'url' => $url, 'type' => $type, 'value' => $value]), $user);
        return ['message' => $url . ' now goes to ' . ($type === 'external_url' ? $value : $type . ' ' . $value) . '. You can undo it from the list of changes.'];
    }

    /** @return array{message:string} */
    public static function removePermalink(int $siteId, int $permalinkId, array $user): array
    {
        $row = null; foreach (self::permalinks($siteId) as $p) { if ($p['id'] === $permalinkId) { $row = $p; } }
        if ($row === null) { throw new JobFailedException('That permalink is not on the forum any more.', 404); }
        DiscourseApi::call($siteId, 'DELETE', '/admin/permalinks/' . $permalinkId . '.json');
        self::record($siteId, 'permalink', $row['url'], json_encode($row), null, $user);
        return ['message' => $row['url'] . ' is no longer a permalink. You can undo it from the list of changes.'];
    }

    // ------------------------------------------------------------------ the log and undo

    private static function record(int $siteId, string $kind, string $target, ?string $before, ?string $after, array $user): void
    {
        $db = Database::getInstance();
        $db->insert('discourse_changes', ['site_id' => $siteId, 'kind' => $kind, 'target' => mb_substr($target, 0, 190), 'before_json' => $before, 'after_json' => $after, 'user_id' => isset($user['id']) ? (int)$user['id'] : null, 'username' => mb_substr((string)($user['username'] ?? ''), 0, 100)]);
        Audit::log('discourse_change', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), 'site #' . $siteId . ', ' . $kind . ' ' . mb_substr($target, 0, 80) . ($before !== null && $kind === 'setting' ? ', was ' . mb_substr((string)json_decode($before, true), 0, 80) : ''));
    }

    /** @return list<array{id:int,kind:string,target:string,by:string,at:string,undone_at:?string}> */
    public static function changes(int $siteId): array
    {
        $db = Database::getInstance();
        return array_map(static fn (array $r): array => ['id' => (int)$r['id'], 'kind' => (string)$r['kind'], 'target' => (string)$r['target'], 'by' => (string)$r['username'], 'at' => (string)$r['created_at'], 'undone_at' => $r['undone_at']],
            $db->fetchAll('SELECT id, kind, target, username, created_at, undone_at FROM `' . $db->t('discourse_changes') . '` WHERE site_id = :s ORDER BY id DESC LIMIT 30', ['s' => $siteId]));
    }

    /** @return array{message:string} @throws JobFailedException */
    public static function undo(int $siteId, int $changeId, array $user): array
    {
        $db = Database::getInstance();
        $c = $db->fetchOne('SELECT * FROM `' . $db->t('discourse_changes') . '` WHERE id = :i AND site_id = :s', ['i' => $changeId, 's' => $siteId]) ?? throw new JobFailedException('Change not found.', 404);
        if ($c['undone_at'] !== null) { throw new JobFailedException('That change was already undone.', 409); }
        $before = $c['before_json'] !== null ? json_decode((string)$c['before_json'], true) : null; $after = $c['after_json'] !== null ? json_decode((string)$c['after_json'], true) : null;
        if ($c['kind'] === 'setting') {
            $now = null; foreach (self::settings($siteId) as $s) { if ($s['name'] === $c['target']) { $now = $s['value']; } }
            if ($now !== (string)$after) { throw new JobFailedException('The setting was changed on the forum since Sitewright set it, so it is left as it is now.', 409); }
            DiscourseApi::call($siteId, 'PUT', '/admin/site_settings/' . rawurlencode((string)$c['target']) . '.json', [(string)$c['target'] => (string)$before]);
        } elseif ($c['kind'] === 'robots') {
            if (is_array($before) && ($before['overridden'] ?? false) === true) { DiscourseApi::call($siteId, 'PUT', '/admin/customize/robots.json', ['robots_txt' => (string)($before['text'] ?? '')]); }
            else { DiscourseApi::call($siteId, 'DELETE', '/admin/customize/robots.json'); }
        } else {
            if (is_array($after) && isset($after['id'])) { DiscourseApi::call($siteId, 'DELETE', '/admin/permalinks/' . (int)$after['id'] . '.json', null, true); }   // a created permalink goes again
            elseif (is_array($before)) {   // a removed permalink comes back
                $type = ['topic' => 'topic_id', 'post' => 'post_id', 'category' => 'category_id', 'tag' => 'tag_name', 'user' => 'user_id', 'address' => 'external_url'][(string)($before['kind'] ?? '')] ?? '';
                if ($type === '') { throw new JobFailedException('This permalink cannot be put back automatically.', 409); }
                DiscourseApi::call($siteId, 'POST', '/admin/permalinks.json', ['url' => (string)$before['url'], 'permalink_type' => $type, 'permalink_type_value' => (string)$before['target']]);
            }
        }
        $db->update('discourse_changes', ['undone_at' => gmdate('Y-m-d H:i:s')], ['id' => $changeId]);
        Audit::log('discourse_undo', isset($user['id']) ? (int)$user['id'] : null, (string)($user['username'] ?? ''), 'site #' . $siteId . ', ' . $c['kind'] . ' ' . mb_substr((string)$c['target'], 0, 80));
        return ['message' => 'Undone.'];
    }
}
