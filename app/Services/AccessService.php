<?php

namespace App\Services;

use App\Jobs\NodeUserSyncJob;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class AccessService
{
    /** Same precedence as User::effectiveGroupId and User::isAvailable, in bulk for node pulls. */
    public function availableUsers(?array $groupIds = null): Builder
    {
        $at = now()->timestamp;
        $default = (int) admin_setting('default_group_id', 0);
        $group = DB::raw("CASE
            WHEN access_group_id IS NOT NULL AND (access_expires_at IS NULL OR access_expires_at > {$at})
                THEN access_group_id
            WHEN group_id > 0 AND (expired_at IS NULL OR expired_at > {$at}) THEN group_id
            ELSE {$default} END");

        return User::query()
            ->where('banned', false)
            ->when($groupIds === null,
                fn (Builder $q) => $q->where($group, '>', 0),
                fn (Builder $q) => $q->whereIn($group, array_filter(array_map('intval', $groupIds))))
            ->where(function (Builder $query) use ($at) {
                $query->where(fn (Builder $q) => $q->whereRaw('u + d < transfer_enable')
                    ->where(fn (Builder $q) => $q->whereNull('expired_at')->orWhere('expired_at', '>', $at)))
                    ->orHas('usableTrafficPacks');
            });
    }

    /** Direct assignments can be permanent. Paid plans always supply a deadline. */
    public function setAccess(User $user, ?int $groupId, ?int $expiresAt, ?int $planId = null): void
    {
        $user->access_group_id = $groupId;
        $user->access_plan_id = $groupId ? $planId : null;
        $user->access_expires_at = $groupId ? $expiresAt : null;
    }

    /**
     * Reads enforce expiry immediately. This cursor only schedules WebSocket notifications.
     * The caller holds the user lock and persists the resulting timestamp.
     */
    public function scheduleSync(User $user): void
    {
        $at = now()->timestamp;
        if ($user->access_group_id && !$user->hasGroupAccess($at)) {
            $user->billing_sync_at = $at;
            return;
        }
        $packDeadline = $user->trafficPacks()->usable($at)->min('expires_at');
        $dates = [$packDeadline, $user->access_expires_at, $user->expired_at];
        $future = array_filter($dates, fn ($date) => $date !== null && $date > $at);

        $user->billing_sync_at = $future ? min($future) : null;
    }

    public function syncDue(): int
    {
        $count = 0;
        User::where('billing_sync_at', '<=', now()->timestamp)->select('id')->lazyById(500)
            ->each(function (User $record) use (&$count) {
                DB::transaction(function () use ($record, &$count) {
                    $user = User::whereKey($record->id)->where('billing_sync_at', '<=', now()->timestamp)
                        ->lockForUpdate()->first();
                    if (!$user) {
                        return;
                    }

                    if ($user->access_group_id && !$user->hasGroupAccess(now()->timestamp)) {
                        // UserObserver also removes the previous override from its nodes.
                        $this->setAccess($user, null, null);
                    } else {
                        // A subscription expiry may move a pack holder back to the default group.
                        NodeUserSyncJob::dispatch($user->id, 'updated', $user->group_id)->afterCommit();
                        $this->scheduleSync($user);
                    }

                    $user->saveOrFail();
                    $count++;
                });
            });

        return $count;
    }
}
