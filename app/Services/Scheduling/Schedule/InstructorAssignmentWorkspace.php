<?php

namespace App\Services\Scheduling\Schedule;

use App\Models\Schedule;
use App\Services\Scheduling\Department\CrossDepartmentApprovalGate;
use App\Services\Scheduling\Support\SchedulingPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as ScheduleCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

final class InstructorAssignmentWorkspace
{
    public function __construct(
        private readonly ProgramCourseVisibility $visibility,
        private readonly CrossDepartmentApprovalGate $approval,
        private readonly ScheduleAuthorizationService $authorization,
    ) {}

    /** @return Builder<Schedule> */
    public function query(int $semesterId, int $departmentId, ?int $programId): Builder
    {
        return Schedule::query()->where('semester_id', $semesterId)
            ->whereIn('status', SchedulingPolicy::INSTRUCTOR_ASSIGNED_STATUSES)
            ->whereHas('course', fn ($course) => $course->where('status', 'active'))
            ->where(fn ($rows) => $rows->where('department_id', $departmentId)
                ->orWhere(fn ($delegated) => $delegated->delegatedTo($departmentId)))
            ->when($programId !== null, fn ($query) => $query->where(fn ($scoped) => $scoped
                ->whereHas('course', fn ($course) => $course->where('program_id', $programId))
                ->orWhere(fn ($local) => $local->where('department_id', $departmentId)
                    ->whereHas('section', fn ($section) => $section->where('program_id', $programId)))
                ->orWhere(fn ($handed) => $handed->handedToProgram($programId))));
    }

    /** @param Collection<int, Schedule> $rows @return Collection<int, Schedule> */
    public function visible(Request $request, Collection $rows, int $departmentId, int $semesterId): Collection
    {
        $blocked = array_fill_keys([
            ...$this->visibility->hiddenInstructorScheduleIds($request, $rows),
            ...$this->approval->unapprovedIncomingIds($rows, $departmentId, $semesterId),
        ], true);

        return $rows->reject(fn (Schedule $row): bool => isset($blocked[$row->id]))->values();
    }

    /** @param Collection<int, Schedule> $rows @return Collection<int, Schedule> */
    public function incoming(Collection $rows, int $receivingDepartmentId): Collection
    {
        (new ScheduleCollection($rows->all()))->loadMissing(['course.teachingAssignments', 'section']);

        return $rows->filter(function (Schedule $row) use ($receivingDepartmentId): bool {
            $course = SchedulingPolicy::courseForSchedule($row);
            if ($course === null || (int) ($course->teaching_department_id ?? $course->department_id) !== $receivingDepartmentId) {
                return false;
            }
            if ((int) $row->department_id !== $receivingDepartmentId) {
                return true;
            }

            $teachingProgramId = SchedulingPolicy::requiredTeachingProgramId($course);
            $offeringProgramId = $row->section?->program_id ?? $row->program_id ?? $course->program_id;

            return $teachingProgramId !== null && $teachingProgramId !== (int) $offeringProgramId;
        })->values();
    }

    /** @param Collection<int, Schedule> $rows */
    public function pendingClassCount(Collection $rows): int
    {
        return $rows->filter(fn (Schedule $row): bool => in_array($row->status, SchedulingPolicy::INSTRUCTOR_ASSIGNABLE_STATUSES, true)
            && ! $row->hasAssignedInstructor())
            ->unique(InstructorAssignmentMeetings::classKey(...))->count();
    }

    /** Booked slots for conflict previews, using the same read scope as the timetable. */
    public function facultyBookings(Request $request, int $semesterId, int $departmentId, array $facultyIds): Collection
    {
        if ($facultyIds === []) {
            return collect();
        }

        return $this->authorization->scopeReadableSchedules(Schedule::query(), $request)
            ->where('semester_id', $semesterId)
            ->whereIntegerInRaw('faculty_id', $facultyIds)
            ->where(fn ($visible) => $visible->where('department_id', '!=', $departmentId)
                ->orWhere('faculty_assignment_done', true)
                ->orWhereNot(fn ($private) => $private->delegatedAwayFromOwner()))
            ->with(['course:id,course_code', 'section:id,section_name'])
            ->latest()->orderByDesc('id')
            ->get([
                'id', 'semester_id', 'department_id', 'section_id', 'course_id', 'faculty_id',
                'day', 'start_time', 'end_time', 'preferred_pattern', 'room_id', 'status',
            ])
            ->each(fn (Schedule $row) => $row->makeHidden('split'));
    }
}
