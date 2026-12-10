<?php

namespace App\Services\Scheduling\Schedule;

use App\Models\Curriculum;
use App\Models\Sections;
use App\Models\Semester;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class CourseAssignmentCurricula
{
    /**
     * @param  list<int>  $departmentIds
     * @param  list<int>  $excludedProgramIds
     * @return Collection<int, Curriculum>
     */
    public function forDepartments(Semester $semester, array $departmentIds, ?int $programId = null, array $excludedProgramIds = []): Collection
    {
        $period = $this->period($semester);
        if ($period === null || $departmentIds === []) {
            return collect();
        }

        $curricula = Curriculum::query()->select(['id', 'department_id', 'program_id', 'code', 'name', 'effective_school_year'])
            ->active()->whereIn('curriculum.department_id', $departmentIds)
            ->when($programId !== null, fn ($query) => $query->where(fn ($scope) => $scope
                ->whereNull('curriculum.program_id')->orWhere('curriculum.program_id', $programId)))
            ->when($excludedProgramIds !== [], fn ($query) => $query->where(fn ($scope) => $scope
                ->whereNull('curriculum.program_id')->orWhereNotIn('curriculum.program_id', $excludedProgramIds)))
            ->withExists(['courses as has_term_courses' => fn ($query) => $query->where('curriculum_course.semester', $period)])
            ->orderByDesc('effective_school_year')->orderByDesc('id')->get();
        if ($curricula->isEmpty()) {
            return $curricula;
        }

        $sections = Sections::query()->leftJoin('schedules', fn ($join) => $join
            ->on('schedules.section_id', '=', 'sections.id')
            ->on('schedules.semester_id', '=', 'sections.semester_id')
            ->whereNull('schedules.deleted_at')->whereNotNull('schedules.curriculum_id'))
            ->where('sections.semester_id', $semester->id)->where('sections.status', 'active')
            ->whereIn('sections.department_id', $departmentIds)
            ->when($programId !== null, fn ($query) => $query->where('sections.program_id', $programId))
            ->when($excludedProgramIds !== [], fn ($query) => $query->where(fn ($scope) => $scope
                ->whereNull('sections.program_id')->orWhereNotIn('sections.program_id', $excludedProgramIds)))
            ->selectRaw('sections.department_id, sections.program_id, COALESCE(schedules.curriculum_id, sections.curriculum_id) as curriculum_id')
            ->distinct()->toBase()->get()->groupBy('department_id');

        $applicable = $curricula->groupBy('department_id')->flatMap(function (Collection $options, int $departmentId) use ($sections, $programId): Collection {
            $cohorts = $sections->get($departmentId);
            if ($cohorts === null) {
                return $programId === null
                    ? $options->groupBy('program_id')->flatMap($this->unambiguousLegacyOptions(...))
                    : $this->unambiguousLegacyOptions($options);
            }

            return $cohorts->groupBy('program_id')->flatMap(function (Collection $programSections) use ($options): Collection {
                $cohortProgramId = $programSections->first()->program_id;
                $selectable = $options->filter(fn (Curriculum $curriculum): bool => $curriculum->program_id === null
                    || (int) $curriculum->program_id === (int) $cohortProgramId);
                $linked = $programSections->pluck('curriculum_id')->filter();

                return $linked->isEmpty()
                    ? $this->unambiguousLegacyOptions($selectable)
                    : $selectable->whereIn('id', $linked);
            });
        });

        return $curricula->whereIn('id', $applicable->pluck('id'))->values();
    }

    private function unambiguousLegacyOptions(Collection $options): Collection
    {
        if ($options->count() === 1) {
            return $options;
        }
        $inTerm = $options->where('has_term_courses', true);

        return $inTerm->count() === 1 ? $inTerm : collect();
    }

    /**
     * @param  list<int>  $curriculumIds
     * @param  list<int>|null  $courseIds
     */
    public function placements(Semester $semester, array $curriculumIds, ?array $courseIds = null): Collection
    {
        return DB::table('curriculum_course')
            ->join('curriculum', 'curriculum.id', '=', 'curriculum_course.curriculum_id')
            ->join('courses', 'courses.id', '=', 'curriculum_course.course_id')
            ->whereIn('curriculum_course.curriculum_id', $curriculumIds)
            ->where('curriculum_course.semester', $this->period($semester))
            ->when($courseIds !== null, fn ($query) => $query->whereIn('curriculum_course.course_id', $courseIds))
            ->where('courses.status', 'active')->whereNull('courses.deleted_at')
            ->where(fn ($scope) => $scope->whereNull('courses.department_id')
                ->orWhereColumn('courses.department_id', 'curriculum.department_id'))
            ->where(fn ($scope) => $scope->whereNull('courses.program_id')->orWhereNull('curriculum.program_id')
                ->orWhereColumn('courses.program_id', 'curriculum.program_id'))
            ->get(['curriculum_course.course_id', 'curriculum_course.curriculum_id', 'curriculum_course.year_level']);
    }

    private function period(Semester $semester): ?int
    {
        return match ($semester->semester) {
            '1st' => 1,
            '2nd' => 2,
            'summer' => 3,
            default => null,
        };
    }
}
