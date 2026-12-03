<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Departments;
use App\Models\Faculty;
use App\Models\RoomRequest;
use App\Models\Rooms;
use App\Models\Schedule;
use App\Models\SchedulingAuditLog;
use App\Models\Sections;
use App\Models\Semester;
use App\Models\User;
use App\Services\FacultyLoadService;
use App\Services\Scheduling\History\ApprovedScheduleHistory;
use App\Services\Scheduling\ScheduleSignatories;
use App\Services\Scheduling\Support\SchedulingPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ReportsController extends Controller
{
    public function __construct(
        private readonly FacultyLoadService $facultyLoad,
        private readonly ScheduleSignatories $signatories,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $programScope = $this->viewerProgramId($user);

        $departments = Departments::query()
            ->with(['programs' => fn ($query) => $query->orderBy('code')])
            ->when(! $user->isVpaa(), fn (Builder $query) => $query->whereKey((int) $user->department_id))
            ->orderBy('department_name')
            ->get();

        $semester = $this->requestedSemester($request);
        $departmentIds = $departments->modelKeys();
        $roomBookings = $this->scopedRoomBookings($departmentIds, $programScope);
        $approvedIds = $this->approvedTermIds($departmentIds, $programScope)
            ->merge((clone $roomBookings)->distinct()->pluck('schedules.semester_id')->map('intval'))->unique();
        $periods = $this->reportPeriods($approvedIds->concat([$semester?->id])->filter());
        $terms = $this->termOptions($periods, $approvedIds);
        if ($semester === null && $request->input('semester_id') === 'active') {
            return response()->json(['semester' => null, 'terms' => $terms, 'departments' => []]);
        }

        $completeSections = Sections::query()
            ->whereIn('id', $this->completeSectionIds($departmentIds, $semester?->id))
            ->get(['id', 'department_id', 'program_id']);

        $loadedFaculty = Faculty::query()
            ->whereIn('department_id', $departments->pluck('id'))
            ->whereIn('id', $this->facultyIdsWithLoad($semester?->id))
            ->get(['id', 'department_id', 'program_id']);

        $programTeachers = $this->facultyLoad->programTeachers(
            $departments->flatMap(fn (Departments $department) => $department->programs->pluck('id'))->map('intval')->all(),
            $semester?->id,
        );
        $bookingCounts = $roomBookings
            ->when($semester !== null, fn (Builder $query) => $query->where('schedules.semester_id', $semester->id))
            ->groupBy('report_rooms.department_id', 'report_rooms.home_program_id', 'schedules.department_id', 'booked_sections.program_id')
            ->toBase()->get([
                'report_rooms.department_id as owner_id', 'report_rooms.home_program_id',
                'schedules.department_id as borrower_id', 'booked_sections.program_id as borrower_program_id',
                DB::raw('COUNT(*) as booking_count'),
            ]);

        $payload = $departments->map(function (Departments $department) use ($completeSections, $loadedFaculty, $programScope, $programTeachers, $bookingCounts): array {
            $sections = $completeSections->where('department_id', $department->id);
            $faculty = $loadedFaculty->where('department_id', $department->id);
            $owned = $bookingCounts->where('owner_id', $department->id);
            $borrowed = $bookingCounts->where('borrower_id', $department->id)->where('owner_id', '!=', $department->id);

            $programs = $department->programs
                ->when($programScope !== null, fn (Collection $programs) => $programs->where('id', $programScope))
                ->map(fn ($program): array => [
                    'id' => (int) $program->id,
                    'code' => $program->code,
                    'name' => $program->name,
                    'complete_section_count' => $sections->where('program_id', $program->id)->count(),
                    'room_booking_count' => (int) ($owned->whereIn('home_program_id', [null, $program->id])->sum('booking_count')
                        + $borrowed->where('borrower_program_id', $program->id)->sum('booking_count')),
                    'instructor_count' => $faculty->filter(fn ($member): bool => (int) $member->program_id === (int) $program->id
                        || ($member->program_id === null && in_array((int) $member->id, $programTeachers[(int) $program->id] ?? [], true)))->count(),
                ])
                ->values();

            return [
                'id' => (int) $department->id,
                'code' => $department->department_code,
                'name' => $department->department_name,
                'logo' => $department->logo,
                'can_print_department' => $programScope === null,
                'complete_section_count' => $sections->count(),
                'room_booking_count' => (int) ($owned->sum('booking_count') + $borrowed->sum('booking_count')),
                'instructor_count' => $faculty->count(),
                'programs' => $programs,
            ];
        })->values();

        return response()->json([
            'semester' => $semester ? $this->semesterPayload($periods->get($semester->id) ?? $semester) : null,
            'terms' => $terms,
            'departments' => $payload,
        ]);
    }

    public function show(Request $request, int $department): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate(['program_id' => 'nullable|integer']);
        $programId = $this->authorizeReportScope($user, $department, $validated['program_id'] ?? null);

        // Without a term the report spans every term; a term keeps loads and documents to that period.
        $semester = $this->requestedSemester($request);
        abort_if($semester === null && $request->input('semester_id') === 'active', 404, 'No unique active academic semester found.');
        $faculties = $this->facultyLoad->getForReport($department, $programId, $semester?->id);
        $sections = Sections::query()
            ->with(['department', 'program', 'curriculum'])
            ->whereIn('id', $this->completeSectionIds([$department], $semester?->id))
            ->when($programId !== null, fn (Builder $query) => $query->where('program_id', $programId))
            ->get();

        $schedules = Schedule::query()
            ->with([
                'section:id,section_name,year_level,semester,department_id,program_id,semester_id',
                'course:id,course_code,course_name,lecture_hours,lab_hours,units,course_category,room_type_required,year_level,semester,department_id,teaching_department_id,teaching_program_id,program_id',
                'faculty:id,first_name,last_name,middle_name,suffix,honorific_prefix,credentials,department_id,program_id',
                'room:id,room_code,building,room_type,allow_lecture_usage,status,department_id',
                'department:id,department_name,department_code',
            ])
            ->whereIn('status', SchedulingPolicy::INSTRUCTOR_ASSIGNED_STATUSES)
            ->when($semester !== null, fn (Builder $query) => $query->where('semester_id', $semester->id))
            ->where(fn (Builder $scope) => $scope
                ->whereIn('section_id', $sections->pluck('id'))
                ->orWhereIn('faculty_id', $faculties->pluck('id')))
            ->get();
        $approvedIds = $this->approvedTermIds([$department], $programId)
            ->merge($this->scopedRoomBookings([$department], $programId)->distinct()->pluck('schedules.semester_id')->map('intval'))->unique();
        $periods = $this->reportPeriods($approvedIds->concat($schedules->pluck('semester_id'))->push($semester?->id)->filter());
        foreach ($sections as $section) {
            $section->setRelation('academicSemester', $periods->get($section->semester_id));
        }
        foreach ($schedules as $schedule) {
            $period = $periods->get($schedule->semester_id);
            $schedule->setRelation('academicSemester', $period === null ? null : (clone $period)->setVisible(['id', 'academic_year', 'semester']));
        }
        // Each printed schedule signs with the officials recorded when it was approved, not today's.
        $scheduleSignatories = $this->signatories->attachToSchedules($schedules);

        $departments = Departments::query()
            ->whereIn('id', $schedules->pluck('department_id')->push($department)->unique()->values())
            ->get();

        $users = User::query()
            ->where('is_active', true)
            ->where(fn (Builder $scope) => $scope
                ->where('department_id', $department)
                ->orWhere('role', 'vpaa'))
            ->when($programId !== null, fn (Builder $query) => $query->where(fn (Builder $scope) => $scope
                ->where('role', '!=', 'program_head')
                ->orWhere('program_id', $programId)))
            ->get(['id', 'name', 'role', 'department_id', 'program_id']);

        return response()->json([
            'active_semester' => $semester ? $this->semesterPayload($periods->get($semester->id) ?? $semester) : null,
            'terms' => $this->termOptions($periods, $approvedIds),
            'time_grid' => [
                'opening_time' => substr(SchedulingPolicy::openingTime(), 0, 5),
                'closing_time' => substr(SchedulingPolicy::closingTime(), 0, 5),
                'slot_minutes' => SchedulingPolicy::SLOT_MINUTES,
                'slot_count' => SchedulingPolicy::totalSlots(),
            ],
            'rooms' => $schedules->pluck('room')->filter()->unique('id')->values(),
            'room_summary' => $this->roomSummary($department, $programId, $user->role === 'program_head', $semester?->id, $periods),
            'courses' => $schedules->pluck('course')->filter()->unique('id')->values(),
            'faculties' => $faculties->filter(fn (Faculty $faculty): bool => (int) $faculty->assigned_units > 0)->values(),
            'sections' => $sections->values(),
            'schedules' => $schedules->values(),
            // Keyed by the submission each row names in `signatories_submission_id`.
            'schedule_signatories' => (object) $scheduleSignatories,
            'departments' => $departments,
            'users' => $users,
        ]);
    }

    public function logActivity(Request $request): JsonResponse
    {
        $validated = $request->validate(['milestone' => 'required|in:viewed,generated']);

        return $this->writeReportActivity($request, $validated['milestone']);
    }

    public function logDownload(Request $request): JsonResponse
    {
        return $this->writeReportActivity($request, 'downloaded');
    }

    private function writeReportActivity(Request $request, string $milestone): JsonResponse
    {
        $validated = $request->validate([
            'report_type' => 'required|string|in:schedule,load,room,conflict',
            'department_id' => 'nullable|integer|exists:departments,id',
            'semester_id' => ['nullable', 'integer', Rule::exists('semesters', 'id')],
            'program_id' => 'nullable|integer',
            'format' => 'nullable|string|max:10',
        ]);

        $user = $request->user();
        $department = (int) ($validated['department_id'] ?? $user->department_id);
        abort_if($department <= 0, 422, 'A report department is required.');
        $programId = $this->authorizeReportScope($user, $department, $validated['program_id'] ?? null);
        $semesterId = $validated['semester_id'] ?? null;

        SchedulingAuditLog::create([
            'user_id' => $user->id,
            'semester_id' => $semesterId,
            'department_id' => $department,
            'action' => 'report_'.$milestone,
            'metadata' => [
                'target' => ['type' => 'report', 'id' => null],
                'report_type' => $validated['report_type'],
                'program_id' => $programId,
                'term_scope' => $semesterId === null ? 'all_terms' : 'single_term',
                'format' => $validated['format'] ?? ($milestone === 'viewed' ? null : 'pdf'),
            ],
            'created_at' => now(),
        ]);

        return response()->json(['message' => 'Report activity logged successfully.']);
    }

    private function authorizeReportScope(User $user, int $departmentId, ?int $programId): ?int
    {
        abort_if(! $user->isVpaa() && (int) $user->department_id !== $departmentId, 403, 'You can only access reports for your own department.');

        $viewerProgramId = $this->viewerProgramId($user);
        if ($viewerProgramId !== null) {
            abort_if($programId !== null && $programId !== $viewerProgramId, 403, 'You can only access reports for your own program.');
            $programId = $viewerProgramId;
        }

        $department = Departments::query()->findOrFail($departmentId);
        abort_if($programId !== null && ! $department->programs()->whereKey($programId)->exists(), 404, 'That program does not belong to this department.');

        return $programId;
    }

    private function requestedSemester(Request $request): ?Semester
    {
        if ($request->input('semester_id') === 'active') {
            return Semester::current();
        }

        $validated = $request->validate([
            'semester_id' => ['nullable', 'integer', Rule::exists('semesters', 'id')],
        ]);

        return isset($validated['semester_id']) ? Semester::withTrashed()->findOrFail((int) $validated['semester_id']) : null;
    }

    /** @return array{id: int, academic_year: string, semester: string, is_active: bool} */
    private function semesterPayload(Semester $semester): array
    {
        return [
            'id' => (int) $semester->id,
            'academic_year' => (string) $semester->academic_year,
            'semester' => (string) $semester->semester,
            'is_active' => ! $semester->trashed() && (bool) $semester->is_active,
        ];
    }

    /**
     * Terms holding retained VPAA-approved classes in scope.
     *
     * @param  array<int, int>  $departmentIds
     * @return Collection<int, int>
     */
    private function approvedTermIds(array $departmentIds, ?int $programId): Collection
    {
        if ($departmentIds === []) {
            return collect();
        }

        return DB::table('schedules')
            ->join('sections', 'schedules.section_id', '=', 'sections.id')
            ->whereNull('schedules.deleted_at')
            ->whereIn('schedules.status', SchedulingPolicy::INSTRUCTOR_ASSIGNED_STATUSES)
            ->whereColumn('sections.semester_id', 'schedules.semester_id')
            ->whereIn('sections.department_id', $departmentIds)
            ->when($programId !== null, fn ($query) => $query->where('sections.program_id', $programId))
            ->distinct()
            ->pluck('schedules.semester_id')
            ->map('intval');
    }

    /** @return Collection<int, Semester> */
    private function reportPeriods(Collection $semesterIds): Collection
    {
        $periods = Semester::withTrashed()->whereKey($semesterIds->unique()->values()->all())->get()->keyBy('id');
        $recorded = ApprovedScheduleHistory::retainedPeriods($periods
            ->filter(fn (Semester $semester): bool => $semester->trashed() || ! $semester->is_active)
            ->keys()->map('intval')->all());
        foreach ($recorded as $id => $version) {
            $periods[$id]->academic_year = $version->academic_year;
            $periods[$id]->semester = $version->semester;
        }

        return $periods;
    }

    /** @return array<int, array{id: int, academic_year: string, semester: string, is_active: bool}> */
    private function termOptions(Collection $periods, Collection $approvedIds): array
    {
        $order = array_flip(SchedulingPolicy::SEMESTERS);

        return $periods->only($approvedIds->all())
            ->sort(fn (Semester $a, Semester $b): int => [(string) $b->academic_year, $order[$b->semester] ?? -1]
                <=> [(string) $a->academic_year, $order[$a->semester] ?? -1])
            ->map(fn (Semester $semester): array => $this->semesterPayload($semester))
            ->values()
            ->all();
    }

    private function viewerProgramId(User $user): ?int
    {
        if ($user->role !== 'program_head') {
            return null;
        }

        abort_if($user->program_id === null, 403, 'You must be assigned to a program to access reports.');

        return (int) $user->program_id;
    }

    /** @return array<string, mixed> */
    private function roomSummary(int $departmentId, ?int $programId, bool $programHead, ?int $semesterId, Collection $periods): array
    {
        // Department-wide rooms remain visible alongside the selected program's rooms.
        $programScope = fn (Builder $query) => $query
            ->when($programId !== null, fn (Builder $query) => $query->where(
                fn (Builder $scope) => $scope->whereNull('home_program_id')->orWhere('home_program_id', $programId),
            ));

        $rooms = $this->roomInventory([$departmentId], $programId)
            ->orderBy('room_code')
            ->get(['id', 'room_code', 'building', 'room_type', 'status', 'department_id']);

        // Room utilization follows the physical room, regardless of which department teaches there.
        $bookings = $this->scopedRoomBookings([$departmentId], $programId)->without('split')
            ->with([
                'room:id,room_code,building,room_type,status,department_id',
                'section:id,section_name',
                'course:id,course_code,course_name',
                'faculty:id,first_name,last_name,middle_name,suffix,honorific_prefix,credentials',
            ])
            ->when($semesterId !== null, fn (Builder $query) => $query->where('schedules.semester_id', $semesterId))
            ->orderBy('schedules.id')
            ->get(['schedules.id', 'schedules.semester_id', 'schedules.department_id', 'schedules.section_id', 'schedules.course_id',
                'schedules.faculty_id', 'schedules.room_id', 'schedules.day', 'schedules.start_time', 'schedules.end_time', 'schedules.mode', 'schedules.status'])
            ->each(fn (Schedule $booking) => $booking->setAppends([]));
        $borrowedRooms = $bookings->pluck('room')->filter()->reject(fn (Rooms $room) => (int) $room->department_id === $departmentId)
            ->unique('id')->sortBy('room_code')->values();

        $requests = RoomRequest::query()
            ->with([
                'room:id,room_code',
                'requestingDepartment:id,department_code,department_name',
                'ownerDepartment:id,department_code,department_name',
                'academicSemester' => fn ($query) => $query->withTrashed()->select('id', 'academic_year', 'semester', 'is_active'),
                'windows',
            ])
            ->when($semesterId !== null, fn (Builder $query) => $query->where('semester_id', $semesterId))
            ->when($programHead,
                fn (Builder $query) => $query->where(fn (Builder $scope) => $scope
                    ->where(fn (Builder $sent) => $sent->requestedByProgram($departmentId, $programId ?? 0))
                    ->orWhere(fn (Builder $received) => $received
                        ->where('owner_department_id', $departmentId)
                        ->where('requesting_department_id', '!=', $departmentId)
                        ->whereHas('room', $programScope))),
                fn (Builder $query) => $query->where(fn (Builder $scope) => $scope
                    ->where('requesting_department_id', $departmentId)
                    ->orWhere('owner_department_id', $departmentId))
                    ->whereHas('room', $programScope),
            )
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return [
            'total_rooms' => $rooms->count(),
            'total_laboratories' => $rooms->where('room_type', 'laboratory')->count(),
            'unavailable_rooms' => $rooms->where('status', 'not available')->count(),
            'rooms' => $rooms->values(),
            'borrowed_rooms' => $borrowedRooms,
            'bookings' => $bookings,
            'requests' => $requests->map(fn (RoomRequest $roomRequest): array => [
                'id' => (int) $roomRequest->id,
                'semester_id' => $roomRequest->semester_id,
                'term' => ($period = $periods->get($roomRequest->semester_id) ?? $roomRequest->academicSemester) ? $this->semesterPayload($period) : null,
                'direction' => (int) $roomRequest->requesting_department_id === $departmentId ? 'sent' : 'received',
                'room_code' => $roomRequest->room?->room_code,
                'owner_department' => $roomRequest->ownerDepartment?->department_code
                    ?: $roomRequest->ownerDepartment?->department_name,
                'requester' => $roomRequest->requestingDepartment?->department_code
                    ?: $roomRequest->requestingDepartment?->department_name,
                'requested_by' => $roomRequest->actor_snapshots['requested_by']['name'] ?? 'Actor unavailable',
                'status' => $roomRequest->status,
                'windows' => $roomRequest->windows->map(fn ($window): array => [
                    'day' => (string) $window->day,
                    'start_time' => substr((string) $window->start_time, 0, 5),
                    'end_time' => substr((string) $window->end_time, 0, 5),
                ])->values(),
            ])->values(),
        ];
    }

    private function roomInventory(array $departmentIds, ?int $programId): Builder
    {
        return Rooms::query()->whereIn('department_id', $departmentIds)
            ->whereNotIn('room_type', Rooms::SHARED_ROOM_TYPES)
            ->when($programId !== null, fn (Builder $query) => $query->where(
                fn (Builder $scope) => $scope->whereNull('home_program_id')->orWhere('home_program_id', $programId),
            ));
    }

    private function scopedRoomBookings(array $departmentIds, ?int $programId): Builder
    {
        $physicalRooms = Rooms::query()->whereNotIn('room_type', Rooms::SHARED_ROOM_TYPES)
            ->select('id', 'department_id', 'home_program_id');

        return Schedule::query()
            ->joinSub($physicalRooms, 'report_rooms', 'report_rooms.id', '=', 'schedules.room_id')
            ->leftJoin('sections as booked_sections', 'booked_sections.id', '=', 'schedules.section_id')
            ->whereIn('schedules.status', SchedulingPolicy::VPAA_VISIBLE_STATUSES)
            ->where('schedules.mode', 'on-site')
            ->where(fn (Builder $scope) => $scope
                ->where(fn (Builder $owned) => $owned->whereIn('report_rooms.department_id', $departmentIds)
                    ->when($programId !== null, fn (Builder $query) => $query->where(fn (Builder $program) => $program
                        ->whereNull('report_rooms.home_program_id')->orWhere('report_rooms.home_program_id', $programId))))
                ->orWhere(fn (Builder $borrowed) => $borrowed->whereIn('schedules.department_id', $departmentIds)
                    ->where(fn (Builder $room) => $room->whereNull('report_rooms.department_id')
                        ->orWhereColumn('report_rooms.department_id', '!=', 'schedules.department_id'))
                    ->when($programId !== null, fn (Builder $query) => $query->where('booked_sections.program_id', $programId))));
    }

    /**
     * @param  array<int, int>  $departmentIds
     * @return array<int, int>
     */
    private function completeSectionIds(array $departmentIds, ?int $semesterId = null): array
    {
        if ($departmentIds === []) {
            return [];
        }

        $approved = SchedulingPolicy::INSTRUCTOR_ASSIGNED_STATUSES;
        $placeholders = implode(',', array_fill(0, count($approved), '?'));

        return Schedule::query()
            ->join('sections', 'schedules.section_id', '=', 'sections.id')
            ->whereIn('sections.department_id', $departmentIds)
            ->whereColumn('sections.semester_id', 'schedules.semester_id')
            ->when($semesterId !== null, fn (Builder $query) => $query->where('schedules.semester_id', $semesterId))
            ->groupBy('schedules.section_id')
            ->havingRaw("SUM(CASE WHEN schedules.status IN ($placeholders) THEN 0 ELSE 1 END) = 0", $approved)
            ->pluck('schedules.section_id')
            ->map('intval')
            ->all();
    }

    /** @return array<int, int> */
    private function facultyIdsWithLoad(?int $semesterId = null): array
    {
        return DB::table('schedules')
            ->whereNull('deleted_at')
            ->when($semesterId !== null, fn ($query) => $query->where('semester_id', $semesterId))
            ->whereIn('status', SchedulingPolicy::INSTRUCTOR_ASSIGNED_STATUSES)
            ->whereNotNull('faculty_id')
            ->distinct()
            ->pluck('faculty_id')
            ->map('intval')
            ->all();
    }
}
