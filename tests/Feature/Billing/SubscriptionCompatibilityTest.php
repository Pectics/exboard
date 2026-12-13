<?php

namespace Tests\Feature\Billing;

use App\Models\Coupon;
use App\Models\Order;
use App\Models\Plan;
use App\Models\TrafficPack;
use App\Services\OrderService;
use App\Services\TrafficPoolService;
use App\Services\TrafficResetService;

class SubscriptionCompatibilityTest extends BillingTestCase
{
    public function test_unmodified_subscription_orders_reset_only_the_subscription_and_can_be_renewed(): void
    {
        $plan = $this->product(Plan::TYPE_SUBSCRIPTION);
        $pack = $this->product(Plan::TYPE_TRAFFIC, ['traffic_validity_days' => 2]);
        $this->purchase($pack);
        app(TrafficPoolService::class)->charge($this->user->id, 4 * Plan::GIB, Plan::GIB);
        $this->purchase($this->product(Plan::TYPE_GROUP), 'monthly');
        $expires = $this->user->access_expires_at;
        $this->purchase($plan, 'monthly');
        $this->assertAccess($this->premium);
        $this->assertSame(145 * Plan::GIB, $this->summary()['remaining']);
        $start = $this->user->expired_at;

        $this->user->update(['u' => 100 * Plan::GIB]);
        $this->purchase($plan, 'reset_traffic');
        $this->assertSame(0, $this->user->u);
        $this->assertSame(145 * Plan::GIB, $this->summary()['remaining']);
        $this->purchase($plan, 'monthly');
        $this->assertGreaterThan($start, $this->user->expired_at);
        $this->assertSame($expires, $this->user->access_expires_at);
        $this->assertSame(45 * Plan::GIB, TrafficPack::first()->remaining());
    }

    public function test_legacy_exhausted_subscription_can_still_buy_a_reset_but_expired_one_cannot(): void
    {
        $plan = $this->subscription(['u' => 100 * Plan::GIB, 'd' => 0]);
        $this->assertAccess(null);
        $this->purchase($plan, 'reset_traffic');
        $this->assertAccess($this->standard);
        $this->purchase($this->product(Plan::TYPE_TRAFFIC));
        $this->user->update(['expired_at' => now()->subDay()->timestamp]);
        $this->assertAccess($this->base);
        $this->postJson('/api/v1/user/order/save', [
            'plan_id' => $plan->id, 'period' => 'reset_price',
        ])->assertStatus(400);
    }

    public function test_period_and_one_time_subscription_credits_ignore_independent_orders(): void
    {
        $oneTime = $this->purchase($this->product(Plan::TYPE_SUBSCRIPTION), 'onetime');
        $pack = $this->purchase($this->product(Plan::TYPE_TRAFFIC));
        $access = $this->purchase($this->product(Plan::TYPE_GROUP), 'yearly');
        $replacement = $this->product(Plan::TYPE_SUBSCRIPTION, ['prices' => ['monthly' => 80]]);
        $monthly = $this->purchase($replacement, 'monthly');
        $this->assertSame([$oneTime->id], $monthly->surplus_order_ids);
        $this->assertSame(6000, $monthly->surplus_amount);
        $this->assertSame(Order::STATUS_COMPLETED, $pack->refresh()->status);
        $this->assertSame(Order::STATUS_COMPLETED, $access->refresh()->status);

        $second = $this->purchase($this->product(Plan::TYPE_SUBSCRIPTION), 'monthly');
        $this->assertSame([$monthly->id], $second->surplus_order_ids);
        $this->assertSame(Order::STATUS_COMPLETED, $access->refresh()->status);
        $this->assertSame(150 * Plan::GIB, $this->summary()['remaining']);
        $this->assertAccess($this->premium);
    }

    public function test_pending_discounted_top_up_cancels_and_refunds_only_once(): void
    {
        $this->subscription();
        $this->user->update(['discount' => 10]);
        $pack = $this->product(Plan::TYPE_TRAFFIC, ['prices' => ['onetime' => 12.99]]);
        Coupon::create([
            'code' => 'TOPUP', 'name' => 'Top up', 'type' => 1, 'value' => 300, 'show' => true,
            'limit_plan_ids' => [$pack->id], 'limit_period' => ['onetime_price'],
            'started_at' => time() - 120, 'ended_at' => time() + 3600,
        ]);
        $order = OrderService::createFromRequest($this->user, $pack, 'onetime_price', 'TOPUP');
        $this->assertSame(869, $order->balance_amount);
        $this->assertSame(99131, $this->user->refresh()->balance);
        $stale = $order->fresh();
        $this->assertTrue((new OrderService($order))->cancel());
        $this->assertFalse((new OrderService($stale))->cancel());
        $this->assertTrue((new OrderService($stale))->paid('late'));
        $this->assertSame(70 * Plan::GIB, $this->summary()['remaining']);
        $this->assertSame(100000, $this->user->balance);
        $this->assertDatabaseCount('v2_traffic_pack', 0);
    }

    public function test_optional_cutover_is_preview_first_preserves_usage_and_cannot_be_replayed(): void
    {
        $old = $this->purchase($this->product(Plan::TYPE_SUBSCRIPTION), 'monthly');
        app(TrafficPoolService::class)->charge($this->user->id, 10 * Plan::GIB, 20 * Plan::GIB);
        $this->user->refresh()->update(['next_reset_at' => time() - 1]);
        $stale = $this->user->fresh();
        $this->artisan('billing:convert', ['--user' => [$this->user->id]])->assertSuccessful();
        $this->assertDatabaseCount('v2_traffic_pack', 0);
        $this->assertSame($old->plan_id, $this->user->refresh()->plan_id);

        $this->artisan('billing:convert', ['--plan' => $old->plan_id, '--apply' => true])->assertSuccessful();
        $this->artisan('billing:convert', ['--user' => [$this->user->id], '--apply' => true])->assertSuccessful();
        $this->assertFalse(app(TrafficResetService::class)->checkAndReset($stale));
        $this->assertDatabaseCount('v2_traffic_pack', 1);
        $this->assertNull(TrafficPack::first()->expires_at);
        $this->assertSame(70 * Plan::GIB, $this->summary()['remaining']);
        $this->assertSame($stale->expired_at, $this->user->expired_at);
        $this->assertNull($this->user->plan_id);
        $this->assertNull($this->user->next_reset_at);
        $this->assertSame(30 * Plan::GIB, $this->user->getTotalUsedTraffic());
        $this->assertAccess($this->standard);
        $this->travel(33)->days();
        $this->assertAccess($this->base);
        $this->travelBack();

        $new = $this->purchase($this->product(Plan::TYPE_SUBSCRIPTION), 'monthly');
        $replacement = $this->purchase($this->product(Plan::TYPE_SUBSCRIPTION), 'monthly');
        $this->assertSame([$new->id], $replacement->surplus_order_ids);
        $this->assertSame(Order::STATUS_COMPLETED, $old->refresh()->status);
    }

    public function test_cutover_skips_expired_users_and_pending_orders(): void
    {
        $plan = $this->subscription();
        $params = ['--user' => [$this->user->id], '--apply' => true];
        $order = OrderService::createFromRequest($this->user, $this->product(Plan::TYPE_TRAFFIC), 'onetime');
        $this->artisan('billing:convert', $params)->assertSuccessful();
        $this->assertSame($plan->id, $this->user->refresh()->plan_id);
        (new OrderService($order))->cancel();
        $this->user->update(['expired_at' => time() - 60]);
        $this->artisan('billing:convert', $params)->assertSuccessful();
        $this->assertDatabaseCount('v2_traffic_pack', 0);
    }
}
