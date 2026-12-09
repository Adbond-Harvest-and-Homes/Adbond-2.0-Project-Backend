<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

use app\Enums\ProjectType as ProjectTypeEnum;

return new class extends Migration
{
    /**
     * Agro outright and 3-month plans are now the plain price: no discount, no interest.
     * The rows are kept at 0% rather than deleted: a category with no outright row
     * falls back to the general full-payment discount.
     */
    public function up(): void
    {
        $this->setAgroDiscount(0);
    }

    /**
     * Reverse the migrations: back to 10% off.
     */
    public function down(): void
    {
        $this->setAgroDiscount(10);
    }

    private function setAgroDiscount(float $discount): void
    {
        $agroId = DB::table('project_types')->where('name', ProjectTypeEnum::AGRO->value)->value('id');
        if (!$agroId) return;

        foreach ([0, 3] as $duration) {
            $exists = DB::table('installment_discounts')
                ->where('project_type_id', $agroId)->where('duration', $duration)->exists();

            if ($exists) {
                DB::table('installment_discounts')
                    ->where('project_type_id', $agroId)->where('duration', $duration)
                    ->update(['discount' => $discount, 'interest' => 0, 'updated_at' => now()]);
            } else {
                DB::table('installment_discounts')->insert([
                    'project_type_id' => $agroId,
                    'duration' => $duration,
                    'discount' => $discount,
                    'interest' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }
};
