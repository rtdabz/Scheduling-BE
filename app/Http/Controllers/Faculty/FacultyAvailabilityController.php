<?php

namespace App\Http\Controllers\Faculty;

use App\Http\Controllers\Controller;
use App\Models\Faculty;
use App\Models\Semester;
use App\Services\Scheduling\FacultyAvailabilityImpact;
use App\Services\Scheduling\Lock\SchedulingScopeLock;
use App\Services\Scheduling\Support\ConflictMessage;
use App\Services\Scheduling\Support\SchedulingPolicy;
use App\Support\ApiCache;
use App\Support\LiveUpdates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FacultyAvailabilityController extends Controller
{
    private const DAY_LABELS = [
        0 => 'Monday',
        1 => 'Tuesday',
        2 => 'Wednesday',
        3 => 'Thursday',
        4 => 'Friday',
        5 => 'Saturday',
        6 => 'Sunday',
    ];

    private const MAX_WINDOWS = 35;

    public function index(Request $request, Faculty $faculty): JsonResponse
    {
        if ($response = $this->guardDepartment($request, $faculty)) {
            return $response;
        }

        return response()->json($this->availability($faculty));
    }

    public function replace(Request $request, Faculty $faculty, FacultyAvailabilityImpact $impact, SchedulingScopeLock $lock): JsonResponse
    {
        if ($response = $this->guardDepartment($request, $faculty)) {
            return $response;
        }

        $validated = $request->validate([
            'expected_revision' => 'sometimes|required|string|size:64',
            'availabilities' => 'present|array|list|max:'.self::MAX_WINDOWS,
            'availabilities.*' => 'array',
            'availabilities.*.day_index' => 'required|integer|between:0,6',
            'availabilities.*.start_time' => 'required|date_format:H:i,H:i:s',
            'availabilities.*.end_time' => 'required|date_format:H:i,H:i:s',
        ]);

        $windows = array_map(static fn (array $window): array => [
            'day_index' => (int) $window['day_index'],
            'start_time' => SchedulingPolicy::normalizeTime($window['start_time']),
            'end_time' => SchedulingPolicy::normalizeTime($window['end_time']),
        ], $validated['availabilities']);
        $expectedRevision = $validated['expected_revision'] ?? null;

        // Same per-semester lock as assignment saves, so an assignment cannot
        // slip in between this impact check and the write.
        $activeSemesterId = (int) Semester::query()->where('is_active', true)->value('id');
        [$response, $changed] = $lock->execute([$activeSemesterId], fn () => DB::transaction(function () use ($request, $faculty, $windows, $expectedRevision, $impact): array {
            $current = Faculty::query()->whereKey($faculty->id)->lockForUpdate()->firstOrFail();
            if ($response = $this->guardDepartment($request, $current)) {
                return [$response, false];
            }

            $saved = $this->availability($current);
            if ($expectedRevision !== null && $saved['availability_revision'] !== $expectedRevision) {
                return [response()->json([
                    'message' => 'Availability changed while you were editing. Review the latest windows before saving.',
                    'current_availability' => $saved,
                ], 409), false];
            }

            if ($this->windowSlots($windows) === $this->windowSlots($saved['availabilities'])) {
                return [response()->json($saved), false];
            }

            $this->validateWindows($windows, $saved);
            $existingConflicts = $impact->assertNoneOutside(
                $current,
                $current->employment_type,
                $windows,
                'availabilities',
                $saved['availabilities'],
            );

            $current->availabilities()->delete();
            if ($windows !== []) {
                $now = now();
                DB::table('faculty_availabilities')->insert(array_map(static fn (array $window): array => [
                    'faculty_id' => $current->id,
                    'day' => SchedulingPolicy::DAYS[$window['day_index']],
                    'start_time' => $window['start_time'],
                    'end_time' => $window['end_time'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $windows));
            }

            return [response()->json([
                ...$this->availability($current),
                'existing_conflicts' => $existingConflicts,
            ]), true];
        }));

        if ($changed) {
            $updates = app(LiveUpdates::class);
            $updates->withoutRecording(fn () => ApiCache::forgetGroups([
                'faculty.index', 'initial.data.faculties', 'instructor_assignments.index',
            ]));
            $updates->touch('faculty');
        }

        return $response;
    }

    private function validateWindows(array $windows, array $availability): void
    {
        $byDay = [];
        $errors = [];
        $opening = $availability['opening_time'];
        $closing = $availability['closing_time'];
        $employment = $availability['employment_type'];

        foreach ($windows as $index => $window) {
            $day = $window['day_index'];
            $start = $window['start_time'];
            $end = $window['end_time'];
            if ($start >= $end) {
                $errors["availabilities.{$index}.end_time"] = 'The window must end after it starts.';

                continue;
            }
            if ($start < $opening || $end > $closing) {
                $errors["availabilities.{$index}.start_time"] = "The window must fall inside operating hours ({$opening}-{$closing}).";

                continue;
            }
            foreach ($availability['standard_availabilities'] as $default) {
                if ($default['day_index'] === $day && $start < $default['end_time'] && $end > $default['start_time']) {
                    $errors["availabilities.{$index}.start_time"] = 'This window overlaps the default '.$employment.' hours for '
                        .self::DAY_LABELS[$day].' ('.ConflictMessage::time($default['start_time']).' - '
                        .ConflictMessage::time($default['end_time']).'). Add only hours outside the default.';

                    continue 2;
                }
            }
            foreach ($byDay[$day] ?? [] as $existing) {
                if ($start < $existing['end_time'] && $end > $existing['start_time']) {
                    $errors["availabilities.{$index}.start_time"] = 'This window overlaps another '.self::DAY_LABELS[$day].' window.';

                    break;
                }
            }
            $byDay[$day][] = $window;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function windowSlots(array $windows): array
    {
        $slots = array_map(static fn (array $window): string => implode('|', [
            $window['day_index'], $window['start_time'], $window['end_time'],
        ]), $windows);
        sort($slots, SORT_STRING);

        return $slots;
    }

    /**
     * The default week of the employment type and the windows added on top of
     * it. Availability is their union; "custom" means windows were added.
     *
     * @return array<string, mixed>
     */
    private function availability(Faculty $faculty): array
    {
        $windows = $this->windows($faculty);

        $payload = [
            'faculty_id' => $faculty->id,
            'employment_type' => $faculty->employment_type,
            'opening_time' => SchedulingPolicy::openingTime(),
            'closing_time' => SchedulingPolicy::closingTime(),
            'max_windows' => self::MAX_WINDOWS,
            'availability_mode' => $windows === [] ? 'standard' : 'custom',
            'availabilities' => $windows,
            'standard_availabilities' => SchedulingPolicy::standardFacultyHours($faculty->employment_type),
        ];

        $payload['availability_revision'] = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));

        return $payload;
    }

    /** @return array<int, array<string, mixed>> */
    private function windows(Faculty $faculty): array
    {
        return $faculty->availabilities()
            ->orderBy('start_time')
            ->orderBy('end_time')
            ->orderBy('id')
            ->get()
            ->sortBy(fn ($window) => $window->day_index, SORT_NUMERIC)
            ->values()
            ->map(fn ($window) => [
                'id' => (int) $window->id,
                'day_index' => (int) $window->day_index,
                'day_label' => self::DAY_LABELS[(int) $window->day_index] ?? null,
                'start_time' => SchedulingPolicy::normalizeTime((string) $window->start_time),
                'end_time' => SchedulingPolicy::normalizeTime((string) $window->end_time),
            ])
            ->all();
    }

    private function guardDepartment(Request $request, Faculty $faculty): ?JsonResponse
    {
        $user = $request->user();
        if (! $user || $user->isVpaa()) {
            return null;
        }

        if ($user->department_id !== null && (int) $faculty->department_id !== (int) $user->department_id) {
            return response()->json(['message' => 'Instructor not found in your department.'], 404);
        }

        if ($user->role === 'program_head' && (int) $faculty->program_id !== (int) ($user->program_id ?? 0)) {
            return response()->json(['message' => 'Instructor not found in your program.'], 404);
        }

        return null;
    }
}
