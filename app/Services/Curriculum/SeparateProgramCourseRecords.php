<?php

namespace App\Services\Curriculum;

use App\Models\Course;
use App\Models\Semester;
use App\Services\CourseTeachingAssignments;
use App\Services\Scheduling\Lock\SchedulingScopeLock;
use App\Support\ApiCache;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use stdClass;

final class SeparateProgramCourseRecords
{
    public function __construct(private readonly SchedulingScopeLock $scheduleWrites) {}

    public function run(): void
    {
        $semesterIds = Semester::query()->pluck('id')->all();
        $changed = $this->scheduleWrites->execute($semesterIds, fn () => DB::transaction(function (): bool {
            $periods = Semester::lockPeriods()->keyBy('id');
            $active = $periods->where('is_active', true);
            $activeId = $active->count() === 1 ? (int) $active->first()->id : null;
            $headedCourses = DB::table('curriculum_course as placement')
                ->join('curriculum', 'curriculum.id', '=', 'placement.curriculum_id')
                ->join('programs', 'programs.id', '=', 'curriculum.program_id')
                ->whereNull('programs.deleted_at')
                ->whereExists(fn (Builder $heads) => $heads->selectRaw('1')->from('users')
                    ->whereColumn('users.program_id', 'programs.id')
                    ->whereColumn('users.department_id', 'programs.department_id')
                    ->where('users.role', 'program_head')
                    ->where('users.is_active', true)
                    ->whereNull('users.deleted_at'))
                ->groupBy('placement.course_id')
                ->havingRaw('COUNT(DISTINCT curriculum.program_id) > 1')
                ->select('placement.course_id');
            $courses = DB::table('courses')->whereIn('id', $headedCourses)
                ->whereNotNull('department_id')->whereNull('deleted_at')
                ->orderBy('id')->lockForUpdate()->get();
            $replacements = [];
            foreach ($courses as $course) {
                $placements = DB::table('curriculum_course as placement')
                    ->join('curriculum', 'curriculum.id', '=', 'placement.curriculum_id')
                    ->where('placement.course_id', $course->id)
                    ->get(['placement.id', 'placement.semester', 'curriculum.id as curriculum_id',
                        'curriculum.program_id', 'curriculum.department_id', 'curriculum.notes']);
                // Department-wide curricula are shared by design.
                if ($placements->contains(fn (object $row): bool => $row->program_id === null || $row->department_id !== $course->department_id)) {
                    continue;
                }
                $replacements[$course->id] = $this->split($course, $placements, $periods, $activeId);
            }
            if ($replacements === []) {
                return false;
            }
            $this->updateDrafts($replacements);

            return true;
        }, 3));

        if ($changed) {
            ApiCache::forgetGroups(['curriculum.index', 'courses.index', 'initial.data', 'instructor_assignments.index']);
        }
    }

    /** @return array<int, int> course ID by offering program */
    private function split(object $course, Collection $placements, Collection $periods, ?int $activeId): array
    {
        $programs = $placements->pluck('program_id')->unique()->sort()->values();
        $meetings = $this->sectionReferences('schedules', $course->id)
            ->get(['schedules.id', 'schedules.program_id as recorded_program_id', 'sections.program_id']);
        $rules = $this->sectionReferences('department_course_rules', $course->id)->get(['department_course_rules.*', 'sections.program_id']);
        $assignments = DB::table('course_teaching_assignments')->where('course_id', $course->id)
            ->orderByDesc('semester_id')->lockForUpdate()->get();
        $assignmentSources = $assignments->pluck('teaching_source_program_id')->filter();
        if (($course->program_id !== null && $programs->doesntContain($course->program_id))
            || $assignmentSources->diff($programs)->isNotEmpty()
            || $meetings->pluck('program_id')->diff($programs)->isNotEmpty()
            || $meetings->contains(fn (object $meeting): bool => $meeting->recorded_program_id !== null && $meeting->recorded_program_id !== $meeting->program_id)
            || $rules->whereNotNull('section_id')->pluck('program_id')->diff($programs)->isNotEmpty()) {
            throw new RuntimeException("The offering program for course {$course->course_code} (#{$course->id}) cannot be determined from its references.");
        }
        $unownedAssignments = $course->program_id === null
            ? $assignments->whereNull('teaching_source_program_id')->whereNotNull('teaching_department_id')
            : collect();
        foreach ($unownedAssignments as $assignment) {
            $term = match ($periods->get($assignment->semester_id)?->semester) {
                '1st' => 1,
                '2nd' => 2,
                'summer' => 3,
                default => null,
            };
            if ($placements->contains('semester', $term)
                || DB::table('schedules')->where('course_id', $course->id)->where('semester_id', $assignment->semester_id)->exists()) {
                throw new RuntimeException("The teaching assignment for course {$course->course_code} (#{$course->id}) in term {$assignment->semester_id} needs a source program.");
            }
            // An assignment for a term with no offerings can stay on the original course as recorded.
        }

        $originalProgram = (int) ($course->program_id
            ?? $assignments->firstWhere('semester_id', $activeId)?->teaching_source_program_id
            ?? $assignmentSources->first()
            ?? $meetings->countBy('program_id')->sortDesc()->keys()->first()
            ?? $programs->first());
        $courseIds = [$originalProgram => (int) $course->id];
        $now = now();
        $base = (array) $course;
        unset($base['id'], $base['code_program_scope']);
        foreach ($programs->reject(fn ($program): bool => (int) $program === $originalProgram) as $program) {
            $courseIds[$program] = DB::table('courses')->insertGetId(array_replace($base, [
                'program_id' => $program,
                'split_from_course_id' => $course->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]));
        }

        foreach ($assignments as $assignment) {
            $newId = $courseIds[$assignment->teaching_source_program_id ?? $originalProgram];
            if ($newId !== (int) $course->id) {
                DB::table('course_teaching_assignments')->where('id', $assignment->id)->update(['course_id' => $newId]);
            }
        }
        $projection = DB::table('course_teaching_assignments')->where('semester_id', $activeId)
            ->whereIn('course_id', $courseIds)->get()->keyBy('course_id');
        foreach ($courseIds as $program => $newId) {
            $teaching = [];
            foreach (CourseTeachingAssignments::FIELDS as $field) {
                $teaching[$field] = $projection->get($newId)?->$field;
            }
            DB::table('courses')->where('id', $newId)->update($teaching + ['program_id' => $program, 'updated_at' => $now]);
            if ($newId === (int) $course->id) {
                continue;
            }
            $ownerPlacements = $placements->where('program_id', $program);
            DB::table('curriculum_course')->whereIn('id', $ownerPlacements->pluck('id'))
                ->update(['course_id' => $newId, 'updated_at' => $now]);
            $this->updateCurriculumNotes($ownerPlacements, (int) $course->id, $newId);
            DB::table('schedules')->whereIn('id', $meetings->where('program_id', $program)->pluck('id'))
                ->update(['course_id' => $newId]);
            DB::table('department_course_rules')->whereIn('id', $rules->where('program_id', $program)->pluck('id'))
                ->update(['course_id' => $newId]);
            foreach ($rules->whereNull('section_id') as $rule) {
                $copy = (array) $rule;
                unset($copy['id'], $copy['program_id']);
                DB::table('department_course_rules')->insert(array_replace($copy, ['course_id' => $newId]));
            }
        }
        Course::syncPlacementFromCurricula(array_values($courseIds));

        return $courseIds;
    }

    private function sectionReferences(string $table, int $courseId): Builder
    {
        return DB::table($table)->leftJoin('sections', 'sections.id', '=', $table.'.section_id')
            ->where($table.'.course_id', $courseId)->lockForUpdate();
    }

    private function updateCurriculumNotes(Collection $placements, int $oldId, int $newId): void
    {
        foreach ($placements->whereNotNull('notes') as $placement) {
            $notes = json_decode($placement->notes, false, flags: JSON_THROW_ON_ERROR);
            $changed = false;
            foreach ($notes as $note) {
                if ((int) ($note->scope->course_id ?? 0) === $oldId) {
                    $note->scope->course_id = $newId;
                    $changed = true;
                }
            }
            if ($changed) {
                DB::table('curriculum')->where('id', $placement->curriculum_id)
                    ->update(['notes' => json_encode($notes, JSON_THROW_ON_ERROR)]);
            }
        }
    }

    /** @param array<int, array<int, int>> $replacements */
    private function updateDrafts(array $replacements): void
    {
        $programs = DB::table('sections')->pluck('program_id', 'id');
        foreach (['schedule_generation_drafts', 'instructor_assignment_drafts'] as $table) {
            $drafts = DB::table($table.' as draft')->join('users', 'users.id', '=', 'draft.user_id')
                ->whereNotNull('draft.payload')->lockForUpdate()->get(['draft.id', 'draft.payload', 'users.program_id']);
            foreach ($drafts as $draft) {
                $payload = json_decode($draft->payload, false, flags: JSON_THROW_ON_ERROR);
                $original = json_encode($payload, JSON_THROW_ON_ERROR);
                $replacement = fn ($id, $program) => $program !== null && isset($replacements[$id][$program])
                    ? (is_string($id) ? (string) $replacements[$id][$program] : $replacements[$id][$program])
                    : $id;
                if ($table === 'schedule_generation_drafts') {
                    foreach ($payload->configs ?? [] as $section => $config) {
                        $program = $programs[$section] ?? $draft->program_id;
                        foreach ($config as $key => $value) {
                            if (in_array($key, ['courseIds', 'splitCourseIds', 'gecSplitCourseIds', 'hybridSplitCourseIds'], true) && is_array($value)) {
                                $config->$key = array_map(fn ($id) => $replacement($id, $program), $value);
                            } elseif (str_ends_with($key, 'ByCourseId') && is_object($value)) {
                                $mapped = new stdClass;
                                foreach ($value as $id => $settings) {
                                    $mapped->{(string) $replacement($id, $program)} = $settings;
                                }
                                $config->$key = $mapped;
                            }
                        }
                    }
                    if (isset($payload->setup_draft->excludedCourseIds)) {
                        $program = $draft->program_id ?? $programs[$payload->active_section_id ?? 0] ?? null;
                        $payload->setup_draft->excludedCourseIds = array_map(fn ($id) => $replacement($id, $program), $payload->setup_draft->excludedCourseIds);
                    }
                } else {
                    if (isset($payload->course_id)) {
                        $payload->course_id = $replacement($payload->course_id, $draft->program_id);
                    }
                    foreach ($payload->assignments ?? [] as $assignment) {
                        $key = explode(':', $assignment->key, 2);
                        if (count($key) === 2) {
                            $assignment->key = $replacement($key[0], $programs[$key[1]] ?? $draft->program_id).':'.$key[1];
                        }
                    }
                }
                $updated = json_encode($payload, JSON_THROW_ON_ERROR);
                if ($updated !== $original) {
                    DB::table($table)->where('id', $draft->id)->update(['payload' => $updated]);
                }
            }
        }
    }
}
