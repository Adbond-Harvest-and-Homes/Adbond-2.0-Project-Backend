<?php

namespace app\Services;

use app\Models\Discount;
use app\Models\InstallmentDiscount;

use app\Enums\DiscountType;

use app\Helpers;

class DiscountService
{
    public function getFullPayment()
    {
        return Discount::fullPayment();
    }

    /**
     * All installment plans: the general ones and every category's, for admins.
     * Pass a project type id to list only that category's plans.
     */
    public function getInstallmentDurations($projectTypeId = null)
    {
        $query = InstallmentDiscount::with("projectType");
        if ($projectTypeId) $query->where("project_type_id", $projectTypeId);
        return $query->orderBy("project_type_id", "ASC")->orderBy("duration", "ASC")->get();
    }

    /**
     * The general plans (not tied to a category).
     */
    public function getGeneralInstallmentDurations()
    {
        return InstallmentDiscount::whereNull("project_type_id")->orderBy("duration", "ASC")->get();
    }

    public function getInstallmentDuration($duration, $projectTypeId = null)
    {
        return InstallmentDiscount::where("duration", $duration)
            ->when($projectTypeId, fn ($q) => $q->where("project_type_id", $projectTypeId), fn ($q) => $q->whereNull("project_type_id"))
            ->first();
    }

    /**
     * Whether a category (project type) has its own payment plans.
     */
    public function categoryHasPlans($projectTypeId): bool
    {
        return $projectTypeId ? InstallmentDiscount::where("project_type_id", $projectTypeId)->exists() : false;
    }

    /**
     * The plans a client can choose for a package: its category's plans if it has any,
     * otherwise the general installment plans.
     */
    public function plansForPackage($package)
    {
        $projectTypeId = $package?->project?->project_type_id;
        if ($this->categoryHasPlans($projectTypeId)) {
            return InstallmentDiscount::with("projectType")->where("project_type_id", $projectTypeId)->orderBy("duration", "ASC")->get();
        }
        return $this->getGeneralInstallmentDurations();
    }

    public function getBondDiscounts()
    {
        return collect([Discount::bond(), Discount::bondInstallment()])->filter();
    }

    public function updateDiscount($data)
    {
        $attributes = ["discount" => $data['discount']];
        if (isset($data['measurement'])) $attributes["discount_measurement"] = $data['measurement'];

        // Match the same row the read paths (Discount::bond(), fullPayment(), etc.) resolve to,
        // since "type" isn't unique and updateOrCreate() would otherwise match an arbitrary row.
        $discount = Discount::where("type", $data['type'])->latest("id")->first();

        if ($discount) {
            $discount->update($attributes);
            return $discount;
        }

        return Discount::create(array_merge(["type" => $data['type']], $attributes));
    }

    /**
     * Create or update plans. Each plan is matched by its category (projectTypeId, or
     * none for a general plan) and duration.
     */
    public function updateInstallmentDiscounts($data)
    {
        foreach ($data['installments'] ?? [] as $installment) {
            $projectTypeId = $installment['projectTypeId'] ?? null;
            $installmentDiscount = $this->getInstallmentDuration($installment['duration'], $projectTypeId);
            if (!$installmentDiscount) {
                $installmentDiscount = new InstallmentDiscount;
                $installmentDiscount->project_type_id = $projectTypeId;
                $installmentDiscount->duration = $installment['duration'];
            }
            $installmentDiscount->discount = $installment['discount'];
            if (array_key_exists('interest', $installment)) $installmentDiscount->interest = $installment['interest'] ?? 0;
            $installmentDiscount->save();
        }
    }

    /**
     * Add plans; a plan that already exists for that category and duration is left as is.
     */
    public function addInstallmentDiscounts($data)
    {
        foreach ($data['installments'] ?? [] as $installment) {
            $projectTypeId = $installment['projectTypeId'] ?? null;
            if ($this->getInstallmentDuration($installment['duration'], $projectTypeId)) continue;

            InstallmentDiscount::create([
                "project_type_id" => $projectTypeId,
                "duration" => $installment['duration'],
                "discount" => $installment['discount'],
                "interest" => $installment['interest'] ?? 0
            ]);
        }
    }

    public function delete($installment)
    {
        $installment->delete();
    }
}
