<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Production's clients table is missing client_identification_id even though the migration that adds it
     * (2025_02_21_090252) is recorded as run, so saving a client's ID fails. Add it where it's missing and link
     * each client to their latest identification record.
     */
    public function up(): void
    {
        if (!Schema::hasColumn('clients', 'client_identification_id')) {
            Schema::table('clients', function (Blueprint $table) {
                $table->foreignId("client_identification_id")->nullable()->after("photo_id");
            });
        }

        DB::table('clients')
            ->whereNull('client_identification_id')
            ->whereIn('id', DB::table('client_identifications')->select('client_id'))
            ->update([
                'client_identification_id' => DB::raw('(select max(ci.id) from client_identifications ci where ci.client_id = clients.id)'),
            ]);
    }

    /**
     * The column belongs to 2025_02_21_090252_add_identification_to_clients_table, so it is left in place.
     */
    public function down(): void
    {
        //
    }
};
