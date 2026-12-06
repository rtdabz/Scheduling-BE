<?php

namespace App\Http\Controllers\Academic;

use App\Http\Controllers\Controller;
use App\Http\Requests\Course\StoreCourseRequest;
use App\Http\Requests\Course\UpdateCourseRequest;
use App\Models\Course;
use App\Models\Curriculum;
use App\Models\Semester;
use App\Services\Curriculum\CurriculumCourseHours;
use App\Services\Curriculum\CurriculumImportSettings;
use App\Services\Scheduling\Schedule\ApprovedCourseProtection;
use App\Services\Scheduling\Schedule\ProgramCourseVisibility;
use App\Services\Scheduling\Schedule\ScheduleAuthorizationService;
use App\Services\Scheduling\Submission\RevisionChangeRecorder;
use App\Support\ApiCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CoursesController extends Controller
{
    public function __construct(
        private readonly ScheduleAuthorizationService $authorization,
        private readonly RevisionChangeRecorder $revisionChanges,
    ) {}

    public function index(Request $request)
    {
        if ($this->authorization->rejectsRequestedDepartment($request, $request->query('department_id'))) {
            return response()->json(['message' => 'You can only view courses for your department.'], 403);
        }
        $deptId = $this->authorization->requestedDepartment($request, $request->query('department_id'));
        $bypassActiveCurriculum = $request->query('all') === 'true' || $request->query('catalog') === 'true';
        $curriculumId = $request->query('curriculum_id') !== null
            ? (int) $request->query('curriculum_id')
            : null;
        if ($curriculumId !== null
            && ! $this->authorization->curriculumBelongsToProgram($request, Curriculum::query()->whereKey($curriculumId)->value('program_id'))) {
            return response()->json(['message' => 'You can only view your own program curriculum.'], 403);
        }

        $cacheKey = ApiCache::compositeKey('courses.index', ['departments.index', 'curriculum.index'], [
            'department_id' => $deptId,
            'curriculum_id' => $curriculumId,
            'all' => $bypassActiveCurriculum,
            'status' => $request->query('status'),
        ]);

        $courses = collect(Cache::remember($cacheKey, ApiCache::LOOKUP_TTL_SECONDS, function () use ($request, $deptId, $bypassActiveCurriculum, $curriculumId) {
            if (! $bypassActiveCurriculum) {
                $curriculumQuery = Curriculum::where('status', 'active');

                if ($deptId) {
                    $curriculumQuery->where('department_id', $deptId);
                }

                if ($curriculumId !== null) {
                    $curriculumQuery->where('id', $curriculumId);
                }

                $activeCurriculumIds = $curriculumQuery->pluck('id');

                if ($activeCurriculumIds->isNotEmpty()) {
                    $courses = Course::with('department')
                        ->whereHas('curriculum', function ($q) use ($activeCurriculumIds) {
                            $q->whereIn('curriculum.id', $activeCurriculumIds);
                        })
                        ->when($deptId, fn ($q) => $q->where('department_id', $deptId))
                        ->when($request->has('status') && $request->query('status'), function ($q) use ($request) {
                            $q->where('status', $request->query('status'));
                        })
                        ->get();

                    $pivotData = DB::table('curriculum_course')
                        ->join('curriculum', 'curriculum.id', '=', 'curriculum_course.curriculum_id')
                        ->whereIn('curriculum_course.curriculum_id', $activeCurriculumIds)
                        ->orderByDesc('curriculum.effective_school_year')
                        ->orderByDesc('curriculum_course.curriculum_id')
                        ->get([
                            'curriculum_course.course_id',
                            'curriculum_course.curriculum_id',
                            'curriculum_course.year_level',
                            'curriculum_course.semester',
                            'curriculum_course.lecture_minutes',
                            'curriculum_course.laboratory_minutes',
                        ]);

                    $placements = [];
                    $classMinutes = [];
                    foreach ($pivotData as $p) {
                        if ($p->lecture_minutes !== null || $p->laboratory_minutes !== null) {
                            $classMinutes[$p->course_id][(int) $p->curriculum_id] = [
                                'lecture' => $p->lecture_minutes === null ? null : (int) $p->lecture_minutes,
                                'laboratory' => $p->laboratory_minutes === null ? null : (int) $p->laboratory_minutes,
                            ];
                        }
                        $placements[$p->course_id][] = [
                            'curriculum_id' => (int) $p->curriculum_id,
                            'year_level' => (string) $p->year_level,
                            'semester' => $p->semester == 1 ? '1st' : ($p->semester == 2 ? '2nd' : 'summer'),
                        ];
                    }

                    $courses->transform(function ($course) use ($placements, $classMinutes) {
                        $rows = $placements[$course->id] ?? [];
                        $course->setAttribute('curriculum_placements', $rows);
                        // Class minutes each curriculum recorded on import; scheduling sizes the course from them.
                        $course->setAttribute('class_minutes_by_curriculum', (object) ($classMinutes[$course->id] ?? []));

                        if ($rows !== []) {
                            $course->year_level = $rows[0]['year_level'];
                            $course->semester = $rows[0]['semester'];
                        }

                        return $course;
                    });

                    $courses = $courses->sort(function ($a, $b) {
                        $yA = (int) ($a->year_level ?? 0);
                        $yB = (int) ($b->year_level ?? 0);
                        if ($yA !== $yB) {
                            return $yA <=> $yB;
                        }

                        $semOrder = ['1st' => 1, '2nd' => 2, 'summer' => 3];
                        $sA = $semOrder[$a->semester ?? ''] ?? 99;
                        $sB = $semOrder[$b->semester ?? ''] ?? 99;
                        if ($sA !== $sB) {
                            return $sA <=> $sB;
                        }

                        $catA = strtolower($a->course_category ?? '') === 'major' ? 1 : 2;
                        $catB = strtolower($b->course_category ?? '') === 'major' ? 1 : 2;
                        if ($catA !== $catB) {
                            return $catA <=> $catB;
                        }

                        return strcmp($a->course_code ?? '', $b->course_code ?? '');
                    })->values();

                    return $courses;
                } else {
                    return collect();
                }
            }

            $query = Course::with('department');

            if ($deptId) {
                $query->where('department_id', $deptId);
            }

            if ($request->has('status') && $request->query('status')) {
                $query->where('status', $request->query('status'));
            }

            $courses = $query->get()->sort(function ($a, $b) {
                $yA = (int) ($a->year_level ?? 0);
                $yB = (int) ($b->year_level ?? 0);
                if ($yA !== $yB) {
                    return $yA <=> $yB;
                }

                $semOrder = ['1st' => 1, '2nd' => 2, 'summer' => 3];
                $sA = $semOrder[$a->semester ?? ''] ?? 99;
                $sB = $semOrder[$b->semester ?? ''] ?? 99;
                if ($sA !== $sB) {
                    return $sA <=> $sB;
                }

                $catA = strtolower($a->course_category ?? '') === 'major' ? 1 : 2;
                $catB = strtolower($b->course_category ?? '') === 'major' ? 1 : 2;
                if ($catA !== $catB) {
                    return $catA <=> $catB;
                }

                return strcmp($a->course_code ?? '', $b->course_code ?? '');
            })->values();

            return $courses;
        }));

        // Do not cache access decisions: assigning/removing a Program Head changes visibility.
        $hidden = app(ProgramCourseVisibility::class)->hiddenCourseIds($request);
        $courses = $courses->reject(fn (Course $course): bool => in_array((int) $course->id, $hidden, true))->values();
        if (($programId = $this->authorization->programScope($request)) !== null) {
            $visible = Course::query()->whereIn('id', $courses->pluck('id'))
                ->where(fn ($scope) => $scope->where('program_id', $programId)
                    ->orWhere('teaching_program_id', $programId)
                    ->orWhereHas('curriculum', fn ($curriculum) => $curriculum
                        ->where('status', 'active')->where(fn ($own) => $own
                        ->where('program_id', $programId)->orWhereNull('program_id'))))
                ->pluck('id')->map('intval')->all();
            $courses = $courses->filter(fn (Course $course): bool => in_array((int) $course->id, $visible, true))->values();
        }

        // Computed outside the cache: it follows Program Head assignments as they change.
        $headManaged = $this->authorization->headManagedCourseIds($request, $courses->pluck('id')->map('intval')->all());
        if ($headManaged !== []) {
            $courses = $courses->map(fn (Course $course): array => $course->toArray()
                + ['program_head_managed' => in_array((int) $course->id, $headManaged, true)])->values();
        }

        return response()->json($courses);
    }

    public function store(StoreCourseRequest $request, CurriculumImportSettings $settings)
    {
        $validated = $request->validated();

        if (! $this->authorization->payloadBelongsToDepartment($request, (int) $validated['department_id'])) {
            return response()->json(['message' => 'You can only manage courses for your department.'], 403);
        }

        if (! isset($validated['course_category'])) {
            $match = CurriculumImportSettings::classify(
                CurriculumImportSettings::normalizeCode($validated['course_code']),
                $settings->rules((int) $validated['department_id']),
            );
            $validated['course_category'] = $match['category'] ?? throw ValidationException::withMessages([
                'course_category' => 'This course code matches no classification rule. Choose Major or Minor.',
            ]);
        }

        if (! $this->authorization->curriculumBelongsToProgram($request, $validated['program_id'] ?? null)) {
            return response()->json(['message' => 'You can only manage courses for your program.'], 403);
        }
        if (! $this->authorization->officeMayManageProgram($request, $validated['program_id'] ?? null)) {
            return response()->json(['message' => ScheduleAuthorizationService::PROGRAM_HEAD_MANAGED_MESSAGE], 403);
        }

        $course = Course::create($validated);
        ApiCache::forgetGroups(['courses.index', 'initial.data']);

        return response()->json($course->load(['department', 'program']), 201);
    }

    public function show(Request $request, Course $course)
    {
        if (in_array((int) $course->id, app(ProgramCourseVisibility::class)->hiddenCourseIds($request), true)) {
            return response()->json(['message' => ProgramCourseVisibility::ASSIGNED_ELSEWHERE], 403);
        }
        if (! $this->authorization->payloadBelongsToDepartment($request, (int) $course->department_id)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return response()->json($course->load(['department', 'program']));
    }

    public function update(UpdateCourseRequest $request, Course $course)
    {
        $validated = $request->validated();
        if ($refused = $this->headManagedCourseRefusal($request, $course)) {
            return $refused;
        }
        if (! $this->authorization->curriculumBelongsToProgram($request, $validated['program_id'] ?? null)) {
            return response()->json(['message' => 'You can only manage courses for your program.'], 403);
        }
        if (array_key_exists('program_id', $validated) && ! $this->authorization->officeMayManageProgram($request, $validated['program_id'])) {
            return response()->json(['message' => ScheduleAuthorizationService::PROGRAM_HEAD_MANAGED_MESSAGE], 403);
        }

        $course = DB::transaction(function () use ($request, $course, $validated): Course {
            Semester::lockPeriods();
            $course = Course::query()->lockForUpdate()->findOrFail($course->id);
            app(ApprovedCourseProtection::class)->assertCanUpdate($course, $validated);
            if (isset($validated['course_code']) && $validated['course_code'] !== $course->course_code
                && DB::table('curriculum_course as current_placement')
                    ->join('curriculum_course as other_placement', 'other_placement.curriculum_id', '=', 'current_placement.curriculum_id')
                    ->join('courses as other_course', 'other_course.id', '=', 'other_placement.course_id')
                    ->where('current_placement.course_id', $course->id)
                    ->where('other_course.id', '!=', $course->id)->where('other_course.course_code', $validated['course_code'])->exists()) {
                throw ValidationException::withMessages(['course_code' => 'A course code can only be placed once in a curriculum.']);
            }
            $original = $course->getAttributes();
            $course->update($validated);
            $this->revisionChanges->recordCourseChanged($original, $course, $request->user()?->id);
            if ($course->wasChanged(['lecture_hours', 'lab_hours'])) {
                // Placements keep their hours per unit; their weekly minutes follow the new units.
                CurriculumCourseHours::recalculateForCourse($course);
            }

            return $course;
        }, 3);
        ApiCache::forgetGroups(['courses.index', 'initial.data', 'curriculum.index']);

        return response()->json($course->load(['department', 'program']));
    }

    /** The department office may not change a course that a Program Head's program uses. */
    private function headManagedCourseRefusal(Request $request, Course $course): ?JsonResponse
    {
        return $this->authorization->headManagedCourseIds($request, [(int) $course->id]) === []
            ? null
            : response()->json(['message' => ScheduleAuthorizationService::PROGRAM_HEAD_MANAGED_COURSE_MESSAGE], 403);
    }

    public function destroy(Request $request, Course $course)
    {
        $blocked = DB::transaction(function () use ($request, $course): ?JsonResponse {
            // Plotting takes the same semester locks before it validates and writes classes.
            Semester::lockPeriods();
            $course = Course::query()->lockForUpdate()->findOrFail($course->id);

            if (! $this->authorization->curriculumBelongsToProgram($request, $course->program_id)) {
                return response()->json(['message' => 'You can only manage courses for your program.'], 403);
            }
            if (! $this->authorization->payloadBelongsToDepartment($request, (int) $course->department_id)) {
                return response()->json(['message' => 'Forbidden.'], 403);
            }
            if ($refused = $this->headManagedCourseRefusal($request, $course)) {
                return $refused;
            }
            if ($course->schedules()->exists()) {
                return response()->json([
                    'message' => 'This course cannot be archived while classes of it are scheduled.',
                ], 422);
            }

            $curricula = $course->curriculum()->active()->orderBy('curriculum.code')
                ->get(['curriculum.id', 'curriculum.code', 'curriculum.name', 'curriculum.effective_school_year'])
                ->map(fn (Curriculum $curriculum): array => $curriculum->only(['id', 'code', 'name', 'effective_school_year']));
            if ($curricula->isNotEmpty()) {
                return response()->json([
                    'message' => 'This course cannot be archived while these curricula are active. '.$curricula->pluck('name')->implode(', ').'.',
                    'code' => 'active_curriculum_dependency',
                    'curricula' => $curricula,
                ], 422);
            }

            $course->delete();

            return null;
        }, 3);
        if ($blocked !== null) {
            return $blocked;
        }
        ApiCache::forgetGroups(['curriculum.index', 'courses.index', 'initial.data']);

        return response()->json(['message' => 'Course archived successfully']);
    }
}
