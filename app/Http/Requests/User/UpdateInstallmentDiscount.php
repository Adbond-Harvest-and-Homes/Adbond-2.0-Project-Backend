<?php

namespace app\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;
use app\Http\Requests\BaseRequest;

class UpdateInstallmentDiscount extends BaseRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            "installments" => "required|array",
            "installments.*" => "array",
            // Duration in months; 0 means outright (full) payment
            "installments.*.duration" => "required|integer|min:0",
            "installments.*.discount" => "required|numeric|min:0|max:100",
            "installments.*.interest" => "nullable|numeric|min:0|max:100",
            // Category (Land, Agro, Homes) the plan belongs to; leave out for a general plan
            "installments.*.projectTypeId" => "nullable|integer|exists:project_types,id"
        ];
    }
}
