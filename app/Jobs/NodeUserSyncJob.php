<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\NodeSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class NodeUserSyncJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 2;
    public $timeout = 10;

    public function __construct(
        private readonly int $userId,
        private readonly string $action,
        private readonly int|array|null $oldGroupId = null
    ) {
        $this->onQueue('node_sync');
    }

    public function handle(): void
    {
        $user = User::find($this->userId);

        $current = $user?->effectiveGroupId();
        foreach (array_unique(array_filter((array) $this->oldGroupId)) as $groupId) {
            if ((int) $groupId !== $current) {
                NodeSyncService::notifyUserRemovedFromGroup($this->userId, (int) $groupId);
            }
        }
        if ($user && $this->action !== 'deleted') {
            NodeSyncService::notifyUserChanged($user);
        }
    }
}
