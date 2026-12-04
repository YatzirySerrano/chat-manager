<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Es sucursal»: a tag that names the sucursal of the contacts carrying it
 * (field managers are tagged «MIACATLAN» + «VOLANTE»). Mesa de Control, the
 * reports and the API take the sucursal of a request from it (BranchResolver).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tags', function (Blueprint $table): void {
            $table->boolean('is_branch')->default(false)->after('description')->index();
        });
    }

    public function down(): void
    {
        Schema::table('tags', function (Blueprint $table): void {
            $table->dropIndex(['is_branch']);
            $table->dropColumn('is_branch');
        });
    }
};
