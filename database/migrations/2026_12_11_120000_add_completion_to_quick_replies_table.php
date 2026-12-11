<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Usar al completar solicitud»: a quick reply may be marked as the reply
 * sent to the field manager when a request is completed with a result
 * (`completion_outcome`: approved, rejected, cancelled) and, optionally, only
 * for some request types (`completion_types`: ["Nuevo", "Adicional"]; null
 * for any). Both nullable: existing replies keep working exactly as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quick_replies', function (Blueprint $table): void {
            $table->string('completion_outcome', 20)->nullable()->after('body');
            $table->json('completion_types')->nullable()->after('completion_outcome');
        });
    }

    public function down(): void
    {
        Schema::table('quick_replies', function (Blueprint $table): void {
            $table->dropColumn(['completion_outcome', 'completion_types']);
        });
    }
};
