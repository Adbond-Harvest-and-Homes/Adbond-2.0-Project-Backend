<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

use app\Enums\ProjectType as ProjectTypeEnum;

return new class extends Migration
{
    /**
     * Homes outright is now the plain price, like 6 months. Without an outright row,
     * Homes outright fell back to the general full-payment discount; a 0% row stops that.
     * The Homes plans now also price Homes bond packages (see DiscountService).
     */
    public function up(): void
    {
        $homesId = DB::table('project_types')->where('name', ProjectTypeEnum::HOMES->value)->value('id');
        if (!$homesId) return;

        $query = DB::table('installment_discounts')->where('project_type_id', $homesId)->where('duration', 0);
        if ($query->exists()) {
            $query->update(['discount' => 0, 'interest' => 0, 'updated_at' => now()]);
        } else {
            DB::table('installment_discounts')->insert([
                'project_type_id' => $homesId,
                'duration' => 0,
                'discount' => 0,
                'interest' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Reverse the migrations: remove the row, so Homes outright uses the full-payment discount again.
     */
    public function down(): void
    {
        $homesId = DB::table('project_types')->where('name', ProjectTypeEnum::HOMES->value)->value('id');
        if (!$homesId) return;

        DB::table('installment_discounts')->where('project_type_id', $homesId)->where('duration', 0)->delete();
    }
};
