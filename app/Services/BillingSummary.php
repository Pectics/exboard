<?php

namespace App\Services;

use App\Models\TrafficPack;
use App\Models\User;

/**
 * Read-only totals for API clients. Never write pooled totals into subscription counters.
 */
class BillingSummary
{
    public function forUser(User $user): array
    {
        $at = now()->timestamp;
        $inDate = $user->subscriptionInDate($at);
        $subscriptionLeft = $user->getSubscriptionRemainingTraffic($at);
        $access = $user->hasGroupAccess($at);
        $group = $user->effectiveGroupId($at);
        $default = (int) admin_setting('default_group_id', 0) ?: null;

        $packs = $user->relationLoaded('trafficPacks')
            ? $user->trafficPacks->filter(fn (TrafficPack $pack) => $pack->expires_at === null || $pack->expires_at > $at)
            : $user->trafficPacks()->unexpired($at)->inConsumptionOrder()->get();
        $remaining = $subscriptionLeft + $packs->sum(fn (TrafficPack $pack) => $pack->remaining());
        $upload = ($inDate ? (int) $user->u : 0) + $packs->sum('u');
        $download = ($inDate ? (int) $user->d : 0) + $packs->sum('d');

        // A client can only display one expiry. Access and usable traffic must both last until then.
        $trafficUntil = $subscriptionLeft > 0 ? ($user->expired_at ?? PHP_INT_MAX) : 0;
        foreach ($packs as $pack) {
            if ($pack->remaining() > 0) {
                $trafficUntil = max($trafficUntil, $pack->expires_at ?? PHP_INT_MAX);
            }
        }
        $accessUntil = $default ? PHP_INT_MAX : max(
            $inDate && $user->group_id ? ($user->expired_at ?? PHP_INT_MAX) : 0,
            $access ? ($user->access_expires_at ?? PHP_INT_MAX) : 0
        );
        $expires = min($accessUntil, $trafficUntil);

        return [
            'subscription' => [
                'plan_id' => $user->plan_id,
                'group_id' => $user->group_id,
                'expired_at' => $user->expired_at,
                'next_reset_at' => $user->next_reset_at,
                'transfer_enable' => (int) $user->transfer_enable,
                'u' => (int) $user->u,
                'd' => (int) $user->d,
                'remaining' => $subscriptionLeft,
            ],
            'traffic_packs' => $packs->map(fn (TrafficPack $pack) => [
                'id' => $pack->id,
                'name' => $pack->name,
                'bytes' => $pack->bytes,
                'remaining' => $pack->remaining(),
                'expires_at' => $pack->expires_at,
            ])->values()->all(),
            'access' => $access ? [
                'plan_id' => $user->access_plan_id,
                'name' => $user->access_plan_id ? $user->accessPlan?->name : null,
                'group_id' => $user->access_group_id,
                'expires_at' => $user->access_expires_at,
            ] : null,
            'default_group_id' => $default,
            'effective_group_id' => $group,
            'u' => $upload,
            'd' => $download,
            'transfer_enable' => $upload + $download + $remaining,
            'remaining' => $remaining,
            'available' => !$user->banned && $group && $remaining > 0,
            'expires_at' => $expires === PHP_INT_MAX ? null : $expires,
        ];
    }

    /** A clone keeps protocol adapters and old API fields working without affecting billing. */
    public function forDisplay(User $user, bool $client = false): User
    {
        $summary = $this->forUser($user);
        $view = clone $user;
        $view->unsetRelation('accessPlan')->unsetRelation('trafficPacks');
        $view->billing = $summary;
        $view->group_id = $summary['effective_group_id'];
        if ($summary['traffic_packs']) {
            $view->u = $summary['u'];
            $view->d = $summary['d'];
            $view->transfer_enable = $summary['transfer_enable'];
            if ($client || !$user->plan_id) {
                $view->expired_at = $summary['expires_at'];
            }
        }
        return $view;
    }
}
