<?php

namespace App\Observers;

use App\Jobs\NodeUserSyncJob;
use App\Models\User;
use App\Services\AccessService;
use App\Services\TrafficResetService;

class UserObserver
{
  public bool $afterCommit = true;

  public function __construct(
    private readonly TrafficResetService $trafficResetService
  ) {
  }

  public function updating(User $user): void
  {
    if ($user->isDirty(['access_group_id', 'access_expires_at'])
      || ($user->isDirty('expired_at') && array_key_exists('billing_sync_at', $user->getAttributes())
        && ($user->access_group_id || $user->trafficPacks()->exists()))) {
      app(AccessService::class)->scheduleSync($user);
    }
  }

  public function updated(User $user): void
  {
    // With $afterCommit = true, isDirty() is always false after commit.
    // Use wasChanged() to detect what was actually modified.
    $syncFields = ['group_id', 'uuid', 'speed_limit', 'device_limit', 'banned', 'expired_at', 'transfer_enable', 'u', 'd', 'plan_id', 'access_group_id', 'access_expires_at'];
    $needsSync = $user->wasChanged($syncFields);
    $oldGroups = [];
    if ($user->wasChanged(['group_id', 'expired_at', 'access_group_id', 'access_expires_at'])) {
      // getOriginal() already contains the new values after the transaction has committed.
      $old = $user->getPrevious() + $user->getAttributes();
      $oldGroups = [$old['access_group_id'] ?? null, $old['group_id'] ?? null, admin_setting('default_group_id')];
    }

    if ($user->wasChanged(['plan_id', 'expired_at'])) {
      $this->recalculateNextResetAt($user);
    }

    if ($needsSync) {
      NodeUserSyncJob::dispatch($user->id, 'updated', $oldGroups);
    }
  }

  public function created(User $user): void
  {
    $this->recalculateNextResetAt($user);
    NodeUserSyncJob::dispatch($user->id, 'created');
  }

  public function deleted(User $user): void
  {
    NodeUserSyncJob::dispatch($user->id, 'deleted', [
      $user->access_group_id, $user->group_id, admin_setting('default_group_id'),
    ]);
  }

  /**
   * 根据当前用户状态重新计算 next_reset_at
   */
  private function recalculateNextResetAt(User $user): void
  {
    $user->refresh();
    User::withoutEvents(function () use ($user) {
      $nextResetTime = $this->trafficResetService->calculateNextResetTime($user);
      $user->next_reset_at = $nextResetTime?->timestamp;
      $user->save();
    });
  }
}
