<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** Hosting accounts (administrators only): list, add or edit, test, delete, tie a site, and what a site's host says. The token is never in an answer. */
final class HostingController
{
    private function user(): array { return Auth::user() ?? []; }

    public function index(array $params): never { Response::success('Hosting', ['accounts' => HostingAccounts::list()]); }

    public function save(array $params): never
    {
        $in = Request::json(); $id = isset($in['id']) && $in['id'] !== '' ? Validator::id($in['id']) : null;
        $r = HostingAccounts::save($in, $id, $this->user()); Response::success($id === null ? 'Account added' : 'Account saved', $r);
    }

    public function test(array $params): never { Response::success('Tested', HostingStatus::test(Validator::id($params['id'] ?? null))); }

    public function delete(array $params): never { HostingAccounts::delete(Validator::id($params['id'] ?? null), $this->user()); Response::success('Account deleted', []); }

    public function link(array $params): never
    {
        $in = Request::json(); $acc = isset($in['account_id']) && $in['account_id'] !== null && $in['account_id'] !== '' ? Validator::id($in['account_id']) : null;
        HostingAccounts::link(Validator::id($params['id'] ?? null), $acc, $this->user()); Response::success($acc === null ? 'Untied' : 'Tied', []);
    }

    public function find(array $params): never
    {
        $in = Request::json(); $apply = ($in['apply'] ?? false) === true;
        $r = HostingStatus::find(Validator::id($params['id'] ?? null), $apply, $this->user()); Response::success($apply ? ($r['tied'] . ' site' . ($r['tied'] === 1 ? '' : 's') . ' tied') : 'Sites found', $r);
    }

    /** Adds the chosen websites found on the account as sites. */
    public function discoverAdd(array $params): never
    {
        $in = Request::json(); $d = is_array($in['domains'] ?? null) ? array_values(array_filter($in['domains'], 'is_string')) : []; if (!$d) { Validator::fail('domains', 'choose at least one domain'); }
        $r = HostingDiscover::add(Validator::id($params['id'] ?? null), $d, $this->user()); Response::success($r['added'] . ' site' . ($r['added'] === 1 ? '' : 's') . ' added and tied', $r);
    }

    /** Runs a host action; a refusal from it reaches the owner as its own message and status, not as an internal error. */
    private static function guard(callable $f): mixed
    {
        try { return $f(); } catch (JobFailedException $e) { Response::error($e->getMessage(), $e->httpStatus >= 400 && $e->httpStatus < 600 ? $e->httpStatus : 502); }
    }

    public function sshCreate(array $params): never
    {
        $in = Request::json(); $r = self::guard(fn () => SshHost::create((string)($in['name'] ?? ''), (string)($in['host'] ?? ''), (int)($in['port'] ?? 22), (string)($in['username'] ?? 'sitewright'), $this->user()));
        Response::success('Server added. Add the key line to the server, then confirm its host key.', $r);
    }

    public function siteContainer(array $params): never { $in = Request::json(); $n = $in['names'] ?? []; self::guard(fn () => SshHost::setContainers(Validator::id($params['id'] ?? null), is_array($n) ? $n : [], $this->user())); Response::success('Saved', []); }

    public function siteServices(array $params): never { $in = Request::json(); $n = $in['names'] ?? []; self::guard(fn () => SshHost::setServices(Validator::id($params['id'] ?? null), is_array($n) ? $n : [], $this->user())); Response::success('Saved', []); }

    public function sshLogs(array $params): never { $in = Request::json(); Response::success('Container log', self::guard(fn () => SshHost::logs(Validator::id($params['id'] ?? null), (string)($in['container'] ?? '')))); }

    public function sshDiscover(array $params): never { $in = Request::json(); Response::success('Scan', self::guard(fn () => SshHost::discover(Validator::id($params['id'] ?? null), array_map('strval', (array)($in['checks'] ?? []))))); }

    public function sshRenew(array $params): never { Response::success('A new key was made. Run the new command on the server.', self::guard(fn () => SshHost::renew(Validator::id($params['id'] ?? null), $this->user()))); }

    public function sshCertKey(array $params): never { Response::success('The certificate key was made. Run the command on the server.', self::guard(fn () => SshHost::certKey(Validator::id($params['id'] ?? null), $this->user()))); }

    public function sshCertCheck(array $params): never { $r = self::guard(fn () => SshHost::certCheck(Validator::id($params['id'] ?? null))); Response::success($r['note'], $r); }

    /** Silences (or brings back) the named containers, databases and PHP units of a server on the dashboard and in the host alerts. */
    public function sshSilence(array $params): never
    {
        $id = Validator::id($params['id'] ?? null); $in = Request::json(); $on = ($in['on'] ?? true) !== false;
        self::guard(fn () => SshHost::silence($id, is_array($in['names'] ?? null) ? $in['names'] : [], $on));
        Audit::log($on ? 'host_silenced' : 'host_unsilenced', null, '', 'server #' . $id . ': ' . implode(', ', array_slice(array_map('strval', (array)$in['names']), 0, 10)));
        Response::success($on ? 'Silenced. Sitewright will not list or alert about these again.' : 'Alerting again.', []);
    }

    public function sshScan(array $params): never { Response::success('Host key', self::guard(fn () => SshHost::scan(Validator::id($params['id'] ?? null)))); }

    public function sshPin(array $params): never { $in = Request::json(); self::guard(fn () => SshHost::pin(Validator::id($params['id'] ?? null), (string)($in['fingerprint'] ?? ''), $this->user())); Response::success('Host key pinned', []); }

    public function pluginCheck(array $params): never { Response::success('Plugin on the host', self::guard(fn () => HostingPlugin::check(Validator::id($params['id'] ?? null)))); }

    public function pluginInstall(array $params): never { $r = self::guard(fn () => HostingPlugin::install(Validator::id($params['id'] ?? null), $this->user())); Response::success($r['message'], $r); }

    public function pluginRemove(array $params): never { $r = self::guard(fn () => HostingPlugin::remove(Validator::id($params['id'] ?? null), $this->user())); Response::success($r['message'], $r); }

    public function status(array $params): never { Response::success('Hosting', HostingStatus::forSite(Validator::id($params['id'] ?? null))); }

    public function fileView(array $params): never { Response::success('File', HostedFiles::view(Validator::id($params['id'] ?? null), (string)($params['name'] ?? ''))); }

    public function fileSave(array $params): never
    {
        $in = Request::json(); $r = HostedFiles::save(Validator::id($params['id'] ?? null), (string)($params['name'] ?? ''), (string)($in['content'] ?? ''), array_key_exists('expect', $in) ? ($in['expect'] === null ? null : (string)$in['expect']) : null, $this->user());
        Response::success($r['message'], $r);
    }

    public function fileUndo(array $params): never { Response::success('Undone', ['message' => HostedFiles::undo(Validator::id($params['id'] ?? null), (string)($params['name'] ?? ''), $this->user())]); }

    public function facts(array $params): never { Response::success('Host information', ['facts' => HostingFacts::saved(Validator::id($params['id'] ?? null))]); }

    public function factRead(array $params): never { Response::success('Read from the host', HostingFacts::read(Validator::id($params['id'] ?? null), (string)($params['kind'] ?? ''))); }

    public function rawView(array $params): never
    {
        $id = Validator::id($params['id'] ?? null); $kind = (string)($params['kind'] ?? ''); $raw = in_array($kind, ['errors', 'logs'], true) ? HostingRaw::get($id, $kind) : null;
        if ($raw === null) { Response::error('No copy has been read yet. Read the log first.', 404); }
        $q = mb_substr((string)Request::query('q', ''), 0, 100); $limit = Request::queryInt('limit', 100, 1, 200); $off = Request::queryInt('offset', 0, 0, 100000);
        $v = $kind === 'logs' ? HostingLogs::view($raw['text'], mb_substr((string)Request::query('status', ''), 0, 3), $q, Request::query('bots', '') === '1', $limit, $off) : HostingErrors::view($raw['text'], mb_substr((string)Request::query('level', ''), 0, 20), $q, $limit, $off);
        Response::success('Log', $v + ['taken_at' => $raw['taken_at'], 'bytes' => $raw['bytes']]);
    }

    public function rawDownload(array $params): never
    {
        $id = Validator::id($params['id'] ?? null); $kind = (string)($params['kind'] ?? ''); $raw = in_array($kind, ['errors', 'logs'], true) ? HostingRaw::get($id, $kind) : null;
        if ($raw === null) { Response::error('No copy has been read yet. Read the log first.', 404); }
        $u = $this->user(); Audit::log('hosting_raw_download', isset($u['id']) ? (int)$u['id'] : null, (string)($u['username'] ?? ''), 'site #' . $id . ', ' . $kind);
        Response::raw($raw['text'], 'text/plain; charset=utf-8', ['Content-Disposition' => 'attachment; filename="' . ($kind === 'logs' ? 'access-log' : 'php-errors') . '-site' . $id . '-' . gmdate('Y-m-d', strtotime($raw['taken_at'] . ' UTC')) . '.txt"', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function certStatus(array $params): never { Response::success('Certificate', HostingCerts::status(Validator::id($params['id'] ?? null))); }

    public function certImport(array $params): never { $in = Request::json(); $r = HostingCerts::import(Validator::id($params['id'] ?? null), Validator::id($in['dns_provider_id'] ?? null), $this->user()); Response::success($r['message'], $r); }

    public function certPush(array $params): never
    {
        $st = HostingCerts::status(Validator::id($params['id'] ?? null)); $c = $st['certificate'] ?? Response::error('This site has no certificate in Sitewright yet.', 409);
        Response::success('Installed', ['message' => HostingCerts::install((int)$c['id'], $this->user())]);
    }
}
