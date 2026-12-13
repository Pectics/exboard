<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\NormalizesEmail;
use App\Models\Plan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OrderAssign extends FormRequest
{
    use NormalizesEmail;
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'plan_id' => 'required|integer',
            'replace_access' => 'sometimes|boolean',
            'email' => 'required|email:strict|max:64',
            'total_amount' => 'required|integer|min:0|max:2147483647',
            'period' => ['required', 'string', Rule::in([...array_keys(Plan::LEGACY_PERIOD_MAPPING), ...Plan::LEGACY_PERIOD_MAPPING])],
        ];
    }

    public function messages()
    {
        return [
            'plan_id.required' => '订阅不能为空',
            'email.required' => '邮箱不能为空',
            'total_amount.required' => '支付金额不能为空',
            'period.required' => '订阅周期不能为空',
            'period.in' => '订阅周期格式有误'
        ];
    }
}
