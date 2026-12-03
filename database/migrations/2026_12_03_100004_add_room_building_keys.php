<?php

use App\Models\Rooms;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rooms', function (Blueprint $table): void {
            $key = $table->string('building_key')->nullable();
            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                $key->charset('utf8mb4')->collation('utf8mb4_bin');
            }
            $table->index(['building_key', 'deleted_at']);
        });

        DB::table('rooms')->whereNotNull('building')->select(['id', 'building'])->chunkById(500, function ($rooms): void {
            foreach ($rooms->groupBy(fn ($room) => Rooms::buildingKey($room->building)) as $key => $matching) {
                DB::table('rooms')->whereIn('id', $matching->pluck('id'))->update(['building_key' => $key === '' ? null : (string) $key]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('rooms', function (Blueprint $table): void {
            $table->dropIndex(['building_key', 'deleted_at']);
            $table->dropColumn('building_key');
        });
    }
};
