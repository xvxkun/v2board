<?php

namespace {
    $NOWHERE_TEST_ENV = [
        'NOWHERE_SUBSCRIPTION_ENABLED' => 'true',
        'NOWHERE_SUBSCRIPTION_NODE_IDS' => '48, 46, 48, 0, invalid',
        'NOWHERE_SUBSCRIPTION_TEST_USER_IDS' => '2, 7, 2',
        'NOWHERE_USER_PORT_BASE' => '32400',
        'NOWHERE_USER_KEY_SECRET_FILE' => '/test/secret',
        'NOWHERE_USER_KEY_CONTEXT' => 'xiaov2b-nowhere-v1:',
    ];

    function env($key, $default = null)
    {
        global $NOWHERE_TEST_ENV;
        return array_key_exists($key, $NOWHERE_TEST_ENV)
            ? $NOWHERE_TEST_ENV[$key]
            : $default;
    }

    function storage_path($path = '')
    {
        return '/storage/' . ltrim($path, '/');
    }

    function check($condition, $message)
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    $root = dirname(__DIR__);
    $parsedConfig = require $root . '/config/nowhere.php';
    check($parsedConfig['subscription_enabled'] === true, 'enabled flag parsing failed');
    check($parsedConfig['subscription_node_ids'] === [48, 46], 'node ID parsing failed');
    check($parsedConfig['subscription_test_user_ids'] === [2, 7], 'user ID parsing failed');
    check($parsedConfig['user_port_base'] === 32400, 'port base parsing failed');
    check($parsedConfig['user_key_context'] === 'xiaov2b-nowhere-v1:', 'key context parsing failed');
}

namespace App\Protocols {
    function config($key, $default = null)
    {
        global $NOWHERE_RUNTIME_CONFIG;
        return array_key_exists($key, $NOWHERE_RUNTIME_CONFIG)
            ? $NOWHERE_RUNTIME_CONFIG[$key]
            : $default;
    }

    $root = dirname(__DIR__);
    require $root . '/app/Protocols/General.php';
    require $root . '/app/Protocols/Nowhere.php';

    $secretFile = tempnam(sys_get_temp_dir(), 'xiaov2b-nowhere-test-');
    if ($secretFile === false) {
        throw new \RuntimeException('unable to create test secret file');
    }
    file_put_contents($secretFile, str_repeat('test-only-secret-material-', 3));

    try {
        $NOWHERE_RUNTIME_CONFIG = [
            'nowhere.user_port_base' => 32400,
            'nowhere.user_key_secret_file' => $secretFile,
            'nowhere.user_key_context' => 'xiaov2b-nowhere-v1:',
        ];
        $user = [
            'id' => 2,
            'uuid' => '11111111-2222-3333-4444-555555555555',
        ];
        $nodes = [
            [
                'protocol' => 'nowhere',
                'network' => 'mix',
                'tls' => 1,
                'host' => 'relay-one.example',
                'name' => 'Nowhere One',
                'network_settings' => [
                    'up' => 'udp',
                    'down' => 'tcp',
                    'pool' => 9,
                    'alpn' => 'now/1',
                ],
                'tls_settings' => [
                    'server_name' => 'relay-one.example',
                    'allow_insecure' => 0,
                ],
            ],
            [
                'protocol' => 'nowhere',
                'network' => 'mix',
                'tls' => 1,
                'host' => '2001:db8::1',
                'name' => 'Nowhere Two',
                'network_settings' => [
                    'up' => 'tcp',
                    'down' => 'tcp',
                    'pool' => 3,
                    'alpn' => 'now/1',
                ],
                'tls_settings' => [
                    'server_name' => 'relay-two.example',
                    'allow_insecure' => 0,
                ],
            ],
        ];

        $decoded = base64_decode((new Nowhere($user, [], $nodes))->handle(), true);
        \check($decoded !== false, 'subscription is not valid base64');
        $lines = array_values(array_filter(explode("\n", trim($decoded))));
        \check(count($lines) === 2, 'multi-node subscription count is wrong');

        $expectedKey = rtrim(strtr(base64_encode(hash_hmac(
            'sha256',
            'xiaov2b-nowhere-v1:' . strtolower($user['uuid']),
            file_get_contents($secretFile),
            true
        )), '+/', '-_'), '=');
        foreach ($lines as $line) {
            \check(strpos($line, 'nowhere://' . $expectedKey . '@') === 0, 'derived key is wrong');
            \check(strpos($line, ':32402?') !== false, 'per-user port is wrong');
            \check(strpos($line, 'alpn=now%2F1') !== false, 'ALPN is missing');
            \check(strpos($line, 'insecure') === false, 'unsafe certificate option leaked');
        }
        \check(strpos($lines[0], 'pool=') === false, 'pool must be omitted outside tcp/tcp');
        \check(strpos($lines[0], 'sni=') === false, 'matching SNI should be omitted');
        \check(strpos($lines[1], '@[2001:db8::1]:32402?') !== false, 'IPv6 authority is wrong');
        \check(strpos($lines[1], 'pool=3') !== false, 'tcp/tcp pool is missing');
        \check(strpos($lines[1], 'sni=relay-two.example') !== false, 'alternate SNI is missing');

        $unsafe = $nodes[0];
        $unsafe['tls_settings']['allow_insecure'] = 1;
        try {
            (new Nowhere($user, [], [$unsafe]))->handle();
            throw new \RuntimeException('unsafe certificate node was accepted');
        } catch (\RuntimeException $error) {
            \check(
                $error->getMessage() === 'Nowhere subscription requires strict certificate verification',
                'unexpected unsafe-certificate failure'
            );
        }

        $badNetwork = $nodes[0];
        $badNetwork['network'] = 'tcp';
        try {
            (new Nowhere($user, [], [$badNetwork]))->handle();
            throw new \RuntimeException('non-mix node was accepted');
        } catch (\RuntimeException $error) {
            \check(
                $error->getMessage() === 'Nowhere subscription node is not strict TLS/QUIC mix',
                'unexpected non-mix failure'
            );
        }
    } finally {
        @unlink($secretFile);
    }

    echo "xiaov2b nowhere behavior tests: ok\n";
}
