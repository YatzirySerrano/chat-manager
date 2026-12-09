<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * V.DESEM and OBSERVACIONES as ChatManager last wrote them, so they are
     * written again only when they change in the app (what the team types
     * in the sheet stays until then). Additive and nullable.
     */
    public function up(): void
    {
        Schema::table('synology_sheet_rows', function (Blueprint $table) {
            $table->json('notes')->nullable()->after('values_hash');
        });
    }

    public function down(): void
    {
        Schema::table('synology_sheet_rows', function (Blueprint $table) {
            $table->dropColumn('notes');
        });
    }
};
