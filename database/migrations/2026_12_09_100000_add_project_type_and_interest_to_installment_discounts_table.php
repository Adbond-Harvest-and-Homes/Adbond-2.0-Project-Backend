<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

use Database\Seeders\PaymentPlanDiscounts;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Installment discounts become per project type (category) and can carry interest.
     * Rows with no project_type_id are the existing general rows, used for categories
     * that have no rows of their own. A duration of 0 means outright (full) payment.
     */
    public function up(): void
    {
        Schema::table('installment_discounts', function (Blueprint $table) {
            $table->foreignId('project_type_id')->nullable()->after('id')->constrained('project_types')->nullOnDelete();
            $table->double('interest')->default(0)->after('discount');
        });

        // Load the Land, Agro and Homes payment plans
        (new PaymentPlanDiscounts)->run();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('installment_discounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_type_id');
            $table->dropColumn('interest');
        });
    }
};
