<?php

declare(strict_types=1);

namespace App\Http\Controllers\Scheduling;

use App\Exceptions\ConflictResolutionException;
use App\Exceptions\ScheduleConflictException;
use App\Http\Controllers\Concerns\EnforcesFacultyUnitCeiling;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AssignmentSemester;
use App\Models\Faculty;
use App\Models\Schedule;
use App\Models\SchedulingAuditLog;
use App\Models\Semester;
use App\Services\FacultyLoadService;
use App\Services\Scheduling\Department\CrossDepartmentApprovalGate;
use App\Services\Scheduling\Recommendations\RecommendationContext;
use App\Services\Scheduling\Recommendations\RecommendationEngine;
use App\Services\Scheduling\Recommendations\RecommendationSource;
use App\Services\Scheduling\Schedule\ConflictRecommender;
use App\Services\Scheduling\Schedule\ConflictResolutionLog;
use App\Services\Scheduling\Schedule\InstructorAssignmentMeetings;
use App\Services\Scheduling\Schedule\ResolveScheduleConflict;
use App\Services\Scheduling\Schedule\ScheduleAuthorizationService;
use App\Services\Scheduling\Schedule\ScheduleConflictCase;
use App\Services\Scheduling\Schedule\ScheduleConflictScanner;
use App\Services\Scheduling\Schedule\SchedulePlottingSemester;
use App\Services\Scheduling\Schedule\StandingRuleScanner;
use App\Services\Scheduling\Support\SchedulingPolicy;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ScheduleConflictController extends Controller
{
    use EnforcesFacultyUnitCeiling;

    public function __construct(
        private readonly ScheduleConflictScanner $scanner,
        private readonly ResolveScheduleConflict $resolver,
        private readonly ScheduleAuthorizationService $authorization,
        private readonly CrossDepartmentApprovalGate $approvalGate,
        private readonly FacultyLoadService $facultyLoad,
        private readonly RecommendationEngine $recommendationEngine,
        private readonly ConflictResolutionLog $resolutionLog,
        private readonly StandingRuleScanner $standingRules,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'semester_id' => 'nullable|integer|exists:semesters,id',
            'department_id' => 'nullable|integer|exists:departments,id',
            'section_id' => 'nullable|integer|exists:sections,id',
        ]);

        if ($this->authorization->rejectsRequestedDepartment($request, $validated['department_id'] ?? null)) {
            return $this->forbidden();
        }

        $semesterId = (int) ($validated['semester_id'] ?? Semester::query()->where('is_active', true)->value('id'));
        if ($semesterId <= 0) {
            return response()->json(['semester_id' => null, 'conflicts' => []]);
        }

        $departmentId = $this->authorization->requestedDepartment($request, $validated['department_id'] ?? null);

        $conflicts = $this->scanner->scan(
            $semesterId,
            $departmentId,
            isset($validated['section_id']) ? (int) $validated['section_id'] : null,
        );

        return response()->json([
            'semester_id' => $semesterId,
            'department_id' => $departmentId,
            'conflicts' => array_map(
                static fn (ScheduleConflictCase $case): array => $case->toArray(),
                $conflicts,
            ),
        ]);
    }

    public function recommendations(Request $request, string $conflict): JsonResponse
    {
        $validated = $request->validate([
            'limit' => 'sometimes|integer|min:1|max:10',
        ]);

        $lookup = $this->openReadableConflict($request, $conflict);
        if ($lookup instanceof JsonResponse) {
            return $lookup;
        }
        [$case] = $lookup;

        $result = $this->recommendationEngine->recommend(new RecommendationContext(
            RecommendationSource::Conflict,
            ['case' => $case, 'limit' => (int) ($validated['limit'] ?? ConflictRecommender::DEFAULT_LIMIT) + 5],
            scope: ['semester_id' => $case->semesterId, 'schedule_ids' => $case->scheduleIds(), ...$case->owners()],
        ));
        $options = array_values(array_filter(
            $result->legacyPayload,
            fn (array $option): bool => $this->authorizeAction($request, (int) $option['schedule_id'], (string) $option['action']) === null,
        ));
        $options = array_slice($options, 0, (int) ($validated['limit'] ?? ConflictRecommender::DEFAULT_LIMIT));

        return response()->json([
            'conflict' => $case->toArray(),
            'options' => array_map(
                static fn (array $option, int $index): array => [...$option, 'rank' => $index + 1],
                $options,
                array_keys($options),
            ),
        ]);
    }

    public function ruleIssues(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'semester_id' => 'nullable|integer|exists:semesters,id',
            'department_id' => 'nullable|integer|exists:departments,id',
            'section_id' => 'nullable|integer|exists:sections,id',
        ]);

        if ($this->authorization->rejectsRequestedDepartment($request, $validated['department_id'] ?? null)) {
            return $this->forbidden();
        }

        $semesterId = (int) ($validated['semester_id'] ?? Semester::query()->where('is_active', true)->value('id'));
        if ($semesterId <= 0) {
            return response()->json(['semester_id' => null, 'issues' => []]);
        }

        $departmentId = $this->authorization->requestedDepartment($request, $validated['department_id'] ?? null);

        return response()->json([
            'semester_id' => $semesterId,
            'department_id' => $departmentId,
            'issues' => $this->standingRules->scan(
                $semesterId,
                $departmentId,
                isset($validated['section_id']) ? (int) $validated['section_id'] : null,
            ),
        ]);
    }

    public function resolved(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'semester_id' => 'nullable|integer|exists:semesters,id',
            'department_id' => 'nullable|integer|exists:departments,id',
            'section_id' => 'nullable|integer|exists:sections,id',
        ]);

        if ($this->authorization->rejectsRequestedDepartment($request, $validated['department_id'] ?? null)) {
            return $this->forbidden();
        }

        $semesterId = (int) ($validated['semester_id'] ?? Semester::query()->where('is_active', true)->value('id'));
        if ($semesterId <= 0) {
            return response()->json(['semester_id' => null, 'resolutions' => []]);
        }

        $departmentId = $this->authorization->requestedDepartment($request, $validated['department_id'] ?? null);
        $sectionId = isset($validated['section_id']) ? (int) $validated['section_id'] : null;

        $openIds = array_map(
            static fn (ScheduleConflictCase $case): string => $case->id(),
            $this->scanner->scan($semesterId, $departmentId, $sectionId),
        );

        return response()->json([
            'semester_id' => $semesterId,
            'department_id' => $departmentId,
            'resolutions' => $this->resolutionLog->entries($semesterId, $departmentId, $sectionId, $openIds),
        ]);
    }

    public function resolve(Request $request, string $conflict): JsonResponse
    {
        $validated = $request->validate([
            'action' => 'required|string|in:'.implode(',', ResolveScheduleConflict::ACTIONS),
            'schedule_id' => 'required|integer|exists:schedules,id',
            'day' => SchedulingPolicy::allowedDaysRule('sometimes'),
            'start_time' => 'sometimes|required|date_format:H:i',
            'end_time' => 'sometimes|required|date_format:H:i|after:start_time',
            'room_id' => 'sometimes|nullable|integer|exists:rooms,id',
            'faculty_id' => 'sometimes|nullable|integer|exists:faculties,id,deleted_at,NULL',
            'mode' => SchedulingPolicy::allowedDeliveryModesRule('sometimes'),
            'reason' => 'nullable|string|max:2000',
            'source' => 'sometimes|in:manual,recommendation',
        ]);

        $scheduleId = (int) $validated['schedule_id'];
        $action = (string) $validated['action'];

        if ($action !== 'reassign_instructor' && ($guard = $this->authorizeAction($request, $scheduleId, $action)) !== null) {
            return $guard;
        }

        if ($action === 'move_schedule'
            && (! isset($validated['day']) || ! isset($validated['start_time']) || ! isset($validated['end_time']))) {
            return response()->json([
                'message' => 'A move needs a day, a start time and an end time.',
            ], 422);
        }

        if ($action === 'change_room' && ! array_key_exists('room_id', $validated)) {
            return response()->json(['message' => 'Choose a room to move this class to.'], 422);
        }

        if ($action === 'change_delivery_mode' && ! isset($validated['mode'])) {
            return response()->json(['message' => 'Choose a delivery mode for this class.'], 422);
        }

        $guardActivePeriod = static function (int $conflictSemesterId) use ($request): ?array {
            SchedulePlottingSemester::ensureTarget($conflictSemesterId, SchedulePlottingSemester::lock($request));

            return null;
        };
        if ($action === 'reassign_instructor') {
            if (! array_key_exists('faculty_id', $validated)) {
                return response()->json(['message' => 'Choose the instructor to reassign this class to.'], 422);
            }

            $guardActivePeriod = function (int $conflictSemesterId) use ($request, $scheduleId, $validated): ?array {
                $activeSemesterId = (int) AssignmentSemester::lock($request)->id;
                AssignmentSemester::ensureTarget($conflictSemesterId, $activeSemesterId);
                if ($refusal = $this->authorizeAction($request, $scheduleId, 'reassign_instructor')) {
                    throw new HttpResponseException($refusal);
                }
                $schedule = Schedule::query()->findOrFail($scheduleId);
                AssignmentSemester::ensureTarget((int) $schedule->semester_id, $activeSemesterId);
                $meetings = app(InstructorAssignmentMeetings::class)->linked($schedule);
                abort_unless($this->authorization->scheduleIdsAssignableByDepartment($request, $meetings->modelKeys())
                    && ! $this->authorization->majorInstructorAssignmentBlocked($request, $meetings),
                    403, 'You can only assign instructors for linked meetings your department teaches.');
                abort_unless($this->authorization->instructorIdsBelongToProgram($request, [$validated['faculty_id']]),
                    422, ScheduleAuthorizationService::INSTRUCTOR_PROGRAM_FORBIDDEN_MESSAGE);
                if ($meetings->every(fn (Schedule $row): bool => in_array($row->status, SchedulingPolicy::INSTRUCTOR_ASSIGNABLE_STATUSES, true))
                    && ($waiting = $this->approvalGate->incomingRefusal($meetings, (int) $request->user()?->department_id, $activeSemesterId))) {
                    throw new HttpResponseException($waiting);
                }
                $projection = $this->assignmentLoad($schedule, $validated['faculty_id'], $activeSemesterId);
                if ($projection !== null && ($refusal = $this->unitCeilingRefusal($request, [$projection]))) {
                    throw new HttpResponseException($refusal);
                }

                return $projection;
            };
        }

        return $this->run(fn (): array => $this->resolver->resolve(
            $conflict,
            $validated,
            $request->user()?->id,
            $guardActivePeriod,
        ));
    }

    /**
     * @param  callable(): array<string, mixed>  $work
     */
    private function run(callable $work): JsonResponse
    {
        try {
            return response()->json($work());
        } catch (ConflictResolutionException $exception) {
            return response()->json($exception->payload(), $exception->status());
        } catch (ScheduleConflictException $exception) {
            return response()->json($exception->payload(), 422);
        }
    }

    private function authorizeAction(Request $request, int $scheduleId, string $action): ?JsonResponse
    {
        if ($action === 'reassign_instructor') {
            if (! $this->authorization->scheduleIdsAssignableByDepartment($request, [$scheduleId])) {
                return $this->forbidden();
            }

            return $request->user()?->hasCapability('schedule.assign_instructor') === true
                ? null
                : response()->json([
                    'message' => 'Reassigning an instructor needs the Assign Instructors permission.',
                ], 403);
        }

        if (! $this->authorization->scheduleIdsBelongToDepartment($request, [$scheduleId])) {
            return $this->forbidden();
        }
        if (! $this->authorization->scheduleIdsWritable($request, [$scheduleId])) {
            return response()->json(['message' => ScheduleAuthorizationService::PROGRAM_FORBIDDEN_MESSAGE], 403);
        }

        return $request->user()?->hasCapability('schedule.update') === true
            ? null
            : response()->json([
                'message' => 'Changing a schedule placement needs the Update Schedules permission.',
            ], 403);
    }

    private function assignmentLoad(Schedule $schedule, mixed $facultyId, int $activeSemesterId): ?array
    {
        if ($facultyId === null) {
            return null;
        }

        $faculty = Faculty::query()->find((int) $facultyId);
        abort_if($faculty === null, 422, 'Select an instructor who is available for staffing.');
        $pair = $this->loadPairForSchedule($schedule);

        if ($pair === null) {
            return null;
        }

        return $this->withAssignmentLabel(
            $this->facultyLoad->projectLoad($faculty, $activeSemesterId, [$pair]),
            $this->assignmentLabelForSchedule($schedule),
        );
    }

    public function review(Request $request, string $conflict): JsonResponse
    {
        $lookup = $this->openReadableConflict($request, $conflict);
        if ($lookup instanceof JsonResponse) {
            return $lookup;
        }
        [$case, $schedule] = $lookup;

        SchedulingAuditLog::create([
            'user_id' => $request->user()->id,
            'semester_id' => $case->semesterId,
            'department_id' => $schedule->department_id,
            'section_id' => $schedule->section_id,
            'action' => 'conflict_reviewed',
            'metadata' => [
                'conflict_id' => $conflict,
                'rule' => $case->rule,
                'schedule_id' => $case->scheduleId,
                'other_schedule_id' => $case->otherScheduleId,
            ],
            'created_at' => now(),
        ]);

        return response()->json(['message' => 'Conflict review logged successfully.']);
    }

    /** @return array{ScheduleConflictCase, Schedule}|JsonResponse */
    private function openReadableConflict(Request $request, string $conflict): array|JsonResponse
    {
        $parsed = ScheduleConflictCase::parseId($conflict);
        if ($parsed === null) {
            return response()->json(['message' => 'That is not a conflict identifier.'], 404);
        }

        $ids = [$parsed['schedule_id'], $parsed['other_schedule_id']];
        $meetings = Schedule::query()->whereKey($ids)->get(['id', 'semester_id']);
        if ($meetings->count() !== 2 || $meetings->pluck('semester_id')->unique()->count() !== 1) {
            return response()->json(['message' => 'This conflict is no longer available.'], 404);
        }

        $visible = $this->authorization->scopeReadableSchedules(Schedule::query()->whereKey($ids), $request)
            ->orderBy('schedules.id')
            ->get(['schedules.id', 'schedules.department_id', 'schedules.section_id']);
        if ($visible->isEmpty()) {
            return $this->forbidden();
        }

        $semesterId = (int) $meetings->first()->semester_id;
        $case = $this->scanner->findPairConflict($semesterId, $ids, $parsed['rule']);
        if ($case?->id() !== $conflict) {
            return response()->json(['message' => 'This conflict is already resolved.'], 404);
        }

        $anchor = $visible->firstWhere('department_id', $this->authorization->departmentScope($request)) ?? $visible->first();

        return [$case, $anchor];
    }

    private function forbidden(): JsonResponse
    {
        return response()->json(['message' => 'You can only manage schedules for your department.'], 403);
    }
}
