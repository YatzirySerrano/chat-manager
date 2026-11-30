<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Mesa de Control» (docs/mesa-de-control.md). New tables only: nothing
 * existing changes.
 *
 * - control_desk_schedules: the weekly schedule of each analyst, one row per
 *   ISO weekday (1 = Monday … 7 = Sunday): requests expected (`goal`), net
 *   working minutes and person-minutes available.
 * - control_desk_day_overrides: incidences of one day (vacations, permits,
 *   absences, half days…); a null value takes the one of the schedule.
 * - request_reprocesses: «Registrar reproceso» on a request, with its cause.
 * - control_desk_findings: findings and action plans written on a board
 *   (the team panel or one analyst) for a period.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('control_desk_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('weekday');
            $table->unsignedSmallInteger('goal')->default(0);
            $table->unsignedSmallInteger('net_minutes')->default(0);
            $table->unsignedSmallInteger('available_minutes')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'weekday']);
        });

        Schema::create('control_desk_day_overrides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedSmallInteger('goal')->nullable();
            $table->unsignedSmallInteger('net_minutes')->nullable();
            $table->unsignedSmallInteger('available_minutes')->nullable();
            $table->string('reason', 160)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'date']);
            $table->index('date');
        });

        Schema::create('request_reprocesses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->string('cause', 20);
            $table->string('note', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['conversation_id', 'cause']);
        });

        Schema::create('control_desk_findings', function (Blueprint $table) {
            $table->id();
            $table->string('scope', 20);
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('period_type', 10);
            $table->date('period_start');
            $table->date('period_end');
            $table->text('finding');
            $table->text('action')->nullable();
            $table->string('responsible', 160)->nullable();
            $table->date('due_date')->nullable();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['scope', 'user_id', 'period_start', 'period_end'], 'control_desk_findings_board_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('control_desk_findings');
        Schema::dropIfExists('request_reprocesses');
        Schema::dropIfExists('control_desk_day_overrides');
        Schema::dropIfExists('control_desk_schedules');
    }
};
