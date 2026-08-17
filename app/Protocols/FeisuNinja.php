<?php

namespace App\Protocols;

class FeisuNinja
{
    private const USER_KEY_CONTEXT = "FS-NINJA-USER-V1\0";

    public $flag = '__fsninja_internal__';

    private $servers;
    private $server;
    private $user;

    public function __construct($user, array $servers, array $server = [])
    {
        $this->user = $user;
        $this->servers = $servers;
        $this->server = $server;
    }

    public function handle()
    {
        $normal = base64_decode((new General($this->user, $this->servers))->handle(), true);
        if ($normal === false) {
            throw new \RuntimeException('Unable to build the base subscription');
        }

        $uri = $this->buildUri();
        $payload = rtrim($normal, "\r\n");
        if ($payload !== '') {
            $payload .= "\n";
        }
        $payload .= $uri . "\n";
        return base64_encode($payload);
    }

    private function buildUri(): string
    {
        $server = $this->server;
        if (($server['protocol'] ?? null) !== 'fsninja'
            || ($server['network'] ?? null) !== 'ws'
            || (int)($server['tls'] ?? 0) !== 1) {
            throw new \RuntimeException('FS-Ninja subscription node is not strict WSS');
        }

        $host = trim((string)($server['host'] ?? ''));
        $port = (int)($server['port'] ?? $server['server_port'] ?? 0);
        $settings = $server['network_settings'] ?? [];
        $path = (string)($settings['path'] ?? '');
        if ($host === '' || $port < 1 || $port > 65535
            || strlen($path) < 8 || strlen($path) > 256 || $path[0] !== '/') {
            throw new \RuntimeException('FS-Ninja subscription endpoint is invalid');
        }

        $uuid = strtolower((string)$this->user['uuid']);
        $userId = 'u' . substr(hash('sha256', $uuid), 0, 16);
        $userKey = $this->deriveUserKey($uuid);
        $tlsSettings = $server['tls_settings'] ?? [];
        $sni = trim((string)($tlsSettings['server_name'] ?? $host));
        $wsHost = trim((string)($settings['headers']['Host'] ?? $host));
        $name = (string)($server['name'] ?? 'FS-Ninja');

        $query = http_build_query([
            'v' => '1',
            'security' => 'tls',
            'path' => $path,
            'sni' => $sni,
            'host' => $wsHost,
            'padding-min' => '128',
            'padding-max' => '512',
            'connect-timeout' => '15',
        ], '', '&', PHP_QUERY_RFC3986);

        return 'fsninja://' . rawurlencode($userId) . ':' . rawurlencode($userKey)
            . '@' . $host . ':' . $port . '?' . $query . '#' . rawurlencode($name);
    }

    private function deriveUserKey(string $uuid): string
    {
        $path = (string)config('fsninja.user_key_secret_file');
        $encoded = $path !== '' ? @file_get_contents($path) : false;
        if ($encoded === false) {
            throw new \RuntimeException('FS-Ninja subscription secret is unavailable');
        }
        $encoded = trim($encoded);
        $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
        $secret = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($secret === false || strlen($secret) !== 32) {
            throw new \RuntimeException('FS-Ninja subscription secret is invalid');
        }
        $key = hash_hmac('sha256', self::USER_KEY_CONTEXT . $uuid, $secret, true);
        return rtrim(strtr(base64_encode($key), '+/', '-_'), '=');
    }
}
