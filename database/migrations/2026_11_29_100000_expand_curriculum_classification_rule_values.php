<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('curriculum_classification_rules', function (Blueprint $table): void {
            $table->string('match_value', 255)->change();
        });
    }

    public function down(): void
    {
        // Retain the expanded column so rollback preserves stored course codes.
    }
};
