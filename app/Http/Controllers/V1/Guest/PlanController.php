<?php

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\Controller;
use App\Http\Resources\PlanResource;
use App\Models\Plan;
use App\Services\PlanService;
use Auth;
use Illuminate\Http\Request;

class PlanController extends Controller
{

    protected $planService;
    public function __construct(PlanService $planService)
    {
        $this->planService = $planService;
    }
    public function fetch(Request $request)
    {
        $request->validate(['product_type' => 'sometimes|in:subscription,traffic,group,addons']);
        $plan = $this->planService->getAvailablePlans($request->input('product_type', Plan::TYPE_SUBSCRIPTION));
        return $this->success(PlanResource::collection($plan));
    }
}
