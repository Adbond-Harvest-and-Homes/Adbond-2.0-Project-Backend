<?php

namespace app\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InstallmentDiscountResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            "duration" => $this->duration,
            "isInstallment" => $this->duration > 0,
            "label" => $this->duration > 0 ? $this->duration." Months" : "Outright",
            "discount" => $this->discount,
            // Set only on an outright option whose full-payment discount is a fixed naira amount
            "discountAmount" => $this->discount_amount ?? null,
            "interest" => $this->interest ?? 0,
            "projectTypeId" => $this->project_type_id,
            "projectType" => $this->projectType?->name
        ];
    }
}
