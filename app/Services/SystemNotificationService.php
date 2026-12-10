<?php

namespace App\Services;

use App\Jobs\DeliverSystemNotifications;
use App\Models\Course;
use App\Models\Departments;
use App\Models\Program;
use App\Models\Schedule;
use App\Models\Semester;
use App\Models\SystemNotification;
use App\Models\User;
use App\Services\Scheduling\Schedule\InstructorAssignmentMeetings;
use App\Services\Scheduling\Support\SchedulingPolicy;
use Illuminate\Database\Eloquent\Collection as ScheduleCollection;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use LogicException;

class SystemNotificationService
{
    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<int, string>  $roles
     * @param  list<int>|null  $programIds
     */
    public function notifyRoles(
        array $roles,
        string $type,
        string $title,
        string $message,
        ?User $actor = null,
        ?int $departmentId = null,
        ?int $semesterId = null,
        ?string $remarks = null,
        array $metadata = [],
        ?array $programIds = null,
    ): void {
        $metadata = $this->roleMetadata($roles, $type, $departmentId, $metadata, $programIds);
        $users = $this->usersForRoles($roles, $departmentId, $metadata['program_ids']);
        $this->createForUsers($users, $type, $title, $message, $actor, $departmentId, $semesterId, $remarks, $metadata);
    }

    /** Persist the delivery job in the same transaction as the workflow decision. */
    public function queueDecisionNotice(
        array $roles,
        string $type,
        string $title,
        string $message,
        User $actor,
        int $departmentId,
        int $semesterId,
        ?string $remarks,
        array $metadata,
    ): void {
        $queue = Queue::connection('database');
        if (! $queue instanceof DatabaseQueue || $queue->getDatabase() !== DB::connection() || DB::transactionLevel() === 0) {
            throw new LogicException('Schedule decisions and their notification jobs must use the same database transaction.');
        }

        $metadata = $this->roleMetadata($roles, $type, $departmentId, $metadata, null);
        $users = $this->usersForRoles($roles, $departmentId, $metadata['program_ids']);
        $queue->push((new DeliverSystemNotifications([[
            'user_ids' => $users->modelKeys(),
            'type' => $type,
            'title' => $title,
            'message' => $message,
            'actor_id' => (int) $actor->id,
            'department_id' => $departmentId,
            'semester_id' => $semesterId,
            'remarks' => $remarks,
            'metadata' => $metadata,
        ]]))->beforeCommit());
    }

    private function roleMetadata(array $roles, string $type, ?int $departmentId, array $metadata, ?array $programIds): array
    {
        $metadata['audience_roles'] = User::withDepartmentOffice($roles);
        $metadata['event_id'] ??= (string) Str::uuid();

        return SystemNotificationAudience::metadata($type, $departmentId, $metadata, $programIds);
    }

    /**
     * @param  Collection<int, User>  $users
     * @param  array<string, mixed>  $metadata
     */
    public function createForUsers(
        Collection $users,
        string $type,
        string $title,
        string $message,
        ?User $actor = null,
        ?int $departmentId = null,
        ?int $semesterId = null,
        ?string $remarks = null,
        array $metadata = [],
    ): void {
        $metadata = SystemNotificationAudience::metadata($type, $departmentId, $metadata);
        // Re-read recipients at delivery time: a queued user may have moved or lost access.
        User::query()->whereKey($users->pluck('id')->unique())->where('is_active', true)->get()->each(function (User $user) use (
            $type,
            $title,
            $message,
            $actor,
            $departmentId,
            $semesterId,
            $remarks,
            $metadata,
        ): void {
            if (! SystemNotificationAudience::allows($user, $type, $departmentId, $metadata)) {
                return;
            }

            $recipientMetadata = [...$metadata, 'recipient_role' => $user->role,
                'recipient_program_id' => $user->role === 'program_head' ? (int) $user->program_id : null];
            if (! isset($metadata['event_id'])) {
                $duplicate = SystemNotification::query()
                    ->where('user_id', $user->id)
                    ->where('type', $type)
                    ->where('message', $message)
                    ->where('department_id', $departmentId)
                    ->where('semester_id', $semesterId)
                    ->where('actor_id', $actor?->id)
                    ->where('remarks', $remarks)
                    ->where('created_at', '>=', now()->subMinutes(2))->get(['metadata'])
                    ->contains(fn (SystemNotification $notice): bool => Arr::except($notice->metadata ?? [], ['_actor', '_actor_type', '_references', '_queued_actor']) == Arr::except($recipientMetadata, ['_actor', '_actor_type', '_references', '_queued_actor']));
                if ($duplicate) {
                    return;
                }
            }

            $attributes = [
                'user_id' => $user->id,
                'event_id' => $metadata['event_id'] ?? null,
                'actor_id' => $actor?->id,
                'department_id' => $departmentId,
                'semester_id' => $semesterId,
                'type' => $type,
                'title' => $title,
                'message' => $message,
                'remarks' => $remarks,
                'metadata' => $recipientMetadata,
            ];
            if (isset($metadata['event_id'])) {
                // The unique key also handles two workers delivering the same event concurrently.
                SystemNotification::firstOrCreate(['user_id' => $user->id, 'event_id' => $metadata['event_id']], $attributes);
            } else {
                SystemNotification::create($attributes);
            }
        });
    }

    /**
     * @param  array<int, string>  $roles
     * @param  list<int>|null  $programIds
     * @return Collection<int, User>
     */
    private function usersForRoles(array $roles, ?int $departmentId = null, ?array $programIds = null): Collection
    {
        // A department is run by a Secretary or a Director; both receive the office's notices.
        $roles = User::withDepartmentOffice($roles);

        return User::query()
            ->where('is_active', true)
            ->whereIn('role', $roles)
            ->when($departmentId !== null, function ($query) use ($roles, $departmentId) {
                $hasInstitutionRole = in_array('vpaa', $roles, true);
                $query->where(function ($roleQuery) use ($departmentId, $hasInstitutionRole) {
                    $roleQuery->where('department_id', $departmentId);

                    if ($hasInstitutionRole) {
                        $roleQuery->orWhere('role', 'vpaa');
                    }
                });
            })
            ->when($programIds !== null, fn ($query) => $query->where(fn ($programQuery) => $programQuery
                ->where('role', '!=', 'program_head')
                ->orWhereIn('program_id', $programIds)))
            ->get();
    }

    public function departmentWorkflowMessage(
        string $action,
        Departments $department,
        ?Semester $semester,
        ?User $actor,
        int $updatedCount,
        ?string $remarks = null,
    ): string {
        $actorName = $actor?->name ?? 'System';
        $semesterText = $semester?->semester ? strtoupper($semester->semester).' semester' : 'active semester';
        $academicYear = $semester?->academic_year ? " AY {$semester->academic_year}" : '';
        $count = "{$updatedCount} schedule".($updatedCount === 1 ? '' : 's');

        $message = "{$actorName} {$action} {$department->department_name} for {$semesterText}{$academicYear}. {$count} updated.";

        if ($remarks) {
            $message .= " Remarks: {$remarks}";
        }

        return $message;
    }

    public function notifyInstructorAssignmentProgress(Schedule $schedule, User $actor, ?array $scheduleIds = null): void
    {
        $schedule->loadMissing(['course', 'section', 'academicSemester']);

        $courseDepartmentId = (int) ($schedule->department_id ?? $schedule->course?->department_id ?? 0);
        if ($courseDepartmentId === 0) {
            return;
        }

        $semesterId = (int) $schedule->semester_id;
        $programId = $this->offeringProgramId($schedule);

        $query = Schedule::query()
            ->where('semester_id', $semesterId)
            ->whereIn('status', SchedulingPolicy::INSTRUCTOR_ASSIGNED_STATUSES)
            ->where('department_id', $courseDepartmentId)
            ->when($programId !== null, fn ($query) => $query->whereHas('section', fn ($section) => $section->where('program_id', $programId)));

        $total = (clone $query)->count();
        $unassigned = (clone $query)->doesntHave('activeFaculty')->count();

        $department = Departments::find($courseDepartmentId);
        if (! $department) {
            return;
        }

        $semester = $schedule->academicSemester;
        $assignmentType = $schedule->faculty_id === null ? 'instructor_assignment_released' : 'instructor_assigned';

        $this->notifyRoles(
            ['secretary', 'program_head'],
            $assignmentType,
            'Instructor assignment updated',
            $this->departmentWorkflowMessage(
                $schedule->faculty_id === null ? 'released instructor assignments in' : 'assigned instructors in',
                $department,
                $semester,
                $actor,
                count($scheduleIds ?? [$schedule->id]),
            ),
            $actor,
            $courseDepartmentId,
            $semesterId,
            null,
            [
                'schedule_id' => $schedule->id,
                'schedule_ids' => $scheduleIds ?? [$schedule->id],
                'course_id' => $schedule->course_id,
                'faculty_id' => $schedule->faculty_id,
                'assigned_count' => max(0, $total - $unassigned),
                'total_count' => $total,
                'program_id' => $programId,
            ],
        );

        // Per class: a section reassigned on its own notifies its own teaching department.
        $effective = SchedulingPolicy::courseForSchedule($schedule);
        $teachingDepartmentId = (int) ($effective?->teaching_department_id ?? 0);
        if ($teachingDepartmentId !== 0 && $teachingDepartmentId !== $courseDepartmentId) {
            $this->notifyRoles(
                ['secretary', 'program_head'], $assignmentType, 'Cross-department instructor assignment updated',
                $actor->name.' '.($schedule->faculty_id === null ? 'released' : 'updated').' instructor assignments for '
                    .($schedule->course?->course_code ?? 'a course')." offered by {$department->department_name}.",
                actor: $actor, departmentId: $teachingDepartmentId, semesterId: $semesterId,
                metadata: ['schedule_ids' => $scheduleIds ?? [$schedule->id], 'course_id' => $schedule->course_id,
                    'source_department_id' => $courseDepartmentId,
                    'program_ids' => $effective->teaching_program_id === null ? null : [(int) $effective->teaching_program_id]],
            );
        }

        if ($total > 0 && $unassigned === 0 && ! $this->isTeachingHandoff($schedule, $effective)) {
            $this->notifyRoles(
                ['secretary', 'program_head'],
                'instructor_assignment_completed',
                'Instructor assignment completed',
                $this->departmentWorkflowMessage(
                    'completed instructor assignments for',
                    $department,
                    $semester,
                    $actor,
                    $total,
                ),
                $actor,
                $courseDepartmentId,
                $semesterId,
                null,
                [
                    'assigned_count' => $total,
                    'total_count' => $total,
                    'program_id' => $programId,
                ],
            );
        }
    }

    private function offeringProgramId(Schedule $row): ?int
    {
        $programId = $row->section?->program_id ?? $row->program_id;

        return $programId === null ? null : (int) $programId;
    }

    private function isTeachingHandoff(Schedule $row, ?Course $effective): bool
    {
        return $effective?->teaching_department_id !== null
            && ((int) $effective->teaching_department_id !== (int) $row->department_id
                || ($effective->teaching_program_id !== null
                    && (int) $effective->teaching_program_id !== $this->offeringProgramId($row)));
    }

    /**
     * Group newly completed handoffs by the offering and receiving scopes that the class uses.
     *
     * @param  ScheduleCollection<int, Schedule>  $completed
     */
    public function notifyCrossDepartmentCompletion(ScheduleCollection $completed, User $actor): void
    {
        $completed->loadMissing(['course.teachingAssignments', 'section']);
        $handoffs = $completed->toBase()->map(function (Schedule $row): ?array {
            $effective = SchedulingPolicy::courseForSchedule($row);
            if (! $this->isTeachingHandoff($row, $effective)) {
                return null;
            }

            return [
                'row' => $row,
                'source_program_id' => $this->offeringProgramId($row),
                'receiving_department_id' => (int) $effective->teaching_department_id,
                'receiving_program_id' => $effective->teaching_program_id === null ? null : (int) $effective->teaching_program_id,
            ];
        })->filter();
        if ($handoffs->isEmpty()) {
            return;
        }

        // A class may contain independent groups. Wait until every editable meeting is done.
        $rows = $handoffs->pluck('row');
        $unfinished = Schedule::query()
            ->whereIn('semester_id', $rows->pluck('semester_id')->unique())
            ->whereIn('section_id', $rows->pluck('section_id')->unique())
            ->whereIn('course_id', $rows->pluck('course_id')->unique())
            ->whereIn('status', SchedulingPolicy::INSTRUCTOR_ASSIGNABLE_STATUSES)
            ->where(fn ($pending) => $pending->where('faculty_assignment_done', false)
                ->orWhereNull('faculty_assignment_done')->orWhereDoesntHave('activeFaculty'))
            ->distinct()->get(['semester_id', 'department_id', 'section_id', 'course_id'])
            ->map(InstructorAssignmentMeetings::classKey(...))->flip();
        $groups = $handoffs->reject(fn (array $handoff): bool => $unfinished->has(InstructorAssignmentMeetings::classKey($handoff['row'])))
            ->groupBy(fn (array $handoff): string => implode(':', [
                $handoff['row']->semester_id, $handoff['row']->department_id, $handoff['source_program_id'],
                $handoff['receiving_department_id'], $handoff['receiving_program_id'],
            ]));

        foreach ($groups as $group) {
            $scope = $group->first();
            $rows = $group->pluck('row');
            $classCount = $rows->unique(InstructorAssignmentMeetings::classKey(...))->count();
            $sourceDepartmentId = (int) $scope['row']->department_id;
            $receivingDepartmentId = $scope['receiving_department_id'];
            $receivingProgramId = $scope['receiving_program_id'];
            $receiving = ($receivingProgramId === null ? null : Program::find($receivingProgramId)?->shortLabel())
                ?? Departments::find($receivingDepartmentId)?->department_name ?? 'The receiving department';
            $classLabel = $classCount === 1 ? '1 class' : "{$classCount} classes";
            $this->notifyRoles(
                ['secretary', 'program_head'],
                'cross_department_instructor_assignments_completed',
                'Cross-department assignments completed',
                "{$receiving} completed instructor assignments for {$classLabel}.",
                actor: $actor,
                departmentId: $sourceDepartmentId,
                semesterId: (int) $scope['row']->semester_id,
                metadata: [
                    'schedule_ids' => $rows->pluck('id')->map('intval')->values()->all(),
                    'course_ids' => $rows->pluck('course_id')->map('intval')->unique()->values()->all(),
                    'class_count' => $classCount,
                    'source_department_id' => $sourceDepartmentId,
                    'source_program_id' => $scope['source_program_id'],
                    'receiving_department_id' => $receivingDepartmentId,
                    'receiving_program_id' => $receivingProgramId,
                ],
                programIds: $scope['source_program_id'] === null ? [] : [$scope['source_program_id']],
            );
        }
    }

    /**
     * @param  Collection<int, Schedule>  $releasedRows
     */
    public function notifyCrossDepartmentInstructorsReleased(Collection $releasedRows, User $actor, string $action): void
    {
        $releasedRows
            ->groupBy(static function (Schedule $row): string {
                $teaching = SchedulingPolicy::courseForSchedule($row);

                return $teaching?->teaching_department_id.'|'.($teaching?->teaching_program_id ?? '');
            })
            ->each(function ($rows) use ($actor, $action): void {
                $first = $rows->first();
                // The class's own teaching assignment: course-level, or section-level once returned.
                $teaching = SchedulingPolicy::courseForSchedule($first);
                $classes = $rows
                    ->unique(static fn (Schedule $row): string => $row->section_id.':'.$row->course_id)
                    ->map(static fn (Schedule $row): string => trim(($row->course?->course_code ?? 'Course').' ('.($row->section?->section_name ?? 'section').')'))
                    ->values();
                $owner = $first->course?->department?->department_name ?? 'The owning department';
                $label = $classes->take(5)->implode(', ').($classes->count() > 5 ? ' and '.($classes->count() - 5).' more' : '');
                $message = "{$owner} {$action} its schedule, so your instructor assignment"
                    .($classes->count() === 1 ? ' was' : 's were')
                    ." released for {$label}. Assign them again once the new schedule is approved.";
                $this->notifyRoles(
                    ['secretary', 'program_head'],
                    'cross_department_instructors_released',
                    'Cross-department instructors released',
                    $message,
                    $actor,
                    (int) $teaching->teaching_department_id,
                    (int) $first->semester_id ?: null,
                    null,
                    [
                        'program_ids' => $teaching->teaching_program_id === null ? null : [(int) $teaching->teaching_program_id],
                        'schedule_ids' => $rows->pluck('id')->map('intval')->values()->all(),
                        'course_ids' => $rows->pluck('course_id')->map('intval')->unique()->values()->all(),
                        'source_department_id' => (int) $first->department_id,
                    ],
                    $teaching->teaching_program_id === null ? null : [(int) $teaching->teaching_program_id],
                );
            });
    }
}
