<?php

use App\Models\Course;
use App\Support\ApiCache;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $changed = DB::transaction(function (): bool {
            $departmentId = DB::table('departments')->where('department_code', 'CAS')->whereNull('deleted_at')->value('id');
            $programs = DB::table('programs')->where('department_id', $departmentId)
                ->whereIn('code', ['BAS', 'BSCD'])->whereNull('deleted_at')->pluck('id', 'code');
            if ($departmentId === null || ! isset($programs['BAS'], $programs['BSCD'])) {
                return false;
            }

            $sociologyId = (int) $programs['BAS'];
            $communityDevelopmentId = (int) $programs['BSCD'];
            $courses = DB::table('courses')->where('department_id', $departmentId)
                ->where('course_code', 'PATH-FIT 1')->whereNull('deleted_at')->lockForUpdate()->get();
            $original = $courses->firstWhere('program_id', null);
            if ($original === null) {
                return false;
            }

            $curricula = DB::table('curriculum')
                ->join('curriculum_course', 'curriculum_course.curriculum_id', '=', 'curriculum.id')
                ->where('curriculum_course.course_id', $original->id)
                ->get(['curriculum.id', 'curriculum.program_id', 'curriculum.notes']);
            $sociologyCurricula = $curricula->where('program_id', $sociologyId);
            if ($sociologyCurricula->isEmpty() || ! $curricula->contains('program_id', $communityDevelopmentId)) {
                return false;
            }

            // This correction applies to the shared CAS row whose teaching assignments belong to BSCD.
            if ($courses->count() !== 1 || $curricula->contains(fn ($row) => ! in_array((int) $row->program_id, [$sociologyId, $communityDevelopmentId], true))
                || DB::table('course_teaching_assignments')->where('course_id', $original->id)
                    ->where('teaching_source_program_id', '!=', $communityDevelopmentId)->exists()) {
                throw new RuntimeException('Cannot split CAS PATH-FIT 1 automatically because its existing course links or teaching assignments differ.');
            }

            $now = now();
            $copy = (array) $original;
            unset($copy['id'], $copy['code_program_scope']);
            $sociologyCourseId = DB::table('courses')->insertGetId(array_replace($copy, [
                'program_id' => $sociologyId,
                'teaching_department_id' => null,
                'teaching_program_id' => null,
                'teaching_source_program_id' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]));
            DB::table('courses')->where('id', $original->id)
                ->update(['program_id' => $communityDevelopmentId, 'updated_at' => $now]);

            DB::table('curriculum_course')->where('course_id', $original->id)
                ->whereIn('curriculum_id', $sociologyCurricula->pluck('id'))
                ->update(['course_id' => $sociologyCourseId, 'updated_at' => $now]);
            foreach ($sociologyCurricula as $curriculum) {
                if ($curriculum->notes === null) {
                    continue;
                }
                $notes = json_decode($curriculum->notes, true, flags: JSON_THROW_ON_ERROR);
                foreach ($notes as &$note) {
                    if ((int) ($note['scope']['course_id'] ?? 0) === (int) $original->id) {
                        $note['scope']['course_id'] = $sociologyCourseId;
                    }
                }
                unset($note);
                DB::table('curriculum')->where('id', $curriculum->id)
                    ->update(['notes' => json_encode($notes, JSON_THROW_ON_ERROR)]);
            }

            $sociologySections = DB::table('sections')->where('program_id', $sociologyId)->select('id');
            foreach (['schedules', 'department_course_rules'] as $table) {
                DB::table($table)->where('course_id', $original->id)->whereIn('section_id', $sociologySections)
                    ->update(['course_id' => $sociologyCourseId]);
            }
            Course::syncPlacementFromCurricula([$original->id, $sociologyCourseId]);

            return true;
        }, 3);

        if ($changed) {
            ApiCache::forgetGroups(['curriculum.index', 'courses.index', 'initial.data']);
        }
    }

    public function down(): void
    {
        // A merge would overwrite independent teaching assignments and curriculum placements.
    }
};
