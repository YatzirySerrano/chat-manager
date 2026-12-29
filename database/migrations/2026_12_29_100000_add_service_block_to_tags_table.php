<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Bloquea la atención»: while a contact carries the tag («PARO DE
 * COLOCACIÓN»), their requests cannot be taken nor completed (ServiceBlocks)
 * and, with a `block_message`, they are told so when they write.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tags', function (Blueprint $table): void {
            $table->boolean('blocks_service')->default(false)->after('is_branch')->index();
            $table->string('block_message', 1000)->nullable()->after('blocks_service');
        });
    }

    public function down(): void
    {
        Schema::table('tags', function (Blueprint $table): void {
            $table->dropIndex(['blocks_service']);
            $table->dropColumn(['blocks_service', 'block_message']);
        });
    }
};
