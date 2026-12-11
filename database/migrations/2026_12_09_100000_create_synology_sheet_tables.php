<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * «ATENCION A SOLICITUDES» in Synology Spreadsheet (config/synology_sheets.php).
     *
     * synology_sheet_syncs: one row per conversation waiting for, or done
     * with, its write to the sheet (state, attempts, the last error and when
     * to try again), so a NAS that does not answer only delays it.
     *
     * synology_sheet_rows: where each request landed (tab and row) under its
     * key (CM-{conversation}-{n}, also written in column X so the row is found
     * again if the team sorts or filters), with a hash of what was written to
     * skip unchanged rows. Additive: no existing table changes.
     */
    public function up(): void
    {
        Schema::create('synology_sheet_syncs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('state', 16)->default('pending')->index();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error', 500)->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('next_attempt_at')->nullable()->index();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('synology_sheet_rows', function (Blueprint $table) {
            $table->id();
            $table->string('row_key', 64)->unique();
            $table->foreignId('conversation_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->string('sheet_title', 120);
            $table->unsignedInteger('row_number');
            $table->char('values_hash', 64);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('synology_sheet_rows');
        Schema::dropIfExists('synology_sheet_syncs');
    }
};
