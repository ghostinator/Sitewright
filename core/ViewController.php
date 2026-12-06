<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** Saved views: a person's named sort and filter choices for a table or list, kept on the server for that person only. */
final class ViewController
{
    private const MAX_PER_TABLE = 20;

    private static function key(mixed $k): string
    {
        $k = is_string($k) ? trim($k) : ''; if ($k === '') { Validator::fail('key', 'which table or list'); }
        $k = preg_replace('/[^\x20-\x7E]/', '', $k) ?? ''; return strlen($k) > 150 ? 'h:' . hash('sha256', $k) : $k;   // a long key (a table named by its headers) is shortened, the same way every time
    }
    private static function uid(): int { try { return (int)(Auth::user()['id'] ?? 0); } catch (\Throwable) { return 0; } }

    public function list(array $params): never
    {
        $db = Database::getInstance(); $k = self::key(Request::query('key'));
        $rows = $db->fetchAll('SELECT name, state FROM `' . $db->t('saved_views') . '` WHERE user_id = :u AND tkey = :k ORDER BY name', ['u' => self::uid(), 'k' => $k]);
        Response::success('Saved views', ['views' => array_map(static fn (array $r): array => ['name' => $r['name'], 'state' => json_decode((string)$r['state'], true) ?: new \stdClass()], $rows)]);
    }

    public function save(array $params): never
    {
        $in = Request::json(); $db = Database::getInstance(); $k = self::key($in['key'] ?? null); $name = trim((string)Validator::str($in, 'name', 60, true));
        if ($name === '') { Validator::fail('name', 'give the view a name'); }
        $st = $in['state'] ?? null; if (!is_array($st)) { Validator::fail('state', 'nothing to save'); }
        $json = (string)json_encode($st, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); if (strlen($json) > 1900) { Validator::fail('state', 'that view is too large'); }
        $t = $db->t('saved_views'); $mine = ['u' => self::uid(), 'k' => $k];
        $has = $db->fetchOne("SELECT id FROM `$t` WHERE user_id = :u AND tkey = :k AND name = :n", $mine + ['n' => $name]);
        if (!$has && (int)$db->fetchOne("SELECT COUNT(*) c FROM `$t` WHERE user_id = :u AND tkey = :k", $mine)['c'] >= self::MAX_PER_TABLE) { Validator::fail('name', 'at most ' . self::MAX_PER_TABLE . ' views for one table: delete one first'); }
        if ($has) { $db->update('saved_views', ['state' => $json], ['id' => (int)$has['id']]); } else { $db->insert('saved_views', ['user_id' => self::uid(), 'tkey' => $k, 'name' => $name, 'state' => $json]); }
        Response::success('View saved', []);
    }

    public function delete(array $params): never
    {
        $in = Request::json(); $db = Database::getInstance();
        $db->delete('saved_views', ['user_id' => self::uid(), 'tkey' => self::key($in['key'] ?? null), 'name' => (string)($in['name'] ?? '')]);
        Response::success('View deleted', []);
    }
}
