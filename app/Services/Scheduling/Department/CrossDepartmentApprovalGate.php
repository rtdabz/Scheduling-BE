<?php

namespace App\Services\Scheduling\Department;

use App\Models\CourseTeachingAssignment;
use App\Models\Schedule;
use App\Models\ScheduleSubmission;
use App\Models\Sections;
use App\Models\Semester;
use App\Models\User;
use App\Services\Scheduling\Support\SchedulingPolicy;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;

/**
 * Course Assignment (handing a course to another college to teach) opens only
 * after final VPAA approval: for a Program Head, of their own program's
 * timetable, and for the department office, of the whole department timetable.
 */
class CrossDepartmentApprovalGate
{
    public const MESSAGE = 'Course Assignment opens after final VPAA approval of the timetable for the active semester.';

    public const ERROR_CODE = 'cross_department_awaiting_vpaa_approval';

    public const INCOMING_MESSAGE = 'This handoff will be available for instructor assignment after the offering timetable receives final VPAA approval.';

    public function __construct(private readonly DepartmentScheduleStatusDeriver $statusDeriver) {}

    /**
     * @param  list<string>  $sectionStatuses  Derived per-section statuses.
     */
    public function allowsSectionStatuses(array $sectionStatuses): bool
    {
        return $sectionStatuses === []
            || $this->statusDeriver->derive($sectionStatuses) === 'approved';
    }

    /**
     * Whether the department has a fully approved timetable in the given
     * semester (the active one when omitted). Room borrowing uses this.
     */
    public function isOpen(int $departmentId, ?int $semesterId = null): bool
    {
        $semesterId ??= Semester::current()?->id;

        return $semesterId !== null && $this->hasApprovedTimetable($this->activeSections($departmentId, $semesterId));
    }

    /** @param iterable<Sections> $sections Active sections of the current term with their meetings loaded. */
    public function hasApprovedTimetable(iterable $sections): bool
    {
        $sections = collect($sections);

        return $sections->isNotEmpty()
            && $sections->every(fn (Sections $section): bool => $section->schedules->isNotEmpty()
                && $section->schedules->every(fn (Schedule $row): bool => in_array($row->status, SchedulingPolicy::INSTRUCTOR_ASSIGNED_STATUSES, true)));
    }

    /**
     * Whether Course Assignment is open for this user. A Program Head submits only their
     * own program's sections, so their gate opens once the VPAA approves *their program's*
     * active sections — a sibling program still in Draft or review no longer holds it shut.
     * A program with no active sections this semester has nothing of its own to approve and
     * falls back to the department-wide rule. Every other role keeps the department-wide rule.
     */
    public function isOpenFor(?User $user, ?int $semesterId = null): bool
    {
        $departmentId = (int) ($user?->department_id ?? 0);
        $semesterId ??= Semester::query()->where('is_active', true)->value('id');
        if ($departmentId === 0 || $semesterId === null) {
            return false;
        }

        $programId = $user->role === 'program_head' && $user->program_id !== null ? (int) $user->program_id : null;

        return $this->hasApprovedTimetable($this->sourceSections($departmentId, $semesterId, $programId));
    }

    /** @return Collection<int, Sections> */
    private function sourceSections(int $departmentId, int $semesterId, ?int $programId): Collection
    {
        if ($programId !== null) {
            $programSections = $this->activeSections($departmentId, $semesterId, $programId);
            if ($programSections->isNotEmpty()) {
                return $programSections;
            }
        }

        return $this->activeSections($departmentId, $semesterId);
    }

    private function sectionStatus(Sections $section): string
    {
        return $this->statusDeriver->derive($section->schedules->pluck('status')->all());
    }

    /** @return Collection<int, Sections> */
    private function activeSections(int $departmentId, int $semesterId, ?int $programId = null): Collection
    {
        return Sections::query()
            ->with(['schedules' => fn ($query) => $query->select('id', 'section_id', 'status')->where('semester_id', $semesterId)])
            ->where('department_id', $departmentId)
            ->when($programId !== null, fn ($q) => $q->where('program_id', $programId))
            ->where('status', 'active')
            ->where('semester_id', $semesterId)
            ->get(['id']);
    }

    /**
     * The department was VPAA-approved this semester but no longer is: it recalled some or
     * all sections (or added new ones) and awaits VPAA approval again. Room borrowing treats
     * that college as updating its schedules.
     */
    public function isAwaitingReapproval(int $departmentId, ?int $semesterId = null): bool
    {
        $semesterId ??= Semester::query()->where('is_active', true)->value('id');
        if ($semesterId === null || $this->isOpen($departmentId, (int) $semesterId)) {
            return false;
        }

        return ScheduleSubmission::query()
            ->where('department_id', $departmentId)
            ->where('semester_id', $semesterId)
            ->whereNotNull('vpaa_reviewed_at')
            ->exists();
    }

    /**
     * Of the given departments, those awaiting VPAA re-approval.
     *
     * @param  iterable<int|string>  $departmentIds
     * @return list<int>
     */
    public function awaitingReapproval(iterable $departmentIds, int $semesterId): array
    {
        return collect($departmentIds)
            ->map(static fn (int|string $id): int => (int) $id)
            ->unique()
            ->filter(fn (int $id): bool => $this->isAwaitingReapproval($id, $semesterId))
            ->values()
            ->all();
    }

    /**
     * Foreign classes in the recorded source program follow that program's approval. Shared
     * offerings outside the recorded source and legacy handoffs with no source program keep the
     * college gate. Foreign section-level handoffs follow the section's offering program.
     *
     * @param  iterable<Schedule>  $schedules
     * @return list<int>
     */
    public function unapprovedIncomingIds(iterable $schedules, int $receivingDepartmentId, int $semesterId): array
    {
        $rows = new Collection(collect($schedules)
            ->reject(fn (Schedule $row): bool => (int) $row->department_id === $receivingDepartmentId)->all());
        if ($rows->isEmpty()) {
            return [];
        }

        $assignments = CourseTeachingAssignment::query()->where('semester_id', $semesterId)
            ->where('teaching_department_id', $receivingDepartmentId)
            ->whereIn('course_id', $rows->pluck('course_id')->unique()->all())
            ->get(['course_id', 'teaching_source_program_id'])->keyBy('course_id');
        $rows->loadMissing('section');

        $approval = [];
        $unapproved = [];
        foreach ($rows as $row) {
            $departmentId = (int) $row->department_id;
            $offeringProgramId = (int) ($row->section?->program_id ?? $row->program_id);
            if ($row->delegation_returned_from_department_id !== null) {
                if ((int) $row->section_teaching_department_id !== $receivingDepartmentId) {
                    continue;
                }
                $sourceProgramId = $offeringProgramId ?: null;
            } else {
                $assignment = $assignments->get($row->course_id);
                if ($assignment === null) {
                    continue;
                }
                $sourceProgramId = $offeringProgramId > 0 && (int) $assignment->teaching_source_program_id === $offeringProgramId
                    ? $offeringProgramId : null;
            }

            $scope = $departmentId.':'.$sourceProgramId;
            $approval[$scope] ??= $this->allowsSectionStatuses(
                $this->sourceSections($departmentId, $semesterId, $sourceProgramId)->map($this->sectionStatus(...))->all(),
            );
            if (! $approval[$scope]) {
                $unapproved[] = (int) $row->id;
            }
        }

        return $unapproved;
    }

    /** @param  iterable<Schedule>  $schedules */
    public function incomingRefusal(iterable $schedules, int $receivingDepartmentId, int $semesterId): ?JsonResponse
    {
        return $this->unapprovedIncomingIds($schedules, $receivingDepartmentId, $semesterId) === [] ? null : response()->json([
            'message' => self::INCOMING_MESSAGE,
            'error_code' => self::ERROR_CODE,
        ], 422);
    }

    /**
     * Refusal for a Course Assignment write by this user, or null when the
     * write may proceed. Scoped like {@see isOpenFor()}.
     */
    public function refusal(?User $user): ?JsonResponse
    {
        if ($this->isOpenFor($user)) {
            return null;
        }

        return response()->json([
            'message' => self::MESSAGE,
            'error_code' => self::ERROR_CODE,
        ], 422);
    }
}
