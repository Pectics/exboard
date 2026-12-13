<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PlanSave;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\NodeSyncService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PlanController extends Controller
{
    public function fetch(Request $request)
    {
        $request->validate(['product_type' => 'sometimes|in:subscription,traffic,group,addons,all']);
        $plans = Plan::catalog($request->input('product_type', Plan::TYPE_SUBSCRIPTION))
            ->orderBy('sort', 'ASC')
            ->with([
                'group:id,name'
            ])
            ->withCount([
                'users',
                'users as active_users_count' => function ($query) {
                    $query->where(function ($q) {
                        $q->where('expired_at', '>', time())
                          ->orWhereNull('expired_at');
                    });
                }
            ])
            ->get();

        return $this->success($plans);
    }

    public function save(PlanSave $request)
    {
        $params = $request->validated();
        $type = $params['product_type'] ?? Plan::TYPE_SUBSCRIPTION;
        unset($params['force_update']);
        if ($type !== Plan::TYPE_SUBSCRIPTION) {
            $params['traffic_validity_days'] ??= null;
            $params['reset_traffic_method'] = Plan::RESET_TRAFFIC_NEVER;
            $params['capacity_limit'] = null;
            $params['prices'] = $request->input('prices');
        }
        
        if ($request->input('id')) {
            $plan = Plan::find($request->input('id'));
            if (!$plan) {
                return $this->fail([400202, '该订阅不存在']);
            }
            if ($type !== $plan->product_type) {
                return $this->fail([422, '不能更改已有商品的类型']);
            }

            DB::beginTransaction();
            try {
                $plan->fill($params);
                if (!$plan->isAddon() && $request->boolean('force_update')) {
                    $subscribers = User::where('plan_id', $plan->id);
                    $groups = (clone $subscribers)->distinct()->pluck('group_id')
                        ->merge((clone $subscribers)->distinct()->pluck('access_group_id'))
                        ->push($plan->group_id, admin_setting('default_group_id'))->filter()->unique();
                    $subscribers->update([
                        ...$plan->only(['group_id', 'speed_limit', 'device_limit']),
                        'transfer_enable' => $plan->transfer_enable * Plan::GIB,
                    ]);
                    DB::afterCommit(fn () => $groups->each(fn ($id) => NodeSyncService::notifyUsersUpdatedByGroup($id)));
                }
                $plan->saveOrFail();
                DB::commit();
                return $this->success(true);
            } catch (\Exception $e) {
                DB::rollBack();
                Log::error($e);
                return $this->fail([500, '保存失败']);
            }
        }
        if (!Plan::create($params)) {
            return $this->fail([500, '创建失败']);
        }
        return $this->success(true);
    }

    public function drop(Request $request)
    {
        $id = $request->validate(['id' => 'required|integer'])['id'];
        return DB::transaction(function () use ($id) {
            $plan = Plan::lockForUpdate()->find($id);
            if (!$plan) {
                return $this->fail([400202, '该商品不存在']);
            }
            if (Order::where('plan_id', $id)->exists()) {
                return $this->fail([400201, '该商品下存在订单，无法删除']);
            }
            if (User::where('plan_id', $id)->orWhere('access_plan_id', $id)->exists()) {
                return $this->fail([400201, '该商品下存在用户，无法删除']);
            }
            return $this->success($plan->delete());
        });
    }

    public function update(Request $request)
    {
        $updateData = $request->only([
            'show',
            'renew',
            'sell'
        ]);

        $plan = Plan::find($request->input('id'));
        if (!$plan) {
            return $this->fail([400202, '该订阅不存在']);
        }

        try {
            $plan->update($updateData);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '保存失败']);
        }

        return $this->success(true);
    }

    public function sort(Request $request)
    {
        $params = $request->validate([
            'ids' => 'required|array'
        ]);

        try {
            DB::beginTransaction();
            foreach ($params['ids'] as $k => $v) {
                if (!Plan::find($v)->update(['sort' => $k + 1])) {
                    throw new \Exception();
                }
            }
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e);
            return $this->fail([500, '保存失败']);
        }
        return $this->success(true);
    }
}
