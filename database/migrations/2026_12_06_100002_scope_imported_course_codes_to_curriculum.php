<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table): void {
            // 0 is the shared catalog. Imported records retain the originating curriculum ID.
            $table->unsignedBigInteger('import_curriculum_scope')->default(0);
        });
        Schema::table('courses', function (Blueprint $table): void {
            $table->unique(['course_code', 'department_id', 'code_program_scope', 'import_curriculum_scope'], 'courses_code_catalog_unique');
        });
        Schema::table('courses', fn (Blueprint $table) => $table->dropUnique('courses_code_owner_unique'));
    }

    public function down(): void
    {
        if (DB::table('courses')->where('import_curriculum_scope', '!=', 0)->exists()) {
            throw new RuntimeException('This migration cannot be rolled back after independent curriculum courses have been imported.');
        }

        Schema::table('courses', function (Blueprint $table): void {
            $table->unique(['course_code', 'department_id', 'code_program_scope'], 'courses_code_owner_unique');
        });
        Schema::table('courses', fn (Blueprint $table) => $table->dropUnique('courses_code_catalog_unique'));
        Schema::table('courses', fn (Blueprint $table) => $table->dropColumn('import_curriculum_scope'));
    }
};
