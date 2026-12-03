<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_recovery_plans', function (Blueprint $table): void {
            // Older MariaDB installations can add ON UPDATE to the first TIMESTAMP implicitly.
            $table->dateTime('expires_at')->change();
        });
    }

    public function down(): void
    {
        Schema::table('room_recovery_plans', function (Blueprint $table): void {
            $table->timestamp('expires_at')->useCurrent()->change();
        });
    }
};
