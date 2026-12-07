<?php

namespace App\Services;

use App\Models\BalancerMember;
use App\Models\BalancerPool;
use App\Models\Server;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** 依据当前绑定和面板已认证的前置连接生成落地防火墙策略。 */
final class RelayFirewallService
{
    private const FAMILIES = ['ipv4' => FILTER_FLAG_IPV4, 'ipv6' => FILTER_FLAG_IPV6];

    public static function policy(Server $landing): array
    {
        $pending = fn (string $message) => ['version' => 1, 'status' => 'pending', 'sources' => [],
            'valid_until' => 0, 'message' => $message . '；保留原规则'];
        if (!$landing->auto_firewall) return $pending('该落地已关闭自动防火墙管理');
        if (!$landing->machine_id) return $pending('落地未绑定服务器，无法核对端口');
        if ($message = ServerPortService::conflictMessage($landing)) return $pending($message);

        $now = now()->timestamp;
        if (!$landing->relay_pool_id) {
            $entry = Server::with('machine')->find($landing->relayEntryId());
            if (!$entry || $entry->enabled === false || !ServerRelayService::isSupportedEntry($entry)) {
                return $pending('前置成员缺失、停用或配置不兼容');
            }
            $machine = $entry->machine;
            if (!$machine || !$machine->is_active || (int) $machine->id === (int) $landing->machine_id) {
                return $pending("前置 {$entry->id} 的服务器绑定不可核对");
            }
            $resolved = self::activeAddresses($machine->agent_runtime ?? [], $now);
            if ($resolved['sources'] === []) {
                return $pending("面板尚未从前置 {$entry->id} 的认证连接识别到公网 IP");
            }
            return ['version' => 1, 'status' => 'ready', 'sources' => $resolved['sources'],
                'valid_until' => $resolved['valid_until'], 'message' => ''];
        }

        $pool = BalancerPool::with('members.runtimeNode.machine')->find($landing->relay_pool_id);
        if (!$pool || !$pool->enabled || $pool->mode !== 'dns' || $pool->members->isEmpty()) {
            return $pending('前置池不存在、已停用或没有成员');
        }

        // 包含未被 DNS 选中的成员与保留了历史认证 IP 的离线成员，跳过已停用成员，避免单个离线或待装成员阻塞全池下发。
        $sources = ['ipv4' => [], 'ipv6' => []];
        $validUntil = $now + MachineAgentService::ADDRESS_STALE_SECONDS;
        $warnings = [];
        $hasEnabledEntry = false;
        foreach ($pool->members->pluck('runtimeNode') as $entry) {
            if (!$entry || $entry->enabled === false) {
                continue;
            }
            $machine = $entry->machine;
            if ($machine && !$machine->is_active) {
                continue;
            }
            $hasEnabledEntry = true;
            if (!$machine) {
                $warnings[] = "前置 {$entry->id} 未绑定服务器";
                continue;
            }
            if ((int) $machine->id === (int) $landing->machine_id) {
                return $pending("前置 {$entry->id} 的服务器绑定不可核对");
            }
            if (!ServerRelayService::isSupportedEntry($entry)) {
                $warnings[] = "前置 {$entry->id} 配置不兼容";
                continue;
            }
            $resolved = self::activeAddresses($machine->agent_runtime ?? [], $now);
            if ($resolved['sources'] === []) {
                $warnings[] = "面板尚未从前置 {$entry->id} 的认证连接识别到公网 IP";
                continue;
            }
            foreach ($resolved['ipv4'] as $ip) {
                $sources['ipv4'][$ip] = true;
            }
            foreach ($resolved['ipv6'] as $ip) {
                $sources['ipv6'][$ip] = true;
            }
            $validUntil = min($validUntil, $resolved['valid_until']);
        }

        $ipv4 = array_keys($sources['ipv4']);
        $ipv6 = array_keys($sources['ipv6']);
        sort($ipv4, SORT_STRING);
        sort($ipv6, SORT_STRING);
        $merged = [...$ipv4, ...$ipv6];
        if ($merged === []) {
            if (!$hasEnabledEntry) {
                return $pending('前置成员缺失或已停用');
            }
            return $pending($warnings[0] ?? '面板尚未从前置池成员识别到认证公网 IP');
        }
        if (count($merged) > 4096) {
            return $pending('前置公网地址名单超过容量');
        }
        $message = $warnings === [] ? '' : implode('；', $warnings) . '（已先行放行其余已核对前置）';
        return ['version' => 1, 'status' => 'ready', 'sources' => $merged, 'valid_until' => $validUntil, 'message' => $message];
    }

    /**
     * 提取机器当前有效的已认证公网 IP。
     * 机器近期活跃时淘汰超过有效窗口未续报的地址族；整机离线时保留离线前最后活跃窗口内的地址族并滚动续期。
     */
    private static function activeAddresses(array $runtime, int $now): array
    {
        $candidates = [];
        $latestSeen = 0;
        $reportedAt = (int) ($runtime['reported_at'] ?? 0);
        if ($reportedAt > 0 && $reportedAt <= $now + 10) {
            $latestSeen = $reportedAt;
        }
        foreach (self::FAMILIES as $family => $flag) {
            $raw = $runtime["public_{$family}"] ?? null;
            $seenAt = (int) ($runtime["public_{$family}_at"] ?? 0);
            if ($seenAt <= 0 || $seenAt > $now + 10 || !is_string($raw) || !filter_var($raw, FILTER_VALIDATE_IP)) {
                continue;
            }
            $ip = PublicDeviceIp::normalize($raw);
            if ($ip === null || !filter_var($ip, FILTER_VALIDATE_IP, $flag)) {
                continue;
            }
            $candidates[$family] = ['ip' => $ip, 'seen_at' => $seenAt];
            $latestSeen = max($latestSeen, $seenAt);
        }
        if ($candidates === []) {
            return ['ipv4' => [], 'ipv6' => [], 'sources' => [], 'valid_until' => 0];
        }

        $window = MachineAgentService::ADDRESS_STALE_SECONDS;
        $machineOnline = $latestSeen > $now - $window;
        $cutoff = ($machineOnline ? $now : $latestSeen) - $window;
        $result = ['ipv4' => [], 'ipv6' => []];
        $validUntil = $now + $window;
        foreach ($candidates as $family => $item) {
            if ($item['seen_at'] <= $cutoff) {
                continue;
            }
            $result[$family][] = $item['ip'];
            if ($machineOnline) {
                $validUntil = min($validUntil, $item['seen_at'] + $window);
            }
        }
        $sources = [...$result['ipv4'], ...$result['ipv6']];
        return $result + ['sources' => $sources, 'valid_until' => $sources === [] ? 0 : $validUntil];
    }

    public static function machineAddressChanged(int $machineId, array $before, array $after): void
    {
        $now = now()->timestamp;
        if (self::activeAddresses($before, $now)['sources'] !== self::activeAddresses($after, $now)['sources']) {
            DB::afterCommit(function () use ($machineId): void {
                try {
                    self::notifyMachineLandings($machineId);
                } catch (\Throwable $error) {
                    // 已保存地址，后续同步重新读取；推送异常不影响本次心跳。
                    FailureLog::record('同步中转落地白名单失败', $error, ['machine_id' => $machineId], 'warning');
                }
            });
        }
    }

    public static function notifyMachineLandings(int $machineId): void
    {
        self::notifyEntryLandings(Server::where('machine_id', $machineId)->select('id'));
    }

    /** 直接绑定和前置池成员都可能影响多个落地。 */
    public static function notifyEntryLandings(array|Builder $entryIds): void
    {
        $poolIds = BalancerMember::whereIn('runtime_node_id', $entryIds)->select('pool_id');
        Server::whereIn('type', Server::RELAY_TRANSIT_TYPES)
            ->where(fn ($query) => $query->whereIn('relay_entry_id', $entryIds)->orWhereIn('relay_pool_id', $poolIds))
            ->select('id')
            ->eachById(fn (Server $landing) => NodeSyncService::notifyConfigUpdated((int) $landing->id));
    }

    /** 续期已下发的地址并补偿推送丢失。节点拉取和重连始终读取当前策略。 */
    public static function refresh(): void
    {
        Server::where(fn ($query) => $query->where('relay_entry_id', '>', 0)->orWhere('relay_pool_id', '>', 0))
            ->whereIn('type', Server::RELAY_TRANSIT_TYPES)
            ->select('id')
            ->eachById(fn (Server $landing) => NodeSyncService::notifyConfigUpdated((int) $landing->id));
    }
}
