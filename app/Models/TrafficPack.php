<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A single credit to the independent pool. All amounts are bytes.
 * @property int $id
 * @property int $user_id
 * @property int|null $order_id
 * @property string $name
 * @property int $bytes
 * @property int $u
 * @property int $d
 * @property int|null $expires_at
 */
class TrafficPack extends Model
{
    protected $table = 'v2_traffic_pack';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $attributes = ['u' => 0, 'd' => 0];
    protected $casts = [
        'bytes' => 'integer',
        'u' => 'integer',
        'd' => 'integer',
        'expires_at' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    /**
     * @param Builder<TrafficPack> $query
     * @return Builder<TrafficPack>
     */
    public function scopeUnexpired(Builder $query, int $at): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $at));
    }

    /**
     * @param Builder<TrafficPack> $query
     * @return Builder<TrafficPack>
     */
    public function scopeUsable(Builder $query, int $at): Builder
    {
        return $query->unexpired($at)->whereRaw('u + d < bytes');
    }

    /**
     * @param Builder<TrafficPack> $query
     * @return Builder<TrafficPack>
     */
    public function scopeInConsumptionOrder(Builder $query): Builder
    {
        return $query->orderByRaw('CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('expires_at')->orderBy('id');
    }

    public function remaining(): int
    {
        return max(0, $this->bytes - $this->u - $this->d);
    }
}
