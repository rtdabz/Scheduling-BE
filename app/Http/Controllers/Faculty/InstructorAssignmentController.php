<?php

namespace App\Http\Controllers\Faculty;

use App\Http\Controllers\Concerns\EnforcesFacultyUnitCeiling;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AssignmentSemester;
use App\Models\Course;
use App\Models\Departments;
use App\Models\Faculty;
use App\Models\Program;
use App\Models\Schedule;
use App\Models\SchedulingAuditLog;
use App\Models\Sections;
use App\Models\Semester;
use App\Models\User;
use App\Services\CourseTeachingAssignments;
use App\Services\FacultyLoadService;
use App\Services\ScheduleHistoryRecorder;
use App\Services\Scheduling\Department\CrossDepartmentApprovalGate;
use App\Services\Scheduling\Engine\RuleEngine;
use App\Services\Scheduling\Schedule\InstructorAssignmentMeetings;
use App\Services\Scheduling\Schedule\InstructorAssignmentWorkspace;
use App\Services\Scheduling\Schedule\ProgramCourseVisibility;
use App\Services\Scheduling\Schedule\ScheduleAuthorizationService;
use App\Services\Scheduling\Support\SchedulingPolicy;
use App\Services\SystemNotificationService;
use App\Support\ApiCache;
use Illuminate\Database\Eloquent\Collection as ScheduleCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class InstructorAssignmentController extends Controller
{
    use EnforcesFacultyUnitCeiling;

    private const ASSIGNABLE_STATUSES = SchedulingPolicy::INSTRUCTOR_ASSIGNABLE_STATUSES;

    public function __construct(
        private readonly RuleEngine $ruleEngine,
        private readonly SystemNotificationService $notifications,
        private readonly FacultyLoadService $facultyLoad,
        private readonly InstructorAssignmentMeetings $assignmentMeetings,
        private readonly InstructorAssignmentWorkspace $workspace,
        private readonly ScheduleHistoryRecorder $historyRecorder,
        private readonly CrossDepartmentApprovalGate $approvalGate,
        private readonly ScheduleAuthorizationService $authorization,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $departmentId = (int) ($request->user()?->department_id ?? 0);
        if ($departmentId === 0) {
            return response()->json(['message' => 'Your account must belong to a department.'], 422);
        }

        $programId = $request->user()?->role === 'program_head'
            ? (int) ($request->user()?->program_id ?? 0)
            : null;

        $activeSemester = Semester::current();
        $cacheKey = ApiCache::compositeKey('instructor_assignments.index', [
            'departments.index', 'courses.index', 'faculty.index', 'rooms.index',
            'sections.index', 'semesters.index', 'initial.data', 'initial.data.schedules',
        ], [
            'department_id' => $departmentId,
            'program_id' => $programId,
            'active_semester_id' => $activeSemester?->id,
            'active_semester_revision' => $activeSemester?->getRawOriginal('updated_at'),
            'version' => 12,
        ]);

        $data = Cache::remember($cacheKey, ApiCache::LOOKUP_TTL_SECONDS, function () use ($departmentId, $programId, $activeSemester) {
            if (! $activeSemester) {
                return [
                    'active_semester' => null,
                    'current_department_id' => $departmentId,
                    'departments' => [],
                    'subjects' => [],
                    'faculties' => [],
                    'schedules' => [],
                ];
            }

            $schedules = $this->workspace->query((int) $activeSemester->id, $departmentId, $programId)
                ->with(['section.program:id,code', 'course.department', 'course.program', 'faculty', 'room', 'department'])
                ->orderBy('department_id')
                ->orderBy('day')
                ->orderBy('start_time')
                ->get();

            $faculties = Faculty::query()
                ->with(['department', 'program', 'availabilities'])
                ->where('department_id', $departmentId)
                ->when($programId !== null, fn ($query) => $query->where('program_id', $programId))
                ->where('status', 'active')
                ->orderBy('last_name')
                ->orderBy('first_name')
                ->get();

            $this->facultyLoad->decorateMany($faculties, (int) $activeSemester->id, true);

            $courses = $schedules->pluck('course')->filter()->unique('id')->values();

            $departments = Departments::query()
                ->whereIn('id', $schedules->pluck('department_id')->filter()->unique())
                ->orderBy('id')
                ->get();
            $schedules->each(fn (Schedule $schedule) => $schedule->department?->makeHidden('logo'));
            $courses->each(fn (Course $course) => $course->department?->makeHidden('logo'));
            $faculties->each(fn (Faculty $faculty) => $faculty->department?->makeHidden('logo'));

            return [
                'active_semester' => $activeSemester,
                'current_department_id' => $departmentId,
                'departments' => $departments,
                'courses' => $courses,
                'subjects' => $courses,
                'faculties' => $faculties,
                'schedules' => $schedules,
            ];
        });

        $rows = collect($data['schedules'] ?? []);
        $data['time_grid'] = SchedulingPolicy::timeGrid();
        $data['writable_program_ids'] = $request->user()?->isSecretaryOrDirector() === true
            ? $this->authorization->writableProgramIds($request) : null;
        $semesterId = (int) ($data['active_semester']?->id ?? 0);
        $data['schedules'] = $this->workspace->visible($request, $rows, $departmentId, $semesterId);
        $visibleCourses = $data['schedules']->pluck('course_id')->unique()->all();
        foreach (['courses', 'subjects'] as $key) {
            $data[$key] = collect($data[$key] ?? [])->filter(fn (Course $course): bool => in_array($course->id, $visibleCourses))->values();
        }
        $visibleDepartments = $data['schedules']->pluck('department_id')->unique()->all();
        $data['departments'] = collect($data['departments'] ?? [])
            ->filter(fn (Departments $department): bool => in_array($department->id, $visibleDepartments))->values();
        $data['schedules'] = $this->assignmentMeetings->forWorkspace($data['schedules']);
        $incoming = $this->workspace->incoming($data['schedules'], $departmentId)->pluck('id')->flip();
        $data['faculty_bookings'] = $incoming->isEmpty() ? [] : $this->workspace->facultyBookings(
            $request, $semesterId, $departmentId, $data['faculties']->modelKeys(),
        );
        $candidates = $data['schedules']->filter(fn (Schedule $row): bool => $this->isDelegatedHere($row, $departmentId)
            && in_array($row->status, self::ASSIGNABLE_STATUSES, true) && ! $row->hasAssignedInstructor());
        $classes = $this->returnClasses($candidates, $semesterId);
        $returnable = $this->returnAuthorizedClasses($request, $classes, $departmentId)
            ->filter(fn (Collection $rows): bool => $this->returnClassBlockReason($rows) === null);
        foreach ($data['schedules'] as $row) {
            $row->setAttribute('instructor_assignment_incoming', $incoming->has($row->id));
            $row->setAttribute('instructor_assignment_returnable', $returnable->has(self::returnClassKey($row)));
        }

        return response()->json($data);
    }

    public function update(Request $request, Schedule $schedule): JsonResponse
    {
        $validated = $request->validate([
            'faculty_id' => 'present|nullable|integer|exists:faculties,id,deleted_at,NULL',
        ]);

        $departmentId = (int) ($request->user()?->department_id ?? 0);
        // Per class: a section the teaching college returned follows the offering department's rules.
        $course = SchedulingPolicy::courseForSchedule($schedule);
        $teachingDepartmentId = SchedulingPolicy::scheduleTeachingDepartmentId($schedule);

        if (! $course) {
            return response()->json([
                'message' => 'Only the college that offers this course can assign its instructor.',
            ], 403);
        }

        $isMajor = SchedulingPolicy::isMajorCourse($course);

        if ((int) $teachingDepartmentId !== $departmentId) {
            return response()->json([
                'message' => $isMajor
                    ? 'Only the department that offers this major can assign its instructor.'
                    : 'Only the college that offers this course can assign its instructor.',
            ], 403);
        }

        if (app(ProgramCourseVisibility::class)->hiddenInstructorScheduleIds($request, [$schedule]) !== []) {
            return response()->json(['message' => ProgramCourseVisibility::ASSIGNED_ELSEWHERE], 403);
        }

        if ($this->authorization->majorInstructorAssignmentBlocked($request, [$schedule])) {
            return response()->json(['message' => ScheduleAuthorizationService::MAJOR_INSTRUCTOR_FORBIDDEN_MESSAGE], 403);
        }

        $activeSemesterId = (int) $request->attributes->get(AssignmentSemester::ATTRIBUTE)->id;
        AssignmentSemester::ensureTarget((int) $schedule->semester_id, $activeSemesterId);

        $facultyId = $validated['faculty_id'] === null ? null : (int) $validated['faculty_id'];
        $linkedSchedules = $this->assignmentMeetings->linked($schedule);
        if ($linkedSchedules->contains(fn (Schedule $meeting): bool => ! $this->userCanManageInstructor($request, $meeting, $departmentId))) {
            return response()->json(['message' => 'You can only assign instructors for linked meetings your department teaches.'], 403);
        }
        $this->assignmentMeetings->reopenUnavailableAssignments($linkedSchedules);
        foreach ($linkedSchedules as $linkedSchedule) {
            if ($error = SchedulingPolicy::instructorAssignmentEditError($linkedSchedule, $facultyId)) {
                return response()->json(['message' => $error], 422);
            }
        }
        if ($waiting = $this->approvalGate->incomingRefusal($linkedSchedules, $departmentId, $activeSemesterId)) {
            return $waiting;
        }

        $faculty = $facultyId === null ? null : Faculty::query()->findOrFail($facultyId);
        if ($faculty !== null && ((int) $faculty->department_id !== $departmentId || $faculty->status !== 'active')) {
            return response()->json([
                'message' => 'The selected instructor must be active and belong to the college that teaches this course.',
            ], 422);
        }

        if ($faculty !== null && ! $this->authorization->payloadBelongsToProgram($request, $faculty->program_id)) {
            return response()->json([
                'message' => ScheduleAuthorizationService::INSTRUCTOR_PROGRAM_FORBIDDEN_MESSAGE,
            ], 422);
        }

        $requiredProgramId = SchedulingPolicy::requiredTeachingProgramId($course);
        if ($faculty !== null && $requiredProgramId !== null && (int) $faculty->program_id !== $requiredProgramId) {
            $requiredProgram = Program::query()->find($requiredProgramId);
            $programLabel = $requiredProgram?->code ?? $requiredProgram?->name;

            return response()->json([
                'message' => $programLabel !== null
                    ? ($isMajor
                        ? "This major belongs to the {$programLabel} program, so only instructors of that program can be assigned."
                        : "This course is assigned to the {$programLabel} program, so only instructors of that program can be assigned.")
                    : 'This course is assigned to a program the selected instructor is not assigned to.',
            ], 422);
        }

        $linkedScheduleIds = $linkedSchedules->pluck('id')->all();
        $violations = [];

        foreach ($linkedSchedules as $linkedSchedule) {
            $attempt = array_merge($linkedSchedule->toArray(), [
                'faculty_id' => $facultyId,
                'ignore_schedule_id' => $linkedScheduleIds,
            ]);
            $linkedViolations = $this->ruleEngine->validateInstructorAssignment($attempt);
            foreach ($linkedViolations as $violation) {
                $violations[] = [...$violation, 'schedule_id' => $linkedSchedule->id];
            }
        }

        if ($violations !== []) {
            return response()->json([
                'message' => 'The instructor assignment conflicts with an existing schedule.',
                'violations' => $violations,
            ], 422);
        }

        $projection = null;
        if ($faculty !== null) {
            $incoming = array_values(array_filter([$this->loadPairForSchedule($schedule)]));
            $projection = $this->withAssignmentLabel(
                $this->facultyLoad->projectLoad($faculty, $activeSemesterId, $incoming),
                $this->assignmentLabelForSchedule($schedule),
            );

            $refusal = $this->unitCeilingRefusal($request, [$projection]);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        $previousFacultyId = $schedule->faculty_id;
        $updatedSchedules = DB::transaction(function () use (
            $request,
            $linkedSchedules,
            $linkedScheduleIds,
            $facultyId,
            $previousFacultyId,
            $departmentId,
            $projection,
        ) {
            $before = Schedule::query()->whereIn('id', $linkedScheduleIds)->get();
            // Removing the instructor also releases the handoff's "done" lock, so the class
            // is open for reassignment instead of staying done with nobody assigned.
            foreach ($before as $meeting) {
                (clone $meeting)->update($facultyId === null
                    ? ['faculty_id' => null, 'faculty_assignment_done' => false]
                    : ['faculty_id' => $facultyId]);
            }
            if ($projection !== null) {
                $this->facultyLoad->markProBonoAssignment((int) $before->first()->semester_id, $projection);
            }

            $after = Schedule::query()->whereIn('id', $linkedScheduleIds)->get();
            $action = $facultyId === null ? 'instructor_assignment_released' : 'instructor_assigned';
            $version = $this->historyRecorder->record($action, $before, $after, $request->user()?->id, $linkedSchedules->first()->semester_id, $departmentId, 'instructor_assignment');
            SchedulingAuditLog::create([
                'user_id' => $request->user()?->id,
                'semester_id' => $linkedSchedules->first()->semester_id,
                'section_id' => $linkedSchedules->first()->section_id,
                'department_id' => $departmentId,
                'action' => $action,
                'history_version_id' => $version->id,
                'metadata' => [
                    'schedule_id' => $linkedSchedules->first()->id,
                    'schedule_ids' => $linkedScheduleIds,
                    'course_id' => $linkedSchedules->first()->course_id,
                    'previous_faculty_id' => $previousFacultyId,
                    'faculty_id' => $facultyId,
                    'reason' => $facultyId === null ? 'manual_removal' : 'manual_assignment',
                    'pro_bono' => (bool) ($projection['pro_bono'] ?? false),
                    'offering_department_id' => $linkedSchedules->first()->department_id,
                ],
                'created_at' => now(),
            ]);

            return Schedule::query()
                ->with(['section', 'course.department', 'course.program', 'faculty', 'room', 'department'])
                ->whereIn('id', $linkedScheduleIds)
                ->orderBy('day')
                ->orderBy('start_time')
                ->get();
        });

        DB::afterCommit(fn () => ApiCache::forgetGroups(['instructor_assignments.index', 'faculty.index', 'initial.data']));

        if ($request->user() && $linkedSchedules->contains(fn (Schedule $row): bool => ($row->faculty_id === null ? null : (int) $row->faculty_id) !== $facultyId)) {
            $this->notifications->notifyInstructorAssignmentProgress($updatedSchedules->first(), $request->user(), $updatedSchedules->modelKeys());
        }

        $releasedFacultyIds = $linkedSchedules->pluck('faculty_id')->filter()->map('intval')->unique()
            ->reject(fn (int $id): bool => $id === $facultyId)->values()->all();
        $released = Faculty::query()->whereKey($releasedFacultyIds)->where('department_id', $departmentId)
            ->when($request->user()?->role === 'program_head', fn ($query) => $query->where('program_id', $request->user()->program_id))
            ->get();
        $this->facultyLoad->decorateMany($released, $activeSemesterId, true);
        $releasedLoads = $released->map(fn (Faculty $row): array => [
            'faculty_id' => (int) $row->id,
            'projected_units' => (int) $row->assigned_units,
            'has_confirmed_pro_bono' => (bool) $row->has_confirmed_pro_bono,
        ])->all();
        $proBonoNotice = $projection === null ? null : $this->proBonoNotice($projection);

        return response()->json(array_filter([
            'schedule' => $updatedSchedules->first(),
            'schedules' => $updatedSchedules,
            'warnings' => [],
            'load' => $projection === null ? null : array_replace($projection, ['pro_bono_confirmation_required' => false]),
            'released_loads' => $releasedLoads,
            'message' => $proBonoNotice,
        ], static fn ($value, string $key): bool => $key !== 'message' || $value !== null, ARRAY_FILTER_USE_BOTH));
    }

    public function recommendations(Request $request, Schedule $schedule): JsonResponse
    {
        $departmentId = (int) ($request->user()?->department_id ?? 0);
        if (! $this->userCanManageInstructor($request, $schedule, $departmentId)) {
            return response()->json(['message' => 'You cannot assign an instructor to this class.'], 403);
        }

        return response()->json([
            'code' => 'instructor_recommendations_retired',
            'message' => 'Instructor recommendations have been retired. Choose an instructor manually in Instructor Assignment.',
            'options' => [],
        ], 410);
    }

    public function clearSection(Request $request, Sections $section): JsonResponse
    {
        return $this->clearSectionInstructors($request, collect([$section]));
    }

    public function clearSections(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'section_ids' => ['required', 'array', 'min:1'],
            'section_ids.*' => ['integer', 'distinct', 'exists:sections,id'],
        ]);

        return $this->clearSectionInstructors(
            $request,
            Sections::query()->whereIn('id', $validated['section_ids'])->get(),
        );
    }

    /**
     * @param  Collection<int, Sections>  $sections
     */
    private function clearSectionInstructors(Request $request, Collection $sections): JsonResponse
    {
        $departmentId = (int) ($request->user()?->department_id ?? 0);
        if ($departmentId === 0) {
            return response()->json(['message' => 'Your account must belong to a department.'], 422);
        }

        $activeSemesterId = (int) $request->attributes->get(AssignmentSemester::ATTRIBUTE)->id;
        if ($sections->contains(
            static fn (Sections $section): bool => (int) $section->semester_id !== $activeSemesterId
        )) {
            return response()->json(['message' => 'Instructor assignments can only be cleared for the active semester.'], 422);
        }

        $sectionIds = $sections->pluck('id')->map('intval')->values()->all();
        $section = $sections->count() === 1 ? $sections->first() : null;

        $sectionSchedules = Schedule::query()
            ->with('course')
            ->where('semester_id', $activeSemesterId)
            ->whereIn('section_id', $sectionIds)
            ->whereIn('status', self::ASSIGNABLE_STATUSES)
            ->has('faculty')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $eligible = $sectionSchedules->filter(fn (Schedule $schedule): bool => $this->userCanManageInstructor($request, $schedule, $departmentId));
        $targetSchedules = new ScheduleCollection;
        foreach ($this->assignmentMeetings->groups($eligible) as $group) {
            if ($group->contains(fn (Schedule $meeting): bool => SchedulingPolicy::instructorAssignmentCompletionError($meeting) !== null
                || ! $this->userCanManageInstructor($request, $meeting, $departmentId))
                || $this->approvalGate->unapprovedIncomingIds($group, $departmentId, $activeSemesterId) !== []) {
                continue;
            }
            $this->assignmentMeetings->reopenUnavailableAssignments($group);
            if ($group->contains(fn (Schedule $meeting): bool => $meeting->faculty_assignment_done)) {
                continue;
            }
            $targetSchedules = $targetSchedules->merge($group->loadMissing('faculty')->filter(fn (Schedule $meeting): bool => $meeting->hasAssignedInstructor()));
        }

        if ($targetSchedules->isEmpty()) {
            return response()->json([
                'message' => $section !== null
                    ? 'This section has no instructor assignments that your account can clear.'
                    : 'These sections have no instructor assignments that your account can clear.',
            ], 422);
        }

        $scheduleIds = $targetSchedules->pluck('id')->map('intval')->values()->all();
        $facultyIds = $targetSchedules->pluck('faculty_id')->filter()->map('intval')->unique()->values();
        $previousFacultyIds = $targetSchedules->mapWithKeys(
            static fn (Schedule $schedule): array => [(string) $schedule->id => (int) $schedule->faculty_id]
        )->all();

        $coursesCleared = $targetSchedules
            ->map(static fn (Schedule $schedule): string => $schedule->section_id.'-'.$schedule->course_id)
            ->unique()
            ->count();

        $updatedSchedules = DB::transaction(function () use (
            $request,
            $targetSchedules,
            $coursesCleared,
            $scheduleIds,
            $previousFacultyIds,
            $facultyIds,
            $departmentId,
            $activeSemesterId,
            $section,
            $sectionIds,
        ) {
            $before = Schedule::query()->whereIn('id', $scheduleIds)->get();
            Schedule::query()->whereIn('id', $scheduleIds)->update(['faculty_id' => null, 'pro_bono' => false, 'pro_bono_confirmed' => false]);
            $after = Schedule::query()->whereIn('id', $scheduleIds)->get();
            $version = $this->historyRecorder->record(
                'instructor_assignment_released',
                $before,
                $after,
                $request->user()?->id,
                $activeSemesterId,
                $departmentId,
                'instructor_assignment',
            );
            SchedulingAuditLog::create([
                'user_id' => $request->user()?->id,
                'semester_id' => $activeSemesterId,
                'section_id' => $section?->id,
                'department_id' => $departmentId,
                'action' => 'instructor_assignment_released',
                'history_version_id' => $version->id,
                'metadata' => [
                    'reason' => $section !== null ? 'section_clear' : 'sections_clear',
                    'section_ids' => $sectionIds,
                    'schedule_ids' => $scheduleIds,
                    'course_ids' => $targetSchedules->pluck('course_id')->map('intval')->unique()->values()->all(),
                    'previous_faculty_ids' => $previousFacultyIds,
                    'faculty_ids' => $facultyIds->all(),
                    'schedules_updated' => count($scheduleIds),
                    'courses_cleared' => $coursesCleared,
                    'offering_department_ids' => $targetSchedules->pluck('department_id')->map('intval')->unique()->values()->all(),
                ],
                'created_at' => now(),
            ]);

            return Schedule::query()
                ->with(['section', 'course.department', 'course.program', 'faculty', 'room', 'department'])
                ->whereIn('id', $scheduleIds)
                ->orderBy('day')
                ->orderBy('start_time')
                ->get();
        });

        $affectedFaculties = Faculty::query()
            ->with(['department', 'program', 'availabilities'])
            ->whereIn('id', $facultyIds->all())
            ->get();
        $this->facultyLoad->decorateMany($affectedFaculties, $activeSemesterId, true);
        DB::afterCommit(fn () => ApiCache::forgetGroups(['instructor_assignments.index', 'faculty.index', 'initial.data']));

        return response()->json([
            'message' => $section !== null
                ? 'All eligible instructor assignments for the section were cleared.'
                : 'All eligible instructor assignments for the selected sections were cleared.',
            'section_id' => $section?->id,
            'section_ids' => $sectionIds,
            'schedules_updated' => $updatedSchedules->count(),
            'courses_cleared' => $coursesCleared,
            'schedules' => $updatedSchedules,
            'faculties' => $affectedFaculties,
        ]);
    }

    /**
     * A receiving department hands delegated classes it cannot staff back to the department
     * that offers them. Each id stands for its whole class (every meeting of that section's
     * course). Only classes with no live instructor may go back; a staffed class stays with
     * the receiving department. Returned classes then follow the offering department's own
     * instructor-assignment rules (SchedulingPolicy::courseForRow).
     */
    public function returnSections(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'schedule_ids' => ['required', 'array', 'min:1', 'max:500'],
            'schedule_ids.*' => ['integer', 'distinct', 'exists:schedules,id'],
        ]);

        $departmentId = (int) ($request->user()?->department_id ?? 0);
        if ($departmentId === 0) {
            return response()->json(['message' => 'Your account must belong to a department.'], 422);
        }

        $activeSemesterId = (int) $request->attributes->get(AssignmentSemester::ATTRIBUTE)->id;
        $seeds = Schedule::query()->whereIn('id', $validated['schedule_ids'])->get(['id', 'semester_id', 'section_id', 'course_id']);
        if ($seeds->contains(static fn (Schedule $seed): bool => (int) $seed->semester_id !== $activeSemesterId)) {
            return response()->json(['message' => 'Sections can only be returned for the active semester.'], 422);
        }

        $classes = $this->returnClasses($seeds, $activeSemesterId, lock: true);
        if ($classes->isEmpty() || $seeds->count() !== count($validated['schedule_ids'])) {
            return response()->json(['message' => 'A selected schedule no longer exists.'], 422);
        }

        // The caller must currently teach every class through a delegation it has not returned.
        if ($classes->count() !== $this->returnAuthorizedClasses($request, $classes, $departmentId)->count()) {
            return response()->json([
                'message' => 'You can only return sections explicitly assigned to your college or program that you may manage.',
            ], 403);
        }

        $blocked = $classes->map(function (Collection $rows): ?array {
            $first = $rows->first();
            $reason = $this->returnClassBlockReason($rows);

            return $reason === null ? null : [
                'section_id' => (int) $first->section_id,
                'section_name' => $first->section?->section_name,
                'course_id' => (int) $first->course_id,
                'course_code' => $first->course?->course_code,
                'reason' => $reason,
            ];
        })->filter()->values();
        if ($blocked->isNotEmpty()) {
            return response()->json([
                'message' => $blocked->count() === 1
                    ? "{$blocked[0]['course_code']} ({$blocked[0]['section_name']}): {$blocked[0]['reason']}"
                    : 'Some selected sections cannot be returned. Only sections without an assigned instructor can be returned.',
                'blocked' => $blocked->all(),
            ], 422);
        }

        $rows = $classes->flatten(1)->values();
        if ($waiting = $this->approvalGate->incomingRefusal($rows, $departmentId, $activeSemesterId)) {
            return $waiting;
        }
        $scheduleIds = $rows->pluck('id')->map('intval')->values()->all();
        $actor = $request->user();
        $clearedCourseIds = DB::transaction(function () use ($rows, $scheduleIds, $departmentId, $activeSemesterId, $actor): array {
            $before = Schedule::query()->whereIn('id', $scheduleIds)->get();
            // An archived instructor's id goes too: the class is no longer this department's to restore.
            // The class is detached from the course-level delegation and any section-level
            // target is cleared: it is the offering department's again, to keep or hand on.
            Schedule::query()->whereIn('id', $scheduleIds)->update([
                'delegation_returned_from_department_id' => $departmentId,
                'delegation_returned_at' => now(),
                'section_teaching_department_id' => null,
                'section_teaching_program_id' => null,
                'section_teaching_assigned_at' => null,
                'faculty_id' => null,
                'pro_bono' => false,
                'pro_bono_confirmed' => false,
                'faculty_assignment_done' => false,
            ]);
            // Returning a section-level handoff must not remove a different course-level target.
            $courseIds = $rows->filter(fn (Schedule $row): bool => ! SchedulingPolicy::isDetachedClass($row))
                ->pluck('course_id')->map('intval')->unique()->values()->all();
            $cleared = app(CourseTeachingAssignments::class)->clearFullyReturned($courseIds, $activeSemesterId, $departmentId);
            $after = Schedule::query()->whereIn('id', $scheduleIds)->get();
            $version = $this->historyRecorder->record('cross_department_sections_returned', $before, $after, $actor?->id, $activeSemesterId, $departmentId, 'instructor_assignment', changeSummary: ['cleared_course_ids' => $cleared]);
            SchedulingAuditLog::create([
                'user_id' => $actor?->id,
                'semester_id' => $activeSemesterId,
                'section_id' => $rows->pluck('section_id')->unique()->count() === 1 ? $rows->first()->section_id : null,
                'department_id' => $departmentId,
                'action' => 'cross_department_sections_returned',
                'history_version_id' => $version->id,
                'metadata' => [
                    'schedule_ids' => $scheduleIds,
                    'section_ids' => $rows->pluck('section_id')->map('intval')->unique()->values()->all(),
                    'course_ids' => $rows->pluck('course_id')->map('intval')->unique()->values()->all(),
                    'cleared_course_ids' => $cleared,
                    'offering_department_ids' => $rows->pluck('department_id')->map('intval')->unique()->values()->all(),
                ],
                'created_at' => now(),
            ]);

            return $cleared;
        });

        DB::afterCommit(fn () => ApiCache::forgetGroups(['instructor_assignments.index', 'faculty.index', 'initial.data', 'courses.index']));
        if ($actor !== null) {
            $this->notifySectionsReturned($classes, $actor, $activeSemesterId);
        }

        return response()->json([
            'message' => $classes->count() === 1
                ? '1 section was returned to the offering department.'
                : "{$classes->count()} sections were returned to the offering department.",
            'schedule_ids' => $scheduleIds,
            'sections_returned' => $classes->count(),
            'cleared_course_ids' => $clearedCourseIds,
            'schedules' => Schedule::query()
                ->with(['section', 'course.department', 'course.program', 'faculty', 'room', 'department'])
                ->whereIn('id', $scheduleIds)
                ->orderBy('day')
                ->orderBy('start_time')
                ->get(),
        ]);
    }

    /** @return Collection<string, Collection<int, Schedule>> */
    private function returnClasses(Collection $seeds, int $semesterId, bool $lock = false): Collection
    {
        if ($seeds->isEmpty()) {
            return collect();
        }

        return Schedule::query()
            ->with([
                'course.department', 'section', 'faculty',
                'course.teachingAssignments' => fn ($query) => $query->where('semester_id', $semesterId),
            ])
            ->where('semester_id', $semesterId)
            ->when($lock, function ($query) use ($seeds): void {
                $query->where(function ($scope) use ($seeds): void {
                    foreach ($seeds->groupBy('section_id') as $sectionId => $sectionRows) {
                        $scope->orWhere(fn ($class) => $class->where('section_id', $sectionId)
                            ->whereIntegerInRaw('course_id', $sectionRows->pluck('course_id')->unique()->all()));
                    }
                })->lockForUpdate();
            }, fn ($query) => $query
                ->whereIntegerInRaw('section_id', $seeds->pluck('section_id')->unique()->all())
                ->whereIntegerInRaw('course_id', $seeds->pluck('course_id')->unique()->all()))
            ->orderBy('id')
            ->get()
            ->toBase()
            ->groupBy(self::returnClassKey(...))
            ->only($seeds->map(self::returnClassKey(...))->unique()->all());
    }

    private static function returnClassKey(Schedule $row): string
    {
        return $row->section_id.':'.$row->course_id;
    }

    private function returnAuthorizedClasses(Request $request, Collection $classes, int $departmentId): Collection
    {
        if ($classes->isEmpty()) {
            return $classes;
        }
        $hidden = array_fill_keys(app(ProgramCourseVisibility::class)
            ->hiddenInstructorScheduleIds($request, $classes->flatten(1)), true);

        return $classes->filter(fn (Collection $rows): bool => $rows->every(fn (Schedule $row): bool => ! isset($hidden[$row->id])
            && $this->isDelegatedHere($row, $departmentId))
            && ! $this->authorization->majorInstructorAssignmentBlocked($request, $rows));
    }

    private function returnClassBlockReason(Collection $rows): ?string
    {
        $hasArchivedInstructor = $rows->contains(static fn (Schedule $row): bool => $row->faculty_id !== null && ! $row->hasAssignedInstructor());

        return match (true) {
            $rows->contains(static fn (Schedule $row): bool => $row->hasAssignedInstructor()) => 'An instructor is already assigned, so this section stays with your department.',
            $rows->contains(static fn (Schedule $row): bool => ! in_array($row->status, self::ASSIGNABLE_STATUSES, true)) => 'This section is not open for instructor assignment.',
            ! $hasArchivedInstructor && $rows->contains(static fn (Schedule $row): bool => (bool) $row->faculty_assignment_done) => 'Instructor assignments are marked done. Choose Edit Assignments first.',
            default => null,
        };
    }

    /** The class reached this department through a delegation, course- or section-level. */
    private function isDelegatedHere(Schedule $row, int $departmentId): bool
    {
        $course = SchedulingPolicy::courseForSchedule($row);
        if ($course === null || (int) ($course->teaching_department_id ?? 0) !== $departmentId) {
            return false;
        }

        if ((int) $row->department_id !== $departmentId) {
            return true;
        }

        $offeringProgramId = $row->section?->program_id ?? $row->program_id;

        return $course->teaching_program_id !== null && $offeringProgramId !== null
            && (int) $course->teaching_program_id !== (int) $offeringProgramId;
    }

    /**
     * @param  Collection<string, Collection<int, Schedule>>  $classes
     */
    private function notifySectionsReturned(Collection $classes, User $actor, int $semesterId): void
    {
        $classes->flatten(1)
            ->groupBy(static fn (Schedule $row): int => (int) $row->department_id)
            ->each(function (Collection $rows, int $offeringDepartmentId) use ($actor, $semesterId): void {
                $first = $rows->first();
                $labels = $rows->unique(static fn (Schedule $row): string => $row->section_id.':'.$row->course_id)
                    ->map(static fn (Schedule $row): string => trim(($row->course?->course_code ?? 'Course').' ('.($row->section?->section_name ?? 'section').')'))
                    ->values();
                // The returning department is the actor's (course-level or section-level receiver).
                $receiving = $actor->department?->department_name ?? 'The teaching department';
                $label = $labels->take(5)->implode(', ').($labels->count() > 5 ? ' and '.($labels->count() - 5).' more' : '');
                $this->notifications->notifyRoles(
                    ['secretary', 'program_head'],
                    'cross_department_sections_returned',
                    'Cross-department sections returned',
                    "{$receiving} could not assign an instructor and returned {$label}. Assign them yourself, or hand them to another department in Course Assignment.",
                    $actor,
                    $offeringDepartmentId,
                    $semesterId,
                    null,
                    [
                        'schedule_ids' => $rows->pluck('id')->map('intval')->values()->all(),
                        'course_ids' => $rows->pluck('course_id')->map('intval')->unique()->values()->all(),
                        'receiving_department_id' => (int) ($actor->department_id ?? 0),
                    ],
                    $rows->map(static fn (Schedule $row) => $row->program_id ?? $row->section?->program_id)->filter()->map('intval')->unique()->values()->all() ?: null,
                );
            });
    }

    private function userCanManageInstructor(Request $request, Schedule $schedule, int $departmentId): bool
    {
        if (app(ProgramCourseVisibility::class)->hiddenInstructorScheduleIds($request, [$schedule]) !== []) {
            return false;
        }
        $course = SchedulingPolicy::courseForSchedule($schedule);
        if ($course === null) {
            return false;
        }

        if ((int) SchedulingPolicy::scheduleTeachingDepartmentId($schedule) !== $departmentId) {
            return false;
        }

        return ! $this->authorization->majorInstructorAssignmentBlocked($request, [$schedule]);
    }
}
