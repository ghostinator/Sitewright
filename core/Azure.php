<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Azure OpenAI, used only to describe a photo (Piwigo suggestions). The photo (a gallery's medium-size copy) and the text around it are sent to the owner's own Azure resource,
 * the key goes in a header, and nothing the model says is trusted: the caller cleans and caps every field.
 */
final class Azure
{
    public static function configured(): bool
    {
        return (string)Config::get('azure.endpoint') !== '' && (string)Config::get('azure.deployment') !== '' && (string)Config::get('azure.api_key') !== '';
    }

    /**
     * One request: a system instruction, some text and (optionally) one image; the model must answer with a JSON object.
     * @return array{0:?array<string,mixed>,1:?string} the decoded object, or null and a sentence saying what to fix
     */
    public static function describe(string $system, string $text, ?string $mime = null, ?string $bytes = null): array
    {
        if (!self::configured()) { return [null, 'Azure is not set up (Settings, Integrations: endpoint, deployment name and key).']; }
        $key = (string)Config::get('azure.api_key');
        // Foundry and current Azure OpenAI resources answer the "v1" route (no dated api-version, the deployment name goes in the body); a dated version selects the older per-deployment route.
        $ver = (string)Config::get('azure.api_version'); $ep = (string)Config::get('azure.endpoint'); $base = (string)parse_url($ep, PHP_URL_SCHEME) . '://' . (string)parse_url($ep, PHP_URL_HOST);
        // only the host counts: a pasted sample address such as .../openai/v1/responses is reduced to it
        $dep = (string)Config::get('azure.deployment');
        $url = $ver === 'v1' || $ver === '' ? $base . '/openai/v1/chat/completions' : $base . '/openai/deployments/' . rawurlencode($dep) . '/chat/completions?api-version=' . rawurlencode($ver);
        $payload = ['messages' => [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $bytes === null ? $text : [['type' => 'text', 'text' => $text], ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $mime . ';base64,' . base64_encode($bytes), 'detail' => in_array((string)Config::get('piwigo_ai.detail'), ['low', 'auto', 'high'], true) ? (string)Config::get('piwigo_ai.detail') : 'high']]]],
        ], 'max_completion_tokens' => 4000, 'response_format' => ['type' => 'json_object']];
        if ($ver === 'v1' || $ver === '') { $payload = ['model' => $dep] + $payload; }
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
        try {
            $res = SafeHttpClient::default()->request('POST', $url, ['headers' => ['Content-Type: application/json', 'api-key: ' . $key], 'body' => $body, 'follow' => false, 'max_bytes' => 1048576, 'timeout' => 90, 'accept' => 'application/json']);
        } catch (FetchException $e) { return [null, 'Could not reach Azure: ' . str_replace($key, '[hidden]', $e->getMessage())]; }
        $s = (int)$res['status']; $j = json_decode((string)$res['body'], true);
        if ($s === 401 || $s === 403) { return [null, 'Azure refused the key (check the key and that it belongs to this resource).']; }
        if ($s === 404) { return [null, 'Azure does not know this deployment name or endpoint (Settings, Integrations). The deployment must be a vision-capable model such as gpt-4o.']; }
        if ($s === 429) { return [null, 'Azure says too many requests or the quota is used up; try again later.']; }
        if ($s !== 200 || !is_array($j)) {
            $m = is_array($j) && is_array($j['error'] ?? null) ? SiteProfile::clean($j['error']['message'] ?? null, 200) : null;
            return [null, 'Azure answered HTTP ' . $s . ($m !== null ? ': ' . str_replace($key, '[hidden]', $m) : '')];
        }
        $choice = $j['choices'][0] ?? [];
        if (($choice['finish_reason'] ?? '') === 'content_filter') { return [null, 'Azure\'s content filter declined this photo.']; }
        $text = is_string($choice['message']['content'] ?? null) ? trim($choice['message']['content']) : '';
        $out = $text !== '' ? json_decode($text, true) : null;
        if (!is_array($out)) { return [null, ($choice['finish_reason'] ?? '') === 'length' ? 'The model ran out of room before it answered.' : 'Azure answered, but not with the JSON asked for.']; }
        return [$out, null];
    }
}
