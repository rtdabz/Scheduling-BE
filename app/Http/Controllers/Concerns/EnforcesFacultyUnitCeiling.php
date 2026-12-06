<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Course;
use App\Models\Schedule;
use App\Services\FacultyLoadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

trait EnforcesFacultyUnitCeiling
{
    /**
     * @param  array<int, array<string, mixed>>  $projections  FacultyLoadService::projectLoad() results
     */
    protected function unitCeilingRefusal(Request $request, array $projections): ?JsonResponse
    {
        $over = array_values(array_filter(
            $projections,
            static fn (array $projection): bool => $projection['refusal_reason'] !== null,
        ));

        if ($over === []) {
            return $this->proBonoConfirmationRequired($request, $projections);
        }

        $describe = static fn (array $projection): string => sprintf(
            '%s (%d of %d units)',
            $projection['faculty_name'] ?? 'Instructor',
            (int) ($projection['projected_units'] ?? 0),
            (int) ($projection['unit_ceiling'] ?? 0),
        );

        return response()->json([
            'message' => count($over) === 1
                ? $this->unitCeilingRefusalMessage($over[0])
                : 'These instructors would go past their unit limit (basic load + overload): '
                    .implode(', ', array_map($describe, $over)).'.',
            'unit_ceiling_exceeded' => ['instructors' => $over],
        ], 422);
    }

    /** @param list<array<string, mixed>> $projections */
    private function proBonoConfirmationRequired(Request $request, array $projections): ?JsonResponse
    {
        $pending = array_values(array_filter($projections, static fn (array $projection): bool => $projection['pro_bono_confirmation_required']));
        if ($pending === []) {
            return null;
        }

        $token = hash_hmac('sha256', json_encode([
            $request->user()?->id,
            $request->method(),
            $request->path(),
            $request->except('pro_bono_confirmation'),
            $pending,
        ], JSON_THROW_ON_ERROR), config('app.key'));

        $confirmation = $request->input('pro_bono_confirmation');
        if (is_string($confirmation) && hash_equals($token, $confirmation)) {
            return null;
        }

        $warnings = array_map(static fn (array $projection): string => sprintf(
            '%s would carry %d units, exceeding the %d-unit teaching limit. %s would be the instructor’s final assignment and would be marked Pro-Bono.',
            $projection['faculty_name'],
            $projection['projected_units'],
            $projection['unit_ceiling'],
            $projection['pro_bono_assignment_label'] ?? $projection['assignment_label'],
        ), $pending);

        return response()->json([
            'message' => implode("\n\n", $warnings),
            'pro_bono_confirmation_required' => ['token' => $token, 'instructors' => $pending],
        ], 422);
    }

    /**
     * @param  array<string, mixed>  $projection
     */
    private function unitCeilingRefusalMessage(array $projection): string
    {
        $name = $projection['faculty_name'] ?? 'This instructor';
        $projected = (int) ($projection['projected_units'] ?? 0);
        $ceiling = (int) ($projection['unit_ceiling'] ?? 0);

        return match ($projection['refusal_reason'] ?? null) {
            'pro_bono_used' => sprintf(
                '%s already has a confirmed final Pro-Bono assignment. Choose another instructor.',
                $name,
            ),
            default => sprintf(
                '%s would carry %d of %d units. Only one final class may take the load up to %d units over the limit. Choose another instructor.',
                $name, $projected, $ceiling, FacultyLoadService::MAX_PRO_BONO_OVERAGE,
            ),
        };
    }

    /**
     * The notice to show when an assignment saved as an instructor's Pro-Bono.
     *
     * @param  array<string, mixed>  $projection  FacultyLoadService::projectLoad() result taken before saving
     */
    protected function proBonoNotice(array $projection): ?string
    {
        if (! ($projection['pro_bono'] ?? false)) {
            return null;
        }

        return sprintf(
            $projection['pro_bono_confirmation_required']
                ? 'Final assignment saved as Pro-Bono. %s now carries %d of %d units.'
                : 'Assigned as Pro-Bono: %s has reached the unit limit at %d of %d units.',
            $projection['faculty_name'] ?? 'The instructor',
            (int) ($projection['projected_units'] ?? 0),
            (int) ($projection['unit_ceiling'] ?? 0),
        );
    }

    /**
     * @return array{section_id: int, course_id: int, units: int}|null
     */
    protected function loadPairForSchedule(Schedule $schedule): ?array
    {
        $course = $this->scheduleCourse($schedule);

        if ($course === null) {
            return null;
        }

        return [
            'section_id' => (int) $schedule->section_id,
            'course_id' => (int) $schedule->course_id,
            'units' => (int) ($course->units ?? 0),
        ];
    }

    /**
     * @param  iterable<Schedule>  $schedules
     * @return array<int, array{section_id: int, course_id: int, units: int}>
     */
    protected function loadPairsForSchedules(iterable $schedules): array
    {
        $schedules = is_array($schedules) ? $schedules : iterator_to_array($schedules);

        $courseIds = [];
        foreach ($schedules as $schedule) {
            if ($schedule->course_id !== null) {
                $courseIds[(int) $schedule->course_id] = true;
            }
        }

        $units = $courseIds === []
            ? []
            : Course::query()
                ->whereIn('id', array_keys($courseIds))
                ->pluck('units', 'id')
                ->all();

        $pairs = [];
        foreach ($schedules as $schedule) {
            $courseId = (int) $schedule->course_id;

            if (! array_key_exists($courseId, $units)) {
                continue;
            }

            $pairs["{$schedule->section_id}:{$courseId}"] = [
                'section_id' => (int) $schedule->section_id,
                'course_id' => $courseId,
                'units' => (int) $units[$courseId],
            ];
        }

        return array_values($pairs);
    }

    protected function assignmentLabelForSchedule(Schedule $schedule): string
    {
        $parts = array_filter([
            $this->scheduleCourse($schedule)?->course_code,
            $schedule->relationLoaded('section')
                ? $schedule->section?->section_name
                : $schedule->section()->first()?->section_name,
        ]);

        return $parts === [] ? 'this class' : implode(' — ', $parts);
    }

    /**
     * @param  array<int, Schedule>  $schedules
     */
    protected function assignmentLabelForClasses(array $schedules, int $classCount): string
    {
        if ($classCount <= 0 || $schedules === []) {
            return 'this class';
        }

        return $classCount === 1
            ? $this->assignmentLabelForSchedule(reset($schedules))
            : "{$classCount} classes";
    }

    /**
     * @param  array<string, mixed>  $projection
     * @return array<string, mixed>
     */
    protected function withAssignmentLabel(array $projection, string $label): array
    {
        return array_merge($projection, ['assignment_label' => $label]);
    }

    private function scheduleCourse(Schedule $schedule): ?Course
    {
        return $schedule->relationLoaded('course')
            ? $schedule->course
            : $schedule->course()->first();
    }
}
