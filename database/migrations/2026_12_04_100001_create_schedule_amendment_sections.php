<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'schedule_amendment_sections';

    private const FOREIGN_KEYS = [
        'schedule_amendment_id' => ['schedule_amendments', 'cascade'],
        'section_id' => ['sections', 'restrict'],
        'original_submission_id' => ['schedule_submissions', 'restrict'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table): void {
                $table->id();
                foreach (self::FOREIGN_KEYS as $column => [$parent, $onDelete]) {
                    $table->foreignId($column)->constrained($parent)->onDelete($onDelete);
                }
                $table->json('meetings');
                $table->json('course_snapshot');
                $table->unique(['schedule_amendment_id', 'section_id'], 'schedule_amendment_section_unique');
            });

            return;
        }

        // MySQL can commit CREATE TABLE and individual constraints before an ALTER fails.
        if (! Schema::hasColumns(self::TABLE, ['id', 'meetings', 'course_snapshot', ...array_keys(self::FOREIGN_KEYS)])
            || ! Schema::hasIndex(self::TABLE, ['id'], 'primary')) {
            throw new RuntimeException('The existing schedule_amendment_sections table has an unexpected structure.');
        }
        $existing = collect(Schema::getForeignKeys(self::TABLE));
        $missing = [];
        foreach (self::FOREIGN_KEYS as $column => [$parent, $onDelete]) {
            $keys = $existing->filter(fn (array $key): bool => in_array($column, $key['columns'], true));
            if ($keys->isEmpty()) {
                $missing[$column] = [$parent, $onDelete];
            } elseif ($keys->count() !== 1 || ! $keys->contains(fn (array $key): bool => $key['columns'] === [$column]
                && $key['foreign_table'] === $parent && $key['foreign_columns'] === ['id'] && $key['on_delete'] === $onDelete)) {
                throw new RuntimeException("Unexpected foreign key for schedule_amendment_sections.{$column}.");
            }
        }
        $needsUnique = ! Schema::hasIndex(self::TABLE, ['schedule_amendment_id', 'section_id'], 'unique');
        if ($missing !== [] || $needsUnique) {
            Schema::table(self::TABLE, function (Blueprint $table) use ($missing, $needsUnique): void {
                foreach ($missing as $column => [$parent, $onDelete]) {
                    $table->foreign($column)->references('id')->on($parent)->onDelete($onDelete);
                }
                if ($needsUnique) {
                    $table->unique(['schedule_amendment_id', 'section_id'], 'schedule_amendment_section_unique');
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
