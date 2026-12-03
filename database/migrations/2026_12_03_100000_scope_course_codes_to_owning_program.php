<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table): void {
            $table->unsignedBigInteger('code_program_scope')->virtualAs('COALESCE(program_id, 0)');
            $table->unique(['course_code', 'department_id', 'code_program_scope'], 'courses_code_owner_unique');
        });
        Schema::table('courses', fn (Blueprint $table) => $table->dropUnique(['course_code', 'department_id']));
    }

    public function down(): void
    {
        // The previous constraint can only be restored before separate courses have been created.
        Schema::table('courses', fn (Blueprint $table) => $table->unique(['course_code', 'department_id']));
        Schema::table('courses', fn (Blueprint $table) => $table->dropUnique('courses_code_owner_unique'));
        Schema::table('courses', fn (Blueprint $table) => $table->dropColumn('code_program_scope'));
    }
};
