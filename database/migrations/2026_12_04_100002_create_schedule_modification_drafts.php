<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schedule_modification_drafts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('schedule_submission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('base_token', 64);
            $table->unsignedInteger('revision')->default(0);
            $table->json('placements');
            $table->unique(['schedule_submission_id', 'user_id'], 'schedule_modification_draft_owner');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('schedule_modification_drafts');
    }
};
