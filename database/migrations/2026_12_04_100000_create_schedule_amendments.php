<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schedule_amendments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('original_submission_id')->constrained('schedule_submissions')->restrictOnDelete();
            $table->foreignId('semester_id')->constrained('semesters')->restrictOnDelete();
            $table->foreignId('department_id')->constrained('departments')->restrictOnDelete();
            $table->foreignId('section_id')->constrained('sections')->restrictOnDelete();
            $table->foreignId('course_id')->constrained('courses')->restrictOnDelete();
            $table->foreignId('history_version_id')->nullable()->constrained('schedule_history_versions')->nullOnDelete();
            $table->string('status', 24);
            $table->json('meetings');
            $table->json('course_snapshot');
            $table->json('actor_snapshots');
            $table->json('signatories');
            $table->text('reason');
            $table->text('decision_notes')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at');
            $table->foreignId('dean_reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dean_reviewed_at')->nullable();
            $table->foreignId('vpaa_reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('vpaa_reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['semester_id', 'department_id', 'status']);
            $table->index(['section_id', 'course_id', 'status']);
        });

        Schema::table('schedules', function (Blueprint $table): void {
            $table->foreignId('schedule_amendment_id')->nullable()->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('schedules', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('schedule_amendment_id');
        });
        Schema::dropIfExists('schedule_amendments');
    }
};
