<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_releases', function (Blueprint $table): void {
            $table->id();
            $table->string('version', 64)->unique();
            $table->string('title', 160);
            $table->date('release_date');
            $table->string('summary', 500)->nullable();
            $table->enum('status', ['draft', 'published', 'unpublished'])->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->char('manifest_hash', 64)->nullable();
            $table->timestamps();
            $table->index(['status', 'published_at', 'id'], 'system_releases_publication_order');
        });

        Schema::create('system_release_updates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('system_release_id')->index()->constrained()->cascadeOnDelete();
            $table->string('module_name', 100);
            $table->enum('category', ['new', 'improved', 'fixed', 'changed']);
            $table->text('description');
            $table->timestamps();
        });

        Schema::create('system_release_update_roles', function (Blueprint $table): void {
            $table->foreignId('system_release_update_id')->constrained()->cascadeOnDelete();
            $table->string('role', 32);
            $table->primary(['system_release_update_id', 'role'], 'system_release_update_audience');
        });

        Schema::create('system_release_acknowledgments', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('system_release_id')->constrained()->cascadeOnDelete();
            $table->timestamp('acknowledged_at');
            $table->primary(['user_id', 'system_release_id'], 'system_release_acknowledgment');
            $table->index('system_release_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_release_acknowledgments');
        Schema::dropIfExists('system_release_update_roles');
        Schema::dropIfExists('system_release_updates');
        Schema::dropIfExists('system_releases');
    }
};
