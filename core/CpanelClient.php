<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * One call to a cPanel host's UAPI with an API token: GET https://HOST:PORT/execute/Module/function?params, header "Authorization: cpanel USER:TOKEN"
 * (cPanel documentation, "How to Use cPanel API Tokens"). Read only here. Errors are sentences; the token is never in them.
 */
final class CpanelClient
{
    private function __construct(private readonly string $host, private readonly int $port, private readonly string $user, private readonly string $token) {}

    /** @param array<string,mixed> $account a row from HostingAccounts::forSite or list (id, host, port, username) */
    public static function forAccount(array $account): self
    {
        return new self((string)$account['host'], (int)$account['port'], (string)$account['username'], HostingAccounts::token((int)$account['id']));
    }

    /** @param array<string,scalar> $params @return array<string,mixed> the decoded "result" of the UAPI answer (keys status, data, errors, ...) */
    public function call(string $module, string $function, array $params = []): array
    {
        if (preg_match('/^[A-Za-z0-9_]{1,40}$/D', $module . $function) !== 1) { throw new CpanelException('Not a valid cPanel function name.'); }
        $url = 'https://' . $this->host . ($this->port === 443 ? '' : ':' . $this->port) . '/execute/' . $module . '/' . $function . ($params ? '?' . http_build_query($params) : '');
        try {
            $res = SafeHttpClient::default()->withPorts([$this->port])->request('GET', $url, ['headers' => ['Authorization: cpanel ' . $this->user . ':' . $this->token, 'Accept: application/json'], 'follow' => false, 'max_bytes' => 4194304, 'timeout' => 25]);
        } catch (\Throwable $e) {
            throw new CpanelException('Could not reach the host: ' . str_replace($this->token, '***', mb_substr($e->getMessage(), 0, 140)));
        }
        $s = (int)$res['status'];
        if ($s === 401 || $s === 403) { throw new CpanelException('cPanel did not accept the token. Check the user name, that the token is current and not limited to other functions, and that this server may use the API.'); }
        if ($s >= 300 && $s < 400) { $to = strtolower((string)parse_url((string)($res['headers']['location'] ?? $res['headers']['Location'] ?? ''), PHP_URL_HOST)); throw new CpanelException('The host sent the request on to ' . ($to !== '' ? mb_substr($to, 0, 80) : 'another address') . ', so this is probably a company website and not the cPanel server. Use the host name you see in your browser when you open cPanel.'); }
        $j = json_decode((string)$res['body'], true);
        if ($s >= 300 || !is_array($j) || !isset($j['result']) && !isset($j['status'])) { throw new CpanelException($s >= 300 ? 'The host answered HTTP ' . $s . '.' : 'That did not look like a cPanel answer (a login page or the wrong host?).'); }
        $r = is_array($j['result'] ?? null) ? $j['result'] : $j;
        if ((int)($r['status'] ?? 0) !== 1) { $why = is_array($r['errors'] ?? null) && $r['errors'] ? (string)reset($r['errors']) : 'no reason given'; throw new CpanelException('cPanel refused it: ' . str_replace($this->token, '***', mb_substr($why, 0, 160))); }
        return $r;
    }
}
