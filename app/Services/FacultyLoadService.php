<?php

namespace App\Services;

use App\Models\Faculty;
use App\Models\Schedule;
use App\Services\Scheduling\Support\SchedulingPolicy;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class FacultyLoadService
{
    public const MAX_PRO_BONO_OVERAGE = 2;

    public function get(?int $departmentId, ?int $semesterId, ?int $programId = null, bool $includeStaffingLoad = false): Collection
    {
        $faculties = $this->faculties($departmentId, $programId);

        if ($semesterId === null) {
            return $faculties->each(fn (Faculty $faculty) => $this->applyRows($faculty, collect()));
        }

        return $this->decorateMany($faculties, $semesterId, includeStaffingLoad: $includeStaffingLoad);
    }

    /** Approved loads for a report: one term when $semesterId is given, otherwise every term combined. */
    public function getForReport(?int $departmentId, ?int $programId = null, ?int $semesterId = null): Collection
    {
        $faculties = $programId === null
            ? $this->faculties($departmentId, null)
            : $this->programReportFaculties($departmentId, $programId, $semesterId);
        $byFaculty = $this->assignmentRows($semesterId, $faculties->pluck('id')->all())->groupBy('faculty_id');

        return $faculties->each(function (Faculty $faculty) use ($byFaculty): void {
            $this->applyRows($faculty, $byFaculty->get($faculty->id, collect()));
        });
    }

    private function programReportFaculties(?int $departmentId, int $programId, ?int $semesterId): Collection
    {
        $teaching = $this->programTeachers([$programId], $semesterId)[$programId] ?? [];

        return Faculty::query()
            ->with(['department', 'program', 'availabilities', 'user', 'designations.parent'])
            ->when($departmentId !== null, fn ($query) => $query->where('department_id', $departmentId))
            ->where(fn ($query) => $query
                ->where('program_id', $programId)
                ->orWhere(fn ($shared) => $shared->whereNull('program_id')->whereIn('id', $teaching)))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get();
    }

    /**
     * @param  array<int, int>  $programIds
     * @return array<int, array<int, int>>
     */
    public function programTeachers(array $programIds, ?int $semesterId): array
    {
        if ($programIds === []) {
            return [];
        }

        return DB::table('schedules')
            ->join('sections', 'schedules.section_id', '=', 'sections.id')
            ->whereColumn('sections.semester_id', 'schedules.semester_id')
            ->whereNull('schedules.deleted_at')
            ->whereIn('schedules.status', SchedulingPolicy::INSTRUCTOR_ASSIGNED_STATUSES)
            ->whereNotNull('schedules.faculty_id')
            ->whereIn('sections.program_id', $programIds)
            ->when($semesterId !== null, fn ($query) => $query->where('schedules.semester_id', $semesterId))
            ->distinct()
            ->get(['sections.program_id', 'schedules.faculty_id'])
            ->groupBy('program_id')
            ->map(fn ($rows) => $rows->pluck('faculty_id')->map('intval')->values()->all())
            ->mapWithKeys(fn ($ids, $programId) => [(int) $programId => $ids])
            ->all();
    }

    private function faculties(?int $departmentId, ?int $programId): Collection
    {
        return Faculty::query()
            ->with(['department', 'program', 'availabilities', 'user', 'designations.parent'])
            ->when($departmentId !== null, fn ($query) => $query->where('department_id', $departmentId))
            ->when($programId !== null, fn ($query) => $query->where('program_id', $programId))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get();
    }

    public function decorate(Faculty $faculty, ?int $semesterId): Faculty
    {
        $rows = $semesterId === null
            ? collect()
            : $this->assignmentRows($semesterId, [$faculty->id]);

        $this->applyRows($faculty, $rows);

        return $faculty;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Faculty>|Collection  $faculties
     */
    public function decorateMany($faculties, ?int $semesterId, bool $includeHeld = false, bool $includeStaffingLoad = false)
    {
        if ($faculties->isEmpty()) {
            return $faculties;
        }

        $rows = $semesterId === null
            ? collect()
            : $this->assignmentRows($semesterId, $faculties->pluck('id')->all(), $includeHeld || $includeStaffingLoad);

        $byFaculty = $rows->groupBy('faculty_id');

        return $faculties->each(function (Faculty $faculty) use ($byFaculty, $includeHeld, $includeStaffingLoad): void {
            $rows = $byFaculty->get($faculty->id, collect());
            $approved = $includeHeld || $includeStaffingLoad
                ? $rows->whereIn('status', SchedulingPolicy::INSTRUCTOR_ASSIGNED_STATUSES)
                : $rows;
            $this->applyRows($faculty, $includeHeld ? $rows : $approved);
            if ($includeHeld) {
                $faculty->setAttribute('approved_assigned_units', $this->assignedUnits($approved));
            }
            if ($includeStaffingLoad) {
                $faculty->setAttribute('staffing_assigned_units', $this->assignedUnits($rows));
                $faculty->setAttribute('has_confirmed_pro_bono', $rows->contains('pro_bono_confirmed', true));
            }
        });
    }

    /**
     * @param  array<int, array{section_id: int, course_id: int, units: int}>  $incoming
     * @param  list<int>  $replacedScheduleIds  Existing rows replaced or removed by this write
     * @return array<string, mixed>
     */
    public function projectLoad(Faculty $faculty, ?int $semesterId, array $incoming, array $replacedScheduleIds = []): array
    {
        $rows = $semesterId === null
            ? collect()
            : $this->assignmentRows($semesterId, [$faculty->id], true);

        $currentUnits = [];
        $projectedUnits = [];
        $markedClasses = [];
        $confirmedClasses = [];
        $replacedRows = array_fill_keys($replacedScheduleIds, true);
        foreach ($rows as $row) {
            $key = "{$row->section_id}:{$row->course_id}";
            $currentUnits[$key] = (int) $row->units;
            if ($row->pro_bono) {
                $markedClasses[$key] = true;
            }
            if ($row->pro_bono_confirmed) {
                $confirmedClasses[$key] = true;
            }
            if (! isset($replacedRows[$row->schedule_id])) {
                $projectedUnits[$key] = (int) $row->units;
            }
        }

        $newClasses = [];
        $retainedProBonoClass = null;
        foreach ($incoming as $pair) {
            $key = "{$pair['section_id']}:{$pair['course_id']}";
            if (! isset($currentUnits[$key])) {
                $newClasses[$key] = $pair;
            }
            if (isset($markedClasses[$key])) {
                $retainedProBonoClass = $pair;
            }
            $projectedUnits[$key] = $pair['units'];
        }

        $current = array_sum($currentUnits);
        $projected = array_sum($projectedUnits);
        $basic = SchedulingPolicy::facultyBasicLoad($faculty);
        $ceiling = SchedulingPolicy::facultyUnitCeiling($faculty);
        $overage = $projected - $ceiling;
        $hasConfirmedProBono = array_intersect_key($confirmedClasses, $projectedUnits) !== [];
        $finalClass = end($newClasses) ?: null;
        $pastCeiling = $overage > 0 && ($projected > $current || $finalClass !== null);
        $canConfirm = $pastCeiling && ! $hasConfirmedProBono && $finalClass !== null
            && $overage <= self::MAX_PRO_BONO_OVERAGE && $finalClass['units'] >= $overage;

        $refusalReason = match (true) {
            $hasConfirmedProBono && $finalClass !== null => 'pro_bono_used',
            $pastCeiling && ! $canConfirm => 'would_exceed',
            default => null,
        };

        $positiveClasses = array_filter($newClasses, static fn (array $pair): bool => $pair['units'] > 0);
        $proBonoClass = match (true) {
            $canConfirm => $finalClass,
            $projected === $ceiling && $refusalReason === null => end($positiveClasses) ?: null,
            default => null,
        };
        $tier = $proBonoClass === null
            ? SchedulingPolicy::facultyLoadTier($faculty, $projected)
            : SchedulingPolicy::LOAD_TIER_PRO_BONO;

        return [
            'faculty_id' => (int) $faculty->id,
            'faculty_name' => trim("{$faculty->first_name} {$faculty->last_name}"),
            'current_units' => $current,
            'added_units' => $projected - $current,
            'projected_units' => $projected,
            'basic_load' => $basic,
            'overload_units' => (int) ($faculty->overload_units ?? 0),
            'unit_ceiling' => $ceiling,
            'tier' => $tier,
            'tier_label' => SchedulingPolicy::loadTierLabel($tier),
            'pro_bono' => $proBonoClass !== null,
            'pro_bono_units' => $proBonoClass['units'] ?? 0,
            'pro_bono_class' => $proBonoClass,
            'retained_pro_bono_class' => $retainedProBonoClass,
            'pro_bono_confirmation_required' => $canConfirm,
            'has_confirmed_pro_bono' => $hasConfirmedProBono || $canConfirm,
            'exceeds_ceiling' => $pastCeiling,
            'refusal_reason' => $refusalReason,
        ];
    }

    /** @param array<string, mixed> $projection */
    public function markProBonoAssignment(int $semesterId, array $projection): void
    {
        $class = $projection['pro_bono_class'] ?? $projection['retained_pro_bono_class'];
        if ($class === null) {
            return;
        }

        $assignments = Schedule::query()->where('semester_id', $semesterId)->where('faculty_id', $projection['faculty_id']);
        if ($projection['pro_bono']) {
            (clone $assignments)->where('pro_bono', true)->update(['pro_bono' => false, 'pro_bono_confirmed' => false]);
        }
        $confirmed = $projection['has_confirmed_pro_bono'];
        $assignments->where('section_id', $class['section_id'])->where('course_id', $class['course_id'])
            ->where(fn ($rows) => $rows->where('pro_bono', false)->orWhere('pro_bono_confirmed', '!=', $confirmed))
            ->update(['pro_bono' => true, 'pro_bono_confirmed' => $confirmed]);
    }

    /**
     * @param  array<int, int>  $facultyIds
     */
    private function assignmentRows(?int $semesterId, array $facultyIds, bool $includeHeld = false): \Illuminate\Support\Collection
    {
        if ($facultyIds === []) {
            return collect();
        }

        return DB::table('schedules')
            ->join('courses', 'schedules.course_id', '=', 'courses.id')
            ->join('sections', 'schedules.section_id', '=', 'sections.id')
            ->when($semesterId !== null, fn ($query) => $query->where('schedules.semester_id', $semesterId))
            ->when(
                ! $includeHeld || $semesterId === null,
                fn ($query) => $query->whereIn('schedules.status', SchedulingPolicy::INSTRUCTOR_ASSIGNED_STATUSES),
            )
            ->whereNull('schedules.deleted_at')
            ->whereIn('schedules.faculty_id', $facultyIds)
            ->select([
                'schedules.id as schedule_id',
                'schedules.faculty_id',
                'schedules.section_id',
                'schedules.course_id',
                'schedules.status',
                'schedules.pro_bono',
                'schedules.pro_bono_confirmed',
                'courses.units',
                'courses.course_code',
                'courses.course_name',
                'sections.section_name',
            ])
            ->distinct()
            ->get();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $rows
     */
    private function applyRows(Faculty $faculty, \Illuminate\Support\Collection $rows): void
    {
        $assignedCourses = $rows
            ->unique('course_id')
            ->map(fn ($row) => [
                'id' => $row->course_id,
                'course_code' => $row->course_code,
                'course_name' => $row->course_name,
                'subject_code' => $row->course_code,
                'subject_name' => $row->course_name,
            ])
            ->values();

        $faculty->setAttribute('assigned_units', $this->assignedUnits($rows));
        $faculty->setAttribute('has_confirmed_pro_bono', $rows->contains('pro_bono_confirmed', true));
        $faculty->setAttribute('assigned_courses', $assignedCourses);
        $faculty->setAttribute('assigned_subjects', $assignedCourses);
        $faculty->setAttribute('assigned_classes', $rows
            ->unique('section_id')
            ->map(fn ($row) => [
                'id' => $row->section_id,
                'section_name' => $row->section_name,
            ])
            ->values());

        $faculty->setAttribute('live_schedule_count', $rows->unique('schedule_id')->count());
        $faculty->setAttribute('required_units', SchedulingPolicy::facultyRequiredUnits($faculty));
        $faculty->setAttribute('unit_ceiling', SchedulingPolicy::facultyUnitCeiling($faculty));
        $faculty->append(Faculty::AVAILABILITY_APPENDS);
    }

    private function assignedUnits(\Illuminate\Support\Collection $rows): int
    {
        return (int) $rows->unique(fn ($row) => "{$row->section_id}:{$row->course_id}")->sum('units');
    }
}
