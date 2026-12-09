<?php

declare(strict_types=1);

namespace App\Services\Scheduling\Generation;

use App\Models\Course;
use App\Models\Sections;
use App\Services\Scheduling\Schedule\ProgramCourseVisibility;
use App\Services\Scheduling\Schedule\SectionCurriculumResolver;
use App\Services\Scheduling\Support\SchedulingPolicy;
use InvalidArgumentException;

final class GenerationCourseSelection
{
    public function __construct(private readonly SectionCurriculumResolver $curriculumResolver) {}

    /** Keep the course-specific settings that apply to the remaining solver work. */
    public static function onlyCourses(array $config, array $courseIds): array
    {
        $config['course_ids'] = $courseIds;
        $hadIntegrated = ! empty($config['selected_split_session_course_ids']);
        foreach (['selected_split_session_course_ids', 'selected_gec_course_ids', 'balanced_split_course_ids', 'hybrid_split_course_ids'] as $key) {
            if (isset($config[$key])) {
                $config[$key] = array_values(array_intersect($config[$key], $courseIds));
            }
        }
        if ($hadIntegrated && $config['selected_split_session_course_ids'] === []) {
            $config['is_hybrid'] = false;
        }
        $keys = array_fill_keys($courseIds, true);
        foreach (['preferred_patterns', 'delivery_modes_by_course_id', CourseSetupOverrides::PREFERRED_ROOMS_KEY, ComponentRequiredDays::KEY, 'requirements_by_course_id'] as $key) {
            if (isset($config[$key])) {
                $config[$key] = array_intersect_key($config[$key], $keys);
            }
        }

        return $config;
    }

    /**
     * @param  array<string, mixed>  $config  course_ids, selected_split_session_course_ids,
     *                                        selected_gec_course_ids, hybrid_split_course_ids,
     *                                        preferred_patterns, is_hybrid
     * @return array{course_ids: list<int>, selected_split_session_course_ids: list<int>, is_hybrid: bool, balanced_split_course_ids: list<int>, hybrid_split_course_ids: list<int>, preferred_patterns: array<int, mixed>, delivery_modes_by_course_id: array<int|string, mixed>}
     */
    public function resolve(Sections $section, array $config): array
    {
        $courseIds = $this->resolveCourseIds($section, $config['course_ids'] ?? null);
        $hybridSplitIds = $this->resolveHybridSplitCourseIds($section, $config['hybrid_split_course_ids'] ?? [], $courseIds);
        $balancedSplitIds = array_values(array_unique([
            ...$this->resolveMinorSplitCourseIds($section, $config['selected_gec_course_ids'] ?? [], $courseIds),
            ...$hybridSplitIds,
        ]));
        // Integrated (lecture + laboratory sessions) is only ever an explicit choice. A Regular course
        // with laboratory units keeps one full-length meeting in a laboratory room.
        $splitIds = $this->resolveLectureLabSplitCourseIds($section, $config['selected_split_session_course_ids'] ?? [], $courseIds);

        return [
            'course_ids' => $courseIds,
            'selected_split_session_course_ids' => $splitIds,
            'is_hybrid' => $this->resolvedHybridMode($splitIds, $config['is_hybrid'] ?? false),
            'balanced_split_course_ids' => $balancedSplitIds,
            'hybrid_split_course_ids' => $hybridSplitIds,
            'preferred_patterns' => $this->mergeSelectedSplitPatterns($config['preferred_patterns'] ?? [], $balancedSplitIds, $courseIds),
            'delivery_modes_by_course_id' => (array) ($config['delivery_modes_by_course_id'] ?? []),
        ];
    }

    public function resolveCourseIds(Sections $section, ?array $providedCourseIds): array
    {
        $curriculum = $this->curriculumResolver->forSection($section);

        $period = $this->mapSemesterToInt($section->semester);
        $courseQuery = $curriculum->courses()
            ->wherePivot('year_level', (int) $section->year_level)
            ->wherePivot('semester', $period)
            ->where('courses.status', 'active');

        if (! empty($providedCourseIds)) {
            $courseQuery->whereIn('courses.id', array_map('intval', $providedCourseIds));
        }

        $courses = $courseQuery->toBase()->get(['courses.id', 'courses.course_code', 'courses.program_id']);
        if ($curriculum->program_id !== null) {
            $mismatch = $courses->first(fn (object $course): bool => $course->program_id !== null
                && (int) $course->program_id !== (int) $curriculum->program_id);
            if ($mismatch !== null) {
                throw new InvalidArgumentException(sprintf(
                    '%s belongs to a different program than the curriculum. Replace the course placement before scheduling.',
                    $mismatch->course_code,
                ));
            }
        }
        $courseIds = $courses->pluck('id')->all();
        $excluded = app(ProgramCourseVisibility::class)->excludedCourseIdsForProgram(
            $section->program_id === null ? null : (int) $section->program_id,
            (int) $section->semester_id,
        );
        if ($providedCourseIds && array_intersect(array_map('intval', $providedCourseIds), $excluded) !== []) {
            throw new InvalidArgumentException(ProgramCourseVisibility::ASSIGNED_ELSEWHERE);
        }
        $courseIds = array_values(array_diff($courseIds, $excluded));

        if (! empty($courseIds)) {
            return $courseIds;
        }

        if (! empty($providedCourseIds)) {
            throw new InvalidArgumentException(sprintf(
                'The selected courses are not active entries in "%s" for year %s, %s semester.',
                (string) $curriculum->name,
                (string) $section->year_level,
                (string) $section->semester,
            ));
        }

        throw new InvalidArgumentException(sprintf(
            'Curriculum "%s" has no courses for year %s, %s semester. Add courses to that year level, or point the section at a different curriculum.',
            (string) $curriculum->name,
            (string) $section->year_level,
            (string) $section->semester,
        ));
    }

    private function mapSemesterToInt(string $period): int
    {
        return match ($period) {
            '1st' => 1,
            '2nd' => 2,
            'summer' => 3,
            default => throw new InvalidArgumentException("Unrecognized semester '{$period}'."),
        };
    }

    /**
     * Courses of this section that can run as Integrated (lecture + laboratory).
     *
     * @param  list<int>  $courseIds
     * @return list<int>
     */
    public function integratedEligibleCourseIds(Sections $section, array $courseIds): array
    {
        return $this->resolveLectureLabSplitCourseIds($section, $courseIds, $courseIds);
    }

    private function resolveLectureLabSplitCourseIds(Sections $section, array $requestedCourseIds, array $validCourseIds): array
    {
        $candidateIds = array_values(array_intersect(
            array_map('intval', $requestedCourseIds),
            array_map('intval', $validCourseIds),
        ));

        if ($candidateIds === []) {
            return [];
        }

        return Course::query()
            ->whereIn('id', $candidateIds)
            ->get()
            ->filter(static fn (Course $course): bool => SchedulingPolicy::hasLectureAndLaboratoryComponents($course, (int) $section->department_id))
            ->pluck('id')
            ->map(static fn ($courseId): int => (int) $courseId)
            ->values()
            ->all();
    }

    private function resolveMinorSplitCourseIds(Sections $section, array $requestedCourseIds, array $validCourseIds): array
    {
        $splitSettings = SchedulingPolicy::balancedSplitSettings($section->department);

        $candidateIds = array_values(array_intersect(
            array_map('intval', $requestedCourseIds),
            array_map('intval', $validCourseIds),
        ));

        if ($candidateIds === []) {
            return [];
        }

        return Course::query()
            ->whereIn('id', $candidateIds)
            ->get()
            ->filter(static fn (Course $course): bool => SchedulingPolicy::balancedSplitEligible($course, $splitSettings))
            ->pluck('id')
            ->map(static fn ($courseId): int => (int) $courseId)
            ->values()
            ->all();
    }

    /** @param list<int|string> $requestedCourseIds @param list<int|string> $validCourseIds */
    private function resolveHybridSplitCourseIds(Sections $section, array $requestedCourseIds, array $validCourseIds): array
    {
        $candidateIds = array_values(array_intersect(
            array_map('intval', $requestedCourseIds),
            array_map('intval', $validCourseIds),
        ));

        if ($candidateIds === []) {
            return [];
        }

        return Course::query()
            ->whereIn('id', $candidateIds)
            ->get()
            ->filter(static fn (Course $course): bool => SchedulingPolicy::hybridSplitEligible(SchedulingPolicy::placedCourse(
                $course,
                $section->curriculum_id === null ? null : (int) $section->curriculum_id,
            )))
            ->pluck('id')
            ->map(static fn ($courseId): int => (int) $courseId)
            ->values()
            ->all();
    }

    private function mergeSelectedSplitPatterns(array $preferredPatterns, array $selectedCourseIds, array $validCourseIds): array
    {
        $validCourseIds = array_flip(array_map('intval', $validCourseIds));
        $selectedCourseIds = array_flip(array_map('intval', $selectedCourseIds));
        $merged = [];

        foreach ($preferredPatterns as $courseId => $preferredPattern) {
            $courseId = (int) $courseId;
            if ($courseId <= 0 || ! isset($validCourseIds[$courseId]) || ! isset($selectedCourseIds[$courseId])) {
                continue;
            }

            $merged[$courseId] = $preferredPattern;
        }

        return $merged;
    }

    /** @param array<int, int|string> $selectedLectureLabCourseIds */
    private function resolvedHybridMode(array $selectedLectureLabCourseIds, mixed $requested): bool
    {
        return (bool) filter_var($requested, FILTER_VALIDATE_BOOLEAN)
            || array_values(array_filter(array_map('intval', $selectedLectureLabCourseIds), static fn (int $id): bool => $id > 0)) !== [];
    }
}
