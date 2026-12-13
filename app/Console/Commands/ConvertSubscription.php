<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\TrafficPoolService;
use App\Services\UserService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Optional cutover for selected accounts. Never invoked by install, update or the scheduler. */
class ConvertSubscription extends Command
{
    protected $signature = 'billing:convert
        {--user=* : 用户 ID，可重复指定}
        {--plan= : 指定原套餐 ID}
        {--apply : 执行转换，默认仅预览}';
    protected $description = '将选定用户的有效套餐余量一次性转为永久流量，保留原组和到期时间并停止套餐重置';

    public function handle(TrafficPoolService $pool, UserService $users): int
    {
        $ids = $this->option('user');
        $plan = $this->option('plan');
        $apply = $this->option('apply');
        if ((!$ids && !$plan) || collect([...$ids, ...($plan === null ? [] : [$plan])])
            ->contains(fn ($value) => !ctype_digit((string) $value) || (int) $value < 1)) {
            $this->error('请使用 --user 或 --plan 指定需要转换的用户或套餐 ID。');
            return self::INVALID;
        }

        $query = User::query()->whereNotNull('plan_id')->whereNull('billing_conversion')
            ->when($ids, fn ($q) => $q->whereIn('id', $ids))
            ->when($plan, fn ($q) => $q->where('plan_id', $plan));
        $count = 0;
        $this->info($apply ? '执行转换' : '仅预览，未写入数据。添加 --apply 执行转换。');

        foreach ((clone $query)->select('id')->lazyById(500) as $row) {
            $bytes = DB::transaction(function () use ($query, $row, $apply, $users, $pool) {
                $user = (clone $query)->lockForUpdate()->find($row->id);
                if (!$user || !$user->isActive() || !$user->plan || !$user->getSubscriptionRemainingTraffic()
                    || $users->isNotCompleteOrderByUserId($user->id)) {
                    return 0;
                }

                $remaining = $user->getSubscriptionRemainingTraffic();
                if ($apply) {
                    $pack = $pool->credit($user, mb_substr('套餐结转 · ' . $user->plan->name, 0, 255), $remaining, null);
                    $user->billing_conversion = [
                        'at' => now()->timestamp,
                        'through_order_id' => $user->orders()->max('id') ?? 0,
                        'pack_id' => $pack->id,
                        'subscription' => $user->only(['plan_id', 'group_id', 'expired_at', 'transfer_enable', 'u', 'd', 'next_reset_at']),
                    ];
                    // Leave the original usage, access, limits and expiry intact.
                    $user->transfer_enable = 0;
                    $user->plan_id = null;
                    $user->next_reset_at = null;
                    $user->saveOrFail();
                }
                return $remaining;
            });

            if ($bytes) {
                $this->line("用户 #{$row->id}  结转 {$bytes} 字节");
                $count++;
            } else {
                $this->warn("跳过用户 #{$row->id}，请检查套餐状态、剩余流量和待处理订单。");
            }
        }

        $this->info(($apply ? '已转换' : '可转换') . " {$count} 位用户");
        return self::SUCCESS;
    }
}
