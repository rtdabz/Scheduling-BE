<?php

namespace App\Http\Middleware;

use App\Exceptions\ScheduleConflictException;
use App\Models\Semester;
use App\Services\Scheduling\Lock\SchedulingScopeLock;
use App\Services\Scheduling\Schedule\SchedulePlottingSemester;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Serializes assignment and direct schedule updates with semester activation. */
class AssignmentSemester
{
    public const ATTRIBUTE = 'assignment_semester';

    public function __construct(private readonly SchedulingScopeLock $writeLock) {}

    public function handle(Request $request, Closure $next, string $scope = 'course')
    {
        if ($request->isMethod('GET') || $request->isMethod('HEAD')
            || ($scope === 'completion' && ! in_array($request->input('status'), ['finalized', 'reassignment'], true))) {
            return $next($request);
        }

        if ($scope === 'course') {
            return $this->withinSemester($request, $next, $scope);
        }

        // Take the schedule lock before the semester rows, and retain it until the transaction commits.
        $semesterId = (int) Semester::current()?->id;
        try {
            return $this->writeLock->execute([$semesterId], fn () => $this->withinSemester($request, $next, $scope, $semesterId));
        } catch (ScheduleConflictException $exception) {
            return response()->json($exception->payload(), 422);
        }
    }

    private function withinSemester(Request $request, Closure $next, string $scope, ?int $lockedSemesterId = null)
    {
        return DB::transaction(function () use ($request, $next, $scope, $lockedSemesterId) {
            if ($scope === 'schedule' && ! $request->has('faculty_id')) {
                $semesterId = SchedulePlottingSemester::lock($request);
                SchedulePlottingSemester::ensureTarget((int) $lockedSemesterId, $semesterId);
                $request->attributes->set(SchedulePlottingSemester::class, $semesterId);
            } else {
                $semester = self::lock($request, $scope);
                abort_if($lockedSemesterId !== null && $lockedSemesterId !== (int) $semester->id,
                    409, 'The active semester changed. Refresh Instructor Assignment before saving.');
                $request->attributes->set(self::ATTRIBUTE, $semester);
            }

            // Route binding can run before another writer commits.
            foreach (['course', 'schedule', 'section'] as $parameter) {
                $model = $request->route($parameter);
                if ($model instanceof Model) {
                    $model->refresh();
                }
            }

            $response = $next($request);
            // Laravel's routing pipeline may render a controller exception before returning
            // through middleware. A rendered failure must still roll back the outer transaction.
            if ($response->getStatusCode() >= 400) {
                throw new HttpResponseException($response);
            }

            return $response;
        }, 3);
    }

    /** Call inside the write transaction so activation waits for the assignment to finish. */
    public static function lock(Request $request, string $scope = 'instructor'): Semester
    {
        $active = Semester::lockPeriods()->where('is_active', true);
        $workspace = $scope === 'course' ? 'Course Assignment' : 'Instructor Assignment';
        $action = $scope === 'course' ? 'assigning course teaching' : 'changing instructor assignments';
        abort_unless($active->count() === 1, 422, "Activate an academic semester before {$action}.");

        $semester = $active->first();
        $validated = $request->validate(['expected_active_semester_id' => ['sometimes', 'required', 'integer', 'min:1']]);
        if (isset($validated['expected_active_semester_id'])) {
            abort_unless((int) $validated['expected_active_semester_id'] === (int) $semester->id,
                409, "The active semester changed. Refresh {$workspace} before saving.");
        }

        return $semester;
    }

    public static function ensureTarget(int $targetSemesterId, int $activeSemesterId): void
    {
        abort_unless($targetSemesterId === $activeSemesterId, 422, 'Instructor assignments can only be changed for the active semester.');
    }
}
