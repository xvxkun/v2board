<?php

namespace App\Http\Controllers\V1\Client;

use App\Http\Controllers\Controller;
use App\Protocols\General;
use App\Protocols\FeisuNinja;
use App\Protocols\Nowhere;
use App\Protocols\Singbox\Singbox;
use App\Protocols\Singbox\SingboxOld;
use App\Protocols\ClashMeta;
use App\Services\ServerService;
use App\Services\UserService;
use App\Utils\Helper;
use Illuminate\Http\Request;

class ClientController extends Controller
{
    public function subscribe(Request $request)
    {
        $flag = $request->input('flag')
            ?? ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $flag = strtolower($flag);
        $user = $request->user;
        // account not expired and is not banned.
        $userService = new UserService();
        if ($userService->isAvailable($user)) {
            $serverService = new ServerService();
            $servers = $this->withoutNowhereServers(
                $serverService->getAvailableServers($user)
            );
            if ($this->supportsNowhere($request, $user)) {
                $serverIds = (array)config('nowhere.subscription_node_ids', []);
                if (!$serverIds) {
                    $serverIds = [(int)config('nowhere.subscription_node_id', 0)];
                }
                $hiddenServers = [];
                foreach (array_unique(array_map('intval', $serverIds)) as $serverId) {
                    $hiddenServer = $serverService->getHiddenNowhereServer($user, $serverId);
                    if ($hiddenServer) {
                        $hiddenServers[] = $hiddenServer;
                    }
                }
                if ($hiddenServers) {
                    $compatibleServers = $this->filterServersForFlag(
                        $servers,
                        'anywhere',
                        $request
                    );
                    return (new Nowhere($user, $compatibleServers, $hiddenServers))->handle();
                }
            }
            if ($this->supportsFSNinja($request, $user)) {
                $serverId = (int)config('fsninja.subscription_node_id', 0);
                $hiddenServer = $serverService->getHiddenFsninjaServer($user, $serverId);
                if ($hiddenServer) {
                    return (new FeisuNinja($user, $servers, $hiddenServer))->handle();
                }
            }
            if ($flag) {
                if (strpos($flag, 'sing') === false) {
                    foreach (array_reverse(glob(app_path('Protocols') . '/*.php')) as $file) {
                        $file = 'App\\Protocols\\' . basename($file, '.php');
                        $class = new $file($user, $servers);
                        if (strpos($flag, $class->flag) !== false) {
                            $protocolServers = $this->filterServersForFlag($servers, $flag, $request);
                            $this->setSubscribeInfoToServers($protocolServers, $user);
                            $class = new $file($user, $protocolServers);
                            return $class->handle();
                        }
                    }
                }
                if (strpos($flag, 'sing') !== false) {
                    $protocolServers = $this->filterServersForFlag($servers, $flag, $request);
                    $version = null;
                    if (preg_match('/sing-box\s+([0-9.]+)/i', $flag, $matches)) {
                        $version = $matches[1];
                    }
                    if (!is_null($version) && $version >= '1.12.0') {
                        $class = new Singbox($user, $protocolServers, [
                            'version' => $version,
                        ]);
                    } else {
                        $class = new SingboxOld($user, $protocolServers);
                    }
                    return $class->handle();
                }
            }
            $class = new General($user, $this->filterServersForFlag($servers, $flag, $request));
            return $class->handle();
        }
    }

    private function filterServersForFlag(array $servers, ?string $flag, Request $request): array
    {
        $flag = $flag ?? '';
        $servers = $this->withoutNowhereServers($servers);
        if (!$this->supportsSudoku($flag, $request)) {
            $servers = $this->withoutSudokuServers($servers);
        }

        if ($this->supportsMundo($flag, $request)) {
            return $servers;
        }

        return array_values(array_filter($servers, function ($server) {
            if (($server['type'] ?? null) === 'mx') {
                return false;
            }
            if (($server['type'] ?? null) === 'v2node'
                && ($server['protocol'] ?? null) === 'mx') {
                return false;
            }
            return !in_array(
                ($server['network'] ?? null),
                ['mc1', 'mundordp'],
                true
            );
        }));
    }

    private function withoutNowhereServers(array $servers): array
    {
        return array_values(array_filter($servers, function ($server) {
            return !(($server['type'] ?? null) === 'v2node'
                && ($server['protocol'] ?? null) === 'nowhere');
        }));
    }

    private function withoutSudokuServers(array $servers): array
    {
        return array_values(array_filter($servers, function ($server) {
            return !(($server['type'] ?? null) === 'v2node'
                && ($server['protocol'] ?? null) === 'sudoku');
        }));
    }

    private function supportsSudoku(string $flag, Request $request): bool
    {
        foreach (['meta', 'nyanpasu', 'verge'] as $supportedFlag) {
            if (strpos($flag, $supportedFlag) !== false) {
                return true;
            }
        }

        $capabilities = preg_split(
            '/\s*,\s*/',
            strtolower((string)$request->header('X-Feisu-Protocol-Capabilities', '')),
            -1,
            PREG_SPLIT_NO_EMPTY
        );

        return in_array('sudoku/1', $capabilities, true);
    }

    private function supportsNowhere(Request $request, $user): bool
    {
        if (!config('nowhere.subscription_enabled', false)) {
            return false;
        }
        $isAnywhere = strtolower(trim(
            (string)$request->header('User-Agent', '')
        )) === 'anywhere';
        $capabilities = preg_split(
            '/\s*,\s*/',
            strtolower((string)$request->header('X-Feisu-Protocol-Capabilities', '')),
            -1,
            PREG_SPLIT_NO_EMPTY
        );
        if (!$isAnywhere && !in_array('nowhere/1', $capabilities, true)) {
            return false;
        }
        $testUserIds = array_map(
            'intval',
            (array)config('nowhere.subscription_test_user_ids', [])
        );
        return in_array((int)$user['id'], $testUserIds, true);
    }

    private function supportsMundo(string $flag, Request $request): bool
    {
        if ($flag === 'general') {
            return true;
        }

        $capabilities = preg_split(
            '/\s*,\s*/',
            strtolower((string)$request->header('X-Feisu-Protocol-Capabilities', '')),
            -1,
            PREG_SPLIT_NO_EMPTY
        );

        return strpos($flag, 'fs2026') !== false
            || strpos($flag, 'mundo') !== false
            || in_array('mundordp/1', $capabilities, true);
    }

    private function supportsFSNinja(Request $request, $user): bool
    {
        if (!config('fsninja.subscription_enabled', false)) {
            return false;
        }
        $capabilities = preg_split(
            '/\s*,\s*/',
            strtolower((string)$request->header('X-Feisu-Protocol-Capabilities', '')),
            -1,
            PREG_SPLIT_NO_EMPTY
        );
        if (!in_array('fsninja/1', $capabilities, true)) {
            return false;
        }
        $testUserIds = array_map(
            'intval',
            (array)config('fsninja.subscription_test_user_ids', [])
        );
        return in_array((int)$user['id'], $testUserIds, true);
    }

    private function setSubscribeInfoToServers(&$servers, $user)
    {
        if (!isset($servers[0])) return;
        if (!(int)config('v2board.show_info_to_server_enable', 0)) return;
        $useTraffic = $user['u'] + $user['d'];
        $totalTraffic = $user['transfer_enable'];
        $remainingTraffic = Helper::trafficConvert($totalTraffic - $useTraffic);
        $expiredDate = $user['expired_at'] ? date('Y-m-d', $user['expired_at']) : '长期有效';
        $userService = new UserService();
        $resetDay = $userService->getResetDay($user);
        array_unshift($servers, array_merge($servers[0], [
            'name' => "套餐到期：{$expiredDate}",
        ]));
        if ($resetDay) {
            array_unshift($servers, array_merge($servers[0], [
                'name' => "距离下次重置剩余：{$resetDay} 天",
            ]));
        }
        array_unshift($servers, array_merge($servers[0], [
            'name' => "剩余流量：{$remainingTraffic}",
        ]));
    }
}
