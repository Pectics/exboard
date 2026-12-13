<?php

namespace Tests\Feature\Billing;

use App\Http\Controllers\V2\Admin\BillingController;
use App\Http\Controllers\V2\Admin\UserController;
use App\Jobs\TrafficFetchJob;
use App\Models\Order;
use App\Models\Plan;
use App\Models\TrafficPack;
use App\Services\OrderService;
use App\Services\TrafficPoolService;
use App\Services\TrafficResetService;
use Illuminate\Support\Facades\Redis;

class IndependentBillingTest extends BillingTestCase
{
    public function test_group_changes_and_repeated_top_ups_never_replace_or_reset_a_subscription(): void
    {
        $plan = $this->subscription();
        $old = $this->user->only('plan_id', 'group_id', 'transfer_enable', 'u', 'd', 'expired_at',
            'next_reset_at', 'reset_count', 'speed_limit', 'device_limit');
        admin_setting(['new_order_event_id' => 1, 'renew_order_event_id' => 1,
            'change_order_event_id' => 1, 'plan_change_enable' => 0, 'surplus_enable' => 1]);
        $group = $this->product(Plan::TYPE_GROUP);
        $pack = $this->product(Plan::TYPE_TRAFFIC);

        $this->assertAccess($this->standard);
        $accessOrder = $this->purchase($group, 'monthly');
        $this->assertSame(Order::TYPE_GROUP_ACCESS, $accessOrder->type);
        $this->assertSame(70 * Plan::GIB, $this->summary()['remaining']);
        $this->assertAccess($this->premium);
        $deadline = $this->user->access_expires_at;

        $order = $this->purchase($pack);
        $this->assertSame(Order::TYPE_TRAFFIC_PACK, $order->type);
        $this->assertSame(555, $order->balance_amount);
        $this->assertNull($order->surplus_amount);
        $this->assertSame($deadline, $this->user->access_expires_at);
        $this->assertSame(120 * Plan::GIB, $this->summary()['remaining']);
        $this->assertSame(120 * Plan::GIB, $this->user->getRemainingTraffic());
        $this->postJson(action([UserController::class, 'fetch']))->assertOk()
            ->assertJsonPath('data.0.transfer_enable', 100 * Plan::GIB)
            ->assertJsonPath('data.0.billing.group_name', 'premium')
            ->assertJsonPath('data.0.billing.remaining', 120 * Plan::GIB);
        $this->getJson('/api/v1/user/getSubscribe')->assertOk()
            ->assertJsonPath('data.plan_id', $plan->id)
            ->assertJsonPath('data.group_id', $this->premium)
            ->assertJsonPath('data.transfer_enable', 150 * Plan::GIB)
            ->assertJsonPath('data.billing.subscription.remaining', 70 * Plan::GIB)
            ->assertJsonPath('data.billing.traffic_packs.0.remaining', 50 * Plan::GIB)
            ->assertJsonPath('data.billing.remaining', 120 * Plan::GIB);

        $this->purchase($pack);
        $this->assertSame(170 * Plan::GIB, $this->summary()['remaining']);
        $this->purchase($group, 'monthly');
        $this->assertSame(now()->setTimestamp($deadline)->addMonthNoOverflow()->timestamp, $this->user->access_expires_at);
        $this->assertSame($old, $this->user->only(array_keys($old)));
        $this->assertSame(0, $this->user->trafficResetLogs()->count());
    }

    public function test_earliest_expiry_across_packs_and_subscription_reset_is_charged_first(): void
    {
        $this->subscription();
        $this->user->update(['next_reset_at' => now()->addDays(5)->timestamp]);
        $permanent = $this->purchase($this->product(Plan::TYPE_TRAFFIC));
        $later = $this->purchase($this->product(Plan::TYPE_TRAFFIC, ['traffic_validity_days' => 20]));
        $soon = $this->purchase($this->product(Plan::TYPE_TRAFFIC, ['traffic_validity_days' => 2]));

        Redis::shouldReceive('sadd')->once()->with('traffic:pending_check', $this->user->id);
        (new TrafficFetchJob(['rate' => 1.5], [$this->user->id => [20 * Plan::GIB, 70 * Plan::GIB]], 'test', 0))->handle();

        // 135 GiB charged: 50 early, 70 subscription, 15 later, 0 permanent.
        $this->assertSame(85 * Plan::GIB, $this->summary()['remaining']);
        $this->assertSame(100 * Plan::GIB, $this->user->u + $this->user->d);
        $this->assertSame(0, TrafficPack::whereOrderId($soon->id)->first()->remaining());
        $this->assertSame(35 * Plan::GIB, TrafficPack::whereOrderId($later->id)->first()->remaining());
        $this->assertSame(50 * Plan::GIB, TrafficPack::whereOrderId($permanent->id)->first()->remaining());
        $this->assertSame(38 * Plan::GIB, $this->summary()['u']);
        $this->assertSame(127 * Plan::GIB, $this->summary()['d']);
        $this->assertAccess($this->standard);

        $this->assertTrue(app(TrafficResetService::class)->manualReset($this->user));
        $this->assertSame(185 * Plan::GIB, $this->summary()['remaining']);
        $this->travel(21)->days();
        $this->assertSame(150 * Plan::GIB, $this->summary()['remaining']);
    }

    public function test_standalone_credits_and_access_expire_separately_even_before_the_scheduled_sync(): void
    {
        $this->assertAccess(null);
        $this->purchase($this->product(Plan::TYPE_GROUP), 'monthly');
        $this->assertAccess(null);
        $this->purchase($this->product(Plan::TYPE_TRAFFIC, ['traffic_validity_days' => 2]));
        $this->assertAccess($this->premium);
        $this->travel(2)->days();
        $this->assertAccess(null);
        $this->purchase($this->product(Plan::TYPE_TRAFFIC));
        $this->assertAccess($this->premium);
        $this->assertNull($this->user->plan_id);
        $this->travel(32)->days();
        $this->assertAccess($this->base);
        $this->artisan('billing:sync')->assertSuccessful();
        $this->assertNull($this->user->refresh()->access_group_id);
        $this->assertNull($this->user->billing_sync_at);
        $this->assertSame(50 * Plan::GIB, $this->summary()['remaining']);

        app(TrafficPoolService::class)->charge($this->user->id, 1, 60 * Plan::GIB);
        $this->assertAccess(null);
        $this->assertSame(0, $this->summary()['remaining']);
        $this->purchase($this->product(Plan::TYPE_TRAFFIC));
        $this->assertSame(50 * Plan::GIB, $this->summary()['remaining']);
        $this->assertAccess($this->base);
        $this->user->update(['banned' => true]);
        $this->assertAccess(null);
    }

    public function test_subscription_expiry_does_not_revoke_packs_or_extend_the_paid_group(): void
    {
        $this->subscription(['expired_at' => now()->addDay()->timestamp]);
        $this->purchase($this->product(Plan::TYPE_TRAFFIC));
        $this->assertAccess($this->standard);
        $this->travel(2)->days();
        $this->assertAccess($this->base);
        $this->assertSame(50 * Plan::GIB, $this->summary()['remaining']);
        $this->artisan('billing:sync')->assertSuccessful();
        $this->assertNull($this->user->refresh()->billing_sync_at);
        admin_setting(['default_group_id' => null]);
        $this->assertAccess(null);
        $this->purchase($this->product(Plan::TYPE_GROUP), 'monthly');
        $this->assertAccess($this->premium);
    }

    public function test_late_reset_and_delayed_reports_do_not_spend_the_wrong_allowance(): void
    {
        $this->subscription(['u' => 100 * Plan::GIB, 'd' => 0]);
        $this->purchase($this->product(Plan::TYPE_TRAFFIC));
        $this->user->update(['next_reset_at' => time() - 1]);
        $pool = app(TrafficPoolService::class);
        $pool->charge($this->user->id, 0, 5 * Plan::GIB);
        $this->assertSame(145 * Plan::GIB, $this->user->refresh()->getRemainingTraffic());
        $this->assertSame(50 * Plan::GIB, TrafficPack::first()->remaining());
        $this->assertSame(1, $this->user->reset_count);
        $this->user->update(['expired_at' => time() - 1]);
        $pool->charge($this->user->id, 0, 50 * Plan::GIB);
        $pool->charge($this->user->id, 0, Plan::GIB);
        $this->assertSame(5 * Plan::GIB, $this->user->refresh()->d);
        $this->assertSame(0, $this->user->getRemainingTraffic());
    }

    public function test_admin_can_override_a_group_without_a_matching_product_and_restore_the_original(): void
    {
        $this->subscription();
        $endpoint = action([BillingController::class, 'setAccess']);
        $this->postJson($endpoint, ['id' => $this->user->id, 'group_id' => $this->premium])
            ->assertOk();
        $this->assertAccess($this->premium);
        $this->getJson(action([BillingController::class, 'show'], ['email' => $this->user->email]))
            ->assertOk()->assertJsonPath('data.billing.remaining', 70 * Plan::GIB);
        $this->postJson($endpoint, ['id' => $this->user->id, 'group_id' => null])->assertOk();
        $this->assertAccess($this->standard);
        $this->assertSame(70 * Plan::GIB, $this->summary()['remaining']);
        $this->assertDatabaseCount('v2_order', 0);
    }

    public function test_payment_retries_and_catalog_edits_cannot_duplicate_or_change_entitlements(): void
    {
        $plan = $this->product(Plan::TYPE_TRAFFIC, ['traffic_validity_days' => 7]);
        $order = OrderService::createFromRequest($this->user, $plan, 'onetime');
        $stale = $order->fresh();
        $plan->update(['transfer_enable' => 5, 'traffic_validity_days' => 1]);
        $this->assertTrue((new OrderService($order))->paid('first'));
        $this->assertTrue((new OrderService($stale))->paid('second'));
        (new OrderService($stale))->open();
        $this->assertDatabaseCount('v2_traffic_pack', 1);
        $pack = TrafficPack::first();
        $this->assertSame(50 * Plan::GIB, $pack->bytes);
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $pack->expires_at, 2);
        $this->assertSame('first', $order->refresh()->callback_no);
    }
}
