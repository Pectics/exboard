<?php

namespace App\Console\Commands;

use App\Services\AccessService;
use Illuminate\Console\Command;

class SyncBilling extends Command
{
    protected $signature = 'billing:sync';
    protected $description = '同步流量包、权限计划和套餐到期后的节点权限';

    public function handle(AccessService $access): int
    {
        $count = $access->syncDue();
        $this->info("已处理 {$count} 位用户的到期权益。");
        return self::SUCCESS;
    }
}
