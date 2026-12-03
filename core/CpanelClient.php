<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * One call to a cPanel host's UAPI with an API token: GET https://HOST:PORT/execute/Module/function?params, header "Authorization: cpanel USER:TOKEN"
 * (cPanel documentation, "How to Use cPanel API Tokens"). Read only here. Errors are sentences; the token is never in them.
 */
final class CpanelClient
{
    private function __construct(private readonly string $prefix, private readonly int $port, private readonly array $auth, private readonly string $secret) {}

    private static function mask(string $secret, string $text): string { foreach (explode('|', $secret) as $p) { if (strlen($p) > 6) { $text = str_replace($p, '***', $text); } } return $text; }

    /** @param array<string,mixed> $account a row from HostingAccounts::forSite or list (id, host, port, username) */
    public static function forAccount(array $account): self
    {
        $token = HostingAccounts::token((int)$account['id']);
        if (($account['kind'] ?? 'cpanel') === 'spaceship') { $x = SpaceshipAccess::session($account); return new self($x['base'], $x['port'], ['Cookie: ' . $x['cookie']], $x['cookie'] . '|' . $token); }   // a session instead of a token header
        $port = (int)$account['port'];
        return new self('https://' . $account['host'] . ($port === 443 ? '' : ':' . $port), $port, ['Authorization: cpanel ' . $account['username'] . ':' . $token], $token);
    }

    /** @param array<string,scalar> $params @return array<string,mixed> the decoded "result" of the UAPI answer (keys status, data, errors, ...) */
    public function call(string $module, string $function, array $params = []): array { return $this->send('GET', $module, $function, $params); }

    /** A call that changes something: the parameters go in the request body (a file's content can be longer than an address allows). @param array<string,scalar> $params @return array<string,mixed> */
    public function post(string $module, string $function, array $params = []): array { return $this->send('POST', $module, $function, $params); }

    /** @param array<string,scalar> $params @return array<string,mixed> */
    private function send(string $method, string $module, string $function, array $params): array
    {
        if (preg_match('/^[A-Za-z0-9_]{1,40}$/D', $module . $function) !== 1) { throw new CpanelException('Not a valid cPanel function name.'); }
        $url = $this->prefix . '/execute/' . $module . '/' . $function . ($params && $method === 'GET' ? '?' . http_build_query($params) : '');
        $j = $this->fetch($method, $url, $method === 'POST' ? http_build_query($params) : null);
        if (!isset($j['result']) && !isset($j['status'])) { throw new CpanelException('That did not look like a cPanel answer (a login page or the wrong host?).'); }
        $r = is_array($j['result'] ?? null) ? $j['result'] : $j;
        if ((int)($r['status'] ?? 0) !== 1) { $why = is_array($r['errors'] ?? null) && $r['errors'] ? (string)reset($r['errors']) : 'no reason given'; throw new CpanelException('cPanel refused it: ' . self::mask($this->secret, mb_substr($why, 0, 160))); }
        return $r;
    }

    /** One HTTPS request to the host; the decoded JSON answer, or a sentence about what went wrong (never the token). @return array<string,mixed> */
    private function fetch(string $method, string $url, ?string $body, int $maxBytes = 4194304): array
    {
        try {
            $res = SafeHttpClient::default()->withPorts([$this->port])->request($method, $url, ['headers' => array_merge($this->auth, ['Accept: application/json', 'User-Agent: Sitewright/1 (hosting access)'], $method === 'POST' ? ['Content-Type: application/x-www-form-urlencoded'] : []), 'body' => $body, 'follow' => false, 'max_bytes' => $maxBytes, 'timeout' => $maxBytes > 4194304 ? 60 : 25]);
        } catch (\Throwable $e) {
            throw new CpanelException('Could not reach the host: ' . self::mask($this->secret, mb_substr($e->getMessage(), 0, 140)));
        }
        $s = (int)$res['status'];
        if ($s === 401 || $s === 403) { throw new CpanelException('cPanel did not accept the token. Check the user name, that the token is current and not limited to other functions, and that this server may use the API.'); }
        if ($s >= 300 && $s < 400) { $to = strtolower((string)parse_url((string)($res['headers']['location'] ?? $res['headers']['Location'] ?? ''), PHP_URL_HOST)); throw new CpanelException('The host sent the request on to ' . ($to !== '' ? mb_substr($to, 0, 80) : 'another address') . ', so this is probably a company website and not the cPanel server. Use the host name you see in your browser when you open cPanel.'); }
        $j = json_decode((string)$res['body'], true);
        if ($s >= 300 || !is_array($j)) { throw new CpanelException($s >= 300 ? 'The host answered HTTP ' . $s . '.' : 'That did not look like a cPanel answer (a login page or the wrong host?).'); }
        return $j;
    }

    /** A file's raw bytes through the control panel's download address (needs a signed-in session, so a token account is refused). @throws CpanelException */
    public function download(string $path, int $maxBytes): string
    {
        foreach ($this->auth as $h) { if (stripos($h, 'Authorization:') === 0) { throw new CpanelException('This host account uses an API token, which cPanel does not let download files (only a signed-in session can).'); } }
        try { $res = SafeHttpClient::default()->withPorts([$this->port])->request('GET', $this->prefix . '/download?skipencode=1&file=' . rawurlencode($path), ['headers' => array_merge($this->auth, ['User-Agent: Sitewright/1 (hosting access)']), 'follow' => false, 'max_bytes' => $maxBytes, 'timeout' => 60]); }
        catch (\Throwable $e) { throw new CpanelException('Could not reach the host: ' . self::mask($this->secret, mb_substr($e->getMessage(), 0, 140))); }
        if ((int)$res['status'] !== 200) { throw new CpanelException('The host would not send that file (HTTP ' . (int)$res['status'] . ').'); }
        return (string)$res['body'];
    }

    /**
     * A call to cPanel's older API 2 (for what the newer UAPI of an older cPanel lacks, such as moving a file to the trash). Only through a session (/cpsessNNN/json-api/cpanel).
     * @param array<string,scalar> $params @return array<string,mixed> the "cpanelresult"
     */
    public function api2(string $module, string $function, array $params = [], int $maxBytes = 4194304): array
    {
        if (preg_match('/^[A-Za-z0-9_]{1,40}$/D', $module . $function) !== 1) { throw new CpanelException('Not a valid cPanel function name.'); }
        $q = http_build_query(['cpanel_jsonapi_apiversion' => 2, 'cpanel_jsonapi_module' => $module, 'cpanel_jsonapi_func' => $function] + $params);
        $j = $this->fetch('GET', $this->prefix . '/json-api/cpanel?' . $q, null, $maxBytes); $r = $j['cpanelresult'] ?? null;
        if (!is_array($r)) { throw new CpanelException('That did not look like a cPanel answer (a login page or the wrong host?).'); }
        if (isset($r['error']) && is_string($r['error'])) { throw new CpanelException('cPanel refused it: ' . self::mask($this->secret, mb_substr($r['error'], 0, 160))); }
        return $r;
    }

}
