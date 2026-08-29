<?php

namespace App\Http\Controllers\V1\Admin\Server;

use App\Http\Controllers\Controller;
use App\Models\ServerV2node;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use ParagonIE_Sodium_Compat as SodiumCompat;
use App\Utils\Helper;

class V2nodeController extends Controller
{
    public function save(Request $request)
    {
        $params = $request->validate([
            'group_id' => 'required',
            'route_id' => 'nullable|array',
            'name' => 'required',
            'parent_id' => 'nullable|integer',
            'host' => 'required',
            'listen_ip' => 'nullable',
            'port' => 'required',
            'server_port' => 'required',
            'protocol' => 'required|in:shadowsocks,vmess,vless,trojan,tuic,hysteria2,anytls,mieru,naive,mx,nowhere,sudoku',
            'tls' => 'required|in:0,1,2',
            'tls_settings' => 'nullable|array',
            'flow' => 'nullable|in:xtls-rprx-vision',
            'network' => 'required|in:tcp,udp,ws,grpc,http,httpupgrade,xhttp,mc1,mundordp,mix',
            'network_settings' => 'nullable|array',
            'trusted_x_forwarded_for' => 'nullable|array',
            'encryption' => 'nullable',
            'encryption_settings' => 'nullable|array',
            'disable_sni' => 'required|in:0,1',
            'udp_relay_mode' => 'nullable',
            'zero_rtt_handshake' => 'required|in:0,1',
            'congestion_control' => 'nullable',
            'cipher' => 'nullable',
            'up_mbps' => 'nullable|numeric',
            'down_mbps' => 'nullable|numeric',
            'obfs' => 'nullable',
            'obfs_password' => 'nullable',
            'padding_scheme' => 'nullable',
            'tags' => 'nullable|array',
            'rate' => 'required',
            'show' => 'nullable|in:0,1',
            'sort' => 'nullable'
        ]);
        if ($params['protocol'] == 'anytls' && $params['tls'] === 0) {
            $params['tls'] = 1;
        }
        if (in_array($params['protocol'], ['hysteria2', 'trojan', 'tuic', 'naive'])) {
            $params['tls'] = 1;
        }
        if ($params['protocol'] === 'mieru') {
            if (!in_array($params['network'], ['tcp', 'udp'], true)) {
                throw ValidationException::withMessages([
                    'network' => 'Mieru 传输协议只能是 TCP 或 UDP',
                ]);
            }

            $networkSettings = array_merge([
                'mtu' => 1400,
                'multiplexing' => 'MULTIPLEXING_LOW',
                'handshake_mode' => 'HANDSHAKE_STANDARD',
                'udp' => true,
            ], $params['network_settings'] ?? []);

            $networkSettings['mtu'] = (int)$networkSettings['mtu'];
            if ($networkSettings['mtu'] < 1280 || $networkSettings['mtu'] > 1400) {
                throw ValidationException::withMessages([
                    'network_settings.mtu' => 'Mieru MTU 必须在 1280 到 1400 之间',
                ]);
            }

            $multiplexing = [
                'MULTIPLEXING_OFF',
                'MULTIPLEXING_LOW',
                'MULTIPLEXING_MIDDLE',
                'MULTIPLEXING_HIGH',
            ];
            if (!in_array($networkSettings['multiplexing'], $multiplexing, true)) {
                throw ValidationException::withMessages([
                    'network_settings.multiplexing' => 'Mieru 多路复用设置无效',
                ]);
            }

            $handshakeModes = ['HANDSHAKE_STANDARD', 'HANDSHAKE_NO_WAIT'];
            if (!in_array($networkSettings['handshake_mode'], $handshakeModes, true)) {
                throw ValidationException::withMessages([
                    'network_settings.handshake_mode' => 'Mieru 握手模式无效',
                ]);
            }

            $networkSettings['udp'] = filter_var(
                $networkSettings['udp'],
                FILTER_VALIDATE_BOOLEAN
            );
            $params['network_settings'] = $networkSettings;
            $params['tls'] = 0;
            $params['tls_settings'] = null;
            $params['flow'] = null;
            $params['encryption'] = null;
            $params['encryption_settings'] = null;
        } elseif ($params['protocol'] === 'naive') {
            if ($params['network'] !== 'tcp') {
                throw ValidationException::withMessages([
                    'network' => 'NaiveProxy 试点仅允许 HTTP/2 over TCP',
                ]);
            }

            $tlsSettings = $params['tls_settings'] ?? [];
            if (empty($tlsSettings['server_name'])) {
                throw ValidationException::withMessages([
                    'tls_settings.server_name' => 'NaiveProxy 必须配置受信任证书对应的 SNI',
                ]);
            }
            $tlsSettings['allow_insecure'] = 0;

            $networkSettings = array_merge([
                'insecure_concurrency' => 0,
                'udp_over_tcp' => false,
            ], $params['network_settings'] ?? []);
            $networkSettings['insecure_concurrency'] = (int)$networkSettings['insecure_concurrency'];
            if ($networkSettings['insecure_concurrency'] < 0 || $networkSettings['insecure_concurrency'] > 16) {
                throw ValidationException::withMessages([
                    'network_settings.insecure_concurrency' => 'NaiveProxy 并发隧道数必须在 0 到 16 之间',
                ]);
            }
            $networkSettings['udp_over_tcp'] = filter_var(
                $networkSettings['udp_over_tcp'],
                FILTER_VALIDATE_BOOLEAN
            );

            $params['tls'] = 1;
            $params['tls_settings'] = $tlsSettings;
            $params['network_settings'] = $networkSettings;
            $params['flow'] = null;
            $params['encryption'] = null;
            $params['encryption_settings'] = null;
        } elseif ($params['protocol'] === 'sudoku') {
            if ($params['network'] !== 'tcp') {
                throw ValidationException::withMessages([
                    'network' => 'Sudoku 仅支持 TCP（UDP 通过 UoT 承载）',
                ]);
            }
            foreach (['port', 'server_port'] as $portField) {
                $port = filter_var($params[$portField], FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 1, 'max_range' => 65535],
                ]);
                if ($port === false) {
                    throw ValidationException::withMessages([
                        $portField => 'Sudoku 仅支持 1 到 65535 的单端口',
                    ]);
                }
                $params[$portField] = $port;
            }

            $networkSettings = array_merge([
                'server_key' => '',
                'client_key' => '',
                'aead' => 'chacha20-poly1305',
                'padding_min' => 5,
                'padding_max' => 15,
                'ascii' => 'prefer_entropy',
                'custom_table' => '',
                'custom_tables' => [],
                'enable_pure_downlink' => true,
                'multiplex' => 'off',
                'fallback_address' => '127.0.0.1:80',
                'suspicious_action' => 'fallback',
                'httpmask' => [],
            ], $params['network_settings'] ?? []);

            $networkSettings['server_key'] = strtolower(trim((string)$networkSettings['server_key']));
            $networkSettings['client_key'] = strtolower(trim((string)$networkSettings['client_key']));
            if (!preg_match('/^[0-9a-f]{64}$/', $networkSettings['server_key'])) {
                throw ValidationException::withMessages([
                    'network_settings.server_key' => 'Sudoku 服务端密钥必须是 64 位十六进制 Master Public Key',
                ]);
            }
            if (!preg_match('/^[0-9a-f]{128}$/', $networkSettings['client_key'])) {
                throw ValidationException::withMessages([
                    'network_settings.client_key' => 'Sudoku 客户端密钥必须是 128 位十六进制 Available Private Key',
                ]);
            }

            if (!in_array($networkSettings['aead'], [
                'chacha20-poly1305',
                'aes-128-gcm',
                'none',
            ], true)) {
                throw ValidationException::withMessages([
                    'network_settings.aead' => 'Sudoku AEAD 设置无效',
                ]);
            }

            $networkSettings['padding_min'] = (int)$networkSettings['padding_min'];
            $networkSettings['padding_max'] = (int)$networkSettings['padding_max'];
            if ($networkSettings['padding_min'] < 0
                || $networkSettings['padding_max'] > 100
                || $networkSettings['padding_max'] < $networkSettings['padding_min']) {
                throw ValidationException::withMessages([
                    'network_settings.padding_max' => 'Sudoku 填充率必须在 0 到 100 之间，且最大值不得小于最小值',
                ]);
            }

            if (!in_array($networkSettings['ascii'], [
                'prefer_entropy',
                'prefer_ascii',
                'up_ascii_down_entropy',
                'up_entropy_down_ascii',
            ], true)) {
                throw ValidationException::withMessages([
                    'network_settings.ascii' => 'Sudoku 字节布局模式无效',
                ]);
            }

            $validateTable = function ($pattern, $field) {
                $pattern = strtolower(str_replace(' ', '', trim((string)$pattern)));
                if ($pattern === '') return '';
                if (!preg_match('/^[xpv]{8}$/', $pattern)
                    || substr_count($pattern, 'x') !== 2
                    || substr_count($pattern, 'p') !== 2
                    || substr_count($pattern, 'v') !== 4) {
                    throw ValidationException::withMessages([
                        $field => 'Sudoku 自定义表必须恰好包含 2 个 x、2 个 p、4 个 v',
                    ]);
                }
                return $pattern;
            };
            $networkSettings['custom_table'] = $validateTable(
                $networkSettings['custom_table'],
                'network_settings.custom_table'
            );
            if (!is_array($networkSettings['custom_tables'])) {
                throw ValidationException::withMessages([
                    'network_settings.custom_tables' => 'Sudoku 多表配置必须是数组',
                ]);
            }
            $networkSettings['custom_tables'] = array_values(array_filter(
                array_map(function ($pattern) use ($validateTable) {
                    return $validateTable($pattern, 'network_settings.custom_tables');
                }, $networkSettings['custom_tables']),
                function ($pattern) {
                    return $pattern !== '';
                }
            ));
            if (!empty($networkSettings['custom_tables'])) {
                $networkSettings['custom_table'] = '';
            }

            $normalizeBoolean = function ($value, $field) {
                $normalized = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($normalized === null) {
                    throw ValidationException::withMessages([
                        $field => '布尔值格式无效',
                    ]);
                }
                return $normalized;
            };
            $networkSettings['enable_pure_downlink'] = $normalizeBoolean(
                $networkSettings['enable_pure_downlink'],
                'network_settings.enable_pure_downlink'
            );
            if (!in_array($networkSettings['multiplex'], ['off', 'auto', 'on'], true)) {
                throw ValidationException::withMessages([
                    'network_settings.multiplex' => 'Sudoku Multiplex 只能是 off、auto 或 on',
                ]);
            }

            if (!in_array($networkSettings['suspicious_action'], ['fallback', 'silent'], true)) {
                throw ValidationException::withMessages([
                    'network_settings.suspicious_action' => 'Sudoku 可疑流量动作只能是 fallback 或 silent',
                ]);
            }
            $networkSettings['fallback_address'] = trim((string)$networkSettings['fallback_address']);
            if ($networkSettings['suspicious_action'] === 'fallback') {
                if (!preg_match(
                    '/^(?:\[[0-9a-fA-F:.]+\]|[A-Za-z0-9.-]+):([0-9]{1,5})$/',
                    $networkSettings['fallback_address'],
                    $fallbackMatch
                ) || (int)$fallbackMatch[1] < 1 || (int)$fallbackMatch[1] > 65535) {
                    throw ValidationException::withMessages([
                        'network_settings.fallback_address' => 'Sudoku 回落地址必须是有效的 host:port',
                    ]);
                }
            } else {
                $networkSettings['fallback_address'] = '';
            }

            if (!is_array($networkSettings['httpmask'])) {
                throw ValidationException::withMessages([
                    'network_settings.httpmask' => 'Sudoku HTTPMask 配置必须是对象',
                ]);
            }
            $httpmask = array_merge([
                'disable' => false,
                'mode' => 'auto',
                'tls' => false,
                'host' => '',
                'path_root' => '',
            ], $networkSettings['httpmask']);
            $httpmask['disable'] = $normalizeBoolean(
                $httpmask['disable'],
                'network_settings.httpmask.disable'
            );
            $httpmask['tls'] = $normalizeBoolean(
                $httpmask['tls'],
                'network_settings.httpmask.tls'
            );
            if (!in_array($httpmask['mode'], ['legacy', 'stream', 'poll', 'auto', 'ws'], true)) {
                throw ValidationException::withMessages([
                    'network_settings.httpmask.mode' => 'Sudoku HTTPMask 模式无效',
                ]);
            }
            $httpmask['host'] = trim((string)$httpmask['host']);
            if (strlen($httpmask['host']) > 255 || preg_match('/[\x00-\x20\x7f]/', $httpmask['host'])) {
                throw ValidationException::withMessages([
                    'network_settings.httpmask.host' => 'Sudoku HTTPMask Host 格式无效',
                ]);
            }
            $httpmask['path_root'] = trim((string)$httpmask['path_root'], " \t\n\r\0\x0B/");
            if (!preg_match('/^[A-Za-z0-9._~-]{0,128}$/', $httpmask['path_root'])) {
                throw ValidationException::withMessages([
                    'network_settings.httpmask.path_root' => 'Sudoku HTTPMask 路径必须是单层安全路径名',
                ]);
            }
            if ($httpmask['mode'] === 'ws') {
                $networkSettings['multiplex'] = 'off';
            }
            $networkSettings['httpmask'] = $httpmask;

            $params['network_settings'] = [
                'server_key' => $networkSettings['server_key'],
                'client_key' => $networkSettings['client_key'],
                'aead' => $networkSettings['aead'],
                'padding_min' => $networkSettings['padding_min'],
                'padding_max' => $networkSettings['padding_max'],
                'ascii' => $networkSettings['ascii'],
                'custom_table' => $networkSettings['custom_table'],
                'custom_tables' => $networkSettings['custom_tables'],
                'enable_pure_downlink' => $networkSettings['enable_pure_downlink'],
                'multiplex' => $networkSettings['multiplex'],
                'fallback_address' => $networkSettings['fallback_address'],
                'suspicious_action' => $networkSettings['suspicious_action'],
                'httpmask' => $networkSettings['httpmask'],
            ];
            $params['tls'] = 0;
            $params['tls_settings'] = null;
            $params['flow'] = null;
            $params['encryption'] = null;
            $params['encryption_settings'] = null;
            $params['disable_sni'] = 0;
        } elseif ($params['protocol'] === 'nowhere') {
            if ($params['network'] !== 'mix') {
                throw ValidationException::withMessages([
                    'network' => 'Nowhere 必须使用同端口 TLS/QUIC 混合监听',
                ]);
            }

            $networkSettings = array_merge([
                'up' => 'udp',
                'down' => 'udp',
                'pool' => 0,
                'alpn' => 'now/1',
            ], $params['network_settings'] ?? []);
            foreach (['up', 'down'] as $direction) {
                if (!in_array($networkSettings[$direction], ['tcp', 'udp'], true)) {
                    throw ValidationException::withMessages([
                        "network_settings.{$direction}" => "Nowhere {$direction} 只能是 tcp 或 udp",
                    ]);
                }
            }

            $networkSettings['pool'] = (int)$networkSettings['pool'];
            $supportsPool = $networkSettings['up'] === 'tcp'
                && $networkSettings['down'] === 'tcp';
            if (!$supportsPool) {
                $networkSettings['pool'] = 0;
            } elseif ($networkSettings['pool'] < 0 || $networkSettings['pool'] > 9) {
                throw ValidationException::withMessages([
                    'network_settings.pool' => 'Nowhere TCP 连接池必须在 0 到 9 之间',
                ]);
            }

            $networkSettings['alpn'] = trim((string)$networkSettings['alpn']);
            if ($networkSettings['alpn'] === '' || strlen($networkSettings['alpn']) > 255) {
                throw ValidationException::withMessages([
                    'network_settings.alpn' => 'Nowhere ALPN 必须为 1 到 255 字节',
                ]);
            }

            $tlsSettings = $params['tls_settings'] ?? [];
            if (empty($tlsSettings['server_name'])) {
                throw ValidationException::withMessages([
                    'tls_settings.server_name' => 'Nowhere 必须配置受信任证书对应的 SNI',
                ]);
            }
            $tlsSettings['allow_insecure'] = 0;

            $params['tls'] = 1;
            $params['tls_settings'] = $tlsSettings;
            $params['network_settings'] = [
                'up' => $networkSettings['up'],
                'down' => $networkSettings['down'],
                'pool' => $networkSettings['pool'],
                'alpn' => $networkSettings['alpn'],
            ];
            $params['flow'] = null;
            $params['encryption'] = null;
            $params['encryption_settings'] = null;
            $params['disable_sni'] = 0;
        } elseif ($params['network'] === 'udp') {
            throw ValidationException::withMessages([
                'network' => 'UDP 传输仅用于 Mieru 节点',
            ]);
        }
        if (isset($params['tls']) && (int)$params['tls'] === 2) {
            $keyPair = SodiumCompat::crypto_box_keypair();
            $params['tls_settings'] = $params['tls_settings'] ?? [];
            if (!isset($params['tls_settings']['public_key'])) {
                $params['tls_settings']['public_key'] = Helper::base64EncodeUrlSafe(SodiumCompat::crypto_box_publickey($keyPair));
            }
            if (!isset($params['tls_settings']['private_key'])) {
                $params['tls_settings']['private_key'] = Helper::base64EncodeUrlSafe(SodiumCompat::crypto_box_secretkey($keyPair));
            }
            if (!isset($params['tls_settings']['short_id'])) {
                $params['tls_settings']['short_id'] = substr(sha1($params['tls_settings']['private_key']), 0, 8);
            }
            if (!isset($params['tls_settings']['server_port'])) {
                $params['tls_settings']['server_port'] = "443";
            }
        }
        if (isset($params['tls_settings']) && !empty($params['tls_settings']['ech']) && $params['tls_settings']['ech'] === 'custom') {
            if (empty($params['tls_settings']['ech_server_name'])) {
                $params['tls_settings']['ech'] = '';
            } else {
                $outerSni = $params['tls_settings']['ech_server_name'];
                if (empty($params['tls_settings']['ech_key']) || empty($params['tls_settings']['ech_config'])) {
                    $echPair = Helper::generateEchKeyPair($outerSni);
                    if (empty($params['tls_settings']['ech_key'])) {
                        $params['tls_settings']['ech_key'] = $echPair['ech_key'];
                    }
                    if (empty($params['tls_settings']['ech_config'])) {
                        $params['tls_settings']['ech_config'] = $echPair['ech_config'];
                    }
                }
            }
        }
        if (isset($params['network_settings'])) {
            $ns = $params['network_settings'];
            foreach (['acceptProxyProtocol', 'useTLSCertificate'] as $field) {
                if (isset($ns[$field])) {
                    $ns[$field] = filter_var($ns[$field], FILTER_VALIDATE_BOOLEAN);
                }
            }
            $params['network_settings'] = $ns;
        }
        if ($params['network'] != 'tcp' && isset($params['encryption']) && $params['encryption'] != 'mlkem768x25519plus') {
            $params['flow'] = null;
        }
        if ($params['network'] == 'xhttp' && isset($params['network_settings'])) {
            $ns = $params['network_settings'];
            if (isset($ns['extra']) && is_array($ns['extra'])) {
                $extra = $ns['extra'];
                if (isset($extra['xPaddingObfsMode'])) {
                    $extra['xPaddingObfsMode'] = filter_var($extra['xPaddingObfsMode'], FILTER_VALIDATE_BOOLEAN);
                }
                if (isset($extra['noGRPCHeader'])) {
                    $extra['noGRPCHeader'] = filter_var($extra['noGRPCHeader'], FILTER_VALIDATE_BOOLEAN);
                }
                if (isset($extra['noSSEHeader'])) {
                    $extra['noSSEHeader'] = filter_var($extra['noSSEHeader'], FILTER_VALIDATE_BOOLEAN);
                }
                if (isset($extra['scMaxBufferedPosts'])) {
                    $extra['scMaxBufferedPosts'] = (int)$extra['scMaxBufferedPosts'];
                }
                if (isset($extra['xmux']) && is_array($extra['xmux'])) {
                    $xmux = $extra['xmux'];
                    if (isset($xmux['hKeepAlivePeriod'])) {
                        $xmux['hKeepAlivePeriod'] = (int)$xmux['hKeepAlivePeriod'];
                    }
                    $extra['xmux'] = $xmux;
                }
                if (isset($extra['downloadSettings']) && is_array($extra['downloadSettings'])) {
                    $downloadSettings = $extra['downloadSettings'];
                    if (isset($downloadSettings['port'])) {
                        $downloadSettings['port'] = (int)$downloadSettings['port'];
                    }
                    $extra['downloadSettings'] = $downloadSettings;
                }
                $ns['extra'] = $extra;
            }
            $params['network_settings'] = $ns;
        }
        if (isset($params['encryption']) && $params['encryption'] == 'mlkem768x25519plus') {
            $keyPair = SodiumCompat::crypto_box_keypair();
            $params['encryption_settings'] = $params['encryption_settings'] ?? [];
            if (!isset($params['encryption_settings']['mode'])) {
                $params['encryption_settings']['mode'] = 'native';
            }
            if (isset($params['encryption_settings']['rtt'])) {
                if ($params['encryption_settings']['rtt'] == '1rtt') {
                    $params['encryption_settings']['ticket'] = '0s';
                }
            } else {
                $params['encryption_settings']['rtt'] = '0rtt';
                $params['encryption_settings']['ticket'] = '600s';
            }
            if (!isset($params['encryption_settings']['private_key'])) {
                $params['encryption_settings']['private_key'] = Helper::base64EncodeUrlSafe(SodiumCompat::crypto_box_secretkey($keyPair));
            }
            if (!isset($params['encryption_settings']['password'])) {
                $params['encryption_settings']['password'] = Helper::base64EncodeUrlSafe(SodiumCompat::crypto_box_publickey($keyPair));
            }
        }

        if (isset($params['padding_scheme'])) {
            $params['padding_scheme'] = json_decode($params['padding_scheme']);
        }

        if (!isset($params['up_mbps'])) {
            $params['up_mbps'] = 0;
        }
        if (!isset($params['down_mbps'])) {
            $params['down_mbps'] = 0;
        }

        if(isset($params['obfs'])) {
            if(!isset($params['obfs_password']))  $params['obfs_password'] = Helper::getServerKey($request->input('created_at'), 16);
        } else {
            $params['obfs_password'] = null;
        }

        if($params['protocol'] == 'shadowsocks' && !isset($params['cipher'])) {
            $params['cipher'] = 'aes-128-gcm';
        }

        if ($request->input('id')) {
            $server = ServerV2node::find($request->input('id'));
            if (!$server) {
                abort(500, '服务器不存在');
            }
            try {
                $server->update($params);
            } catch (\Exception $e) {
                abort(500, '保存失败');
            }
            return response([
                'data' => true
            ]);
        }

        if (!ServerV2node::create($params)) {
            abort(500, '创建失败');
        }
        return response([
            'data' => true
        ]);
    }

    public function drop(Request $request)
    {
        if ($request->input('id')) {
            $server = ServerV2node::find($request->input('id'));
            if (!$server) {
                abort(500, '节点ID不存在');
            }
        }
        return response([
            'data' => $server->delete()
        ]);
    }

    public function update(Request $request)
    {
        $params = $request->validate([
            'show' => 'nullable|in:0,1',
        ]);

        $server = ServerV2node::find($request->input('id'));

        if (!$server) {
            abort(500, '该服务器不存在');
        }
        try {
            $server->update($params);
        } catch (\Exception $e) {
            abort(500, '保存失败');
        }
        return response([
            'data' => true
        ]);
    }

    public function copy(Request $request)
    {
        $server = ServerV2node::find($request->input('id'));
        $server->show = 0;
        if (!$server) {
            abort(500, '服务器不存在');
        }
        if (!ServerV2node::create($server->toArray())) {
            abort(500, '复制失败');
        }

        return response([
            'data' => true
        ]);
    }
}
