<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['users', 'departments', 'programs', 'rooms', 'faculties', 'designations', 'courses', 'semesters'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            // Keep this additive so SQLite preserves each table's partial indexes and triggers.
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->unsignedBigInteger('archive_audit_log_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->dropColumn('archive_audit_log_id');
            });
        }
    }
};
