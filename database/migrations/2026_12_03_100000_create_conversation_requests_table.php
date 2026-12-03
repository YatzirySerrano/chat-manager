<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sub-requests of a conversation that holds more than one credit request.
     *
     * A field manager (volante) sometimes sends the request template several
     * times in the same conversation, for different clients, so a single
     * `outcome` / `outcome_amount` on the conversation cannot represent it.
     * When the analyst marks «aquí hay más de una solicitud» and splits it,
     * each sub-request is a row here with its own request data (same shape as
     * `conversations.request_fields`), its own credit result and the messages
     * that belong to it. The weekly volante report reads these instead of the
     * single conversation row.
     *
     * A conversation with no rows here keeps behaving as one request (the
     * normal case), so this is additive and never touches existing data.
     */
    public function up(): void
    {
        Schema::create('conversation_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            // The request data of this sub-request: a JSON list of
            // {key, label, value} like conversations.request_fields.
            $table->json('request_fields')->nullable();
            // The messages of the conversation that belong to this sub-request
            // (provenance), as a JSON list of message ids.
            $table->json('message_ids')->nullable();
            $table->string('outcome', 20)->nullable();
            $table->decimal('outcome_amount', 12, 2)->nullable();
            $table->timestamp('outcome_at')->nullable();
            $table->foreignId('outcome_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['conversation_id', 'position']);
            $table->index(['outcome', 'outcome_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_requests');
    }
};
