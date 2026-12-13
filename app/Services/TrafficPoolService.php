<?php

namespace App\Services;

use App\Jobs\NodeUserSyncJob;
use App\Models\TrafficPack;
use App\Models\TrafficResetLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class TrafficPoolService
{
    /** Called with the user locked, inside the transaction that grants the credit. */
    public function credit(User $user, string $name, int $bytes, ?int $expiresAt, ?int $orderId = null): TrafficPack
    {
        if ($bytes <= 0) {
            throw new \InvalidArgumentException('Traffic credits must be positive.');
        }

        $pack = $user->trafficPacks()->create([
            'name' => $name,
            'bytes' => $bytes,
            'expires_at' => $expiresAt,
            'order_id' => $orderId,
        ]);
        app(AccessService::class)->scheduleSync($user);
        NodeUserSyncJob::dispatch($user->id, 'updated', [$user->group_id, $user->access_group_id])->afterCommit();

        return $pack;
    }

    /**
     * Debit the first allowance to expire, including a subscription's next reset.
     * Keep the single atomic increment for accounts without usable packs.
     */
    public function charge(int $userId, int $upload, int $download): void
    {
        if ($upload < 0 || $download < 0 || ($upload === 0 && $download === 0)) {
            return;
        }

        $at = now()->timestamp;
        $updated = User::whereKey($userId)
            ->where('transfer_enable', '>', 0)
            ->where(fn ($query) => $query->whereNull('expired_at')->orWhere('expired_at', '>', $at))
            ->doesntHave('usableTrafficPacks')
            ->toBase()
            ->incrementEach(['u' => $upload, 'd' => $download], ['t' => $at]);
        if ($updated) {
            return;
        }

        DB::transaction(function () use ($userId, $upload, $download) {
            $user = User::lockForUpdate()->find($userId);
            if (!$user) {
                return;
            }

            $at = now()->timestamp;
            $packs = $user->trafficPacks()->usable($at)->inConsumptionOrder()->lockForUpdate()->get();
            // A late scheduled reset must not charge the new period to a paid pack.
            if ($user->shouldResetTraffic()
                && app(TrafficResetService::class)->checkAndReset($user, TrafficResetLog::SOURCE_USER_ACCESS)) {
                $user->refresh();
            }
            $subscriptionLeft = $user->getSubscriptionRemainingTraffic($at);
            $deadline = min($user->expired_at ?? PHP_INT_MAX, $user->next_reset_at ?? PHP_INT_MAX);

            $baseUpload = $baseDownload = 0;
            foreach ($packs as $pack) {
                if ($subscriptionLeft > 0 && $deadline <= ($pack->expires_at ?? PHP_INT_MAX)) {
                    [$baseUpload, $baseDownload] = $this->take($subscriptionLeft, $upload, $download);
                    $subscriptionLeft = 0;
                }

                if ($upload + $download <= 0) {
                    break;
                }
                [$u, $d] = $this->take($pack->remaining(), $upload, $download);
                $pack->u += $u;
                $pack->d += $d;
                $pack->saveOrFail();
            }

            // Node reports can exceed the last allowance. Never carry a negative pack
            // balance into a later purchase. Statistics retain the full node report.
            if ($subscriptionLeft > 0) {
                [$baseUpload, $baseDownload] = $this->take($subscriptionLeft, $upload, $download);
            }
            User::whereKey($userId)->update([
                'u' => $user->u + $baseUpload,
                'd' => $user->d + $baseDownload,
                't' => $at,
            ]);
        }, 3);
    }

    private function take(int $remaining, int &$upload, int &$download): array
    {
        $u = min($remaining, $upload);
        $d = min($remaining - $u, $download);
        $upload -= $u;
        $download -= $d;

        return [$u, $d];
    }
}
