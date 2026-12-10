<?php

namespace App\Http\Controllers\Scheduling;

use App\Exceptions\ScheduleConflictException;
use App\Http\Controllers\Concerns\EnforcesFacultyUnitCeiling;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AssignmentSemester;
use App\Models\Course;
use App\Models\Faculty;
use App\Models\Rooms;
use App\Models\Schedule;
use App\Models\ScheduleAmendment;
use App\Models\ScheduleSplit;
use App\Models\ScheduleSubmission;
use App\Models\SchedulingAuditLog;
use App\Models\Sections;
use App\Models\Semester;
use App\Services\FacultyLoadService;
use App\Services\ScheduleHistoryRecorder;
use App\Services\Scheduling\Department\CrossDepartmentApprovalGate;
use App\Services\Scheduling\Engine\RuleEngine;
use App\Services\Scheduling\Generation\ComponentRequiredDays;
use App\Services\Scheduling\YearLevel\YearLevelGenerationEligibilityService;
use App\Services\Scheduling\Lock\SchedulingScopeLock;
use App\Services\Scheduling\Recommendations\RecommendationContext;
use App\Services\Scheduling\Recommendations\RecommendationEngine;
use App\Services\Scheduling\Recommendations\RecommendationSource;
use App\Services\Scheduling\Schedule\BatchConflictMessages;
use App\Services\Scheduling\Schedule\ApprovedCourseProtection;
use App\Services\Scheduling\Schedule\BatchConflictValidator;
use App\Services\Scheduling\Schedule\DelegatedCourseSchedules;
use App\Services\Scheduling\Schedule\InstructorAssignmentMeetings;
use App\Services\Scheduling\Schedule\ProgramCourseVisibility;
use App\Services\Scheduling\Schedule\SameTimePartnerMover;
use App\Services\Scheduling\Schedule\ScheduleAuthorizationService;
use App\Services\Scheduling\Schedule\ScheduleConflictCase;
use App\Services\Scheduling\Schedule\ScheduleConflictScanner;
use App\Services\Scheduling\Schedule\SchedulePlottingSemester;
use App\Services\Scheduling\ScheduleSignatories;
use App\Services\Scheduling\Submission\RevisionChangeRecorder;
use App\Services\Scheduling\Support\ConflictMessage;
use App\Services\Scheduling\Support\RoomAccessPolicy;
use App\Services\Scheduling\Support\SchedulingPolicy;
use App\Services\SystemNotificationService;
use App\Services\TimeslotService;
use App\Support\ApiCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ScheduleController extends Controller
{
    use EnforcesFacultyUnitCeiling;

    private const REPLACEABLE_BATCH_STATUSES = Schedule::PLOTTING_EDITABLE_STATUSES;

    private const PLOTTING_EDITABLE_STATUSES = Schedule::PLOTTING_EDITABLE_STATUSES;

    private const DELETABLE_STATUSES = Schedule::UNLOCKED_STATUSES;

    private const LOCKED_DELETE_MESSAGE = 'This class is locked at its current approval stage and cannot be deleted. Recall it first, then refresh and try again.';

    protected RuleEngine $ruleEngine;

    public function __construct(
        RuleEngine $ruleEngine,
        private readonly SystemNotificationService $notifications,
        private readonly TimeslotService $timeslotService,
        private readonly BatchConflictValidator $batchConflicts,
        private readonly FacultyLoadService $facultyLoad,
        private readonly ScheduleAuthorizationService $authorization,
        private readonly CrossDepartmentApprovalGate $approvalGate,
        private readonly InstructorAssignmentMeetings $assignmentMeetings,
        private readonly ScheduleHistoryRecorder $historyRecorder,
        private readonly SchedulingScopeLock $scheduleWriteLock,
        private readonly SameTimePartnerMover $sameTimePartners,
        private readonly ScheduleConflictScanner $conflictScanner,
        private readonly RevisionChangeRecorder $revisionChanges,
        private readonly RecommendationEngine $recommendationEngine,
    ) {
        $this->ruleEngine = $ruleEngine;
    }

    public function index(Request $request)
    {
        $perPage = min(max((int) $request->query('per_page', 500), 1), 1000);
        $query = Schedule::with([
            'academicSemester', 'section', 'course', 'faculty', 'room', 'program',
            'department:id,department_name,department_code',
        ]);

        if ($request->has('semester_id')) {
            $period = $request->input('semester_id');
            if ($period !== 'active') {
                $request->validate(['semester_id' => 'required|integer|min:1']);
            }
            $semesterId = $period === 'active'
                ? Semester::current()?->id
                : (int) $period;
            if ($semesterId === null) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('semester_id', $semesterId);
            }
        }

        if ($request->filled('room_id')) {
            $query->where('room_id', (int) $request->query('room_id'));
        }
        if ($request->filled('faculty_id')) {
            $query->where('faculty_id', (int) $request->query('faculty_id'));
        }

        if ($this->authorization->rejectsRequestedDepartment($request, $request->query('department_id'))) {
            return response()->json(['message' => 'You can only view schedules for your department.'], 403);
        }
        $ownInstructorWeek = $request->filled('faculty_id') && ! $request->filled('department_id')
            && $this->authorization->facultyBelongsToDepartment($request, (int) $request->query('faculty_id'));
        if (! $ownInstructorWeek) {
            if (($scope = $this->authorization->requestedDepartment($request, $request->query('department_id'))) !== null) {
                $query->where('department_id', $scope);
            }
            $this->authorization->scopeSchedulesToProgram($query, $request);
        }
        if (($statuses = $this->authorization->visibleScheduleStatuses($request)) !== null) {
            $query->whereIn('status', $statuses);
        }

        $page = $request->boolean('paginate')
            ? $query->with('section.program:id,code,name,major')->orderByDesc('id')->cursorPaginate($perPage)
            : null;
        $schedules = $page?->getCollection() ?? $query->latest()->limit($perPage)->get();

        // Printed forms (e.g. an instructor's load sheet) sign with the officials recorded on each row's
        // submission, so replacing or renaming an official never rewrites an approved schedule.
        if ($request->boolean('with_signatories')) {
            $recorded = app(ScheduleSignatories::class)->attachToSchedules($schedules);
            $schedules->each(static function (Schedule $schedule) use ($recorded): void {
                $schedule->setAttribute('signatories', $recorded[(int) $schedule->getAttribute('signatories_submission_id')] ?? null);
            });
        }

        return response()->json($page === null ? $schedules : [
            'data' => $schedules,
            'next_cursor' => $page->nextCursor()?->encode(),
        ]);
    }

    public function pendingDepartmentCount(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! in_array($user?->role, ['dean', 'vpaa'], true)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }
        $semesterId = Semester::current()?->id;
        if ($semesterId === null || ($user->role === 'dean' && $user->department_id === null)) {
            return response()->json(['count' => 0, 'approval_badge_count' => 0]);
        }
        $targetStatuses = $user->role === 'vpaa'
            ? ['approved_by_dean', 'conditionally_approved']
            : ['submitted'];

        $departments = Schedule::query()
            ->where('semester_id', $semesterId)
            ->whereIn('status', $targetStatuses)
            ->when(
                ($scope = $this->authorization->departmentScope($request)) !== null,
                fn ($query) => $query->where('department_id', $scope),
            )
            ->distinct()
            ->pluck('department_id');
        $additionsByDepartment = ScheduleAmendment::query()->forReviewer($user, (int) $semesterId)
            ->where('status', 'pending_'.$user->role)
            ->selectRaw('department_id, COUNT(*) AS request_count')
            ->groupBy('department_id')->pluck('request_count', 'department_id');

        return response()->json([
            'count' => $departments->merge($additionsByDepartment->keys())->unique()->count(),
            // Each Course Addition is reviewed separately, including requests from the same department.
            'approval_badge_count' => $departments->count() + $additionsByDepartment->sum(),
        ]);
    }

    public function store(Request $request)
    {
        if (! $request->has('course_id') && $request->has('subject_id')) {
            $request->merge(['course_id' => $request->input('subject_id')]);
        }

        $validated = $request->validate([
            'semester_id' => 'required|exists:semesters,id',
            'section_id' => 'required|exists:sections,id',
            'course_id' => 'required|exists:courses,id',
            'faculty_id' => 'nullable|exists:faculties,id',
            'room_id' => 'nullable|exists:rooms,id',
            'department_id' => 'required|exists:departments,id',
            'program_id' => 'nullable|integer|exists:programs,id',
            'day' => SchedulingPolicy::allowedDaysRule('required'),
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i|after:start_time',
            'mode' => SchedulingPolicy::allowedDeliveryModesRule('sometimes'),
            'is_hybrid' => 'sometimes|boolean',
            'preferred_pattern' => ['nullable', 'string', 'max:20', fn ($attribute, $value, $fail) => SchedulingPolicy::isValidRowPattern($value) ? null : $fail('The preferred pattern is not supported.')],
            'split_group_id' => 'nullable|string|max:36',
            'meeting_type' => 'nullable|in:lecture,laboratory',
            'meeting_index' => 'nullable|integer|min:1',
            'status' => 'sometimes|required|in:draft',
        ], [
            'status.in' => 'New timetable entries must start as draft. Use the approval workflow to advance status.',
        ]);
        $validated['status'] = 'draft';
        $validated = $this->clearOnlineRoomId($validated);

        try {
            $result = $this->withScheduleWriteLock([(int) $validated['semester_id']], function () use ($request, $validated) {
                return DB::transaction(function () use ($request, $validated) {
                    $activeSemesterId = SchedulePlottingSemester::lock($request);
                    SchedulePlottingSemester::ensureTarget((int) $validated['semester_id'], $activeSemesterId);
                    $section = Sections::with('program')->lockForUpdate()->findOrFail($validated['section_id']);
                    $validated['program_id'] = $validated['program_id'] ?? $section->program_id;
                    if ($validated['program_id'] === null) {
                        return response()->json(['message' => 'This section cannot be scheduled until it is assigned to a Program.'], 422);
                    }
                    if ((int) $section->department_id !== (int) $validated['department_id'] || (int) $section->program_id !== (int) $validated['program_id']) {
                        return response()->json(['message' => 'The schedule Department, Program, and Section must match.'], 422);
                    }
                    $validated['curriculum_id'] = $section->curriculum_id;

                    if (! $this->authorization->payloadBelongsToDepartment($request, (int) $validated['department_id'])) {
                        return response()->json(['message' => 'You can only manage schedules for your department.'], 403);
                    }
                    if (! $this->authorization->departmentHasProgram((int) $validated['department_id'])) {
                        return response()->json(['message' => 'Create at least one Program under this Department before scheduling.'], 422);
                    }
                    if (! $this->authorization->programIsWritable($request, (int) $validated['program_id'])) {
                        return $this->programForbidden();
                    }
                    $this->ensureSectionsCanBePlotted([$section->id], $activeSemesterId);

                    $duplicateMessage = $this->delegatedCourseScheduleMessage($validated);
                    if ($duplicateMessage !== null) {
                        return response()->json(['message' => $duplicateMessage], 422);
                    }

                    $violations = $this->ruleEngine->validate($validated);

                    if (! empty($violations)) {
                        return response()->json([
                            'message' => 'Schedule conflicts with existing entries.',
                            'violations' => $violations,
                        ], 422);
                    }

                    $projections = $this->projectScheduleStaffing($activeSemesterId, [new Schedule($validated)]);
                    if ($refusal = $this->unitCeilingRefusal($request, $projections)) {
                        return $refusal;
                    }
                    $schedule = Schedule::create($validated);
                    foreach ($projections as $projection) {
                        $this->facultyLoad->markProBonoAssignment($activeSemesterId, $projection);
                    }
                    $schedule->refresh();
                    $schedule->load(['academicSemester', 'section', 'course', 'faculty', 'room', 'department', 'program']);
                    SchedulingAuditLog::create([
                        'user_id' => $request->user()?->id,
                        'semester_id' => $schedule->semester_id,
                        'section_id' => $schedule->section_id,
                        'department_id' => $schedule->department_id,
                        'action' => 'schedule_created',
                        'metadata' => [
                            'schedule_id' => (int) $schedule->id,
                            'course_id' => $schedule->course_id,
                            'day' => $schedule->day,
                            'start_time' => $schedule->start_time,
                            'end_time' => $schedule->end_time,
                        ],
                        'created_at' => now(),
                    ]);

                    return $schedule;
                });
            });
        } catch (ScheduleConflictException $exception) {
            return response()->json($exception->payload(), 422);
        }
        if ($result instanceof JsonResponse) {
            return $result;
        }
        $schedule = $result;
        $this->notifyScheduleSaved($request, $schedule, 'created');
        ApiCache::forgetGroups(['faculty.index', 'initial.data']);

        return response()->json($schedule, 201);
    }

    /**
     * @var array<int, string|null>|null
     */
    private ?array $roomTypes = null;

    /** @var array<string, string|null>|null */
    private ?array $delegatedCourseMessages = null;

    public function batch(Request $request): JsonResponse
    {
        $this->roomTypes = [];
        $this->delegatedCourseMessages = [];

        try {
            return $this->runBatch($request);
        } finally {
            $this->roomTypes = null;
            $this->delegatedCourseMessages = null;
        }
    }

    private function runBatch(Request $request): JsonResponse
    {
        abort_if($request->exists('replace_courses'),
            409, 'This generation draft uses an obsolete save format. Reload Schedule Management and review the generation scope again.');
        $validated = $request->validate([
            'operations' => 'required_without:delete_ids|array',
            'operations.*.id' => 'nullable|integer',
            'operations.*.semester_id' => 'sometimes|integer',
            'operations.*.section_id' => 'sometimes|integer',
            'operations.*.curriculum_id' => 'sometimes|nullable|integer',
            'operations.*.course_id' => 'sometimes|integer',
            'operations.*.subject_id' => 'sometimes|integer',
            'operations.*.faculty_id' => 'nullable|integer',
            'operations.*.room_id' => 'nullable|integer',
            'operations.*.department_id' => 'sometimes|integer',
            'operations.*.day' => SchedulingPolicy::allowedDaysRule('sometimes'),
            'operations.*.start_time' => 'sometimes|date_format:H:i',
            'operations.*.end_time' => 'sometimes|date_format:H:i|after:operations.*.start_time',
            'operations.*.mode' => SchedulingPolicy::allowedDeliveryModesRule('sometimes'),
            'operations.*.is_hybrid' => 'sometimes|boolean',
            'operations.*.preferred_pattern' => ['nullable', 'string', 'max:20', fn ($attribute, $value, $fail) => SchedulingPolicy::isValidRowPattern($value) ? null : $fail('The preferred pattern is not supported.')],
            'operations.*.split_group_id' => 'nullable|string|max:36',
            'operations.*.meeting_type' => 'nullable|in:lecture,laboratory',
            'operations.*.meeting_index' => 'nullable|integer|min:1',
            'operations.*.status' => SchedulingPolicy::allowedScheduleStatusesRule('sometimes'),
            'delete_ids' => 'sometimes|array',
            'delete_ids.*' => 'integer',
            'replace_section_ids' => 'sometimes|array',
            'replace_section_ids.*' => 'integer',
            'replace_semester_id' => 'nullable|integer',
            'preserve_existing' => 'sometimes|boolean',
            'section_configs' => 'sometimes|array|max:500',
            'section_configs.*' => 'array:section_id,'.ComponentRequiredDays::KEY,
            'section_configs.*.section_id' => 'required|integer|distinct',
            ...ComponentRequiredDays::rules(),
        ]);
        $this->assertBatchReferencesExist($validated);

        $deleteIds = $validated['delete_ids'] ?? [];
        $replaceSectionIds = array_values(array_unique(array_map('intval', $validated['replace_section_ids'] ?? [])));
        $replaceSemesterId = isset($validated['replace_semester_id']) ? (int) $validated['replace_semester_id'] : null;
        $validated['operations'] = $validated['operations'] ?? [];
        $validated['operations'] = array_map(static function (array $operation): array {
            if (! isset($operation['course_id']) && isset($operation['subject_id'])) {
                $operation['course_id'] = $operation['subject_id'];
            }

            return $operation;
        }, $validated['operations']);
        $providedOperationFields = collect($validated['operations'])
            ->filter(static fn (array $operation): bool => isset($operation['id']))
            ->mapWithKeys(static fn (array $operation): array => [
                (int) $operation['id'] => array_keys($operation),
            ])
            ->all();
        $validated['operations'] = array_map($this->clearOnlineRoomId(...), $validated['operations']);

        if ($replaceSectionIds !== []) {
            $operationSemesterIds = collect($validated['operations'])
                ->pluck('semester_id')
                ->filter()
                ->map('intval')
                ->unique()
                ->values()
                ->all();

            if ($replaceSemesterId === null && count($operationSemesterIds) === 1) {
                $replaceSemesterId = (int) $operationSemesterIds[0];
            }

            if ($replaceSemesterId === null) {
                return response()->json([
                    'message' => 'Replacement semester is required when replacing section schedules.',
                ], 422);
            }

            if (! $this->authorization->sectionIdsBelongToDepartment($request, $replaceSectionIds)) {
                return response()->json(['message' => 'You can only manage schedules for your department.'], 403);
            }

        }

        $replacementCourses = $this->replacementCourses($validated, $replaceSectionIds);

        $missingCreateFields = [];
        foreach ($validated['operations'] as $index => $operation) {
            if (isset($operation['id'])) {
                continue;
            }

            foreach (['semester_id', 'section_id', 'course_id', 'department_id', 'day', 'start_time', 'end_time'] as $field) {
                if (! array_key_exists($field, $operation) || $operation[$field] === null || $operation[$field] === '') {
                    $missingCreateFields[] = "operations.{$index}.{$field}";
                }
            }
        }

        if ($missingCreateFields !== []) {
            return response()->json([
                'message' => 'Schedule operation is missing required fields.',
                'missing_fields' => $missingCreateFields,
            ], 422);
        }

        $departmentHasProgram = [];
        foreach ($validated['operations'] as $operation) {
            if (
                ! isset($operation['id'])
                && isset($operation['department_id'])
                && ! $this->authorization->payloadBelongsToDepartment($request, (int) $operation['department_id'])
            ) {
                return response()->json(['message' => 'You can only manage schedules for your department.'], 403);
            }
            if (! isset($operation['id']) && isset($operation['department_id']) && ! ($departmentHasProgram[(int) $operation['department_id']] ??= $this->authorization->departmentHasProgram((int) $operation['department_id']))) {
                return response()->json(['message' => 'Create at least one Program under this Department before scheduling.'], 422);
            }
        }

        foreach ($validated['operations'] as $operation) {
            if (! isset($operation['id'])) {
                if (isset($operation['status']) && $operation['status'] !== 'draft') {
                    return response()->json([
                        'message' => 'New timetable entries must start as draft. Use the approval workflow to advance status.',
                    ], 422);
                }
            }
        }

        $operationIds = collect($validated['operations'])
            ->pluck('id')
            ->filter()
            ->map('intval')
            ->all();

        $preserveExisting = (bool) ($validated['preserve_existing'] ?? false);
        abort_if($preserveExisting && ($operationIds !== [] || $deleteIds !== [] || $replaceSectionIds !== []
            || $replaceSemesterId !== null),
            422, 'A generated save can only add schedules for courses that still need them.');

        $componentRequiredDays = ComponentRequiredDays::normalizeContext(
            $validated['section_configs'] ?? [],
            $preserveExisting ? array_map('intval', array_column($validated['operations'], 'section_id')) : $replaceSectionIds,
        );

        $savedSchedules = [];
        $notificationScheduleIds = [];
        $deletedScheduleIds = [];
        $resolvedConflicts = [];
        $releasedInstructorRows = new \Illuminate\Database\Eloquent\Collection;

        try {
            $semesterIds = $this->conflictScopeSemesterIds($validated['operations'], array_merge($operationIds, $deleteIds));
            $semesterIds[] = $replaceSemesterId ?? (int) Semester::current()?->id;
            $context = compact('validated', 'deleteIds', 'operationIds', 'replaceSectionIds', 'replaceSemesterId', 'replacementCourses', 'componentRequiredDays', 'providedOperationFields', 'preserveExisting');
            $this->withScheduleWriteLock($semesterIds, function () use ($request, $context, &$savedSchedules, &$notificationScheduleIds, &$deletedScheduleIds, &$resolvedConflicts, &$releasedInstructorRows): void {
                DB::transaction(function () use ($request, $context, &$savedSchedules, &$notificationScheduleIds, &$deletedScheduleIds, &$resolvedConflicts, &$releasedInstructorRows): void {
                    $activeSemesterId = SchedulePlottingSemester::lock($request);
                    [$operations, $existing, $deletedBefore] = $this->prepareBatchWrite($request, $context, $activeSemesterId);
                    $deleteIds = $deletedBefore->modelKeys();
                    $mergedIgnoreIds = array_values(array_unique(array_merge($context['operationIds'], $deleteIds)));
                    $componentRequiredDays = $context['componentRequiredDays'];
                    $sectionsById = [];
                    $allViolations = array_merge(
                        $this->checkIntraBatchConflicts($operations),
                        $this->ruleEngine->validateConfiguredMeetingGroups($operations),
                        $this->componentRequiredDayViolations($operations, $componentRequiredDays),
                    );

                    $orderedOperations = $this->prioritizeSplitAnchorMeetings($operations);

                    foreach ($orderedOperations as $orderedOperation) {
                        $index = (int) $orderedOperation['index'];
                        $op = $orderedOperation['operation'];
                        $attemptData = $op;
                        if (isset($attemptData['subject_id']) && ! isset($attemptData['course_id'])) {
                            $attemptData['course_id'] = $attemptData['subject_id'];
                        }

                        $sectionId = (int) ($attemptData['section_id'] ?? 0);
                        $section = $sectionsById[$sectionId] ??= Sections::find($sectionId);
                        if ($section?->program_id === null) {
                            $allViolations[] = ['operation_index' => $index, 'message' => 'This section cannot be scheduled until it is assigned to a Program.'];

                            continue;
                        }
                        $attemptData['program_id'] = $attemptData['program_id'] ?? $section->program_id;

                        $attemptData['ignore_schedule_id'] = $mergedIgnoreIds;

                        // A Consecutive Days run is judged with the rest of the save, so its whole duration is checked at once.
                        $siblings = array_values(array_diff_key($operations, [$index => true]));
                        $violations = $this->ruleEngine->validate($attemptData, $siblings);
                        if (! empty($violations)) {
                            foreach ($violations as $violation) {
                                $allViolations[] = array_merge($violation, [
                                    'operation_index' => $index,
                                ]);
                            }
                        }
                    }

                    if (! empty($allViolations)) {
                        throw new ScheduleConflictException($allViolations);
                    }

                    $projections = $this->projectScheduleStaffing(
                        $activeSemesterId,
                        array_map(static fn (array $operation): Schedule => new Schedule($operation), $operations),
                        $mergedIgnoreIds,
                    );
                    if ($refusal = $this->unitCeilingRefusal($request, $projections)) {
                        throw new HttpResponseException($refusal);
                    }

                    $touchedIds = array_values(array_filter(array_map('intval', $mergedIgnoreIds)));
                    $conflictSemesterId = $touchedIds === []
                        ? 0
                        : (int) Schedule::query()->whereIn('id', $touchedIds)->value('semester_id');
                    $conflictsBefore = $this->conflictsTouching($conflictSemesterId, $touchedIds);

                    if ($deleteIds !== []) {
                        // Schedules are never archived: removed rows and their splits are deleted permanently.
                        $removedIds = $deletedBefore->modelKeys();
                        if ($removedIds !== []) {
                            ScheduleSplit::withTrashed()->whereIn('schedule_id', $removedIds)->forceDelete();
                            Schedule::withTrashed()->whereIn('id', $removedIds)->forceDelete();
                        }
                        $deletedScheduleIds = array_map('intval', $deleteIds);
                        $releasedInstructorRows = $deletedBefore
                            ->filter(static fn (Schedule $schedule): bool => $schedule->faculty_id !== null)
                            ->values();
                    }

                    $savedIds = [];
                    $updateIds = array_values(array_filter(array_map(
                        static fn (array $op): int => (int) ($op['id'] ?? 0),
                        $operations,
                    )));
                    $revisionBefore = $existing->only($updateIds)->toBase()
                        ->map(static fn (Schedule $schedule): array => $schedule->getAttributes())
                        ->values()
                        ->merge($deletedBefore->map(static fn (Schedule $schedule): array => $schedule->getAttributes()));

                    foreach ($operations as $op) {
                        if (isset($op['subject_id']) && ! isset($op['course_id'])) {
                            $op['course_id'] = $op['subject_id'];
                        }

                        $sectionId = (int) ($op['section_id'] ?? 0);
                        $opSection = $sectionsById[$sectionId] ??= Sections::find($sectionId);
                        if (! isset($op['program_id'])) {
                            $op['program_id'] = $opSection?->program_id;
                        }

                        if (isset($op['id'])) {
                            $schedule = $existing->get((int) $op['id']);
                            if (! $schedule) {
                                throw (new ModelNotFoundException)->setModel(Schedule::class, [$op['id']]);
                            }
                            $targetSectionId = isset($op['section_id']) ? $sectionId : (int) $schedule->section_id;
                            if ($schedule->curriculum_id === null || (int) $schedule->section_id !== $targetSectionId) {
                                $op['curriculum_id'] = ($sectionsById[$targetSectionId] ??= Sections::find($targetSectionId))?->curriculum_id;
                            }
                            if ($schedule->faculty_id !== null && array_key_exists('faculty_id', $op) && $op['faculty_id'] === null) {
                                $op += $this->releasedFacultyValues(null);
                            }
                            $schedule->update($op);
                        } else {
                            $op['curriculum_id'] = $opSection?->curriculum_id;
                            $schedule = Schedule::create($op);
                        }
                        $savedIds[] = (int) $schedule->id;
                        if ($schedule->wasRecentlyCreated || $schedule->wasChanged()) {
                            $notificationScheduleIds[] = (int) $schedule->id;
                        }
                    }
                    foreach ($projections as $projection) {
                        $this->facultyLoad->markProBonoAssignment($activeSemesterId, $projection);
                    }

                    $resolvedConflicts = $this->recordClearedConflicts(
                        $conflictSemesterId,
                        $conflictsBefore,
                        $savedIds,
                        array_map('intval', $deleteIds),
                    );

                    $savedSchedules = Schedule::query()
                        ->whereIn('id', $savedIds)
                        ->with(Schedule::RESPONSE_RELATIONS)
                        ->get()
                        ->sortBy(static fn (Schedule $schedule): int => array_search((int) $schedule->id, $savedIds, true))
                        ->values()
                        ->all();
                    $this->revisionChanges->recordScheduleChanges($revisionBefore, $savedSchedules, request()->user()?->id, 'batch');

                    $createdBatchIds = array_values(array_diff($savedIds, $updateIds));
                    if ($createdBatchIds !== []) {
                        $firstCreated = collect($savedSchedules)->first(fn ($s) => in_array((int) $s->id, $createdBatchIds, true));
                        SchedulingAuditLog::create([
                            'user_id' => request()->user()?->id,
                            'semester_id' => $firstCreated?->semester_id,
                            'department_id' => $firstCreated?->department_id,
                            'action' => 'schedule_created',
                            'metadata' => [
                                'schedule_ids' => $createdBatchIds,
                                'count' => count($createdBatchIds),
                                'batch' => true,
                            ],
                            'created_at' => now(),
                        ]);
                    }

                    if ($updateIds !== []) {
                        $firstUpdated = collect($savedSchedules)->first(fn ($s) => in_array((int) $s->id, $updateIds, true));
                        SchedulingAuditLog::create([
                            'user_id' => request()->user()?->id,
                            'semester_id' => $firstUpdated?->semester_id,
                            'department_id' => $firstUpdated?->department_id,
                            'action' => 'schedule_updated',
                            'metadata' => [
                                'schedule_ids' => $updateIds,
                                'count' => count($updateIds),
                                'batch' => true,
                            ],
                            'created_at' => now(),
                        ]);
                    }

                    if ($deletedBefore->isNotEmpty()) {
                        $version = $this->historyRecorder->record(
                            'schedule_batch_deleted',
                            $deletedBefore,
                            [],
                            request()->user()?->id,
                            $deletedBefore->first()->semester_id,
                            $deletedBefore->first()->department_id,
                            'batch_delete',
                        );
                        SchedulingAuditLog::create([
                            'user_id' => request()->user()?->id,
                            'semester_id' => $deletedBefore->first()->semester_id,
                            'department_id' => $deletedBefore->first()->department_id,
                            'action' => 'schedule_batch_deleted',
                            'history_version_id' => $version->id,
                            'metadata' => ['schedule_ids' => $deleteIds],
                            'created_at' => now(),
                        ]);
                    }
                });
            });
        } catch (ScheduleConflictException $exception) {
            return response()->json($exception->payload(), 422);
        }

        ApiCache::forgetGroups(['instructor_assignments.index', 'faculty.index', 'initial.data']);

        $releasedInstructorRows->loadMissing(['course.department', 'section']);
        $crossDepartmentReleased = $releasedInstructorRows->filter(static fn (Schedule $schedule): bool => SchedulingPolicy::delegatedAwayTo($schedule) !== null);
        if ($crossDepartmentReleased->isNotEmpty() && $request->user() !== null) {
            $this->notifications->notifyCrossDepartmentInstructorsReleased(
                $crossDepartmentReleased,
                $request->user(),
                $validated['operations'] === [] ? 'reset' : 'regenerated',
            );
        }
        $classKey = static fn (Schedule $schedule): string => $schedule->section_id.':'.$schedule->course_id;

        foreach (collect($savedSchedules)->whereIn('id', $notificationScheduleIds)->groupBy(fn (Schedule $row): string => $row->department_id.':'.$row->semester_id) as $group) {
            $first = $group->first();
            $generated = $preserveExisting || $replaceSectionIds !== [];
            if (! $generated) {
                $this->notifications->notifyRoles(
                    ['secretary', 'program_head'],
                    'schedule_activity',
                    'Schedules updated',
                    $request->user()->name." updated schedules. {$group->count()} meetings saved.",
                    actor: $request->user(), departmentId: (int) $first->department_id, semesterId: (int) $first->semester_id,
                    metadata: ['schedule_ids' => $group->pluck('id')->map('intval')->all(), 'schedules_updated' => $group->count(),
                        'selected_section_ids' => $group->pluck('section_id')->unique()->values()->all()],
                );
            }
        }

        return response()->json([
            'message' => 'Batch schedule operation completed successfully.',
            'schedules' => $savedSchedules,
            'deleted_schedule_ids' => $deletedScheduleIds,
            'resolved_conflicts' => $resolvedConflicts,
            'instructors_released' => $releasedInstructorRows->unique($classKey)->count(),
            'cross_department_instructors_released' => $crossDepartmentReleased->unique($classKey)->count(),
        ]);
    }

    /** @return array<int, array<int, true>> */
    private function replacementCourses(array $validated, array $replaceSectionIds): array
    {
        $sections = array_fill_keys($replaceSectionIds, true);
        $bySection = [];
        // Older clients imply replacement only for classes they are actually creating.
        foreach ($validated['operations'] as $operation) {
            $sectionId = (int) ($operation['section_id'] ?? 0);
            if (! isset($operation['id']) && isset($operation['course_id'], $sections[$sectionId])) {
                $bySection[$sectionId][(int) $operation['course_id']] = true;
            }
        }

        return $bySection;
    }

    /** Rebuild the write from committed rows after taking the scheduling and term locks. */
    private function prepareBatchWrite(Request $request, array $context, int $activeSemesterId): array
    {
        if ($context['replaceSemesterId'] !== null) {
            SchedulePlottingSemester::ensureTarget($context['replaceSemesterId'], $activeSemesterId);
        }

        $deleteIds = array_map('intval', $context['deleteIds']);
        $explicitIds = array_values(array_unique(array_merge($context['operationIds'], $deleteIds)));
        $existing = Schedule::query()->whereKey($explicitIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        abort_unless($existing->count() === count($explicitIds), 409, 'Some schedules changed. Refresh Schedule Management before saving.');
        foreach ($existing as $schedule) {
            $fields = $context['providedOperationFields'][$schedule->id] ?? [];
            if (! in_array((int) $schedule->id, $deleteIds, true) && in_array('faculty_id', $fields, true)
                && array_diff($fields, ['id', 'faculty_id']) === []) {
                AssignmentSemester::ensureTarget((int) $schedule->semester_id, $activeSemesterId);
            } else {
                SchedulePlottingSemester::ensureTarget((int) $schedule->semester_id, $activeSemesterId);
            }
        }

        $operations = array_map(
            fn (array $operation): array => isset($operation['id'])
                ? $this->hydrateExistingScheduleOperation($operation, $existing->get((int) $operation['id']))
                : $operation,
            $context['validated']['operations'],
        );
        $replaceSectionIds = $context['replaceSectionIds'];
        $touchedSectionIds = array_values(array_unique(array_merge($replaceSectionIds, array_column($operations, 'section_id'))));
        abort_unless($this->authorization->sectionIdsBelongToDepartment($request, $replaceSectionIds)
            && $this->authorization->scheduleIdsBelongToDepartment($request, $explicitIds),
            403, 'You can only manage schedules for your department.');
        abort_unless($this->authorization->sectionIdsWritable($request, $touchedSectionIds)
            && $this->authorization->scheduleIdsWritable($request, $explicitIds),
            403, ScheduleAuthorizationService::PROGRAM_FORBIDDEN_MESSAGE);
        abort_if(Sections::query()->whereKey($replaceSectionIds)->where('semester_id', '!=', $activeSemesterId)->exists(),
            409, 'A replacement section belongs to another semester. Refresh Schedule Management before saving.');

        foreach ($operations as $operation) {
            SchedulePlottingSemester::ensureTarget((int) $operation['semester_id'], $activeSemesterId);
            if (! isset($operation['id']) && ($refusal = $this->delegatedCourseScheduleMessage($operation)) !== null) {
                abort(422, $refusal);
            }
        }
        if ($context['preserveExisting']) {
            $this->assertGeneratedCoursesUnplotted($operations, $activeSemesterId);
        }
        foreach ($operations as &$operation) {
            unset($operation['curriculum_id']);
        }
        unset($operation);

        $legacyClear = $operations === [] && $deleteIds !== [];
        $replacementCourses = $context['replacementCourses'];
        $replacementSectionIds = $legacyClear ? $replaceSectionIds : array_keys($replacementCourses);
        $plottingSectionIds = array_merge(
            $replacementSectionIds,
            collect($operations)->filter(fn (array $operation): bool => ! isset($operation['id'])
                || (int) $operation['section_id'] !== (int) $existing->get((int) $operation['id'])->section_id)
                ->pluck('section_id')->all(),
        );
        $this->ensureSectionsCanBePlotted($plottingSectionIds, $activeSemesterId);
        $this->validateBatchUpdates($operations, $context['providedOperationFields'], $existing);

        $deletedBefore = $existing->only($deleteIds)->values();
        abort_if($deletedBefore->contains(fn (Schedule $row): bool => ! in_array($row->status, self::DELETABLE_STATUSES, true)),
            422, self::LOCKED_DELETE_MESSAGE);
        if ($replacementSectionIds !== []) {
            $replacementRows = Schedule::query()
                ->where('semester_id', $activeSemesterId)
                ->whereIn('section_id', $replacementSectionIds)
                ->whereIn('status', self::REPLACEABLE_BATCH_STATUSES)
                ->orderBy('id')->lockForUpdate()->get()
                ->filter(fn (Schedule $row): bool => $legacyClear || isset($replacementCourses[$row->section_id][$row->course_id]));
            abort_unless($this->authorization->scheduleIdsWritable($request, $replacementRows->modelKeys()),
                403, ScheduleAuthorizationService::PROGRAM_FORBIDDEN_MESSAGE);
            $deletedBefore = $deletedBefore->merge($replacementRows)->values();
        }
        abort_if(array_intersect($context['operationIds'], $deletedBefore->modelKeys()) !== [],
            422, 'A schedule cannot be updated and deleted in the same save.');

        $this->validateBatchStaffing($request, $operations, $context['providedOperationFields'], $existing, $activeSemesterId);

        return [$operations, $existing, $deletedBefore];
    }

    private function assertGeneratedCoursesUnplotted(array $operations, int $semesterId): void
    {
        $bySection = collect($operations)->groupBy('section_id');
        $sections = Sections::query()->whereKey($bySection->keys()->all())->orderBy('id')->lockForUpdate()->get();
        foreach ($sections as $section) {
            $changed = (int) $section->semester_id !== $semesterId || $section->status !== 'active'
                || $bySection[$section->id]->contains(fn (array $op): bool => array_key_exists('curriculum_id', $op)
                    && (int) $op['curriculum_id'] !== (int) $section->curriculum_id);
            abort_if($changed, 409, 'A selected section or its curriculum changed. Review the generation scope again.');
        }

        $scope = app(YearLevelGenerationEligibilityService::class)->summarize($sections, $semesterId,
            $bySection->map(fn ($rows): array => $rows->pluck('course_id')->all())->all());
        abort_if($scope['courses_excluded'] > 0, 409, 'A course in this draft already has plotted schedules. Review the generation scope again.');
        abort_if($scope['sections_eligible'] !== $sections->count(), 409, 'A selected section is now locked for timetable changes. Review the generation scope again.');
    }

    private function ensureSectionsCanBePlotted(array $sectionIds, int $semesterId): void
    {
        if ($sectionIds === []) {
            return;
        }

        $claimed = ScheduleSubmission::claimingSections($semesterId, $sectionIds)->exists()
            || Schedule::query()->where('semester_id', $semesterId)->whereIn('section_id', $sectionIds)
                ->whereIn('status', SchedulingPolicy::VPAA_VISIBLE_STATUSES)->exists();

        abort_if($claimed, 422, 'A selected section is locked for timetable changes. Use Schedule Additions to add a course to a VPAA-approved section.');
    }

    private function validateBatchUpdates(array $operations, array $providedOperationFields, Collection $existingSchedules): void
    {
        $plottingFields = [
            'semester_id', 'section_id', 'course_id', 'subject_id', 'room_id', 'department_id',
            'day', 'start_time', 'end_time', 'mode', 'is_hybrid', 'preferred_pattern',
            'split_group_id', 'meeting_type', 'meeting_index', 'status',
        ];
        foreach ($operations as $operation) {
            if (! isset($operation['id'])) {
                continue;
            }
            $existing = $existingSchedules->get((int) $operation['id']);
            if ($existing === null) {
                continue;
            }
            $providedFields = $providedOperationFields[(int) $operation['id']] ?? array_keys($operation);
            if (collect(['course_id', 'section_id', 'semester_id'])->contains(
                fn (string $field): bool => isset($operation[$field]) && (int) $operation[$field] !== (int) $existing->$field,
            )) {
                $selection = array_merge($existing->toArray(), $operation);
                unset($selection['id']);
                if (($refusal = $this->delegatedCourseScheduleMessage($selection)) !== null) {
                    abort(422, $refusal);
                }
            }
            $statusOnlyUpdate = array_key_exists('status', $operation)
                && $operation['status'] !== $existing->status
                && ! in_array($operation['status'], ['finalized', 'reassignment'], true)
                && SchedulingPolicy::allowsManualStatusChange($existing->status, $operation['status'])
                && collect($providedFields)
                    ->reject(static fn (string $field): bool => in_array($field, ['id', 'status'], true))
                    ->isEmpty();
            if (array_key_exists('status', $operation) && $operation['status'] !== $existing->status && ! $statusOnlyUpdate) {
                abort(422, 'Schedule status must be changed through the approval workflow.');
            }
            $changesPlotting = collect($plottingFields)->contains(
                static fn (string $field): bool => in_array($field, $providedFields, true)
            );
            if ($changesPlotting && ! in_array($existing->status, self::PLOTTING_EDITABLE_STATUSES, true)) {
                app(ApprovedCourseProtection::class)->assertCanChangeMeeting($existing);
                abort(422, 'This schedule is locked at its current approval stage. Recall it or return it to revision before editing the timetable.');
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $operations
     * @param  array<int, list<string>>  $providedFields
     */
    private function validateBatchStaffing(Request $request, array $operations, array $providedFields, Collection $schedules, int $activeSemesterId): void
    {
        if ($providedFields === []) {
            return;
        }

        $requestedFaculty = collect($operations)
            ->filter(fn (array $operation): bool => isset($operation['id']) && in_array('faculty_id', $providedFields[$operation['id']] ?? [], true))
            ->mapWithKeys(fn (array $operation): array => [(int) $operation['id'] => isset($operation['faculty_id']) ? (int) $operation['faculty_id'] : null]);

        foreach ($operations as $operation) {
            $schedule = isset($operation['id']) ? $schedules->get((int) $operation['id']) : null;
            if ($schedule === null) {
                continue;
            }

            if (! in_array('faculty_id', $providedFields[$schedule->id], true)) {
                continue;
            }

            $facultyId = isset($operation['faculty_id']) ? (int) $operation['faculty_id'] : null;
            if ($facultyId === ($schedule->faculty_id === null ? null : (int) $schedule->faculty_id)) {
                continue;
            }

            abort_if(app(ProgramCourseVisibility::class)->hiddenInstructorScheduleIds($request, [$schedule]) !== [],
                403, ProgramCourseVisibility::ASSIGNED_ELSEWHERE);
            abort_if($this->authorization->majorInstructorAssignmentBlocked($request, [$schedule]),
                403, ScheduleAuthorizationService::MAJOR_INSTRUCTOR_FORBIDDEN_MESSAGE);
            abort_if($facultyId !== null && ! Faculty::query()->whereKey($facultyId)->exists(), 422, 'Select an instructor who is available for staffing.');
            $meetings = $this->assignmentMeetings->linked($schedule);
            abort_unless($this->authorization->scheduleIdsAssignableByDepartment($request, $meetings->modelKeys()),
                403, ProgramCourseVisibility::ASSIGNED_ELSEWHERE);
            abort_unless($this->authorization->instructorIdsBelongToProgram($request, [$facultyId]),
                422, ScheduleAuthorizationService::INSTRUCTOR_PROGRAM_FORBIDDEN_MESSAGE);
            $this->assignmentMeetings->reopenUnavailableAssignments($meetings);
            foreach ($meetings as $meeting) {
                if ($error = SchedulingPolicy::instructorAssignmentEditError($meeting, $facultyId, allowRetainedRemoval: true)) {
                    abort(422, $error);
                }
            }
            if ($waiting = $this->approvalGate->incomingRefusal($meetings, (int) $request->user()?->department_id, $activeSemesterId)) {
                throw new HttpResponseException($waiting);
            }
            abort_unless($meetings->every(fn (Schedule $meeting): bool => $requestedFaculty->has($meeting->id)
                && $requestedFaculty->get($meeting->id) === $facultyId), 422, 'Set the same instructor on every linked meeting.');
        }
    }

    /** @param list<int> $semesterIds */
    private function withScheduleWriteLock(array $semesterIds, callable $callback): mixed
    {
        return $this->scheduleWriteLock->execute($semesterIds, $callback);
    }

    /**
     * @param  list<array<string, mixed>>  $operations
     * @param  list<int|string>  $deleteIds
     * @return list<int>
     */
    private function conflictScopeSemesterIds(array $operations, array $deleteIds): array
    {
        $semesterIds = collect($operations)
            ->pluck('semester_id')
            ->filter()
            ->map('intval');

        if ($deleteIds !== []) {
            $semesterIds = $semesterIds->merge(
                Schedule::query()
                    ->whereIn('id', array_map('intval', $deleteIds))
                    ->pluck('semester_id')
                    ->map('intval'),
            );
        }

        return $semesterIds->unique()->sort()->values()->all();
    }

    public function validateSplits(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'operations' => 'required|array',
            'operations.*.id' => 'nullable|integer|exists:schedules,id',
            'operations.*.semester_id' => 'required|integer|exists:semesters,id',
            'operations.*.section_id' => 'required|integer|exists:sections,id',
            'operations.*.course_id' => 'sometimes|integer|exists:courses,id',
            'operations.*.subject_id' => 'sometimes|integer|exists:courses,id',
            'operations.*.faculty_id' => 'nullable|integer|exists:faculties,id',
            'operations.*.room_id' => 'nullable|integer|exists:rooms,id',
            'operations.*.department_id' => 'required|integer|exists:departments,id',
            'operations.*.day' => SchedulingPolicy::allowedDaysRule('required'),
            'operations.*.start_time' => 'required|date_format:H:i',
            'operations.*.end_time' => 'required|date_format:H:i|after:operations.*.start_time',
            'operations.*.mode' => SchedulingPolicy::allowedDeliveryModesRule('sometimes'),
            'operations.*.is_hybrid' => 'sometimes|boolean',
            'operations.*.preferred_pattern' => ['nullable', 'string', 'max:20'],
            'operations.*.split_group_id' => 'nullable|string|max:36',
            'operations.*.meeting_type' => 'nullable|in:lecture,laboratory',
            'operations.*.meeting_index' => 'nullable|integer|min:1',
            'operations.*.status' => SchedulingPolicy::allowedScheduleStatusesRule('sometimes'),
            'delete_ids' => 'sometimes|array',
            'delete_ids.*' => 'integer|exists:schedules,id',
        ]);

        $deleteIds = $validated['delete_ids'] ?? [];
        $validated['operations'] = array_map(
            fn (array $operation): array => $this->hydrateExistingScheduleOperation(
                $this->clearOnlineRoomId($operation)
            ),
            $validated['operations']
        );
        $resolvedOps = [];
        $resolvedOpsByOriginalIndex = [];
        $allViolations = [];

        foreach ($validated['operations'] as $operation) {
            if (
                ! isset($operation['id'])
                && isset($operation['department_id'])
                && ! $this->authorization->payloadBelongsToDepartment($request, (int) $operation['department_id'])
            ) {
                return response()->json(['message' => 'You can only manage schedules for your department.'], 403);
            }
        }

        $operationIds = collect($validated['operations'])
            ->pluck('id')
            ->filter()
            ->map('intval')
            ->all();

        if (! $this->authorization->scheduleIdsBelongToDepartment($request, $operationIds)
            || ! $this->authorization->scheduleIdsBelongToDepartment($request, $deleteIds)) {
            return response()->json(['message' => 'You can only manage schedules for your department.'], 403);
        }

        $mergedIgnoreIds = array_values(array_unique(array_merge($operationIds, array_map('intval', $deleteIds))));

        $orderedOperations = $this->prioritizeSplitAnchorMeetings($validated['operations']);

        foreach ($orderedOperations as $orderedOperation) {
            $index = (int) $orderedOperation['index'];
            $op = $orderedOperation['operation'];
            if (isset($op['subject_id']) && ! isset($op['course_id'])) {
                $op['course_id'] = $op['subject_id'];
            }

            $op['ignore_schedule_id'] = $mergedIgnoreIds;

            $violations = $this->validateCandidate($op, $resolvedOps);

            if (empty($violations)) {
                unset($op['ignore_schedule_id']);
                $resolvedOps[] = $op;
                $resolvedOpsByOriginalIndex[$index] = $op;

                continue;
            }

            $timeConflictRules = ['section_conflict', 'room_conflict', 'faculty_conflict', 'split_group_day_separation'];
            $hasTimeConflict = SchedulingPolicy::consecutiveDayCount($op['preferred_pattern'] ?? null) === null
                && collect($violations)->contains(
                    fn ($v) => in_array($v['rule'] ?? '', $timeConflictRules, true)
                );

            if (! $hasTimeConflict) {
                $hasRoomAssignmentIssue = collect($violations)->contains(
                    fn ($v) => in_array(($v['rule'] ?? ''), ['room_type_match', 'room_exists'], true)
                );

                if ($hasRoomAssignmentIssue) {
                    $swappedOp = $this->attemptRoomSwapResolution($op, $resolvedOps);
                    if ($swappedOp !== null) {
                        unset($swappedOp['ignore_schedule_id']);
                        $resolvedOps[] = $swappedOp;
                        $resolvedOpsByOriginalIndex[$index] = $swappedOp;

                        continue;
                    }
                }

                $courseCode = Course::find($op['course_id'] ?? 0)?->course_code ?? 'Course';
                foreach ($violations as $v) {
                    $allViolations[] = array_merge($v, [
                        'operation_index' => $index,
                        'course_code' => $courseCode,
                        'day' => $op['day'],
                        'start_time' => $op['start_time'],
                        'end_time' => $op['end_time'],
                    ]);
                }

                continue;
            }

            $resolvedOp = $this->attemptSlotShiftResolution(
                $op,
                $resolvedOps
            );

            if ($resolvedOp !== null) {
                unset($resolvedOp['ignore_schedule_id']);
                $resolvedOps[] = $resolvedOp;
                $resolvedOpsByOriginalIndex[$index] = $resolvedOp;
            } else {
                $courseCode = Course::find($op['course_id'] ?? 0)?->course_code ?? 'Course';
                $allViolations[] = [
                    'rule' => 'split_unresolvable',
                    'operation_index' => $index,
                    'course_code' => $courseCode,
                    'day' => $op['day'],
                    'start_time' => $op['start_time'],
                    'end_time' => $op['end_time'],
                    'message' => "Could not find a conflict-free time slot for {$courseCode} on {$op['day']} "
                        .'starting at '.ConflictMessage::time((string) $op['start_time']).'. All slots within operating hours are occupied. '
                        .'Please resolve the conflict manually or change the split day.',
                ];
            }
        }

        if (! empty($allViolations)) {
            return $this->splitValidationResponse([
                'status' => 'conflict',
                'message' => 'One or more split sessions could not be scheduled conflict-free.',
                'violations' => $allViolations,
            ], 422);
        }

        return $this->splitValidationResponse([
            'status' => 'ok',
            'message' => 'All split sessions validated successfully.',
            'operations' => $this->restoreOriginalOperationOrder($resolvedOpsByOriginalIndex),
        ]);
    }

    /** @param array<string, mixed> $payload */
    private function splitValidationResponse(array $payload, int $status = 200): JsonResponse
    {
        $result = $this->recommendationEngine->recommend(new RecommendationContext(
            RecommendationSource::LegacySplit,
            ['payload' => $payload],
        ));

        return response()->json($result->legacyPayload, $status);
    }

    private function prioritizeSplitAnchorMeetings(array $operations): array
    {
        return collect($operations)
            ->map(fn (array $operation, int $index): array => [
                'index' => $index,
                'operation' => $operation,
                'priority' => ! empty($operation['split_group_id']) && (int) ($operation['meeting_index'] ?? 1) === 1 ? 0 : 1,
            ])
            ->sortBy([
                ['priority', 'asc'],
                ['index', 'asc'],
            ])
            ->values()
            ->all();
    }

    private function restoreOriginalOperationOrder(array $operationsByOriginalIndex): array
    {
        ksort($operationsByOriginalIndex);

        return array_values($operationsByOriginalIndex);
    }

    private function validateCandidate(array $op, array $resolvedOps): array
    {
        $dbViolations = $this->ruleEngine->validate($op);
        $intraViolations = $this->checkIntraBatchConflicts(array_merge($resolvedOps, [$op]));
        $splitDayViolations = $this->checkSplitGroupDayConflicts($op, $resolvedOps);

        return array_merge($dbViolations, $intraViolations, $splitDayViolations);
    }

    private function checkSplitGroupDayConflicts(array $op, array $resolvedOps): array
    {
        $splitGroupId = (string) ($op['split_group_id'] ?? '');
        if ($splitGroupId === '') {
            return [];
        }

        $day = (string) ($op['day'] ?? '');
        foreach ($resolvedOps as $resolvedOp) {
            if (
                (string) ($resolvedOp['split_group_id'] ?? '') === $splitGroupId
                && (string) ($resolvedOp['day'] ?? '') === $day
            ) {
                return [[
                    'rule' => 'split_group_day_separation',
                    'message' => 'Split meetings for the same course must be scheduled on different days.',
                ]];
            }
        }

        return [];
    }

    private function testAndResolveCandidate(array $candidate, array $resolvedOps): ?array
    {
        $violations = $this->validateCandidate($candidate, $resolvedOps);
        if (empty($violations)) {
            return $candidate;
        }

        $hasRoomAssignmentIssue = collect($violations)->contains(
            fn ($v) => in_array(($v['rule'] ?? ''), ['room_type_match', 'room_exists'], true)
        );

        if ($hasRoomAssignmentIssue) {
            $swapped = $this->attemptRoomSwapResolution($candidate, $resolvedOps);
            if ($swapped !== null) {
                return $swapped;
            }
        }

        return null;
    }

    private function attemptSlotShiftResolution(
        array $op,
        array $resolvedOps
    ): ?array {
        $origStartMins = $this->timeToMinutesLocal($op['start_time']);
        $origEndMins = $this->timeToMinutesLocal($op['end_time']);
        $durationMins = $origEndMins - $origStartMins;
        $candidateStartMinutes = $this->generatedStartMinutesByCloseness($durationMins, $origStartMins);

        foreach ($candidateStartMinutes as $newStartMins) {
            if ($newStartMins === $origStartMins) {
                continue;
            }

            $res = $this->testAndResolveCandidate(
                $this->withTime($op, $newStartMins, $durationMins),
                $resolvedOps
            );
            if ($res !== null) {
                return $res;
            }
        }

        $daySwaps = [
            'Monday' => ['Wednesday', 'Friday', 'Tuesday', 'Thursday', 'Saturday'],
            'Tuesday' => ['Thursday', 'Wednesday', 'Monday', 'Friday', 'Saturday'],
            'Wednesday' => ['Monday', 'Friday', 'Thursday', 'Tuesday', 'Saturday'],
            'Thursday' => ['Tuesday', 'Friday', 'Wednesday', 'Monday', 'Saturday'],
            'Friday' => ['Wednesday', 'Monday', 'Thursday', 'Tuesday', 'Saturday'],
            'Saturday' => ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'],
            'Sunday' => ['Saturday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'],
        ];

        $alternateDays = $daySwaps[$op['day']] ?? [];
        foreach ($alternateDays as $altDay) {
            $candidate = $op;
            $candidate['day'] = $altDay;
            $res = $this->testAndResolveCandidate($candidate, $resolvedOps);
            if ($res !== null) {
                return $res;
            }

            foreach ($candidateStartMinutes as $newStartMins) {
                $res = $this->testAndResolveCandidate(
                    $this->withTime($candidate, $newStartMins, $durationMins),
                    $resolvedOps
                );
                if ($res !== null) {
                    return $res;
                }
            }
        }

        return null;
    }

    private function withTime(array $op, int $startMinutes, int $durationMinutes): array
    {
        $op['start_time'] = $this->minutesToTimeString($startMinutes);
        $op['end_time'] = $this->minutesToTimeString($startMinutes + $durationMinutes);

        return $op;
    }

    private function generatedStartMinutesByCloseness(int $durationMinutes, int $originalStartMinutes): array
    {
        $minutes = array_map(
            fn (string $time): int => $this->timeToMinutesLocal($time),
            $this->timeslotService->generateStartTimes($durationMinutes)
        );

        usort(
            $minutes,
            static fn (int $left, int $right): int => abs($left - $originalStartMinutes) <=> abs($right - $originalStartMinutes)
        );

        return array_values(array_unique($minutes));
    }

    private function attemptRoomSwapResolution(array $op, array $resolvedOps = []): ?array
    {
        $courseId = (int) ($op['course_id'] ?? 0);
        $meetingType = $op['meeting_type'] ?? null;
        $mode = $op['mode'] ?? 'on-site';
        $deptId = (int) ($op['department_id'] ?? 0);

        $course = $courseId > 0 ? Course::find($courseId) : null;
        $requiredRoomType = match (true) {
            $mode === 'online' => 'online',
            $mode === 'field' => 'field',
            $course !== null && SchedulingPolicy::isFieldCourse($course, $deptId) => 'field',
            $meetingType === 'lecture' => 'lecture',
            $meetingType === 'laboratory' => 'laboratory',
            $course !== null => SchedulingPolicy::effectiveRoomType($course, $deptId, $meetingType),
            default => 'lecture',
        };

        $candidateRooms = Rooms::query()
            ->where('status', 'available')
            ->where('room_type', $requiredRoomType)
            ->tap(fn ($q) => app(RoomAccessPolicy::class)->scopeReachableRooms(
                $q,
                $deptId,
                isset($op['semester_id']) ? (int) $op['semester_id'] : null,
            ))
            ->orderBy('room_code')
            ->get();

        foreach ($candidateRooms as $room) {
            if ((int) $room->id === (int) ($op['room_id'] ?? 0)) {
                continue;
            }

            $candidate = $op;
            $candidate['room_id'] = (int) $room->id;

            if (empty($this->validateCandidate($candidate, $resolvedOps))) {
                return $candidate;
            }
        }

        if ($course !== null && SchedulingPolicy::allowsRoomTbaFallback($course, $deptId, $meetingType)) {
            $candidate = $op;
            $candidate['room_id'] = null;
            $candidate['mode'] = 'on-site';
            if (empty($this->validateCandidate($candidate, $resolvedOps))) {
                return $candidate;
            }
        }

        if ($course !== null && SchedulingPolicy::allowsOnlineRoomFallback($course, $deptId, $meetingType)) {
            $candidate = $op;
            $candidate['room_id'] = null;
            $candidate['mode'] = 'online';
            if (empty($this->validateCandidate($candidate, $resolvedOps))) {
                return $candidate;
            }
        }

        return null;
    }

    private function timeToMinutesLocal(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', $time));

        return ($h * 60) + $m;
    }

    private function minutesToTimeString(int $minutes): string
    {
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return sprintf('%02d:%02d', $h, $m);
    }

    /**
     * @param  list<array<string, mixed>>  $operations
     * @return list<array<string, mixed>>
     */
    /**
     * Rows of a generated save that break the run's Lecture/Laboratory
     * Required Days. Rejected with the rest of the batch, before any write.
     *
     * @param  list<array<string, mixed>>  $operations
     * @param  array<int, array<int, array{lecture?: string, laboratory?: string}>>  $componentRequiredDays
     * @return list<array<string, mixed>>
     */
    private function componentRequiredDayViolations(array $operations, array $componentRequiredDays): array
    {
        if ($componentRequiredDays === []) {
            return [];
        }
        $indexed = [];
        foreach ($operations as $index => $operation) {
            $indexed[] = [...$operation, '_operation_index' => $index];
        }
        $violations = [];
        foreach (ComponentRequiredDays::violations($indexed, $componentRequiredDays) as $violation) {
            $violations[] = [
                'rule' => 'integrated_component_required_day',
                'message' => $violation['message'],
                'operation_index' => (int) ($violation['rows'][0]['_operation_index'] ?? 0),
                'section_id' => $violation['section_id'],
                'course_id' => $violation['course_id'],
                'component_type' => $violation['component'],
                'required_day' => $violation['required_day'],
            ];
        }

        return $violations;
    }

    private function checkIntraBatchConflicts(array $operations): array
    {
        return app(BatchConflictMessages::class)->describe($this->batchConflicts->validate($operations), $operations);
    }

    private function hydrateExistingScheduleOperation(array $operation, ?Schedule $schedule = null): array
    {
        if (! isset($operation['id'])) {
            return $operation;
        }

        $schedule ??= Schedule::query()->find((int) $operation['id']);
        if ($schedule === null) {
            return $operation;
        }

        $persisted = [
            'id' => $schedule->id,
            'semester_id' => $schedule->semester_id,
            'section_id' => $schedule->section_id,
            'course_id' => $schedule->course_id,
            'faculty_id' => $schedule->faculty_id,
            'room_id' => $schedule->room_id,
            'department_id' => $schedule->department_id,
            'day' => $schedule->day,
            'start_time' => $schedule->start_time,
            'end_time' => $schedule->end_time,
            'mode' => $schedule->mode,
            'is_hybrid' => $schedule->is_hybrid,
            'preferred_pattern' => $schedule->preferred_pattern,
            'split_group_id' => $schedule->split_group_id,
            'meeting_type' => $schedule->meeting_type,
            'meeting_index' => $schedule->meeting_index,
            'status' => $schedule->status,
        ];

        $operation['department_id'] = $schedule->department_id;

        return array_merge($persisted, $operation);
    }

    public function show(Request $request, Schedule $schedule)
    {
        $statuses = $this->authorization->visibleScheduleStatuses($request);
        if ($statuses !== null && ! in_array($schedule->status, $statuses, true)) {
            return response()->json(['message' => 'This schedule has not been approved yet.'], 403);
        }

        if (! $this->authorization->scopeReadableSchedules(Schedule::query(), $request)->whereKey($schedule->id)->exists()) {
            return response()->json(['message' => 'You cannot view this schedule.'], 403);
        }

        return response()->json($schedule->load(['academicSemester', 'section', 'course', 'faculty', 'room', 'department', 'program']));
    }

    public function bySemester(Request $request, int|string $semesterId)
    {
        $schedules = $this->scopedScheduleListQuery($request)
            ->where('semester_id', $semesterId)
            ->latest()
            ->limit(1000)
            ->get();

        return response()->json($schedules);
    }

    public function bySection(Request $request, int|string $sectionId)
    {
        $schedules = $this->scopedScheduleListQuery($request)
            ->where('section_id', $sectionId)
            ->latest()
            ->limit(1000)
            ->get();

        return response()->json($schedules);
    }

    private function scopedScheduleListQuery(Request $request): Builder
    {
        return $this->authorization->scopeReadableSchedules(
            Schedule::query()->with(Schedule::RESPONSE_RELATIONS),
            $request,
        );
    }

    public function update(Request $request, Schedule $schedule)
    {
        if (! $request->has('course_id') && $request->has('subject_id')) {
            $request->merge(['course_id' => $request->input('subject_id')]);
        }

        $validated = $request->validate([
            'semester_id' => 'sometimes|required|exists:semesters,id',
            'section_id' => 'sometimes|required|exists:sections,id',
            'course_id' => 'sometimes|required|exists:courses,id',
            'faculty_id' => 'nullable|exists:faculties,id,deleted_at,NULL',
            'room_id' => 'sometimes|nullable|exists:rooms,id',
            'department_id' => 'sometimes|required|exists:departments,id',
            'day' => SchedulingPolicy::allowedDaysRule('sometimes'),
            'start_time' => 'sometimes|required|date_format:H:i',
            'end_time' => 'sometimes|required|date_format:H:i|after:start_time',
            'mode' => SchedulingPolicy::allowedDeliveryModesRule('sometimes'),
            'is_hybrid' => 'sometimes|boolean',
            'preferred_pattern' => ['nullable', 'string', 'max:20', fn ($attribute, $value, $fail) => SchedulingPolicy::isValidRowPattern($value) ? null : $fail('The preferred pattern is not supported.')],
            'split_group_id' => 'nullable|string|max:36',
            'meeting_type' => 'nullable|in:lecture,laboratory',
            'meeting_index' => 'nullable|integer|min:1',
            'status' => SchedulingPolicy::allowedScheduleStatusesRule('sometimes'),
        ]);
        $validated = $this->clearOnlineRoomId($validated);

        if (! $this->authorization->scheduleBelongsToDepartment($request, $schedule)) {
            return response()->json(['message' => 'You can only manage schedules for your department.'], 403);
        }

        if (
            isset($validated['department_id'])
            && ! $this->authorization->payloadBelongsToDepartment($request, (int) $validated['department_id'])
        ) {
            return response()->json(['message' => 'You can only manage schedules for your department.'], 403);
        }
        if (! $this->authorization->scheduleIsWritable($request, $schedule)
            || (isset($validated['section_id']) && ! $this->authorization->sectionIdsWritable($request, [(int) $validated['section_id']]))) {
            return $this->programForbidden();
        }

        if (collect(['course_id', 'section_id', 'semester_id'])->contains(
            fn (string $field): bool => isset($validated[$field]) && (int) $validated[$field] !== (int) $schedule->$field,
        )) {
            $selection = array_merge($schedule->toArray(), $validated);
            unset($selection['id']);
            if (($refusal = $this->delegatedCourseScheduleMessage($selection)) !== null) {
                return response()->json(['message' => $refusal], 422);
            }
        }

        if (array_key_exists('faculty_id', $validated)
            && (int) ($schedule->faculty_id ?? 0) !== (int) ($validated['faculty_id'] ?? 0)
            && app(ProgramCourseVisibility::class)->hiddenInstructorScheduleIds($request, [$schedule]) !== []) {
            return response()->json(['message' => ProgramCourseVisibility::ASSIGNED_ELSEWHERE], 403);
        }

        if (array_key_exists('faculty_id', $validated)
            && (int) ($schedule->faculty_id ?? 0) !== (int) ($validated['faculty_id'] ?? 0)
            && $this->authorization->majorInstructorAssignmentBlocked($request, [$schedule])) {
            return response()->json(['message' => ScheduleAuthorizationService::MAJOR_INSTRUCTOR_FORBIDDEN_MESSAGE], 403);
        }

        $plottingFields = [
            'semester_id', 'section_id', 'course_id', 'subject_id', 'room_id', 'department_id',
            'day', 'start_time', 'end_time', 'mode', 'is_hybrid', 'preferred_pattern',
            'split_group_id', 'meeting_type', 'meeting_index', 'status',
        ];
        $changesPlotting = collect($plottingFields)->contains(
            static fn (string $field): bool => array_key_exists($field, $validated)
        );
        $writesFaculty = array_key_exists('faculty_id', $validated);
        $instructorOnly = $writesFaculty && ! $changesPlotting;
        $facultySchedules = collect([$schedule]);
        if ($writesFaculty && ($instructorOnly || (int) ($validated['faculty_id'] ?? 0) !== (int) ($schedule->faculty_id ?? 0))) {
            $activeSemesterId = (int) $request->attributes->get(AssignmentSemester::ATTRIBUTE)->id;
            AssignmentSemester::ensureTarget((int) $schedule->semester_id, $activeSemesterId);
            $requestedFacultyId = isset($validated['faculty_id']) ? (int) $validated['faculty_id'] : null;
            $facultySchedules = $this->assignmentMeetings->linked($schedule);
            if (! $this->authorization->scheduleIdsAssignableByDepartment($request, $facultySchedules->modelKeys())
                || $this->authorization->majorInstructorAssignmentBlocked($request, $facultySchedules)) {
                return response()->json(['message' => 'You can only assign instructors for linked meetings your department teaches.'], 403);
            }
            if (! $this->authorization->instructorIdsBelongToProgram($request, [$requestedFacultyId])) {
                return response()->json(['message' => ScheduleAuthorizationService::INSTRUCTOR_PROGRAM_FORBIDDEN_MESSAGE], 422);
            }
            $this->assignmentMeetings->reopenUnavailableAssignments($facultySchedules);
            foreach ($facultySchedules as $meeting) {
                if ($error = SchedulingPolicy::instructorAssignmentEditError($meeting, $requestedFacultyId, allowRetainedRemoval: true)) {
                    return response()->json(['message' => $error], 422);
                }
            }
            if ($waiting = $this->approvalGate->incomingRefusal($facultySchedules, (int) $request->user()?->department_id, $activeSemesterId)) {
                return $waiting;
            }
        }
        if ($changesPlotting && ! in_array($schedule->status, self::PLOTTING_EDITABLE_STATUSES, true)) {
            app(ApprovedCourseProtection::class)->assertCanChangeMeeting($schedule);
            return response()->json([
                'message' => 'This schedule is locked at its current approval stage. Recall it or return it to revision before editing the timetable.',
            ], 422);
        }

        if (array_key_exists('status', $validated) && $validated['status'] !== $schedule->status) {
            return response()->json([
                'message' => 'Schedule status must be changed through the approval workflow.',
            ], 422);
        }

        if (array_key_exists('section_id', $validated) && (int) $validated['section_id'] !== (int) $schedule->section_id) {
            $validated['curriculum_id'] = Sections::whereKey($validated['section_id'])->value('curriculum_id');
        }

        $facultyScheduleIds = $facultySchedules
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();
        $attemptData = array_merge($schedule->toArray(), $validated, [
            'ignore_schedule_id' => array_key_exists('faculty_id', $validated)
                ? $facultyScheduleIds
                : $schedule->id,
        ]);

        $semesterId = (int) ($validated['semester_id'] ?? $schedule->semester_id);
        if ($activePlottingSemesterId = $request->attributes->get(SchedulePlottingSemester::class)) {
            SchedulePlottingSemester::ensureTarget((int) $schedule->semester_id, $activePlottingSemesterId);
            SchedulePlottingSemester::ensureTarget($semesterId, $activePlottingSemesterId);
            if (isset($validated['section_id']) && (int) $validated['section_id'] !== (int) $schedule->section_id) {
                $this->ensureSectionsCanBePlotted([(int) $validated['section_id']], $activePlottingSemesterId);
            }
        }

        $groupPartners = $this->sameTimePartners->partnersFor($schedule, $validated);
        if ($activePlottingSemesterId) {
            foreach ($groupPartners as $partner) {
                SchedulePlottingSemester::ensureTarget((int) $partner->semester_id, $activePlottingSemesterId);
            }
        }

        /** @var list<int> $movedPartnerIds */
        $movedPartnerIds = [];
        $resolvedConflicts = [];

        try {
            $actorId = $request->user()?->id;
            $save = function () use ($request, $schedule, $validated, $attemptData, $facultySchedules, $facultyScheduleIds, $groupPartners, $instructorOnly, $semesterId, $actorId, &$movedPartnerIds, &$resolvedConflicts): void {
                DB::transaction(function () use ($request, $schedule, $validated, $attemptData, $facultySchedules, $facultyScheduleIds, $groupPartners, $instructorOnly, $semesterId, $actorId, &$movedPartnerIds, &$resolvedConflicts): void {
                    if (array_key_exists('faculty_id', $validated)) {
                        $activeSemesterId = (int) $request->attributes->get(AssignmentSemester::ATTRIBUTE)->id;
                        AssignmentSemester::ensureTarget((int) $schedule->semester_id, $activeSemesterId);
                        AssignmentSemester::ensureTarget($semesterId, $activeSemesterId);
                    }

                    $facultyRows = $facultySchedules->map(fn (Schedule $row): Schedule => (int) $row->id === (int) $schedule->id
                        ? (clone $row)->fill($validated)->unsetRelation('course')->unsetRelation('section')
                        : (clone $row)->fill(['faculty_id' => $validated['faculty_id']]));
                    $projections = $this->projectScheduleStaffing($semesterId, $facultyRows, $facultyScheduleIds);
                    if ($refusal = $this->unitCeilingRefusal($request, $projections)) {
                        throw new HttpResponseException($refusal);
                    }

                    $touchedIds = array_values(array_unique(array_map('intval', [
                        (int) $schedule->id,
                        ...$groupPartners->pluck('id')->all(),
                        ...$facultyScheduleIds,
                    ])));
                    $conflictsBefore = $this->conflictsTouching((int) $semesterId, $touchedIds);
                    $revisionBefore = Schedule::query()->whereIn('id', $touchedIds)->get();

                    $violations = $instructorOnly
                        ? $this->ruleEngine->validateInstructorAssignment($attemptData)
                        : $this->ruleEngine->validate($attemptData);

                    if (! empty($violations)) {
                        throw new ScheduleConflictException($violations, 'Schedule update conflicts with existing entries.');
                    }

                    if ($groupPartners->isNotEmpty()) {
                        $movedPartnerIds = $this->moveSameTimePartners($attemptData, $groupPartners);
                    }

                    // Removing the instructor releases the "done" lock with it (see releasedFacultyValues).
                    $schedule->update(array_key_exists('faculty_id', $validated)
                        ? array_merge($validated, $this->releasedFacultyValues($validated['faculty_id']))
                        : $validated);

                    if (array_key_exists('faculty_id', $validated)) {
                        foreach ($facultySchedules as $relatedSchedule) {
                            if ((int) $relatedSchedule->id === (int) $schedule->id) {
                                continue;
                            }
                            $relatedAttempt = array_merge(
                                $relatedSchedule->toArray(),
                                [
                                    'faculty_id' => $validated['faculty_id'],
                                    'ignore_schedule_id' => $facultyScheduleIds,
                                ],
                            );
                            $relatedViolations = $this->ruleEngine->validateInstructorAssignment($relatedAttempt);
                            if (! empty($relatedViolations)) {
                                throw new ScheduleConflictException(
                                    $relatedViolations,
                                    'Instructor assignment conflicts with a linked meeting.',
                                );
                            }
                            $relatedSchedule->update(['faculty_id' => $validated['faculty_id']] + $this->releasedFacultyValues($validated['faculty_id']));
                        }
                    }
                    foreach ($projections as $projection) {
                        $this->facultyLoad->markProBonoAssignment($semesterId, $projection);
                    }

                    $resolvedConflicts = $this->recordClearedConflicts(
                        (int) $semesterId,
                        $conflictsBefore,
                        array_values(array_unique([...$touchedIds, ...$movedPartnerIds])),
                    );
                    $this->revisionChanges->recordScheduleChanges(
                        $revisionBefore,
                        Schedule::query()->whereIn('id', $revisionBefore->modelKeys())->get(),
                        $actorId,
                        'update',
                    );
                });
            };

            if ($request->attributes->has(AssignmentSemester::ATTRIBUTE) || $request->attributes->has(SchedulePlottingSemester::class)) {
                $save();
            } else {
                $this->withScheduleWriteLock($semesterId > 0 ? [$semesterId] : [], $save);
            }
        } catch (ScheduleConflictException $exception) {
            return response()->json($exception->payload(), 422);
        }

        $facultyChanged = $schedule->wasChanged('faculty_id');
        $schedule->refresh()->load(['academicSemester', 'section', 'course', 'faculty', 'room', 'department']);
        if ($instructorOnly) {
            if ($facultyChanged) {
                $this->notifications->notifyInstructorAssignmentProgress($schedule->fresh(), $request->user());
            }
        } else {
            $this->notifyScheduleSaved($request, $schedule, 'updated');
        }
        SchedulingAuditLog::create([
            'user_id' => $request->user()?->id,
            'semester_id' => $schedule->semester_id,
            'section_id' => $schedule->section_id,
            'department_id' => $schedule->department_id,
            'action' => 'schedule_updated',
            'metadata' => [
                'schedule_id' => (int) $schedule->id,
                'course_id' => $schedule->course_id,
                'day' => $schedule->day,
                'start_time' => $schedule->start_time,
                'end_time' => $schedule->end_time,
            ],
            'created_at' => now(),
        ]);
        DB::afterCommit(fn () => ApiCache::forgetGroups(['instructor_assignments.index', 'faculty.index', 'initial.data']));

        if (array_key_exists('faculty_id', $validated)) {
            return response()->json([
                ...$schedule->toArray(),
                'resolved_conflicts' => $resolvedConflicts,
                'schedule' => $schedule,
                'schedules' => Schedule::query()
                    ->whereIn('id', $facultyScheduleIds)
                    ->with(Schedule::RESPONSE_RELATIONS)
                    ->get(),
            ]);
        }

        if ($movedPartnerIds !== []) {
            return response()->json([
                ...$schedule->toArray(),
                'resolved_conflicts' => $resolvedConflicts,
                'moved_partners' => Schedule::query()
                    ->whereIn('id', $movedPartnerIds)
                    ->with(Schedule::RESPONSE_RELATIONS)
                    ->get(),
            ]);
        }

        return response()->json([...$schedule->toArray(), 'resolved_conflicts' => $resolvedConflicts]);
    }

    /**
     * @param  list<int>  $scheduleIds
     * @return list<ScheduleConflictCase>
     */
    private function conflictsTouching(int $semesterId, array $scheduleIds): array
    {
        return $semesterId > 0 && $scheduleIds !== []
            ? $this->conflictScanner->scan($semesterId, onlyScheduleIds: $scheduleIds)
            : [];
    }

    /**
     * @param  list<ScheduleConflictCase>  $before  from conflictsTouching()
     * @param  list<int>  $savedIds  the rows as they now are
     * @param  list<int>  $removedIds  rows the write deleted
     * @return list<array<string, mixed>>
     */
    private function recordClearedConflicts(int $semesterId, array $before, array $savedIds, array $removedIds = []): array
    {
        if ($before === []) {
            return [];
        }

        $cleared = ScheduleConflictScanner::cleared(
            $before,
            $this->conflictScanner->scan($semesterId, onlyScheduleIds: $savedIds),
            $removedIds,
        );
        if ($cleared === []) {
            return [];
        }

        $records = array_map(static fn (ScheduleConflictCase $case): array => $case->toResolutionRecord(), $cleared);

        SchedulingAuditLog::create([
            'user_id' => request()->user()?->id,
            'semester_id' => $semesterId,
            'department_id' => $cleared[0]->schedule['department_id'] ?? null,
            'section_id' => $cleared[0]->schedule['section_id'] ?? null,
            'action' => 'schedule_conflicts_cleared',
            'metadata' => [
                'resolved_conflicts' => $records,
                'saved_schedule_ids' => $savedIds,
                'deleted_schedule_ids' => $removedIds,
            ],
            'created_at' => now(),
        ]);

        return $records;
    }

    /**
     * @param  array<string, mixed>  $attemptData
     * @param  Collection<int, Schedule>  $partners
     * @return list<int> the partners moved to the new time
     */
    private function moveSameTimePartners(array $attemptData, Collection $partners): array
    {
        return $this->sameTimePartners->move($attemptData, $partners);
    }

    public function destroy(Request $request, Schedule $schedule)
    {
        if (! $this->authorization->scheduleBelongsToDepartment($request, $schedule)) {
            return response()->json(['message' => 'You can only manage schedules for your department.'], 403);
        }
        if (! $this->authorization->scheduleIsWritable($request, $schedule)) {
            return $this->programForbidden();
        }

        $semesterIds = [(int) $schedule->semester_id];
        if ($request->query('delete_group') === 'true' && $schedule->split_group_id) {
            $semesterIds = Schedule::whereHas('split', fn ($query) => $query->where('split_group_id', $schedule->split_group_id))
                ->pluck('semester_id')->map('intval')->unique()->values()->all();
        }
        try {
            $result = $this->withScheduleWriteLock($semesterIds, function () use ($request, $schedule, $semesterIds) {
                return DB::transaction(function () use ($request, $schedule, $semesterIds) {
                    $activeSemesterId = SchedulePlottingSemester::lock($request);
                    $schedule = Schedule::query()->lockForUpdate()->findOrFail($schedule->id);
                    SchedulePlottingSemester::ensureTarget((int) $schedule->semester_id, $activeSemesterId);
                    if (! in_array((int) $schedule->semester_id, $semesterIds, true)) {
                        return response()->json(['message' => 'The schedule changed. Refresh and try again.'], 422);
                    }
                    if (! $this->authorization->scheduleIsWritable($request, $schedule)) {
                        return $this->programForbidden();
                    }
                    $schedule->load(['academicSemester', 'section', 'course', 'faculty', 'room', 'department', 'split']);
                    $deletedSchedule = clone $schedule;

                    $splitGroupId = $schedule->split_group_id;

                    if ($request->query('delete_group') === 'true' && $splitGroupId) {
                        $schedules = Schedule::whereHas('split', function ($q) use ($splitGroupId) {
                            $q->where('split_group_id', $splitGroupId);
                        })->lockForUpdate()->get();

                        if (! $this->authorization->scheduleIdsBelongToDepartment($request, $schedules->pluck('id')->all())) {
                            return response()->json(['message' => 'You can only manage schedules for your department.'], 403);
                        }
                        if (! $this->authorization->scheduleIdsWritable($request, $schedules->pluck('id')->all())) {
                            return $this->programForbidden();
                        }
                        if ($schedules->contains(static fn (Schedule $s): bool => ! in_array($s->status, self::DELETABLE_STATUSES, true))) {
                            return response()->json(['message' => self::LOCKED_DELETE_MESSAGE], 422);
                        }

                        if ($schedules->contains(fn (Schedule $row) => ! in_array((int) $row->semester_id, $semesterIds, true))) {
                            return response()->json(['message' => 'The meeting group changed. Refresh and try again.'], 422);
                        }
                        foreach ($schedules as $row) {
                            SchedulePlottingSemester::ensureTarget((int) $row->semester_id, $activeSemesterId);
                        }

                        foreach ($schedules as $s) {
                            $s->deletePermanently();
                        }
                        $removed = $schedules;
                    } else {
                        if (! in_array($schedule->status, self::DELETABLE_STATUSES, true)) {
                            return response()->json(['message' => self::LOCKED_DELETE_MESSAGE], 422);
                        }
                        $schedule->deletePermanently();
                        $removed = collect([$schedule]);
                    }
                    $this->revisionChanges->recordScheduleChanges($removed, [], $request->user()?->id, 'delete');

                    SchedulingAuditLog::create([
                        'user_id' => $request->user()?->id,
                        'semester_id' => $deletedSchedule->semester_id,
                        'section_id' => $deletedSchedule->section_id,
                        'department_id' => $deletedSchedule->department_id,
                        'action' => 'schedule_deleted',
                        'metadata' => [
                            'schedule_id' => (int) $deletedSchedule->id,
                            'schedule_ids' => $removed->pluck('id')->map('intval')->values()->all(),
                            'course_id' => $deletedSchedule->course_id,
                            'permanent' => true,
                        ],
                        'created_at' => now(),
                    ]);

                    return $deletedSchedule;
                });
            });
        } catch (ScheduleConflictException $exception) {
            return response()->json($exception->payload(), 422);
        }
        if ($result instanceof JsonResponse) {
            return $result;
        }
        $this->notifyScheduleSaved($request, $result, 'deleted');
        ApiCache::forgetGroups(['faculty.index', 'initial.data']);

        return response()->json([
            'message' => 'Schedule permanently deleted. Schedule History is unchanged.',
            'archived' => false,
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function assertBatchReferencesExist(array $validated): void
    {
        $tables = [
            'id' => 'schedules', 'semester_id' => 'semesters', 'section_id' => 'sections',
            'course_id' => 'courses', 'subject_id' => 'courses', 'faculty_id' => 'faculties',
            'room_id' => 'rooms', 'department_id' => 'departments',
        ];

        /** @var array<string, array<string, int>> $references table => [error key => id] */
        $references = [];
        foreach ($validated['operations'] ?? [] as $index => $operation) {
            foreach ($tables as $field => $table) {
                if (isset($operation[$field])) {
                    $references[$table]["operations.{$index}.{$field}"] = (int) $operation[$field];
                }
            }
        }
        foreach ($validated['delete_ids'] ?? [] as $index => $id) {
            $references['schedules']["delete_ids.{$index}"] = (int) $id;
        }
        foreach ($validated['replace_section_ids'] ?? [] as $index => $id) {
            $references['sections']["replace_section_ids.{$index}"] = (int) $id;
        }
        if (isset($validated['replace_semester_id'])) {
            $references['semesters']['replace_semester_id'] = (int) $validated['replace_semester_id'];
        }

        $errors = [];
        foreach ($references as $table => $idsByKey) {
            $found = array_flip(DB::table($table)
                ->whereIn('id', array_values(array_unique($idsByKey)))
                ->pluck('id')
                ->map('intval')
                ->all());
            foreach ($idsByKey as $key => $id) {
                if (! isset($found[$id])) {
                    $errors[$key] = __('validation.exists', ['attribute' => str_replace('_', ' ', $key)]);
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function clearOnlineRoomId(array $payload): array
    {
        $roomId = (int) ($payload['room_id'] ?? 0);
        if ($roomId > 0) {
            $lookup = static fn (): ?string => Rooms::query()
                ->whereKey($roomId)
                ->value('room_type');
            $roomType = match (true) {
                $this->roomTypes === null => $lookup(),
                array_key_exists($roomId, $this->roomTypes) => $this->roomTypes[$roomId],
                default => $this->roomTypes[$roomId] = $lookup(),
            };

            if ($roomType === 'online') {
                $payload['mode'] = 'online';
            }
        }

        if (($payload['mode'] ?? null) === 'online') {
            $payload['room_id'] = null;
        }

        return $payload;
    }

    private function delegatedCourseScheduleMessage(array $payload): ?string
    {
        $courseId = (int) ($payload['course_id'] ?? $payload['subject_id'] ?? 0);
        $targetDepartmentId = (int) ($payload['department_id'] ?? 0);
        $semesterId = (int) ($payload['semester_id'] ?? 0);

        if ($courseId === 0 || $targetDepartmentId === 0 || $semesterId === 0) {
            return null;
        }

        // Course selections are rechecked server-side; retained timetable moves keep their
        // existing validation. A client cannot bypass this by posting a filtered-out course id.
        $programId = empty($payload['id'])
            ? Sections::query()->whereKey($payload['section_id'] ?? 0)->value('program_id')
            : null;
        $programId = $programId === null ? null : (int) $programId;

        $cacheKey = "{$courseId}:{$targetDepartmentId}:{$semesterId}:{$programId}";
        if ($this->delegatedCourseMessages === null) {
            return $this->resolveDelegatedCourseScheduleMessage($courseId, $targetDepartmentId, $semesterId, $programId);
        }
        if (array_key_exists($cacheKey, $this->delegatedCourseMessages)) {
            return $this->delegatedCourseMessages[$cacheKey];
        }

        return $this->delegatedCourseMessages[$cacheKey] = $this->resolveDelegatedCourseScheduleMessage($courseId, $targetDepartmentId, $semesterId, $programId);
    }

    private function resolveDelegatedCourseScheduleMessage(int $courseId, int $targetDepartmentId, int $semesterId, ?int $programId = null): ?string
    {
        return app(DelegatedCourseSchedules::class)->refusal($courseId, $targetDepartmentId, $semesterId, $programId);
    }

    private function payloadBelongsToDepartment(Request $request, int $targetDeptId): bool
    {
        $scope = $this->authorization->departmentScope($request);

        return $scope === null || $scope === $targetDeptId;
    }

    private function scheduleBelongsToDepartment(Request $request, Schedule $schedule): bool
    {
        return $this->payloadBelongsToDepartment($request, (int) $schedule->department_id);
    }

    private function scheduleIdsBelongToDepartment(Request $request, array $scheduleIds): bool
    {
        $scope = $this->authorization->departmentScope($request);
        if ($scope === null || $scheduleIds === []) {
            return true;
        }

        return ! Schedule::query()
            ->whereIn('id', array_values(array_unique(array_map('intval', $scheduleIds))))
            ->where('department_id', '!=', $scope)
            ->exists();
    }

    /**
     * Extra values for a row whose instructor is being set: removing the instructor also
     * releases the "done" lock, so no class is left marked done with nobody assigned.
     *
     * @return array<string, mixed>
     */
    private function releasedFacultyValues(mixed $facultyId): array
    {
        return $facultyId === null ? ['faculty_assignment_done' => false] : [];
    }

    /**
     * @param  iterable<Schedule>  $rows  Final schedule rows in assignment order
     * @param  list<int>  $replacedIds
     * @return list<array<string, mixed>>
     */
    private function projectScheduleStaffing(int $semesterId, iterable $rows, array $replacedIds = []): array
    {
        $rowsByFaculty = [];
        foreach ($rows as $row) {
            if ($row->faculty_id !== null) {
                $rowsByFaculty[(int) $row->faculty_id][] = $row;
            }
        }
        if ($rowsByFaculty === []) {
            return [];
        }

        $projections = [];
        foreach (Faculty::query()->whereIn('id', array_keys($rowsByFaculty))->get() as $faculty) {
            $facultyRows = $rowsByFaculty[$faculty->id];
            $pairs = $this->loadPairsForSchedules($facultyRows);
            $projection = $this->withAssignmentLabel(
                $this->facultyLoad->projectLoad($faculty, $semesterId, $pairs, $replacedIds),
                $this->assignmentLabelForClasses($facultyRows, count($pairs)),
            );
            if ($projection['pro_bono_confirmation_required']) {
                $class = $projection['pro_bono_class'];
                $meeting = collect($facultyRows)->first(fn (Schedule $row): bool => (int) $row->section_id === $class['section_id']
                    && (int) $row->course_id === $class['course_id']);
                $projection['pro_bono_assignment_label'] = $this->assignmentLabelForSchedule($meeting);
            }
            $projections[] = $projection;
        }

        return $projections;
    }

    private function scheduleIdsAssignableByDepartment(Request $request, array $scheduleIds): bool
    {
        return $this->authorization->scheduleIdsAssignableByDepartment($request, $scheduleIds);
    }

    private function sectionIdsBelongToDepartment(Request $request, array $sectionIds): bool
    {
        $scope = $this->authorization->departmentScope($request);
        if ($scope === null || $sectionIds === []) {
            return true;
        }

        return ! DB::table('sections')
            ->whereIn('id', array_values(array_unique(array_map('intval', $sectionIds))))
            ->where('department_id', '!=', $scope)
            ->exists();
    }

    private function notifyScheduleSaved(Request $request, Schedule $schedule, string $action): void
    {
        if ($action === 'updated' && ! $schedule->wasChanged()) {
            return;
        }
        ApiCache::forgetGroups(['instructor_assignments.index', 'faculty.index', 'initial.data']);

        $actor = $request->user();
        if (! $actor) {
            return;
        }

        $courseCode = $schedule->course?->course_code ?? 'Course';
        $sectionName = $schedule->section?->section_name ?? 'Section';

        $this->notifications->notifyRoles(
            ['secretary', 'program_head'],
            'schedule_activity',
            'Schedule '.ucfirst($action),
            "{$actor->name} {$action} schedule for {$courseCode} ({$sectionName}).",
            $actor,
            $schedule->department_id,
            $schedule->semester_id,
            metadata: ['schedule_id' => $schedule->id, 'program_id' => $schedule->program_id ?? $schedule->section?->program_id,
                'course_id' => $schedule->course_id, 'section_id' => $schedule->section_id, 'action' => $action],
        );
    }

    public function batchFaculty(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'assignments' => 'required|array|min:1',
            'assignments.*.schedule_ids' => 'required|array|min:1',
            'assignments.*.schedule_ids.*' => 'integer|exists:schedules,id',
            'assignments.*.faculty_id' => 'nullable|integer|exists:faculties,id,deleted_at,NULL',
        ]);

        $seedIds = collect($validated['assignments'])->pluck('schedule_ids')->flatten()->unique()->all();
        $seeds = Schedule::query()->whereKey($seedIds)->get()->keyBy('id');
        if ($seeds->count() !== count($seedIds)) {
            return response()->json(['message' => 'A selected schedule no longer exists.'], 422);
        }
        $expandedAssignments = [];
        foreach ($validated['assignments'] as $assignment) {
            $expandedAssignments[] = [
                ...$assignment,
                'schedule_ids' => $this->assignmentMeetings->expandLinked(
                    array_map(fn ($id): Schedule => $seeds->get((int) $id), $assignment['schedule_ids']),
                )->modelKeys(),
            ];
        }
        $validated['assignments'] = $expandedAssignments;

        $scheduleIds = [];
        foreach ($validated['assignments'] as $assignment) {
            foreach ($assignment['schedule_ids'] as $scheduleId) {
                $scheduleIds[] = (int) $scheduleId;
            }
        }

        if (count($scheduleIds) !== count(array_unique($scheduleIds))) {
            return response()->json([
                'message' => 'A schedule cannot appear in more than one assignment.',
            ], 422);
        }

        if (! $this->authorization->scheduleIdsAssignableByDepartment($request, $scheduleIds)) {
            return response()->json([
                'message' => 'You can only assign instructors for schedules your department owns or teaches.',
            ], 403);
        }

        if (! $this->authorization->instructorIdsBelongToProgram($request, collect($validated['assignments'])->pluck('faculty_id'))) {
            return response()->json(['message' => ScheduleAuthorizationService::INSTRUCTOR_PROGRAM_FORBIDDEN_MESSAGE], 422);
        }

        $schedules = Schedule::query()
            ->whereIn('id', $scheduleIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(static fn (Schedule $schedule): int => (int) $schedule->id);

        $activeSemesterId = (int) $request->attributes->get(AssignmentSemester::ATTRIBUTE)->id;
        foreach ($schedules as $schedule) {
            AssignmentSemester::ensureTarget((int) $schedule->semester_id, $activeSemesterId);
        }

        if ($this->authorization->majorInstructorAssignmentBlocked($request, $schedules)) {
            return response()->json(['message' => ScheduleAuthorizationService::MAJOR_INSTRUCTOR_FORBIDDEN_MESSAGE], 403);
        }

        $this->assignmentMeetings->reopenUnavailableAssignments($schedules);
        foreach ($validated['assignments'] as $assignment) {
            $facultyId = isset($assignment['faculty_id']) ? (int) $assignment['faculty_id'] : null;
            foreach ($schedules->only($assignment['schedule_ids']) as $schedule) {
                $stageError = SchedulingPolicy::instructorAssignmentEditError(
                    $schedule,
                    $facultyId,
                    allowRetainedRemoval: (int) $schedule->department_id === (int) $request->user()?->department_id,
                );
                if ($stageError !== null) {
                    return response()->json([
                        'message' => $stageError,
                        'violations' => [[
                            'rule' => 'instructor_assignment_stage',
                            'schedule_id' => (int) $schedule->id,
                            'message' => $stageError,
                        ]],
                    ], 422);
                }
            }
        }

        if ($waiting = $this->approvalGate->incomingRefusal($schedules, (int) $request->user()?->department_id, $activeSemesterId)) {
            return $waiting;
        }

        $facultyRows = [];

        foreach ($validated['assignments'] as $assignment) {
            $facultyId = isset($assignment['faculty_id']) ? (int) $assignment['faculty_id'] : null;

            if ($facultyId === null) {
                continue;
            }

            foreach ($assignment['schedule_ids'] as $scheduleId) {
                $schedule = $schedules->get((int) $scheduleId);

                if ($schedule !== null) {
                    $facultyRows[] = (clone $schedule)->fill(['faculty_id' => $facultyId]);
                }
            }
        }

        $projections = $this->projectScheduleStaffing($activeSemesterId, $facultyRows, $scheduleIds);
        if ($refusal = $this->unitCeilingRefusal($request, $projections)) {
            return $refusal;
        }

        try {
            // AssignmentSemester owns the transaction and rolls back the batch on any refusal.
            foreach ($validated['assignments'] as $assignment) {
                $facultyId = isset($assignment['faculty_id']) ? (int) $assignment['faculty_id'] : null;
                foreach ($assignment['schedule_ids'] as $scheduleId) {
                    $schedule = $schedules->get((int) $scheduleId);
                    if ($schedule === null) {
                        throw new ScheduleConflictException(
                            [[
                                'rule' => 'missing_schedule',
                                'schedule_id' => (int) $scheduleId,
                                'message' => 'A selected schedule no longer exists.',
                            ]],
                            'A selected schedule no longer exists.',
                        );
                    }

                    $violations = $this->ruleEngine->validateInstructorAssignment([
                        ...$schedule->toArray(),
                        'faculty_id' => $facultyId,
                        'ignore_schedule_id' => (int) $schedule->id,
                    ]);
                    if ($violations !== []) {
                        throw new ScheduleConflictException(
                            array_map(static fn (array $violation): array => [...$violation, 'schedule_id' => (int) $schedule->id], $violations),
                            'Instructor assignment conflicts with existing entries.',
                        );
                    }

                    $schedule->update(['faculty_id' => $facultyId] + $this->releasedFacultyValues($facultyId));
                }
            }
            foreach ($projections as $projection) {
                $this->facultyLoad->markProBonoAssignment($activeSemesterId, $projection);
            }
        } catch (ScheduleConflictException $exception) {
            return response()->json($exception->payload(), 422);
        }

        DB::afterCommit(fn () => ApiCache::forgetGroups(['instructor_assignments.index', 'faculty.index', 'initial.data']));

        foreach ($schedules->filter(fn (Schedule $row): bool => $row->wasChanged('faculty_id'))->groupBy(fn (Schedule $row): string => $row->department_id.':'.$row->semester_id.':'.($row->program_id ?? $row->section?->program_id).':'.($row->faculty_id === null ? 'released' : 'assigned')) as $group) {
            $this->notifications->notifyInstructorAssignmentProgress($group->first(), $request->user(), $group->pluck('id')->all());
        }

        return response()->json([
            'message' => 'Instructor assignments completed successfully.',
            'schedules' => Schedule::query()
                ->whereIn('id', $scheduleIds)
                ->with(Schedule::RESPONSE_RELATIONS)
                ->get(),
            'schedules_updated' => count($scheduleIds),
        ]);
    }

    public function batchFacultyDone(Request $request): JsonResponse
    {
        $validated = $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer', 'exists:schedules,id'], 'done' => ['required', 'boolean']]);
        $schedules = $this->assignmentMeetings->expandLinked(Schedule::query()->whereIn('id', $validated['ids'])->get());
        $scheduleIds = $schedules->modelKeys();
        if (! $this->authorization->scheduleIdsAssignableByDepartment($request, $scheduleIds)) {
            return response()->json(['message' => 'You can only update instructor assignments for your department.'], 403);
        }
        if ($this->authorization->majorInstructorAssignmentBlocked($request, $schedules)) {
            return response()->json(['message' => ScheduleAuthorizationService::MAJOR_INSTRUCTOR_FORBIDDEN_MESSAGE], 403);
        }
        $activeSemesterId = (int) $request->attributes->get(AssignmentSemester::ATTRIBUTE)->id;
        foreach ($schedules as $schedule) {
            AssignmentSemester::ensureTarget((int) $schedule->semester_id, $activeSemesterId);
            if ($error = SchedulingPolicy::instructorAssignmentCompletionError($schedule)) {
                return response()->json(['message' => $error], 422);
            }
        }
        if ($waiting = $this->approvalGate->incomingRefusal($schedules, (int) $request->user()?->department_id, $activeSemesterId)) {
            return $waiting;
        }
        if ($validated['done'] && $schedules->loadMissing('faculty')->contains(fn (Schedule $schedule) => ! $schedule->hasAssignedInstructor())) {
            return response()->json(['message' => 'Assign an active instructor to every class before marking done.'], 422);
        }
        $done = (bool) $validated['done'];
        $changed = $schedules->filter(fn (Schedule $row): bool => (bool) $row->faculty_assignment_done !== $done);
        $changed->each(fn (Schedule $row) => $row->update(['faculty_assignment_done' => $done]));
        if ($changed->isNotEmpty()) {
            DB::afterCommit(fn () => ApiCache::forgetGroups(['instructor_assignments.index', 'faculty.index', 'initial.data']));
        }
        if ($done && $changed->isNotEmpty()) {
            // This route holds the assignment lock and commits the flags and their notices together.
            $this->notifications->notifyCrossDepartmentCompletion($changed, $request->user());
        }

        return response()->json(['schedules' => $this->assignmentMeetings->forWorkspace(
            Schedule::query()->whereIn('id', $scheduleIds)->with(Schedule::RESPONSE_RELATIONS)->get(),
        )]);
    }

    public function batchStatus(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer|exists:schedules,id',
            'status' => SchedulingPolicy::allowedScheduleStatusesRule('required'),
        ]);

        if (! $this->authorization->scheduleIdsBelongToDepartment($request, $validated['ids'])) {
            return response()->json(['message' => 'You can only manage schedules for your department.'], 403);
        }
        if (! $this->authorization->scheduleIdsWritable($request, $validated['ids'])) {
            return $this->programForbidden();
        }

        $targetSchedules = Schedule::query()
            ->whereIn('id', $validated['ids'])
            ->with(['course', 'section'])
            ->get();

        if ($targetSchedules->isEmpty()) {
            return response()->json(['message' => 'Select at least one schedule before changing its status.'], 422);
        }

        if ($validated['status'] === 'reassignment' && $targetSchedules->contains(
            fn (Schedule $schedule): bool => $schedule->status !== 'finalized'
        )) {
            return response()->json([
                'message' => 'Only finalized schedules can be placed under Reassignment.',
            ], 422);
        }

        if (in_array($validated['status'], ['draft', 'revision'], true) && Schedule::query()
            ->whereIn('id', $validated['ids'])
            ->where('status', 'finalized')
            ->exists()) {
            return response()->json([
                'message' => 'Finalized timetable rows cannot be reopened for plotting. Use Reassignment instead.',
            ], 422);
        }

        $blockedSchedules = $targetSchedules->reject(
            fn (Schedule $schedule): bool => SchedulingPolicy::allowsManualStatusChange($schedule->status, $validated['status'])
        );
        if ($blockedSchedules->isNotEmpty()) {
            return response()->json([
                'message' => 'Some selected classes are at a stage that cannot move to '.str_replace('_', ' ', $validated['status'])
                    .' here. Submit, approve, return or recall them through the approval workflow, then refresh and try again.',
                'blocked_schedule_ids' => $blockedSchedules->modelKeys(),
            ], 422);
        }

        if ($validated['status'] === 'finalized') {
            $scopeSchedules = Schedule::query()
                ->where(function ($query) use ($targetSchedules): void {
                    foreach ($targetSchedules->groupBy(fn (Schedule $schedule): string => implode(':', [
                        $schedule->semester_id, $schedule->section_id, $schedule->schedule_amendment_id ?? '',
                    ])) as $sectionSchedules) {
                        $first = $sectionSchedules->first();
                        $query->orWhere(function ($sectionQuery) use ($first): void {
                            $sectionQuery->where('semester_id', $first->semester_id)
                                ->where('section_id', $first->section_id)
                                ->where('schedule_amendment_id', $first->schedule_amendment_id);
                        });
                    }
                })
                ->with(['course', 'section', 'faculty'])
                ->get();

            $unselectedScheduleIds = $scopeSchedules->pluck('id')->diff($targetSchedules->pluck('id'));
            if ($unselectedScheduleIds->isNotEmpty()) {
                return response()->json([
                    'message' => 'Finalize every scheduled course in the section together so all faculty assignments can be validated.',
                    'unselected_schedule_ids' => $unselectedScheduleIds->values(),
                ], 422);
            }

            $missingInstructors = $scopeSchedules
                ->filter(fn (Schedule $schedule): bool => ! $schedule->hasAssignedInstructor())
                ->map(function (Schedule $schedule): array {
                    $component = $schedule->meeting_type === null
                        ? null
                        : ucfirst($schedule->meeting_type);

                    return [
                        'schedule_id' => (int) $schedule->id,
                        'course_code' => $schedule->course?->course_code ?? 'Unknown course',
                        'section_name' => $schedule->section?->section_name ?? 'Unknown section',
                        'component' => $component,
                    ];
                })
                ->values();

            if ($missingInstructors->isNotEmpty()) {
                $missingLabels = $missingInstructors
                    ->map(fn (array $item): string => sprintf(
                        '%s (%s%s)',
                        $item['course_code'],
                        $item['section_name'],
                        $item['component'] === null ? '' : ' - '.$item['component'],
                    ))
                    ->unique()
                    ->implode(', ');

                return response()->json([
                    'message' => 'Cannot finalize while instructors are missing: '.$missingLabels.'.',
                    'missing_instructors' => $missingInstructors,
                ], 422);
            }
        }

        if ($validated['status'] === 'finalized' && Schedule::query()
            ->whereIn('id', $targetSchedules->modelKeys())
            ->whereNull('room_id')
            ->where('mode', 'on-site')
            ->whereHas('course', fn ($query) => $query->where('room_type_required', 'laboratory')->orWhere('lab_hours', '>', 0))
            ->exists()) {
            return response()->json([
                'message' => 'Cannot finalize while one or more laboratory schedules still have Room TBA. Assign all rooms first.',
            ], 422);
        }

        $result = DB::transaction(function () use ($validated, $request): array {
            $activeSemester = $request->attributes->get(AssignmentSemester::ATTRIBUTE);
            $before = Schedule::whereIn('id', $validated['ids'])->get();
            if ($activeSemester !== null) {
                foreach ($before as $schedule) {
                    AssignmentSemester::ensureTarget((int) $schedule->semester_id, (int) $activeSemester->id);
                }
            }
            $updateValues = ['status' => $validated['status'], 'updated_at' => now()];
            if ($validated['status'] === 'finalized') {
                $updateValues['faculty_assignment_done'] = true;
            }
            $updated = Schedule::whereIn('id', $validated['ids'])->update($updateValues);
            if ($validated['status'] === 'reassignment') {
                // Rows taught by another department stay done: the owner cannot
                // reassign them, and reopening them would hide their instructors.
                // Decided per class: a returned section the owner teaches reopens like its own.
                Schedule::whereIn('id', $validated['ids'])
                    ->whereNot(fn ($query) => $query->delegatedAwayFromOwner())
                    ->update(['faculty_assignment_done' => false]);
            }
            $schedules = Schedule::whereIn('id', $validated['ids'])->with(Schedule::RESPONSE_RELATIONS)->get();
            $version = $this->historyRecorder->record('schedule_batch_status_updated', $before, $schedules, $request->user()?->id, null, null, 'batch_status', null, ['status' => $validated['status']]);
            SchedulingAuditLog::create([
                'user_id' => $request->user()?->id,
                'semester_id' => $schedules->first()?->semester_id,
                'department_id' => $schedules->first()?->department_id,
                'action' => 'schedule_batch_status_updated',
                'history_version_id' => $version->id,
                'metadata' => ['schedule_ids' => $validated['ids'], 'status' => $validated['status']],
                'created_at' => now(),
            ]);

            return compact('updated', 'schedules');
        });
        $updated = $result['updated'];
        $schedules = $result['schedules'];
        DB::afterCommit(fn () => ApiCache::forgetGroups(['instructor_assignments.index', 'faculty.index', 'initial.data']));

        return response()->json([
            'message' => 'Batch status update completed successfully.',
            'schedules' => $schedules,
            'schedules_updated' => $updated,
        ]);
    }

    private function programForbidden(): JsonResponse
    {
        return response()->json(['message' => ScheduleAuthorizationService::PROGRAM_FORBIDDEN_MESSAGE], 403);
    }
}
