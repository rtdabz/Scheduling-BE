<?php

declare(strict_types=1);

namespace App\Services\Scheduling;

use App\Models\Faculty;
use App\Models\Schedule;
use App\Services\Scheduling\Engine\Rules\InstructorAvailabilityRule;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;

/**
 * Refuses an availability or employment-type change that would leave classes
 * already assigned to the instructor (active semester) outside their hours.
 * Existing schedules are never moved or unassigned automatically.
 */
final class FacultyAvailabilityImpact
{
    /** @param  Collection<int, Schedule>  $schedules */
    private function describe(Collection $schedules): array
    {
        return $schedules->map(static fn (Schedule $schedule): array => [
            'schedule_id' => (int) $schedule->id,
            'course_code' => $schedule->course?->course_code,
            'section_name' => $schedule->section?->section_name,
            'day' => (string) $schedule->day,
            'start_time' => substr((string) $schedule->start_time, 0, 5),
            'end_time' => substr((string) $schedule->end_time, 0, 5),
        ])
            ->values()
            ->all();
    }

    /**
     * Throws a 422 when the change strands assigned classes. When a previous
     * week is supplied, return pre-existing conflicts that the edit leaves open.
     *
     * @param  iterable<array<string, mixed>|object>  $addedWindows
     */
    public function assertNoneOutside(Faculty $faculty, ?string $employmentType, iterable $addedWindows, string $field, ?array $previousWindows = null): array
    {
        $windows = collect($addedWindows)->values()->all();
        $outside = static fn (Schedule $schedule, array $week): bool => InstructorAvailabilityRule::outsideAvailability(
            $employmentType,
            $week,
            (string) $schedule->day,
            (string) $schedule->start_time,
            (string) $schedule->end_time,
        );
        $uncovered = Schedule::query()
            ->with(['course:id,course_code', 'section:id,section_name'])
            ->where('faculty_id', $faculty->id)
            ->whereHas('academicSemester', fn ($query) => $query->where('is_active', true))
            ->orderBy('id')
            ->get()
            ->filter(static fn (Schedule $schedule): bool => $outside($schedule, $windows));

        [$newlyUncovered, $previouslyUncovered] = $uncovered->partition(
            static fn (Schedule $schedule): bool => $previousWindows === null || ! $outside($schedule, $previousWindows),
        );
        $affected = $this->describe($newlyUncovered);
        if ($affected === []) {
            return $this->describe($previouslyUncovered);
        }

        $labels = implode(', ', array_map(
            static fn (array $row): string => sprintf(
                '%s %s (%s %s-%s)',
                $row['course_code'] ?? 'Class',
                $row['section_name'] ?? '',
                $row['day'],
                $row['start_time'],
                $row['end_time'],
            ),
            array_slice($affected, 0, 5),
        ));
        $more = count($affected) > 5 ? ' and '.(count($affected) - 5).' more' : '';
        $message = 'This change would leave '.count($affected).' assigned class'.(count($affected) === 1 ? '' : 'es')
            .' outside the instructor\'s availability: '.$labels.$more
            .'. Reassign or move them first, or keep a window that covers them.';

        throw new HttpResponseException(response()->json([
            'message' => $message,
            'errors' => [$field => [$message]],
            'affected_schedules' => $affected,
        ], 422));
    }
}
