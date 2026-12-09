<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const ORIGINAL_SUMMARY = 'This release adds role-based system updates and improves timetable generation and instructor assignment.';

    private const PLAIN_SUMMARY = 'See what\'s new when you sign in. If you build class schedules, it\'s easier to see which classes still need a time and which ones are already set.';

    private const DESCRIPTIONS = [
        'What\'s New shows updates for your role after you sign in. Use Release History in the profile menu to revisit earlier notes.' => 'See updates that apply to you when you sign in. To read them again, open Release History from your profile menu.',
        'Year-level generation fills in courses that still need schedules in each selected section. Saving the generated timetable preserves existing meetings and instructor assignments.' => 'Generate schedules for classes that still need a time. Saving keeps the class times and instructors you already set.',
        'Setup Courses shows courses still missing from at least one selected section. Review & Generate lists already plotted courses by section and shows how many courses still need scheduling.' => 'Setup Courses shows what still needs a schedule. Review & Generate also shows which classes each section already has scheduled.',
        'When a section is locked for approval, generation can still run for other editable sections in the same year level.' => 'If a section is waiting for approval, you can still make schedules for other sections in the same year.',
        'Generation progress shows how many sections still need scheduling. Schedule Summary counts and filters the sections that received newly generated meetings.' => 'See how many sections still need schedules. Schedule Summary shows the sections that received new class times.',
        'Reset schedules lists sections with plotted meetings in the active semester and explains why any listed section is locked for reset.' => 'Reset schedules shows sections with classes set for the current semester and explains why a section can\'t be reset.',
        'Online classes now show Online in the room field on Instructor Assignment.' => 'The room field now says Online for classes that meet online.',
    ];

    public function up(): void
    {
        $this->replaceCopy(self::ORIGINAL_SUMMARY, self::PLAIN_SUMMARY, self::DESCRIPTIONS);
    }

    public function down(): void
    {
        $this->replaceCopy(self::PLAIN_SUMMARY, self::ORIGINAL_SUMMARY, array_flip(self::DESCRIPTIONS));
    }

    private function replaceCopy(string $oldSummary, string $newSummary, array $descriptions): void
    {
        DB::transaction(function () use ($oldSummary, $newSummary, $descriptions): void {
            $releaseId = DB::table('system_releases')->where('version', 'v1.0.0')->lockForUpdate()->value('id');
            if ($releaseId === null) {
                return;
            }

            DB::table('system_releases')->where('id', $releaseId)->where('summary', $oldSummary)
                ->update(['summary' => $newSummary, 'updated_at' => now()]);

            foreach ($descriptions as $oldDescription => $newDescription) {
                DB::table('system_release_updates')->where('system_release_id', $releaseId)
                    ->where('description', $oldDescription)
                    ->update(['description' => $newDescription, 'updated_at' => now()]);
            }
        }, attempts: 3);
    }
};
