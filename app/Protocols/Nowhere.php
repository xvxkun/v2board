<?php

namespace App\Protocols;

class Nowhere
{
    public $flag = '__nowhere_internal__';

    private $user;
    private $servers;
    private $nowhereServers;

    public function __construct($user, array $servers, array $nowhereServers = [])
    {
        $this->user = $user;
        $this->servers = $servers;
        $this->nowhereServers = $nowhereServers;
    }

    public function handle()
    {
        if (!$this->nowhereServers) {
            throw new \RuntimeException('No eligible Nowhere subscription node is configured');
        }

        $normal = base64_decode((new General($this->user, $this->servers))->handle(), true);
        if ($normal === false) {
            throw new \RuntimeException('Unable to build the base subscription');
        }

        $payload = rtrim($normal, "\r\n");
        foreach ($this->nowhereServers as $server) {
            if ($payload !== '') {
                $payload .= "\n";
            }
            $payload .= $this->buildUri($server);
        }

        return base64_encode($payload . "\n");
    }

    private function buildUri(array $server): string
    {
        if (($server['protocol'] ?? null) !== 'nowhere'
            || ($server['network'] ?? null) !== 'mix'
            || (int)($server['tls'] ?? 0) !== 1) {
            throw new \RuntimeException('Nowhere subscription node is not strict TLS/QUIC mix');
        }

        $host = trim((string)($server['host'] ?? ''));
        $port = $this->userPort();
        if ($host === '' || $port < 1 || $port > 65535) {
            throw new \RuntimeException('Nowhere subscription endpoint is invalid');
        }

        $networkSettings = $server['network_settings'] ?? [];
        $up = strtolower((string)($networkSettings['up'] ?? 'udp'));
        $down = strtolower((string)($networkSettings['down'] ?? 'udp'));
        if (!in_array($up, ['tcp', 'udp'], true)
            || !in_array($down, ['tcp', 'udp'], true)) {
            throw new \RuntimeException('Nowhere subscription carriers are invalid');
        }

        $pool = (int)($networkSettings['pool'] ?? 0);
        if ($up !== 'tcp' || $down !== 'tcp') {
            $pool = 0;
        } elseif ($pool < 0 || $pool > 9) {
            throw new \RuntimeException('Nowhere subscription pool is invalid');
        }

        $alpn = trim((string)($networkSettings['alpn'] ?? 'now/1'));
        if ($alpn === '' || strlen($alpn) > 255) {
            throw new \RuntimeException('Nowhere subscription ALPN is invalid');
        }

        $tlsSettings = $server['tls_settings'] ?? [];
        $sni = trim((string)($tlsSettings['server_name'] ?? ''));
        if ($sni === '' || !empty($tlsSettings['allow_insecure'])) {
            throw new \RuntimeException('Nowhere subscription requires strict certificate verification');
        }

        $query = [
            'up' => $up,
            'down' => $down,
        ];
        if ($up === 'tcp' && $down === 'tcp') {
            $query['pool'] = $pool;
        }
        if (strcasecmp($sni, $host) !== 0) {
            $query['sni'] = $sni;
        }
        $query['alpn'] = $alpn;

        $authorityHost = strpos($host, ':') !== false ? "[{$host}]" : $host;
        $name = trim((string)($server['name'] ?? 'Nowhere'));
        return 'nowhere://' . rawurlencode($this->deriveUserKey())
            . '@' . $authorityHost . ':' . $port
            . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986)
            . '#' . rawurlencode($name === '' ? 'Nowhere' : $name);
    }

    private function userPort(): int
    {
        $base = (int)config('nowhere.user_port_base', 32400);
        $userId = (int)($this->user['id'] ?? 0);
        $port = $base + $userId;
        if ($base < 1024 || $userId < 1 || $port > 65535) {
            throw new \RuntimeException('Nowhere per-user port is invalid');
        }
        return $port;
    }

    private function deriveUserKey(): string
    {
        $path = (string)config('nowhere.user_key_secret_file');
        $secret = $path !== '' ? @file_get_contents($path) : false;
        $uuid = strtolower(trim((string)($this->user['uuid'] ?? '')));
        $context = (string)config('nowhere.user_key_context', 'xiaov2b-nowhere-v1:');
        if ($secret === false || strlen($secret) < 32 || $uuid === '' || $context === '') {
            throw new \RuntimeException('Nowhere per-user credential material is unavailable');
        }
        $digest = hash_hmac('sha256', $context . $uuid, $secret, true);
        return rtrim(strtr(base64_encode($digest), '+/', '-_'), '=');
    }
}
