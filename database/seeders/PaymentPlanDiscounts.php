<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

use app\Models\InstallmentDiscount;
use app\Models\ProjectType;

use app\Enums\ProjectType as ProjectTypeEnum;

/**
 * Default payment plans per category. Duration is in months; 0 means outright payment.
 * A category with no outright row uses the general full-payment discount.
 *
 * Only fills a category that has no plans yet, so rates changed by admins are never overwritten.
 */
class PaymentPlanDiscounts extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $plans = [
            ProjectTypeEnum::LAND->value => [
                ["duration" => 0,  "discount" => 10, "interest" => 0],
                ["duration" => 6,  "discount" => 5,  "interest" => 0],
                ["duration" => 12, "discount" => 0,  "interest" => 0],
                ["duration" => 24, "discount" => 0,  "interest" => 20],
            ],
            ProjectTypeEnum::AGRO->value => [
                // Outright and 3 months: plain price. The outright row must stay (at 0%), or
                // Agro outright would fall back to the general full-payment discount.
                ["duration" => 0,  "discount" => 0,  "interest" => 0],
                ["duration" => 3,  "discount" => 0,  "interest" => 0],
                ["duration" => 6,  "discount" => 0,  "interest" => 5],
                ["duration" => 12, "discount" => 0,  "interest" => 10],
            ],
            ProjectTypeEnum::HOMES->value => [
                // Outright and 6 months: plain price. These plans also price Homes bond packages.
                ["duration" => 0,  "discount" => 0,  "interest" => 0],
                ["duration" => 6,  "discount" => 0,  "interest" => 0],
                ["duration" => 12, "discount" => 0,  "interest" => 10],
                ["duration" => 24, "discount" => 0,  "interest" => 20],
            ],
        ];

        foreach ($plans as $typeName => $rows) {
            $projectType = ProjectType::where("name", $typeName)->first();
            if (!$projectType) continue;
            if (InstallmentDiscount::where("project_type_id", $projectType->id)->exists()) continue;

            foreach ($rows as $row) {
                InstallmentDiscount::create(array_merge($row, ["project_type_id" => $projectType->id]));
            }
        }
    }
}
