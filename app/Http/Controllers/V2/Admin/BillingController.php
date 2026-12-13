<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Services\AccessService;
use App\Services\BillingSummary;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BillingController extends Controller
{
    public function show(Request $request, BillingSummary $billing)
    {
        $data = $request->validate([
            'id' => 'required_without:email|integer',
            'email' => 'required_without:id|string',
        ]);
        $user = isset($data['id'])
            ? User::findOrFail($data['id'])
            : User::byEmail($data['email'])->firstOrFail();

        return $this->success([
            'id' => $user->id,
            'email' => $user->email,
            'billing' => $billing->forUser($user),
        ]);
    }

    public function setAccess(Request $request, AccessService $access)
    {
        $data = $request->validate([
            'id' => 'required|integer|exists:v2_user,id',
            'group_id' => 'present|nullable|integer|exists:v2_server_group,id',
            'expires_at' => 'nullable|integer|min:' . (now()->timestamp + 1),
        ]);

        return DB::transaction(function () use ($data, $access) {
            $user = User::lockForUpdate()->findOrFail($data['id']);
            if ($user->orders()->where('type', Order::TYPE_GROUP_ACCESS)
                ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING])->exists()) {
                return $this->fail([409, '该用户有待处理的权限计划订单']);
            }

            $access->setAccess($user, $data['group_id'], $data['expires_at'] ?? null);
            $user->saveOrFail();
            return $this->success(true);
        });
    }
}
