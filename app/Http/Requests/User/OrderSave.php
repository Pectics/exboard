<?php

namespace App\Http\Requests\User;

use App\Models\Plan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OrderSave extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'plan_id' => 'required|integer',
            'coupon_code' => 'nullable|string|max:255',
            'replace_access' => 'sometimes|boolean',
            'period' => ['required', 'string', Rule::in([...array_keys(Plan::LEGACY_PERIOD_MAPPING), ...Plan::LEGACY_PERIOD_MAPPING])],
        ];
    }

    public function messages()
    {
        return [
            'plan_id.required' => __('Plan ID cannot be empty'),
            'period.required' => __('Plan period cannot be empty'),
            'period.in' => __('Wrong plan period')
        ];
    }
}
