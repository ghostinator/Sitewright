<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** Read-only view of the audit log (admin role). Keyset pagination: pass before_id from the previous page. */
final class AuditController
{
    public function list(array $params): never
    {
        $limit = Request::queryInt('limit', 100, 1, 500);
        $before = Request::queryInt('before_id', 0, 0, PHP_INT_MAX);
        $action = Request::query('action');
        $by = Request::query('sort'); $by = in_array($by, self::SORTS, true) ? $by : 'id'; $dir = strtolower((string)Request::query('dir', 'desc')) === 'asc' ? 'ASC' : 'DESC';
        $offset = Request::queryInt('offset', 0, 0, 10000000);
        [$where, $bind] = self::filter(is_string($action) ? $action : '', (string)Request::query('q', ''));
        $db = Database::getInstance(); $t = '`' . $db->t('audit_log') . '`';
        $total = (int)($db->fetchOne("SELECT COUNT(*) c FROM $t" . ($where ? ' WHERE ' . implode(' AND ', $where) : ''), $bind)['c'] ?? 0);
        if ($before > 0) { $where[] = 'id < :b'; $bind['b'] = $before; }
        $rows = $db->fetchAll("SELECT id, created_at, username, action, ip, detail FROM $t" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY `$by` $dir, id DESC LIMIT :l OFFSET :o", $bind + ['l' => $limit, 'o' => $offset]);
        Response::success('Audit log', ['rows' => $rows, 'total' => $total, 'next_before_id' => count($rows) === $limit ? (int)end($rows)['id'] : null, 'next_offset' => $offset + count($rows) < $total ? $offset + count($rows) : null]);
    }

    private const SORTS = ['id', 'created_at', 'username', 'action'];

    /** WHERE parts for an action and a search text (action, user, detail). @return array{0:list<string>,1:array<string,mixed>} */
    public static function filter(string $action, string $text): array
    {
        $w = []; $b = [];
        if (preg_match('/^[a-z0-9_]{1,40}$/D', $action)) { $w[] = 'action = :a'; $b['a'] = $action; }
        $text = trim($text); if ($text !== '') { $w[] = '(action LIKE :t1 OR username LIKE :t2 OR detail LIKE :t3)'; $b['t1'] = $b['t2'] = $b['t3'] = Validator::like(mb_substr($text, 0, 200)); }
        return [$w, $b];
    }
}
