<?php

namespace App\Services\Scheduling\YearLevel;

use App\Models\Schedule;
use App\Models\ScheduleSubmission;
use App\Models\Sections;
use Illuminate\Database\Eloquent\Collection;

final class YearLevelGenerationEligibilityService
{
    public const BLOCKED_MESSAGE = 'The remaining courses are in sections locked for timetable changes.';

    public const NOTHING_TO_GENERATE = 'All selected courses already have plotted schedules.';

    /**
     * @param  Collection<int, Sections>  $sections
     */
    public function summarize(Collection $sections, int $semesterId, array $courseIdsBySection): array
    {
        $sectionIds = $sections->modelKeys();
        $schedules = Schedule::query()
            ->where('semester_id', $semesterId)
            ->whereIn('section_id', $sectionIds)
            ->get(['section_id', 'course_id', 'curriculum_id', 'status'])
            ->groupBy('section_id');
        $claimed = ScheduleSubmission::claimingSections($semesterId, $sectionIds)
            ->distinct()->pluck('membership.section_id')->flip();

        $details = $sections->toBase()->map(function (Sections $section) use ($schedules, $claimed, $courseIdsBySection): array {
            $rows = $schedules->get($section->id, collect());
            $locked = $claimed->has($section->id) || $rows->contains(
                static fn (Schedule $row): bool => ! in_array($row->status, Schedule::PLOTTING_EDITABLE_STATUSES, true),
            );
            // Legacy rows without a curriculum belong to their section's curriculum.
            $plotted = $rows->filter(static fn (Schedule $row): bool =>
                $row->curriculum_id === null || (int) $row->curriculum_id === (int) $section->curriculum_id)
                ->pluck('course_id')->map('intval')->unique()->all();
            $selected = array_values(array_unique(array_map('intval', $courseIdsBySection[$section->id] ?? [])));
            sort($selected);
            $existing = array_values(array_intersect($selected, $plotted));
            $missing = array_values(array_diff($selected, $plotted));

            return [
                'section_id' => (int) $section->id,
                'section_name' => (string) $section->section_name,
                'curriculum_id' => $section->curriculum_id === null ? null : (int) $section->curriculum_id,
                'has_existing_schedules' => $plotted !== [],
                'existing_course_ids' => $existing,
                'eligible_course_ids' => $locked ? [] : $missing,
                'locked_course_ids' => $locked ? $missing : [],
            ];
        })->values();

        return [
            'sections_evaluated' => $details->count(),
            'sections_with_existing_courses' => $details->where('has_existing_schedules', true)->count(),
            'sections_eligible' => $details->filter(fn (array $section): bool => $section['eligible_course_ids'] !== [])->count(),
            'courses_excluded' => $details->sum(fn (array $section): int => count($section['existing_course_ids'])),
            'courses_remaining' => $details->sum(fn (array $section): int => count($section['eligible_course_ids']) + count($section['locked_course_ids'])),
            'sections' => $details->all(),
        ];
    }
}
