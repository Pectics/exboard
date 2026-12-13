<?php

namespace App\Http\Resources;

use App\Models\Order;
use App\Models\Plan;
use App\Services\PlanService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'period' => PlanService::getLegacyPeriod((string)$this->period),
            'plan' => $this->whenLoaded('plan', function (Plan $plan) {
                $snapshot = $this->addon;
                if ($snapshot !== null) {
                    $plan = clone $plan;
                    $plan->name = $snapshot['name'];
                    $plan->group_id = $snapshot['group_id'] ?? null;
                    $plan->transfer_enable = isset($snapshot['bytes']) ? intdiv($snapshot['bytes'], Plan::GIB) : null;
                    $plan->traffic_validity_days = $snapshot['validity_days'] ?? null;
                }
                return PlanResource::make($plan);
            }),
            'payment' => $this->whenLoaded('payment', fn() => $this->payment ? [
                'id' => $this->payment->id,
                'name' => $this->payment->name,
                'payment' => $this->payment->payment,
                'icon' => $this->payment->icon,
            ] : null),
        ];
    }
}
