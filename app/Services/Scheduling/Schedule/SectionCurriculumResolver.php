<?php

namespace App\Services\Scheduling\Schedule;

use App\Models\Curriculum;
use App\Models\Sections;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SectionCurriculumResolver
{
    /** @var array<int, Curriculum> */
    private array $cache = [];

    /**
     * @throws InvalidArgumentException when the section has no usable curriculum
     */
    public function forSection(Sections $section): Curriculum
    {
        $sectionId = (int) $section->id;
        $curriculumId = $section->curriculum_id === null
            ? $this->adoptUnambiguousCurriculum($section)
            : (int) $section->curriculum_id;

        if ($curriculumId === null) {
            throw new InvalidArgumentException(sprintf(
                'Section %s is not assigned to a curriculum. Choose the curriculum this year level follows before generating a schedule.',
                (string) $section->section_name,
            ));
        }

        $curriculum = $this->cache[$sectionId] ?? null;
        if ((int) $curriculum?->id !== $curriculumId) {
            $curriculum = $section->relationLoaded('curriculum') && (int) $section->curriculum?->id === $curriculumId
                ? $section->curriculum
                : Curriculum::query()->find($curriculumId);
        }

        if ($curriculum === null) {
            throw new InvalidArgumentException(sprintf(
                'Section %s points at a curriculum that no longer exists. Reassign the section before generating a schedule.',
                (string) $section->section_name,
            ));
        }

        if ((string) $curriculum->status !== 'active') {
            throw new InvalidArgumentException(sprintf(
                'Section %s follows "%s", which is %s. Activate that curriculum or move the section to an active one.',
                (string) $section->section_name,
                (string) $curriculum->name,
                (string) $curriculum->status,
            ));
        }

        if ((int) $curriculum->department_id !== (int) $section->department_id) {
            throw new InvalidArgumentException(sprintf(
                'Section %s follows a curriculum belonging to another department.',
                (string) $section->section_name,
            ));
        }

        if ($curriculum->program_id !== null && (int) $curriculum->program_id !== (int) $section->program_id) {
            throw new InvalidArgumentException(sprintf(
                'Section %s follows a curriculum belonging to another program. Reassign the section before scheduling.',
                (string) $section->section_name,
            ));
        }

        return $this->cache[$sectionId] = $curriculum;
    }

    private function adoptUnambiguousCurriculum(Sections $section): ?int
    {
        return DB::transaction(function () use ($section): ?int {
            $selectable = Curriculum::query()
                ->selectableFor(
                    (int) $section->department_id,
                    $section->program_id === null ? null : (int) $section->program_id,
                )
                ->sharedLock()
                ->pluck('id');
            if ($selectable->count() !== 1) {
                return null;
            }

            $curriculumId = (int) $selectable->first();
            $assigned = Sections::query()->whereKey($section->id)
                ->whereNull('curriculum_id')
                ->where('department_id', $section->department_id)
                ->where('program_id', $section->program_id)
                ->update(['curriculum_id' => $curriculumId]);
            if ($assigned === 0) {
                return null;
            }
            $section->curriculum_id = $curriculumId;
            $section->syncOriginalAttribute('curriculum_id');

            return $curriculumId;
        }, 3);
    }

    /**
     * @param  list<int>  $courseIds  empty means every course in the curriculum
     * @return Collection<int, object{course_id: int, year_level: int, semester: int}>
     */
    public function periods(int $curriculumId, array $courseIds = []): Collection
    {
        return DB::table('curriculum_course')
            ->where('curriculum_id', $curriculumId)
            ->when($courseIds !== [], fn ($query) => $query->whereIn('course_id', $courseIds))
            ->orderBy('course_id')
            ->get(['course_id', 'year_level', 'semester'])
            ->keyBy(static fn (object $period): int => (int) $period->course_id);
    }

    /**
     * @param  list<int>  $curriculumIds
     * @param  list<int>  $courseIds
     */
    public function periodsForMany(array $curriculumIds, array $courseIds = []): Collection
    {
        if ($curriculumIds === []) {
            return collect();
        }

        return DB::table('curriculum_course')
            ->whereIn('curriculum_id', $curriculumIds)
            ->when($courseIds !== [], fn ($query) => $query->whereIn('course_id', $courseIds))
            ->orderBy('curriculum_id')
            ->orderBy('course_id')
            ->get(['curriculum_id', 'course_id', 'year_level', 'semester'])
            ->keyBy(static fn (object $period): string => self::periodKey((int) $period->curriculum_id, (int) $period->course_id));
    }

    public static function periodKey(int $curriculumId, int $courseId): string
    {
        return $curriculumId.':'.$courseId;
    }
}
