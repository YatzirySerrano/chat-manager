<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «¿Tuvo retro?»: how many times the request went back to the field manager,
 * as the analyst confirmed it when completing it. Null = not confirmed, the
 * count is read from the timeline (RequestFeedback). A nullable column added
 * at the end: nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->unsignedTinyInteger('feedback_confirmed')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropColumn('feedback_confirmed');
        });
    }
};
