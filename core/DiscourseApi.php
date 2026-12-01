<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** One call to a connected forum's admin API (the key never leaves this class and is never in a message). Answers are untrusted: callers clean what they keep. */
final class DiscourseApi
{
    /**
     * @param array<string,string>|null $form sent as a form for PUT, POST and DELETE
     * @return array{status:int,data:mixed} a 404 is returned (callers decide); anything else that is not a success is a JobFailedException with a sentence to show
     * @throws JobFailedException
     */
    public static function call(int $siteId, string $method, string $path, ?array $form = null, bool $allow404 = false): array
    {
        $db = Database::getInstance(); $site = $db->fetchOne('SELECT base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]); $c = Discourse::credentials($siteId);
        if (!$site || $c === null) { throw new JobFailedException('Connect the forum first (an admin API key).', 409); }
        $base = rtrim((string)$site['base_url'], '/'); $headers = ['Accept: application/json', 'Api-Key: ' . $c['key'], 'Api-Username: ' . $c['user']];
        $opts = ['headers' => $headers, 'follow' => false, 'max_bytes' => 4194304, 'timeout' => 30, 'accept' => 'application/json'];
        if ($form !== null) { $opts['headers'][] = 'Content-Type: application/x-www-form-urlencoded'; $opts['body'] = http_build_query($form); }
        try { $res = SafeHttpClient::default()->request($method, $base . $path, $opts); }
        catch (FetchException $e) { throw new JobFailedException('Could not reach the forum: ' . str_replace($c['key'], '[hidden]', $e->getMessage()), 502); }
        $s = (int)$res['status']; $data = json_decode((string)$res['body'], true);
        if ($s >= 300 && $s < 400) { throw new JobFailedException('The forum redirected the call (check the site address: http or https, www).', 502); }
        if ($s === 429) { throw new JobFailedException('The forum says too many requests; try again in a minute.', 429); }
        if ($s === 403 || $s === 401) { throw new JobFailedException($method === 'GET' ? 'The forum refused the key (it must belong to an administrator).' : 'The forum refused this change. The API key may be read-only: make a key with write access (admin, "Global" or with the permissions for this area) and connect it again.', $s); }
        if ($s === 404 && $allow404) { return ['status' => 404, 'data' => $data]; }
        if ($s === 404) { throw new JobFailedException('The forum does not have this (HTTP 404). It may be an older Discourse.', 404); }
        if ($s === 422) { $m = is_array($data) ? (is_array($data['errors'] ?? null) ? implode(' ', array_map('strval', array_slice($data['errors'], 0, 3))) : (string)($data['error'] ?? '')) : ''; throw new JobFailedException('The forum did not accept it' . ($m !== '' ? ': ' . mb_substr(strip_tags($m), 0, 200) : '.'), 422); }
        if ($s < 200 || $s >= 300) { throw new JobFailedException('The forum answered HTTP ' . $s . '.', 502); }
        return ['status' => $s, 'data' => $data];
    }
}
