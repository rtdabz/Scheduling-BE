<?php

use App\Services\Curriculum\SeparateProgramCourseRecords;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('courses', 'split_from_course_id')) {
            Schema::table('courses', fn (Blueprint $table) => $table->unsignedBigInteger('split_from_course_id')->nullable()->index());
        }

        app(SeparateProgramCourseRecords::class)->run();
    }

    public function down(): void
    {
        // Approved history uses this mapping to resolve the new program-owned course IDs.
    }
};
