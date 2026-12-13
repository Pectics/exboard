<?php

namespace Tests\Feature\Billing;

use App\Models\Order;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\User;
use App\Services\BillingSummary;
use App\Services\PlanService;
use App\Services\ServerService;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

abstract class BillingTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected int $base;
    protected int $standard;
    protected int $premium;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['base', 'standard', 'premium'] as $name) {
            $group = new ServerGroup();
            $group->name = $name;
            $group->saveOrFail();
            $this->{$name} = $group->id;
        }
        admin_setting(['default_group_id' => $this->base]);
        $this->user = User::create([
            'email' => 'billing@example.com',
            'password' => 'test',
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(),
            'balance' => 100000,
            'expired_at' => null,
            'is_admin' => true,
        ])->refresh();
        Sanctum::actingAs($this->user);
    }

    protected function product(string $type, array $overrides = []): Plan
    {
        $specific = match ($type) {
            Plan::TYPE_SUBSCRIPTION => [
                'group_id' => $this->standard, 'transfer_enable' => 100,
                'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
                'prices' => ['monthly' => 10, 'reset_traffic' => 3, 'onetime' => 60],
            ],
            Plan::TYPE_GROUP => [
                'group_id' => $this->premium, 'prices' => ['monthly' => 2, 'yearly' => 20],
            ],
            Plan::TYPE_TRAFFIC => [
                'transfer_enable' => 50, 'prices' => ['onetime' => 5.55],
            ],
        };

        return Plan::create(array_merge([
            'name' => $type,
            'product_type' => $type,
            'sell' => true, 'show' => true, 'renew' => true, 'capacity_limit' => null,
            'reset_traffic_method' => Plan::RESET_TRAFFIC_NEVER,
        ], $specific, $overrides))->refresh();
    }

    protected function subscription(array $overrides = []): Plan
    {
        $plan = $this->product(Plan::TYPE_SUBSCRIPTION);
        $this->user->update(array_merge([
            'plan_id' => $plan->id,
            'group_id' => $this->standard,
            'transfer_enable' => 100 * Plan::GIB,
            'u' => 8 * Plan::GIB,
            'd' => 22 * Plan::GIB,
            'expired_at' => now()->addMonths(3)->timestamp,
            'speed_limit' => 40, 'device_limit' => 3,
        ], $overrides));
        $this->user->refresh();
        return $plan;
    }

    protected function purchase(Plan $plan, string $period = 'onetime', bool $replace = false): Order
    {
        $trade = $this->postJson('/api/v1/user/order/save', [
            'plan_id' => $plan->id, 'period' => PlanService::getLegacyPeriod($period),
            'replace_access' => $replace,
        ])->assertOk()->json('data');

        $this->postJson('/api/v1/user/order/checkout', ['trade_no' => $trade])
            ->assertOk()->assertJsonPath('data', true);

        $this->user->refresh();
        $order = Order::where('trade_no', $trade)->firstOrFail();
        $this->assertSame(Order::STATUS_COMPLETED, $order->status);
        return $order;
    }

    protected function summary(): array
    {
        return app(BillingSummary::class)->forUser($this->user->refresh());
    }

    protected function assertAccess(?int $groupId): void
    {
        $user = $this->user->refresh();
        $this->assertSame($groupId !== null, $user->isAvailable());
        $this->assertSame($groupId !== null, $this->summary()['available']);
        foreach ([$this->base, $this->standard, $this->premium] as $id) {
            $node = new Server(['group_ids' => [(string) $id]]);
            $this->assertSame(
                $id === $groupId ? [$user->id] : [],
                ServerService::getAvailableUsers($node)->pluck('id')->all(),
                "Wrong users for group $id"
            );
        }
    }
}
