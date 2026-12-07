<?php

namespace Tests\Feature\Server;

use App\Models\BalancerMember;
use App\Models\BalancerPool;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\LoadBalancerService;
use App\Services\MachineAgentService;
use App\Services\MachineBindingService;
use App\Services\NodeRegistry;
use App\Services\RelayFirewallService;
use App\Services\ServerService;
use App\WebSocket\NodeWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;
use Workerman\Connection\TcpConnection;

class RelayFirewallTest extends TestCase
{
    use RefreshDatabase;

    private array $messages = [];

    protected function setUp(): void
    {
        parent::setUp();
        Redis::shouldReceive('publish')->with('node:push', \Mockery::type('string'))
            ->andReturnUsing(function (string $channel, string $data): int {
                $this->messages[] = json_decode($data, true, flags: JSON_THROW_ON_ERROR);
                return 1;
            });
    }

    private function topology(bool $bound = true): array
    {
        $machine = $this->machine('前置测试机');
        $landingMachine = $this->machine('落地测试机');
        $entry = Server::create(['name' => '前置', 'type' => 'vless', 'host' => 'entry.example.com',
            'port' => '24443', 'server_port' => 24443, 'machine_id' => $machine->id, 'enabled' => true, 'rate' => 1,
            'protocol_settings' => ['network' => 'tcp', 'tls' => 2, 'flow' => 'xtls-rprx-vision',
                'reality_settings' => ['server_name' => 'example.com', 'public_key' => 'test-only-public-key',
                    'private_key' => 'test-only-private-key', 'short_id' => 'abcd']]]);
        $landing = Server::create(['name' => '落地', 'type' => 'shadowsocks', 'host' => '192.0.2.8',
            'port' => '28388', 'server_port' => 28388, 'machine_id' => $landingMachine->id,
            'relay_entry_id' => $bound ? $entry->id : null, 'enabled' => true, 'rate' => 1,
            'protocol_settings' => ['cipher' => 'aes-128-gcm']]);
        return [$entry, $landing, $machine, $landingMachine];
    }

    private function machine(string $name): ServerMachine
    {
        return ServerMachine::create(['name' => $name, 'token' => Str::random(32), 'is_active' => true]);
    }

    private function publishedPolicies(Server $landing): array
    {
        return collect($this->messages)->where('node_id', $landing->id)
            ->pluck('data.config.relay.firewall')->filter()->values()->all();
    }

    public function test_authenticated_heartbeat_and_dual_stack_requests_update_each_family_independently(): void
    {
        [$entry, $landing, $machine] = $this->topology();
        Cache::put('node_ws_alive:' . $landing->id, true);
        $this->assertSame('pending', RelayFirewallService::policy($landing)['status']);

        $auth = ['machine_id' => $machine->id, 'token' => $machine->token];
        $heartbeat = $auth + ['version' => 'v2.51.3', 'boot_id' => 'process', 'manageable' => false];
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
            ->postJson('/api/v2/server/machine/control', $heartbeat + ['public_ipv4' => '4.4.4.4'])
            ->assertOk();
        $this->assertSame(['8.8.8.8'], $this->publishedPolicies($landing)[0]['sources']);
        $this->assertArrayNotHasKey('relay_egress_targets', ServerService::buildNodeConfig($entry));

        $this->withServerVariables(['REMOTE_ADDR' => '2001:4860:4860:0:0:0:0:1'])
            ->postJson('/api/v2/server/machine/address', $auth)->assertOk();
        $this->assertSame(['8.8.8.8', '2001:4860:4860::1'], $this->publishedPolicies($landing)[1]['sources']);

        $this->withServerVariables(['REMOTE_ADDR' => '::ffff:8.8.4.4'])
            ->postJson('/api/v2/server/machine/control', $heartbeat)->assertOk();
        $this->assertSame(['8.8.4.4', '2001:4860:4860::1'], $this->publishedPolicies($landing)[2]['sources']);

        $this->withServerVariables(['REMOTE_ADDR' => '2606:4700:4700::1111'])
            ->postJson('/api/v2/server/machine/address', $auth)->assertOk();
        $this->assertSame(['8.8.4.4', '2606:4700:4700::1111'], $this->publishedPolicies($landing)[3]['sources']);

        $this->withServerVariables(['REMOTE_ADDR' => '2606:4700:4700:0:0:0:0:1111'])
            ->postJson('/api/v2/server/machine/address', $auth)->assertOk();
        $this->assertCount(4, $this->publishedPolicies($landing));
        $this->assertSame($this->publishedPolicies($landing)[3]['sources'],
            ServerService::buildNodeConfig($landing)['relay']['firewall']['sources']);
    }

    public function test_first_binding_rebinding_and_machine_rebinding_push_current_sources(): void
    {
        [$first, $landing, $firstMachine] = $this->topology(bound: false);
        [$second, , $secondMachine] = $this->topology();
        MachineAgentService::recordAddress($firstMachine, '8.8.8.8');
        MachineAgentService::recordAddress($secondMachine, '2606:4700:4700::1111');
        Cache::put('node_ws_alive:' . $landing->id, true);

        DB::transaction(function () use ($landing, $first): void {
            $landing->update(['relay_entry_id' => $first->id]);
            $this->assertSame([], $this->publishedPolicies($landing));
        });
        $this->assertSame(['8.8.8.8'], $this->publishedPolicies($landing)[0]['sources']);

        $landing->update(['relay_entry_id' => $second->id]);
        $this->assertSame(['2606:4700:4700::1111'], $this->publishedPolicies($landing)[1]['sources']);

        $replacement = $this->machine('新前置机器');
        MachineAgentService::recordAddress($replacement, '9.9.9.9');
        $second->update(['machine_id' => $replacement->id]);
        $this->assertSame(['9.9.9.9'], $this->publishedPolicies($landing)[2]['sources']);
        MachineAgentService::recordAddress($secondMachine, '8.8.4.4');
        $this->assertCount(3, $this->publishedPolicies($landing));

        $replacement = $replacement->fresh();
        $replacement->update(['is_active' => false]);
        $this->assertSame('pending', $this->publishedPolicies($landing)[3]['status']);
        $replacement->update(['is_active' => true]);
        $this->assertSame(['9.9.9.9'], $this->publishedPolicies($landing)[4]['sources']);
        MachineBindingService::delete($replacement->id);
        $this->assertSame('pending', $this->publishedPolicies($landing)[5]['status']);
    }

    public function test_pool_uses_every_member_and_removal_replaces_the_union(): void
    {
        [$first, $landing, $firstMachine] = $this->topology();
        [$second, , $secondMachine] = $this->topology();
        $pool = BalancerPool::create(['name' => '双栈前置池', 'mode' => 'dns', 'enabled' => true,
            'domain' => 'pool.example.test', 'gateway_port' => 24443, 'template_config' => [],
            'gateway_machine_id' => 0, 'gateway_address' => '', 'backend_port' => 24443,
            'protocol' => 'vless', 'template_node_id' => $first->id]);
        foreach ([$first, $second] as $entry) {
            BalancerMember::create(['pool_id' => $pool->id, 'source_node_id' => $entry->id,
                'runtime_node_id' => $entry->id, 'priority' => 1, 'weight' => 1]);
        }
        $landing->update(['relay_entry_id' => null, 'relay_pool_id' => $pool->id]);
        Cache::put('node_ws_alive:' . $landing->id, true);
        MachineAgentService::recordAddress($firstMachine, '8.8.8.8');
        $partial = $this->publishedPolicies($landing)[0];
        $this->assertSame('ready', $partial['status']);
        $this->assertSame(['8.8.8.8'], $partial['sources']);
        $this->assertStringContainsString("前置 {$second->id}", $partial['message']);

        MachineAgentService::recordAddress($secondMachine, '2606:4700:4700::1111');
        $full = $this->publishedPolicies($landing)[1];
        $this->assertSame('ready', $full['status']);
        $this->assertSame(['8.8.8.8', '2606:4700:4700::1111'], $full['sources']);
        $this->assertSame('', $full['message']);
        MachineAgentService::recordAddress($secondMachine, '8.8.8.8');
        $this->assertSame(['8.8.8.8', '2606:4700:4700::1111'], $this->publishedPolicies($landing)[2]['sources']);

        // 模拟池内一台前置因流量耗尽停机离线超过 15 分钟：复制/新建的落地仍立即拿到包含离线前置历史 IP 的完整白名单。
        $this->travel(3600)->seconds();
        MachineAgentService::recordAddress($firstMachine->fresh(), '8.8.8.8');
        $copiedLanding = Server::create(['name' => '新复制落地', 'type' => 'shadowsocks', 'host' => '192.0.2.8',
            'port' => '28389', 'server_port' => 28389, 'machine_id' => $landing->machine_id,
            'relay_pool_id' => $pool->id, 'enabled' => true, 'rate' => 1,
            'protocol_settings' => ['cipher' => 'aes-128-gcm']]);
        $copiedPolicy = RelayFirewallService::policy($copiedLanding);
        $this->assertSame('ready', $copiedPolicy['status']);
        $this->assertSame(['8.8.8.8', '2606:4700:4700::1111'], $copiedPolicy['sources']);
        $this->assertSame('', $copiedPolicy['message']);
        $this->assertGreaterThan(now()->timestamp, $copiedPolicy['valid_until']);

        // 停用池中故障前置节点时，直接跳过该成员而不阻塞池内其余在线成员。
        $second->update(['enabled' => false]);
        $afterDisable = RelayFirewallService::policy($copiedLanding->fresh());
        $this->assertSame('ready', $afterDisable['status']);
        $this->assertSame(['8.8.8.8'], $afterDisable['sources']);
        $this->assertSame('', $afterDisable['message']);
        $second->update(['enabled' => true]);

        $countBeforeRemove = count($this->publishedPolicies($landing));
        DB::transaction(function () use ($pool, $second): void {
            $pool->members()->where('runtime_node_id', $second->id)->delete();
            DB::afterCommit(fn () => app(LoadBalancerService::class)->notify($pool));
        });
        $this->assertSame(['8.8.8.8'], $this->publishedPolicies($landing)[$countBeforeRemove]['sources']);
    }

    public function test_private_addresses_and_legacy_measurements_cannot_authorize_a_source(): void
    {
        [$entry, $landing, $machine] = $this->topology();
        Cache::put('node_ws_alive:' . $landing->id, true);
        foreach (['10.0.0.1', '100.64.0.1', '192.0.2.1', 'fd00::1', 'ff02::1'] as $ip) {
            MachineAgentService::recordAddress($machine, $ip);
        }
        ServerService::updateMetrics($entry, ['relay_egress' => ['version' => 1, 'checked_at' => now()->timestamp,
            'children' => [['node_id' => $landing->id, 'sources' => ['8.8.8.8'], 'complete' => true]]]]);
        $this->assertSame('pending', RelayFirewallService::policy($landing)['status']);
        $this->assertSame([], $this->publishedPolicies($landing));
        MachineAgentService::recordAddress($machine, '8.8.8.8');
        $this->assertNull(MachineAgentService::recordAddress($machine, '100.64.0.1'));
        $this->assertSame(['8.8.8.8'], RelayFirewallService::policy($landing)['sources']);
        $this->assertCount(1, $this->publishedPolicies($landing));
    }

    public function test_rollback_discards_address_notification_and_periodic_sync_keeps_only_fresh_families(): void
    {
        [$entry, $landing, $machine] = $this->topology();
        Cache::put('node_ws_alive:' . $landing->id, true);
        DB::beginTransaction();
        MachineAgentService::recordAddress($machine, '9.9.9.9');
        $this->assertSame([], $this->publishedPolicies($landing));
        DB::rollBack();
        $this->assertSame([], $this->publishedPolicies($landing));
        $this->assertNull($machine->fresh()->agent_runtime);

        $now = now()->timestamp;
        $machine->update(['agent_runtime' => ['public_ipv4' => '8.8.8.8', 'public_ipv4_at' => $now - 30,
            'public_ipv6' => '2606:4700:4700::1111', 'public_ipv6_at' => $now - 930]]);
        Cache::put('node_ws_alive:' . $entry->id, true);
        $this->travel(60)->seconds();
        $this->artisan('relay:sync-firewall')->assertSuccessful();
        $policy = $this->publishedPolicies($landing)[0];
        $this->assertSame('ready', $policy['status']);
        $this->assertSame(['8.8.8.8'], $policy['sources']);
        $this->assertSame($now - 30 + MachineAgentService::ADDRESS_STALE_SECONDS, $policy['valid_until']);
        $this->assertFalse(collect($this->messages)->contains('node_id', $entry->id));

        // 整机离线超过 15 分钟：保留离线前有效的 IPv4 并滚动续期，关机前早已淘汰的 IPv6 不会复活。
        $this->travel(900)->seconds();
        $this->artisan('relay:sync-firewall')->assertSuccessful();
        $offlinePolicy = $this->publishedPolicies($landing)[1];
        $this->assertSame('ready', $offlinePolicy['status']);
        $this->assertSame(['8.8.8.8'], $offlinePolicy['sources']);
        $this->assertSame(now()->timestamp + MachineAgentService::ADDRESS_STALE_SECONDS, $offlinePolicy['valid_until']);

        // 离线机器恢复上线并更换公网 IP：立即推送新地址替换离线保留地址。
        MachineAgentService::recordAddress($machine->fresh(), '9.9.9.9');
        $recoveredPolicy = $this->publishedPolicies($landing)[2];
        $this->assertSame('ready', $recoveredPolicy['status']);
        $this->assertSame(['9.9.9.9'], $recoveredPolicy['sources']);

        // 机器保持在线（仅私网控制心跳）但公网地址超过 15 分钟未刷新：淘汰旧公网地址退回 pending。
        $this->travel(901)->seconds();
        $machine->fresh()->update(['agent_runtime' => array_merge($machine->fresh()->agent_runtime, [
            'reported_at' => now()->timestamp,
        ])]);
        $this->artisan('relay:sync-firewall')->assertSuccessful();
        $this->assertSame('pending', $this->publishedPolicies($landing)[3]['status']);
    }

    public function test_landing_reconnect_receives_current_sources_after_offline_address_change(): void
    {
        [, $landing, $machine, $landingMachine] = $this->topology();
        MachineAgentService::recordAddress($machine, '8.8.8.8');
        MachineAgentService::recordAddress($machine, '2606:4700:4700::1111');
        $old = $this->connectLanding($landing, $landingMachine);
        $this->assertSame(['8.8.8.8', '2606:4700:4700::1111'], $old['config']['relay']['firewall']['sources']);

        MachineAgentService::recordAddress($machine, '8.8.4.4');
        $this->assertSame([], $this->publishedPolicies($landing));
        $new = $this->connectLanding($landing, $landingMachine);
        $this->assertSame(['8.8.4.4', '2606:4700:4700::1111'], $new['config']['relay']['firewall']['sources']);
        $this->assertGreaterThan($old['sequence'], $new['sequence']);
    }

    private function connectLanding(Server $landing, ServerMachine $machine): array
    {
        $frames = [];
        $conn = \Mockery::mock(TcpConnection::class);
        $conn->shouldReceive('getRemoteIp')->andReturn('127.0.0.1');
        $conn->shouldReceive('send')->andReturnUsing(function (string $message) use (&$frames): bool {
            $frames[] = json_decode($message, true, flags: JSON_THROW_ON_ERROR);
            return true;
        });
        $worker = (new \ReflectionClass(NodeWorker::class))->newInstanceWithoutConstructor();
        try {
            $worker->onWebSocketConnect($conn, '/ws?' . http_build_query([
                'machine_id' => $machine->id, 'token' => $machine->token, 'realtime' => '1',
            ]));
            $this->assertSame('auth.success', $frames[0]['event']);
            return collect($frames)->firstWhere('event', 'sync.snapshot')['data'];
        } finally {
            NodeRegistry::remove($landing->id, $conn);
            NodeRegistry::removeMachine($machine->id, $conn);
            Cache::forget('node_ws_alive:' . $landing->id);
            unset($conn->authorizeSend);
        }
    }

    public function test_port_conflicts_manual_mode_and_warnings_are_preserved(): void
    {
        [, $landing, $machine] = $this->topology();
        MachineAgentService::recordAddress($machine, '8.8.8.8');
        $other = $landing->replicate();
        $other->relay_entry_id = null;
        $other->save();
        $this->assertSame('pending', RelayFirewallService::policy($landing)['status']);
        $other->delete();
        $landing->update(['auto_firewall' => false]);
        $this->assertSame('pending', RelayFirewallService::policy($landing)['status']);
        $this->assertFalse(ServerService::buildNodeConfig($landing)['auto_firewall']);
        ServerService::updateMetrics($landing, ['firewall_warning' => '核对失败，保留原规则']);
        $this->assertSame('核对失败，保留原规则', $landing->fresh()->metrics['firewall_warning']);
        ServerService::updateMetrics($landing, []);
        $this->assertArrayNotHasKey('firewall_warning', $landing->fresh()->metrics);
    }
}
