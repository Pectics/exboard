<?php

namespace Tests\Feature\Billing;

use App\Http\Controllers\V2\Admin\BillingController;
use App\Http\Controllers\V2\Admin\ConfigController;
use App\Http\Controllers\V2\Admin\GiftCardController;
use App\Http\Controllers\V2\Admin\OrderController;
use App\Http\Controllers\V2\Admin\PlanController;
use App\Http\Controllers\V2\Admin\Server\GroupController;
use App\Http\Controllers\V2\Admin\UserController;
use App\Models\Order;
use App\Models\GiftCardTemplate;
use App\Models\Plan;
use App\Services\OrderService;
use App\Services\UserService;

class ProductCatalogTest extends BillingTestCase
{
    public function test_legacy_clients_only_see_bundles_and_new_clients_can_list_each_product(): void
    {
        $standard = $this->product(Plan::TYPE_SUBSCRIPTION);
        $traffic = $this->product(Plan::TYPE_TRAFFIC);
        $group = $this->product(Plan::TYPE_GROUP);
        $this->product(Plan::TYPE_GROUP, ['show' => false]);
        $hidden = $this->product(Plan::TYPE_TRAFFIC, ['sell' => false]);
        foreach (['user', 'guest'] as $audience) {
            $url = "/api/v1/{$audience}/plan/fetch";
            $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $standard->id);
            $this->getJson($url . '?product_type=traffic')->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $traffic->id)
                ->assertJsonPath('data.0.onetime_price', 555);
            $this->getJson($url . '?product_type=group')->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $group->id);
            $this->getJson($url . '?product_type=addons')->assertOk()->assertJsonCount(2, 'data');
            $this->getJson($url . '?product_type=unknown')->assertUnprocessable();
        }
        $admin = action([PlanController::class, 'fetch']);
        $this->getJson($admin)->assertJsonCount(1, 'data');
        $this->getJson($admin . '?product_type=addons')->assertJsonCount(4, 'data');
        $this->getJson($admin . '?product_type=all')->assertJsonCount(5, 'data');
        $this->postJson(action([ConfigController::class, 'save']), [
            'try_out_plan_id' => $traffic->id,
        ])->assertUnprocessable();
        foreach ([[$traffic, 'month_price'], [$group, 'onetime_price'], [$group, 'reset_price'],
            [$hidden, 'onetime_price'], [$group, 'quarter_price']] as [$item, $period]) {
            $this->postJson('/api/v1/user/order/save', [
                'plan_id' => $item->id, 'period' => $period,
            ])->assertStatus(400);
        }
        $this->assertDatabaseCount('v2_order', 0);
        $this->assertSame(100000, $this->user->refresh()->balance);
    }

    public function test_catalog_validation_keeps_product_shapes_distinct_and_legacy_payloads_valid(): void
    {
        $save = action([PlanController::class, 'save']);
        $legacy = ['name' => 'Basic', 'group_id' => $this->standard, 'transfer_enable' => 50, 'prices' => ['monthly' => 12]];
        $pack = ['name' => 'Data', 'product_type' => 'traffic', 'transfer_enable' => 10,
            'traffic_validity_days' => 14, 'prices' => ['onetime' => '8.99']];
        $group = ['name' => 'Premium', 'product_type' => 'group', 'group_id' => $this->premium,
            'prices' => ['monthly' => 5, 'yearly' => 35], 'renew' => false];

        foreach ([$legacy, $pack, $group] as $payload) {
            $this->postJson($save, $payload)->assertOk()->assertJsonPath('data', true);
        }
        $this->assertDatabaseHas('v2_plan', ['name' => 'Basic', 'product_type' => 'subscription']);
        $this->assertDatabaseHas('v2_plan', ['name' => 'Premium', 'transfer_enable' => null, 'renew' => false]);
        $product = Plan::where('name', 'Data')->firstOrFail();
        $this->assertNull($product->group_id);
        $this->assertSame(14, $product->traffic_validity_days);
        $this->assertSame(8.99, $product->prices['onetime']);
        $this->postJson($save, $legacy + ['id' => $product->id])->assertUnprocessable();
        $this->postJson($save, ['id' => $product->id, 'traffic_validity_days' => null] + $pack)->assertOk();
        $this->assertNull($product->refresh()->traffic_validity_days);

        foreach ([
            ['prices' => ['monthly' => 1]] + $pack,
            ['prices' => ['onetime' => 0]] + $pack,
            ['prices' => ['onetime' => 2.999]] + $pack,
            ['traffic_validity_days' => -1] + $pack,
            ['transfer_enable' => 0] + $pack,
            ['group_id' => $this->premium] + $pack,
            ['force_update' => true] + $pack,
            ['prices' => ['reset_traffic' => 4]] + $group,
            ['prices' => ['onetime' => 5]] + $group,
            ['speed_limit' => 10] + $group,
            ['group_id' => 77777] + $group,
            ['transfer_enable' => 10] + $group,
        ] as $invalid) {
            $this->postJson($save, $invalid)->assertUnprocessable();
        }
        $this->assertDatabaseCount('v2_plan', 3);
    }

    public function test_admin_assignment_uses_the_same_snapshot_and_blocks_wrong_periods(): void
    {
        $this->subscription();
        $traffic = $this->product(Plan::TYPE_TRAFFIC);
        $payload = ['email' => $this->user->email, 'plan_id' => $traffic->id, 'total_amount' => 0];
        $url = action([OrderController::class, 'assign']);
        $this->postJson($url, $payload + ['period' => 'month_price'])->assertStatus(400);
        $trade = $this->postJson($url, $payload + ['period' => 'onetime_price'])->assertOk()->json('data');
        $this->postJson($url, $payload + ['period' => 'onetime_price'])->assertStatus(400);
        $traffic->update(['name' => 'Another pack', 'transfer_enable' => 60]);
        $this->getJson('/api/v1/user/order/detail?trade_no=' . $trade)->assertOk()
            ->assertJsonPath('data.plan.transfer_enable', 50)->assertJsonPath('data.plan.name', 'traffic');
        $this->postJson(action([OrderController::class, 'paid']), ['trade_no' => $trade])->assertOk();
        $this->assertSame(120 * Plan::GIB, $this->summary()['remaining']);
        $this->assertAccess($this->standard);
    }

    public function test_group_switch_requires_acknowledgment_and_access_does_not_leak_into_subscriptions(): void
    {
        $this->subscription();
        $first = $this->product(Plan::TYPE_GROUP);
        $second = $this->product(Plan::TYPE_GROUP, ['group_id' => $this->base]);
        $this->purchase($first, 'yearly');
        $this->postJson('/api/v1/user/order/save', [
            'plan_id' => $second->id, 'period' => 'month_price',
        ])->assertStatus(400);
        $this->assertSame(1, Order::count());
        $this->assertAccess($this->premium);
        $this->purchase($second, 'monthly', true);
        $this->assertAccess($this->base);
        $this->assertSame(70 * Plan::GIB, $this->summary()['remaining']);
        $this->assertLessThan(now()->addDays(32)->timestamp, $this->user->access_expires_at);
        $this->postJson(action([UserController::class, 'update']), [
            'id' => $this->user->id, 'plan_id' => $second->id,
        ])->assertUnprocessable();
        admin_setting(['try_out_plan_id' => $first->id]);
        $new = app(UserService::class)->createUser(['email' => 'new@example.com']);
        $this->assertNull($new->plan_id);
        $this->assertNull($new->access_group_id);
    }

    public function test_pending_group_purchase_and_default_group_cannot_be_invalidated_by_admin_edits(): void
    {
        $config = action([ConfigController::class, 'save']);
        $drop = action([GroupController::class, 'drop']);
        $this->postJson($config, ['default_group_id' => 99999])->assertUnprocessable();
        $this->postJson($config, ['default_group_id' => $this->base])->assertOk();
        $this->postJson($drop, ['id' => $this->base])->assertStatus(400);
        $group = $this->product(Plan::TYPE_GROUP);
        $order = OrderService::createFromRequest($this->user, $group, 'monthly');
        $this->postJson(action([BillingController::class, 'setAccess']), [
            'id' => $this->user->id, 'group_id' => $this->standard,
        ])->assertStatus(409);
        $group->update(['group_id' => $this->standard]);
        $this->postJson($drop, ['id' => $this->premium])->assertStatus(400);
        $this->assertTrue((new OrderService($order))->paid('paid'));
        $this->assertSame($this->premium, $this->user->refresh()->access_group_id);
        $this->postJson($drop, ['id' => $this->premium])->assertStatus(400);
    }

    public function test_existing_gift_card_payloads_keep_their_rewards_but_cannot_assign_addons_as_bundles(): void
    {
        $plan = $this->product(Plan::TYPE_SUBSCRIPTION);
        $pack = $this->product(Plan::TYPE_TRAFFIC);
        $create = action([GiftCardController::class, 'createTemplate']);
        $template = ['type' => GiftCardTemplate::TYPE_PLAN, 'name' => 'Legacy gift'];
        $this->postJson($create, $template + ['rewards' => ['plan_id' => $pack->id]])->assertUnprocessable();
        $id = $this->postJson($create, $template + [
            'rewards' => ['plan_id' => $plan->id, 'plan_validity_days' => 30],
        ])->assertOk()->json('data.id');
        $this->postJson(action([GiftCardController::class, 'updateTemplate']), [
            'id' => $id, 'rewards' => ['plan_id' => $plan->id, 'plan_validity_days' => 90, 'balance' => 500],
        ])->assertOk()->assertJsonPath('data.rewards.plan_validity_days', 90)->assertJsonPath('data.rewards.balance', 500);
    }

    public function test_user_only_account_cannot_read_admin_balances_or_assign_direct_access(): void
    {
        $this->user->update(['is_admin' => false]);
        $this->getJson(action([BillingController::class, 'show'], ['id' => $this->user->id]))->assertForbidden();
        $this->postJson(action([BillingController::class, 'setAccess']), [
            'id' => $this->user->id, 'group_id' => $this->premium,
        ])->assertForbidden();
        $this->assertNull($this->user->refresh()->access_group_id);
    }

    public function test_bulk_subscription_update_preserves_access_and_independent_traffic(): void
    {
        $plan = $this->subscription();
        $this->purchase($this->product(Plan::TYPE_GROUP), 'monthly');
        $this->purchase($this->product(Plan::TYPE_TRAFFIC));
        $this->postJson(action([PlanController::class, 'save']), [
            'id' => $plan->id, 'name' => 'Bigger bundle', 'transfer_enable' => 200,
            'group_id' => $this->base, 'prices' => $plan->prices, 'force_update' => true,
        ])->assertOk();

        $this->assertAccess($this->premium);
        $this->assertSame(30 * Plan::GIB, $this->user->getTotalUsedTraffic());
        $this->assertSame(220 * Plan::GIB, $this->user->getRemainingTraffic());
        $this->assertSame(50 * Plan::GIB, $this->summary()['traffic_packs'][0]['remaining']);
        $this->travel(32)->days();
        $this->assertAccess($this->base);
    }
}
