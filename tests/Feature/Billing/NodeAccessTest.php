<?php

namespace Tests\Feature\Billing;

use App\Models\Plan;
use App\Models\Server;
use App\Services\TrafficPoolService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Yaml\Yaml;

class NodeAccessTest extends BillingTestCase
{
    private function node(int $id, string $name): Server
    {
        return Server::create([
            'name' => $name, 'type' => Server::TYPE_TROJAN, 'group_ids' => [$id === $this->premium ? $id : (string) $id],
            'show' => true, 'host' => 'node.example.test', 'port' => '443',
            'server_port' => 443, 'rate' => 1, 'protocol_settings' => ['tls' => 1, 'network' => 'tcp'],
        ]);
    }

    public function test_client_subscription_headers_and_node_lists_use_the_pool_and_current_access(): void
    {
        $this->node($this->standard, 'normal');
        $this->node($this->premium, 'premium');
        $this->node($this->base, 'base');
        $this->subscription(['expired_at' => now()->addDays(45)->timestamp]);
        $this->purchase($this->product(Plan::TYPE_GROUP), 'monthly');
        $this->purchase($this->product(Plan::TYPE_TRAFFIC));
        $url = route('client.subscribe', ['token' => $this->user->token]);

        foreach (['premium', 'normal', 'base'] as $name) {
            $response = $this->get($url, ['User-Agent' => 'meta/1.19.9'])->assertOk();
            $this->assertSame([$name], array_column(Yaml::parse($response->getContent())['proxies'], 'name'));
            $this->getJson('/api/v1/user/server/fetch')->assertOk()->assertJsonPath('data.0.name', $name);
            $total = $name === 'base' ? 50 : 150;
            $this->assertStringContainsString('total=' . ($total * Plan::GIB), $response->headers->get('subscription-userinfo'));
            $this->travel(32)->days();
        }

        app(TrafficPoolService::class)->charge($this->user->id, 0, 50 * Plan::GIB);
        $this->get($url, ['User-Agent' => 'meta/1.19.9'])->assertForbidden();
        $this->getJson('/api/v1/user/server/fetch')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_realtime_expiry_removes_old_group_and_goes_back_to_base_after_subscription_expires(): void
    {
        $this->subscription(['expired_at' => now()->addDays(40)->timestamp]);
        $nodes = [];
        foreach ([$this->standard, $this->premium, $this->base] as $id) {
            $nodes[$id] = $this->node($id, 'Group ' . $id);
            Cache::put('node_ws_alive:' . $nodes[$id]->id, true);
        }
        $events = [];
        Redis::shouldReceive('publish')->andReturnUsing(function ($channel, $data) use (&$events) {
            $payload = json_decode($data, true);
            $events[$payload['node_id']] = $payload['data']['action'];
            return 1;
        });
        $this->purchase($this->product(Plan::TYPE_TRAFFIC, ['traffic_validity_days' => 50]));
        $this->assertSame('add', $events[$nodes[$this->standard]->id]);
        $this->purchase($this->product(Plan::TYPE_GROUP), 'monthly');
        $this->assertSame('remove', $events[$nodes[$this->standard]->id]);
        $this->assertSame('add', $events[$nodes[$this->premium]->id]);
        $this->travel(32)->days();
        $this->artisan('billing:sync')->assertSuccessful();
        $this->assertSame('remove', $events[$nodes[$this->premium]->id]);
        $this->assertSame('add', $events[$nodes[$this->standard]->id]);

        $this->travel(10)->days();
        $this->artisan('billing:sync')->assertSuccessful();
        $this->assertSame('remove', $events[$nodes[$this->standard]->id]);
        $this->assertSame('add', $events[$nodes[$this->base]->id]);
        $this->travel(10)->days();
        $this->artisan('billing:sync')->assertSuccessful();
        $this->assertSame('remove', $events[$nodes[$this->base]->id]);
        $this->assertNull($this->user->refresh()->billing_sync_at);
        $this->assertAccess(null);
    }

    public function test_traffic_checks_remove_from_the_effective_group_only_after_both_sources_run_out(): void
    {
        $this->subscription(['u' => 100 * Plan::GIB, 'd' => 0]);
        $this->purchase($this->product(Plan::TYPE_TRAFFIC));
        $this->purchase($this->product(Plan::TYPE_GROUP), 'monthly');
        $premium = $this->node($this->premium, 'Premium');
        Cache::put('node_ws_alive:' . $premium->id, true);
        Redis::shouldReceive('scard')->twice()->andReturn(1);
        Redis::shouldReceive('spop')->twice()->andReturn([$this->user->id]);
        $removed = [];
        Redis::shouldReceive('publish')->once()->andReturnUsing(function ($channel, $data) use (&$removed) {
            $removed = json_decode($data, true);
            return 1;
        });

        $this->artisan('check:traffic-exceeded')->assertSuccessful();
        $this->assertSame([], $removed);
        app(TrafficPoolService::class)->charge($this->user->id, Plan::GIB, 49 * Plan::GIB);
        $this->artisan('check:traffic-exceeded')->assertSuccessful();
        $this->assertSame($premium->id, $removed['node_id']);
        $this->assertSame('remove', $removed['data']['action']);
        $this->assertSame([['id' => $this->user->id]], $removed['data']['users']);
    }
}
