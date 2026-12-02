<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * A client for a host's MCP service (Model Context Protocol over HTTPS, JSON-RPC 2.0), as offered by Spaceship shared hosting with an access token.
 * Flow per MCP's streamable HTTP transport: initialize (keep the session id header), notify "initialized", then requests such as tools/list.
 * The answer may be plain JSON or a server-sent event stream; both are read. The token is sent as a bearer token and never appears in a message.
 */
final class McpClient
{
    private ?string $session = null; private int $n = 0; private bool $ready = false;

    private function __construct(private readonly string $url, private readonly int $port, private readonly string $token) {}

    /** @param array<string,mixed> $account a row with id, endpoint, port */
    public static function forAccount(array $account): self
    {
        return new self((string)$account['endpoint'], (int)$account['port'], HostingAccounts::token((int)$account['id']));
    }

    /** @return array{status:int,headers:array<string,string>,body:string} */
    private function post(array $msg): array
    {
        $h = ['Authorization: Bearer ' . $this->token, 'Content-Type: application/json', 'Accept: application/json, text/event-stream', 'MCP-Protocol-Version: 2025-03-26'];
        if ($this->session !== null) { $h[] = 'Mcp-Session-Id: ' . $this->session; }
        try { $res = SafeHttpClient::default()->withPorts([$this->port])->request('POST', $this->url, ['headers' => $h, 'body' => (string)json_encode($msg), 'follow' => false, 'max_bytes' => 4194304, 'timeout' => 30]); }
        catch (\Throwable $e) { throw new CpanelException('Could not reach the host: ' . str_replace($this->token, '***', mb_substr($e->getMessage(), 0, 140))); }
        $s = (int)$res['status'];
        if ($s === 401 || $s === 403) {
            $said = self::decode((string)$res['body']); $m = is_array($said) && isset($said['error']['message']) ? ' It said: "' . str_replace($this->token, '***', mb_substr((string)$said['error']['message'], 0, 100)) . '".' : '';
            throw new CpanelException('The host did not accept the access token (HTTP ' . $s . ').' . $m . ' It may have expired or been revoked, or it may be a kind of token this service does not take; use the token from the host\'s AI agent tokens.');
        }
        if ($s >= 300 && $s < 400) { throw new CpanelException('The host sent the request on to another address, so this is probably not the MCP address. Copy it from the host\'s AI agent setup instructions.'); }
        if ($s >= 400) { throw new CpanelException('The host answered HTTP ' . $s . '.'); }
        return ['status' => $s, 'headers' => (array)$res['headers'], 'body' => (string)$res['body']];
    }

    /** The JSON-RPC answer inside a plain JSON body or an event stream. */
    private static function decode(string $body): ?array
    {
        $j = json_decode($body, true); if (is_array($j) && (isset($j['result']) || isset($j['error']))) { return $j; }
        foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
            if (str_starts_with($line, 'data:')) { $d = json_decode(trim(substr($line, 5)), true); if (is_array($d) && (isset($d['result']) || isset($d['error']))) { return $d; } }
        }
        return null;
    }

    private function start(): void
    {
        if ($this->ready) { return; }
        $r = $this->post(['jsonrpc' => '2.0', 'id' => ++$this->n, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-03-26', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'Sitewright', 'version' => '1']]]);
        $d = self::decode($r['body']); if ($d === null || isset($d['error'])) { throw new CpanelException(isset($d['error']) ? 'The host refused to start: ' . mb_substr((string)($d['error']['message'] ?? ''), 0, 160) : 'That did not look like an MCP service (a web page or the wrong address?).'); }
        $sid = $r['headers']['mcp-session-id'] ?? null; if (is_string($sid) && $sid !== '') { $this->session = $sid; }
        $this->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']); $this->ready = true;
    }

    /** @return array<string,mixed> the "result" of one request */
    public function request(string $method, array $params = []): array
    {
        $this->start();
        $r = $this->post(['jsonrpc' => '2.0', 'id' => ++$this->n, 'method' => $method, 'params' => $params ?: new \stdClass()]);
        $d = self::decode($r['body']); if ($d === null) { throw new CpanelException('The host\'s answer could not be read.'); }
        if (isset($d['error'])) { throw new CpanelException('The host refused it: ' . str_replace($this->token, '***', mb_substr((string)($d['error']['message'] ?? 'no reason given'), 0, 160))); }
        return (array)$d['result'];
    }

    /** @return list<array{name:string,description:string}> what the host lets an agent do */
    public function tools(): array
    {
        $out = []; $cursor = null;
        for ($i = 0; $i < 5; $i++) {
            $r = $this->request('tools/list', $cursor !== null ? ['cursor' => $cursor] : []);
            foreach ((array)($r['tools'] ?? []) as $t) { if (is_array($t) && is_string($t['name'] ?? null)) { $out[] = ['name' => mb_substr($t['name'], 0, 80), 'description' => mb_substr((string)($t['description'] ?? ''), 0, 300)]; } }
            $cursor = is_string($r['nextCursor'] ?? null) ? $r['nextCursor'] : null; if ($cursor === null || count($out) >= 200) { break; }
        }
        return array_slice($out, 0, 200);
    }
}
