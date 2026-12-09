<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const ORIGINAL = 'What\'s New shows updates for your role after you sign in. Use Release History in the profile menu to revisit earlier notes.';

    private const PREVIOUS = 'See updates that apply to you when you sign in. To read them again, open Release History from your profile menu.';

    private const CURRENT = 'See updates for your role when you sign in. Select Got it to mark an update as read.';

    public function up(): void
    {
        $this->replaceDescription([self::ORIGINAL, self::PREVIOUS], self::CURRENT);
    }

    public function down(): void
    {
        $this->replaceDescription([self::CURRENT], self::PREVIOUS);
    }

    private function replaceDescription(array $from, string $to): void
    {
        DB::table('system_release_updates')
            ->whereIn('system_release_id', DB::table('system_releases')->select('id')->where('version', 'v1.0.0'))
            ->where('module_name', 'System Updates')
            ->whereIn('description', $from)
            ->update(['description' => $to, 'updated_at' => now()]);
    }
};
