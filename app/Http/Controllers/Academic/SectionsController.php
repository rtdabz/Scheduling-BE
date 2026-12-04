<?php

namespace App\Http\Controllers\Academic;

use App\Exceptions\ScheduleConflictException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Section\BatchStoreSectionsRequest;
use App\Http\Requests\Section\StoreSectionRequest;
use App\Http\Requests\Section\UpdateSectionRequest;
use App\Models\Curriculum;
use App\Models\Departments;
use App\Models\Program;
use App\Models\ScheduleSplit;
use App\Models\ScheduleSubmission;
use App\Models\Sections;
use App\Models\Semester;
use App\Services\Scheduling\Lock\SchedulingScopeLock;
use App\Services\Scheduling\Schedule\ScheduleAuthorizationService;
use App\Services\Scheduling\Submission\RevisionChangeRecorder;
use App\Services\Scheduling\Support\SchedulingPolicy;
use App\Support\ApiCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SectionsController extends Controller
{
    private const LOCKED_SECTION_MESSAGE = 'This section has classes at an approval stage. Recall the submission first, then try again.';

    private const OTHER_PROGRAM_MESSAGE = 'You can only manage sections for your own program.';

    private const STRUCTURAL_FIELDS = ['year_level', 'semester_id', 'department_id', 'program_id', 'curriculum_id', 'status'];

    public function __construct(
        private readonly ScheduleAuthorizationService $authorization,
        private readonly RevisionChangeRecorder $revisionChanges,
        private readonly SchedulingScopeLock $scheduleWriteLock,
    ) {}

    public function index(Request $request)
    {
        $validated = $request->validate(['semester_id' => 'sometimes|required|integer|exists:semesters,id']);
        $semesterId = $validated['semester_id'] ?? null;
        $departmentId = $this->authorization->departmentScope($request);
        $programId = $this->authorization->programScope($request);
        $sections = Cache::remember(
            ApiCache::compositeKey('sections.index', ['departments.index', 'curriculum.index', 'semesters.index'], [
                'department_id' => $departmentId, 'program_id' => $programId, 'semester_id' => $semesterId,
            ]),
            ApiCache::LOOKUP_TTL_SECONDS,
            fn () => Sections::with(['department:id,department_name,department_code', 'program', 'academicSemester', 'curriculum'])
                 ->when($semesterId !== null, fn ($query) => $query->where('semester_id', $semesterId))
                ->when($departmentId !== null, fn ($query) => $query->where('department_id', $departmentId))
                ->when($programId !== null, fn ($query) => $query->where('program_id', $programId))
                ->latest()
                ->get(),
        );

        return response()->json($sections);
    }

    private function canSelectCurriculum(int $curriculumId, int $departmentId, ?int $programId): bool
    {
        // Keep the curriculum's program stable until the section assignment is saved.
        return Curriculum::query()
            ->whereKey($curriculumId)
            ->selectableFor($departmentId, $programId)
            ->sharedLock()
            ->first(['id']) !== null;
    }


    private function lockActiveSemester(?int $expected): Semester
    {
        $active = Semester::lockPeriods()->where('is_active', true);
        abort_unless($active->count() === 1, 422, 'Activate one academic semester before changing sections.');

        $semester = $active->first();
        abort_if($expected !== null && $expected !== (int) $semester->id, 409,
            'The active semester changed. Refresh Sections and review the new semester before saving.');

        return $semester;
    }

    public function store(StoreSectionRequest $request)
    {
        $validated = $request->validated();

        if (! $this->authorization->payloadBelongsToDepartment($request, (int) $validated['department_id'])) {
            return response()->json(['message' => 'You can only manage sections for your department.'], 403);
        }
        if (! $this->authorization->payloadBelongsToProgram($request, $validated['program_id'] ?? null)) {
            return response()->json(['message' => self::OTHER_PROGRAM_MESSAGE], 403);
        }
        if (! $this->authorization->officeMayManageProgram($request, $validated['program_id'] ?? null)) {
            return $this->headManagedResponse();
        }

        $curriculumId = $validated['curriculum_id'] ?? null;
        $section = DB::transaction(function () use ($validated, $curriculumId) {
            $activeSemester = $this->lockActiveSemester(isset($validated['expected_active_semester_id']) ? (int) $validated['expected_active_semester_id'] : null);
            abort_if($curriculumId !== null && ! $this->canSelectCurriculum((int) $curriculumId, (int) $validated['department_id'], (int) $validated['program_id']),
                422, 'The selected curriculum is not available to this department and program.');

            unset($validated['expected_active_semester_id']);
            $validated['curriculum_id'] = $curriculumId;
            $validated['semester_id'] = $activeSemester->id;
            $validated['semester'] = $activeSemester->semester;
            $validated['status'] = 'active';

            if (Sections::nameTaken((int) $validated['department_id'], (int) $activeSemester->id, $validated['section_name'])) {
                throw new HttpResponseException($this->duplicateNameResponse(['section_name' => [$this->duplicateNameMessage($validated['section_name'])]]));
            }

            return Sections::create($validated);
        }, 3);
        ApiCache::forgetGroups([
            'sections.index',
            'sections.by_semester',
            'sections.by_department',
            'departments.index',
            'initial.data',
        ]);

        return response()->json($section->load(['department', 'program', 'academicSemester', 'curriculum']), 201);
    }

    public function batchStore(BatchStoreSectionsRequest $request)
    {
        $validated = $request->validated();

        $departmentIds = collect($validated['sections'])
            ->pluck('department_id')
            ->map(fn ($departmentId) => (int) $departmentId)
            ->unique();
        if ($departmentIds->contains(fn (int $departmentId) => ! $this->authorization->payloadBelongsToDepartment($request, $departmentId))) {
            return response()->json(['message' => 'You can only manage sections for your department.'], 403);
        }
        foreach ($validated['sections'] as $data) {
            if (! $this->authorization->payloadBelongsToProgram($request, $data['program_id'] ?? null)) {
                return response()->json(['message' => self::OTHER_PROGRAM_MESSAGE], 403);
            }
            if (! $this->authorization->officeMayManageProgram($request, $data['program_id'] ?? null)) {
                return $this->headManagedResponse();
            }
        }

        foreach ($validated['sections'] as $data) {
            if (! Program::whereKey($data['program_id'])->where('department_id', $data['department_id'])->exists()) {
                return response()->json(['message' => 'Each program must belong to its department.'], 422);
            }
        }

        $created = DB::transaction(function () use ($validated) {
            $activeSemester = $this->lockActiveSemester(isset($validated['expected_active_semester_id']) ? (int) $validated['expected_active_semester_id'] : null);
            $errors = [];
            $seen = [];
            foreach ($validated['sections'] as $index => $data) {
                abort_if(isset($data['curriculum_id']) && ! $this->canSelectCurriculum((int) $data['curriculum_id'], (int) $data['department_id'], (int) $data['program_id']),
                    422, 'A selected curriculum is not available to its department and program.');

                $key = $data['department_id'].'|'.Sections::normalizeName($data['section_name']);
                if (isset($seen[$key])) {
                    $errors["sections.{$index}.section_name"] = ['This name appears more than once in the list.'];
                } elseif (Sections::nameTaken((int) $data['department_id'], (int) $activeSemester->id, $data['section_name'])) {
                    $errors["sections.{$index}.section_name"] = [$this->duplicateNameMessage($data['section_name'])];
                }
                $seen[$key] = true;
            }
            if ($errors !== []) {
                throw new HttpResponseException($this->duplicateNameResponse($errors));
            }

            $list = [];
            foreach ($validated['sections'] as $data) {
                $data['semester_id'] = $activeSemester->id;
                $data['semester'] = $activeSemester->semester;
                $data['status'] = 'active';
                $section = Sections::create($data);
                $list[] = $section->load(['department', 'program', 'academicSemester', 'curriculum']);
            }

            return $list;
        }, 3);

        ApiCache::forgetGroups([
            'sections.index',
            'sections.by_semester',
            'sections.by_department',
            'departments.index',
            'initial.data',
        ]);

        return response()->json([
            'message' => count($created).' sections created successfully.',
            'sections' => $created,
        ], 201);
    }

    public function show(Request $request, Sections $section)
    {
        if (! $this->authorization->payloadBelongsToDepartment($request, (int) $section->department_id)
            || ! $this->authorization->payloadBelongsToProgram($request, $section->program_id)) {
            return response()->json(['message' => 'Section not found.'], 404);
        }

        return response()->json($section->load(['department', 'program', 'academicSemester', 'curriculum']));
    }

    public function update(UpdateSectionRequest $request, Sections $section)
    {
        $response = DB::transaction(function () use ($request, $section) {
            $expected = $request->validated('expected_active_semester_id') ?? $section->semester_id;
            $active = $this->lockActiveSemester((int) $expected);
            $section = Sections::whereKey($section->id)->lockForUpdate()->firstOrFail();
            $validated = $request->validated();
            unset($validated['expected_active_semester_id']);

            if (! $this->authorization->payloadBelongsToDepartment($request, (int) $section->department_id)) {
                return response()->json(['message' => 'You can only manage sections for your department.'], 403);
            }

            if (! $this->authorization->payloadBelongsToProgram($request, $section->program_id)
                || (array_key_exists('program_id', $validated) && ! $this->authorization->payloadBelongsToProgram($request, $validated['program_id']))) {
                return response()->json(['message' => self::OTHER_PROGRAM_MESSAGE], 403);
            }
            if (! $this->authorization->officeMayManageProgram($request, $section->program_id)
                || (array_key_exists('program_id', $validated) && ! $this->authorization->officeMayManageProgram($request, $validated['program_id']))) {
                return $this->headManagedResponse();
            }

            abort_unless((int) $section->semester_id === (int) $active->id, 409,
                'The active semester changed. Refresh Sections and review the new semester before saving.');
            abort_if(isset($validated['semester_id']) && (int) $validated['semester_id'] !== (int) $active->id, 422,
                'A section cannot be moved to another academic semester.');
            unset($validated['semester']);
            if (isset($validated['semester_id'])) {
                $validated['semester'] = $active->semester;
            }

            $changesStructure = collect(self::STRUCTURAL_FIELDS)->contains(
                fn (string $field): bool => array_key_exists($field, $validated)
                    && (string) $validated[$field] !== (string) $section->getAttribute($field),
            );
            if ($changesStructure && $section->hasLockedSchedules()) {
                return response()->json(['message' => self::LOCKED_SECTION_MESSAGE], 422);
            }

            if (isset($validated['department_id']) && ! $this->authorization->payloadBelongsToDepartment($request, (int) $validated['department_id'])) {
                return response()->json(['message' => 'You can only move sections within your department.'], 403);
            }

            if ($changesStructure) {
                $target = array_replace($section->getAttributes(), $validated);
                if ($target['program_id'] !== null && ! Program::whereKey($target['program_id'])->where('department_id', $target['department_id'])->exists()) {
                    return response()->json(['message' => 'The selected program must belong to the section department.'], 422);
                }
                if ($target['curriculum_id'] !== null && ! $this->canSelectCurriculum((int) $target['curriculum_id'], (int) $target['department_id'], $target['program_id'] === null ? null : (int) $target['program_id'])) {
                    return response()->json(['message' => 'The selected curriculum is not available to this department and program.'], 422);
                }
                foreach ($section->schedules()->lockForUpdate()->get() as $schedule) {
                    foreach (['department_id', 'program_id', 'semester_id'] as $field) {
                        if ((string) $schedule->$field !== (string) $target[$field]) {
                            return response()->json(['message' => 'This change would leave existing classes in a different department, program, or semester. Clear those classes first.'], 422);
                        }
                    }
                    if ($schedule->curriculum_id !== null && (string) $schedule->curriculum_id !== (string) $target['curriculum_id']) {
                        return response()->json(['message' => 'This change would leave existing classes in a different curriculum. Clear those classes first.'], 422);
                    }
                    if ($target['curriculum_id'] !== null) {
                        $period = match ($target['semester']) { '1st' => 1, '2nd' => 2, default => 3 };
                        if (! DB::table('curriculum_course')->where('curriculum_id', $target['curriculum_id'])->where('course_id', $schedule->course_id)->where('year_level', $target['year_level'])->where('semester', $period)->exists()) {
                            return response()->json(['message' => 'Existing classes are not placed in the selected curriculum year and semester. Clear those classes first.'], 422);
                        }
                    }
                }
            }

            $targetName = $validated['section_name'] ?? $section->section_name;
            $targetDepartmentId = (int) ($validated['department_id'] ?? $section->department_id);
            $targetSemesterId = (int) ($validated['semester_id'] ?? $section->semester_id);
            if (Sections::nameTaken($targetDepartmentId, $targetSemesterId, (string) $targetName, (int) $section->id)) {
                return $this->duplicateNameResponse(['section_name' => [$this->duplicateNameMessage((string) $targetName)]]);
            }

            $section->update($validated);

            return response()->json($section->load(['department', 'program', 'academicSemester', 'curriculum']));
        });
        if ($response->isSuccessful()) {
            ApiCache::forgetGroups([
                'sections.index',
                'sections.by_semester',
                'sections.by_department',
                'departments.index',
                'initial.data',
                'curriculum.index',
            ]);
        }

        return $response;
    }

    public function assignCurriculumToYearLevel(Request $request)
    {
        $validated = $request->validate([
            'semester_id' => 'required|integer|exists:semesters,id,deleted_at,NULL',
            'department_id' => 'required|integer|exists:departments,id,deleted_at,NULL',
            'year_level' => SchedulingPolicy::allowedYearLevelsRule('required'),
            'curriculum_id' => 'required|integer|exists:curriculum,id',
            'section_ids' => 'sometimes|array|min:1',
            'section_ids.*' => 'integer|distinct|exists:sections,id',
        ]);

        if (! $this->authorization->payloadBelongsToDepartment($request, (int) $validated['department_id'])) {
            return response()->json(['message' => 'You can only manage sections for your department.'], 403);
        }

        $curriculum = Curriculum::query()->find((int) $validated['curriculum_id']);
        if ($curriculum === null
            || (int) $curriculum->department_id !== (int) $validated['department_id']
            || (string) $curriculum->status !== 'active') {
            return response()->json(['message' => 'Choose an active curriculum belonging to this department.'], 422);
        }
        if (! $this->authorization->officeMayManageProgram($request, $curriculum->program_id)) {
            return $this->headManagedResponse();
        }

        $programScope = $this->authorization->programScope($request);
        // The office may not change sections of a Program Head's program. Named sections are
        // refused below; a whole-year-level request leaves those programs out.
        $headManaged = $this->authorization->headManagedProgramIds($request);
        $sections = Sections::query()
            ->when($programScope !== null, fn ($scope) => $scope->where('program_id', $programScope))
            ->when(! isset($validated['section_ids']) && $headManaged !== [], fn ($scope) => $scope->whereNotIn('program_id', $headManaged))
            ->where('semester_id', (int) $validated['semester_id'])
            ->where('department_id', (int) $validated['department_id'])
            ->where('year_level', (string) $validated['year_level'])
            ->where('status', 'active')
            ->when(
                isset($validated['section_ids']),
                fn ($scope) => $scope->whereIn('id', array_map('intval', $validated['section_ids'])),
            )
            ->get();

        if ($sections->isEmpty()) {
            return response()->json(['message' => 'No active sections were found for the selected year level.'], 422);
        }
        if ($sections->contains(fn (Sections $section): bool => in_array((int) $section->program_id, $headManaged, true))) {
            return $this->headManagedResponse();
        }
        abort_if(isset($validated['section_ids']) && $sections->count() !== count($validated['section_ids']), 422,
            'Every selected section must belong to the reviewed academic semester and year level.');

        if ($curriculum->program_id !== null) {
            $mismatched = $sections->filter(
                static fn (Sections $section): bool => (int) $section->program_id !== (int) $curriculum->program_id,
            );

            if ($mismatched->isNotEmpty()) {
                return response()->json([
                    'message' => sprintf(
                        'Curriculum "%s" belongs to a different program than %s.',
                        (string) $curriculum->name,
                        $mismatched->pluck('section_name')->implode(', '),
                    ),
                ], 422);
            }
        }

        DB::transaction(function () use ($sections, $curriculum, $validated): void {
            $active = $this->lockActiveSemester((int) $validated['semester_id']);
            $current = Curriculum::query()->sharedLock()->find($curriculum->id);
            abort_if($current === null || $current->status !== 'active'
                || $current->department_id !== $curriculum->department_id || $current->program_id !== $curriculum->program_id,
                409, 'The selected curriculum changed. Refresh Sections before assigning the curriculum.');

            $reviewedSections = $sections->keyBy('id');
            $freshSections = Sections::whereIn('id', $sections->pluck('id'))
                ->where('semester_id', $active->id)
                ->where('department_id', $validated['department_id'])
                ->where('year_level', $validated['year_level'])
                ->where('status', 'active')
                ->orderBy('id')->lockForUpdate()->get();
            abort_if($freshSections->count() !== $sections->count() || $freshSections->contains(
                fn (Sections $section): bool => $section->program_id !== $reviewedSections->get($section->id)->program_id,
            ), 409,
                'The selected sections changed. Refresh Sections before assigning the curriculum.');

            // Hold existing schedule rows while checking workflow status and
            // applying the curriculum change.
            foreach ($freshSections as $section) {
                if ((int) $section->curriculum_id === (int) $curriculum->id) {
                    continue;
                }

                $section->schedules()->orderBy('id')->lockForUpdate()->get(['id']);
                if ($section->hasLockedSchedules()) {
                    throw new HttpResponseException(response()->json(['message' => self::LOCKED_SECTION_MESSAGE], 422));
                }
            }

            Sections::whereIn('id', $freshSections->pluck('id'))
                ->update(['curriculum_id' => (int) $curriculum->id]);
        });

        ApiCache::forgetGroups([
            'sections.index',
            'sections.by_semester',
            'sections.by_department',
            'departments.index',
            'initial.data',
            'curriculum.index',
            'courses.index',
        ]);

        return response()->json([
            'message' => sprintf(
                '%d section%s now follow%s "%s".',
                $sections->count(),
                $sections->count() === 1 ? '' : 's',
                $sections->count() === 1 ? 's' : '',
                (string) $curriculum->name,
            ),
            'curriculum_id' => (int) $curriculum->id,
            'section_ids' => $sections->pluck('id')->map('intval')->values(),
        ]);
    }

    public function destroy(Request $request, Sections $section)
    {
        $validated = $request->validate(['expected_active_semester_id' => 'sometimes|required|integer|min:1']);
        try {
            $response = $this->scheduleWriteLock->execute([(int) $section->semester_id], fn () => DB::transaction(
                fn () => $this->deleteSection($request, $section, $validated),
                3,
            ));
        } catch (ScheduleConflictException $exception) {
            return response()->json($exception->payload(), 422);
        }
        if (! $response->isSuccessful()) {
            return $response;
        }
        ApiCache::forgetGroups([
            'sections.index',
            'sections.by_semester',
            'sections.by_department',
            'departments.index',
            'schedules.index',
            'faculty.index',
            'instructor_assignments.index',
            'rooms.index',
            'initial.data',
            'initial.data.schedule_submissions',
        ]);

        return $response;
    }

    private function deleteSection(Request $request, Sections $section, array $validated): JsonResponse
    {
        $active = $this->lockActiveSemester((int) ($validated['expected_active_semester_id'] ?? $section->semester_id));
        $departmentId = (int) $section->department_id;
        // Use the same lock order as submission, recall and approval.
        Departments::query()->whereKey($departmentId)->lockForUpdate()->value('id');
        $section = Sections::whereKey($section->id)->lockForUpdate()->firstOrFail();
        if (! $this->authorization->payloadBelongsToDepartment($request, (int) $section->department_id)) {
            return response()->json(['message' => 'You can only manage sections for your department.'], 403);
        }
        if (! $this->authorization->payloadBelongsToProgram($request, $section->program_id)) {
            return response()->json(['message' => self::OTHER_PROGRAM_MESSAGE], 403);
        }
        if (! $this->authorization->officeMayManageProgram($request, $section->program_id)) {
            return $this->headManagedResponse();
        }

        abort_unless((int) $section->semester_id === (int) $active->id, 409,
            'The active semester changed. Refresh Sections and review the new semester before saving.');
        abort_unless((int) $section->department_id === $departmentId, 409,
            'The section changed. Refresh Sections before deleting.');
        if ($section->schedules()->onlyTrashed()->exists()
            || ScheduleSplit::onlyTrashed()->whereIn('schedule_id', $section->schedules()->select('schedules.id'))->exists()) {
            return response()->json([
                'message' => 'This section contains archived classes or meeting splits that must be preserved.',
                'code' => 'legacy_archive_dependency',
            ], 422);
        }

        $submissions = ScheduleSubmission::query()
            ->whereHas('sections', fn ($query) => $query->whereKey($section->id))
            ->orderByDesc('revision_number')->orderByDesc('id')
            ->get();
        $this->revisionChanges->recordSectionDeleted($section, $submissions, $request->user()?->id);

        // The foreign keys remove live meetings, split rows, section rules and submission membership.
        abort_unless($section->delete(), 409, 'The section could not be deleted. Refresh Sections and try again.');

        // The submission counts and decision fields describe the original package. Close only
        // pending reviews that have no section left to review after the cascade.
        ScheduleSubmission::query()->whereKey($submissions->modelKeys())
            ->whereIn('status', ['pending_dean', 'pending_vpaa'])
            ->whereDoesntHave('sections', fn ($query) => $query->where('schedule_submission_sections.state', 'included'))
            ->update(['status' => 'cancelled']);

        return response()->json(['message' => 'Section deleted successfully']);
    }

    public function bySemester(Request $request, $semesterId)
    {
        $departmentId = $this->authorization->departmentScope($request);
        $programId = $this->authorization->programScope($request);
        $sections = Cache::remember(ApiCache::compositeKey('sections.by_semester', ['departments.index', 'curriculum.index'], [
            'semester_id' => $semesterId,
            'department_id' => $departmentId,
            'program_id' => $programId,
        ]), ApiCache::LOOKUP_TTL_SECONDS, fn () => Sections::with(['department', 'program', 'curriculum'])
            ->where('semester_id', $semesterId)
            ->when($departmentId !== null, fn ($query) => $query->where('department_id', $departmentId))
            ->when($programId !== null, fn ($query) => $query->where('program_id', $programId))
            ->get());

        return response()->json($sections);
    }

    public function byDepartment(Request $request, $departmentId)
    {
        if ($this->authorization->rejectsRequestedDepartment($request, $departmentId)) {
            return response()->json(['message' => 'You can only view sections for your department.'], 403);
        }

        $programId = $this->authorization->programScope($request);
        $sections = Cache::remember(ApiCache::compositeKey('sections.by_department', ['departments.index', 'curriculum.index', 'semesters.index'], [
            'department_id' => $departmentId,
            'program_id' => $programId,
        ]), ApiCache::LOOKUP_TTL_SECONDS, fn () => Sections::with(['program', 'academicSemester', 'curriculum'])
            ->where('department_id', $departmentId)
            ->when($programId !== null, fn ($query) => $query->where('program_id', $programId))
            ->get());

        return response()->json($sections);
    }

    private function headManagedResponse(): \Illuminate\Http\JsonResponse
    {
        return response()->json(['message' => ScheduleAuthorizationService::PROGRAM_HEAD_MANAGED_MESSAGE], 403);
    }

    private function duplicateNameMessage(string $name): string
    {
        return Sections::normalizeName($name).' already exists in this department for the active semester.';
    }

    /** @param  array<string, list<string>>  $errors */
    private function duplicateNameResponse(array $errors): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'message' => collect($errors)->flatten()->first(),
            'errors' => $errors,
        ], 422);
    }
}
