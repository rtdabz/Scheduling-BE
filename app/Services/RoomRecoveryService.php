<?php

namespace App\Services;

use App\Models\Course;
use App\Models\Departments;
use App\Models\RoomRecoveryCase;
use App\Models\RoomRecoveryPlan;
use App\Models\Rooms;
use App\Models\Schedule;
use App\Models\SchedulingAuditLog;
use App\Models\Sections;
use App\Models\Semester;
use App\Models\User;
use App\Services\Scheduling\Domain\SchedulingSnapshot;
use App\Services\Scheduling\Engine\RuleEngine;
use App\Services\Scheduling\Engine\Rules\AttemptRecords;
use App\Services\Scheduling\Engine\Rules\DepartmentAssignmentRule;
use App\Services\Scheduling\Engine\Rules\RoomTypeRule;
use App\Services\Scheduling\Engine\Rules\RuleLookupCache;
use App\Services\Scheduling\Lock\SchedulingScopeLock;
use App\Services\Scheduling\Manual\AvailableSlotFinder;
use App\Services\Scheduling\Recommendations\PlacementGroupValidator;
use App\Services\Scheduling\Schedule\BatchConflictValidator;
use App\Services\Scheduling\Schedule\SameTimePartnerMover;
use App\Services\Scheduling\Schedule\ScheduleAuthorizationService;
use App\Services\Scheduling\ScheduleSignatories;
use App\Services\Scheduling\Support\SchedulingPolicy;
use App\Services\Scheduling\Support\SchedulingSnapshotRepository;
use App\Support\ApiCache;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class RoomRecoveryService
{
    private const ROOM_ONLY_STATUS = 'reassignment';

    private const TRANSFER_EDITABLE_STATUSES = [...Schedule::PLOTTING_EDITABLE_STATUSES, 'faculty_assignment', self::ROOM_ONLY_STATUS];

    public const WORKFLOW_APPLY = 'apply';

    public const WORKFLOW_APPROVAL = 'approval';

    /** Plan status for reassignments applied directly to draft schedules; kept out of approval history. */
    public const STATUS_APPLIED_DRAFT = 'applied_draft';

    public function __construct(
        private readonly SchedulingScopeLock $lock,
        private readonly ScheduleAuthorizationService $authorization,
        private readonly SchedulingSnapshotRepository $snapshots,
        private readonly PlacementGroupValidator $validator,
        private readonly AvailableSlotFinder $slots,
        private readonly SameTimePartnerMover $partners,
        private readonly ScheduleHistoryRecorder $history,
    ) {}

    public function close(Rooms $room, string $reason, ?int $actor): void
    {
        // Lock every existing semester, including ones with no current source-room bookings.
        $this->lock->execute(Semester::pluck('id')->map('intval')->all(), function () use ($room, $reason, $actor) {
            DB::transaction(function () use ($room, $reason, $actor) {
                $active = RoomWorkflowSemester::lockCurrent();
                $current = Rooms::whereKey($room->id)->lockForUpdate()->firstOrFail();
                abort_if(Rooms::isSharedType($current->room_type), 422, 'Only physical rooms can be closed.');
                if ($current->status !== 'available') {
                    return;
                }
                $rows = Schedule::where('room_id', $room->id)
                    ->whereIn('semester_id', Semester::query()->operational($active)->select('semesters.id'))
                    ->lockForUpdate()->get();
                $current->update(['status' => 'not available']);
                $this->recordImpact($room->id, $rows, 'room_closed', $reason, $actor);
                $moved = $this->moveOnlineUntilReassigned($rows, (int) $room->id, $reason, $actor);
                SchedulingAuditLog::create(['user_id' => $actor, 'action' => 'room_closed', 'metadata' => ['room_id' => $room->id, 'reason' => $reason,
                    'temporarily_online_schedule_ids' => $moved], 'created_at' => now()]);
            });
        });
        $this->refreshCaches();
    }

    /**
     * Face-to-face classes in a closed room meet online until a replacement room is assigned.
     * The closed room is kept on each row so these classes stay distinct from ones planned online.
     *
     * @return list<int>
     */
    private function moveOnlineUntilReassigned(Collection $rows, int $roomId, string $reason, ?int $actor): array
    {
        $rows = $rows->filter(fn (Schedule $row) => $row->mode === 'on-site')->values();
        $now = now();
        foreach ($rows->groupBy(fn ($row) => $row->semester_id.':'.$row->department_id) as $group) {
            $before = $group->map(fn (Schedule $row) => $row->getAttributes())->all();
            foreach ($group as $row) {
                $row->forceFill(['mode' => 'online', 'room_id' => null, 'displaced_room_id' => $roomId, 'displaced_at' => $now])->save();
            }
            $first = $group->first();
            $this->history->record('room_closed_online', $before, Schedule::whereIn('id', $group->pluck('id'))->orderBy('id')->get(), $actor,
                (int) $first->semester_id, (int) $first->department_id, 'room_recovery',
                'Room unavailable. Classes meet online until a replacement room is assigned.', ['room_id' => $roomId, 'reason' => $reason]);
        }

        return $rows->pluck('id')->map('intval')->all();
    }

    /** Temporarily online classes are restored as face-to-face meetings that need a room. */
    private function asFaceToFace(array $row): array
    {
        return ($row['displaced_room_id'] ?? null) !== null ? [...$row, 'mode' => 'on-site', 'room_id' => null] : $row;
    }

    /** Called within the availability/grant transaction, before assignments are cleared. */
    public function recordImpact(int $roomId, Collection $rows, string $trigger, string $reason, ?int $actor): void
    {
        foreach ($rows->groupBy(fn ($row) => $row->semester_id.':'.$row->department_id) as $group) {
            $first = $group->first();
            $case = RoomRecoveryCase::create([
                'room_id' => $roomId, 'semester_id' => $first->semester_id, 'department_id' => $first->department_id,
                'trigger' => $trigger, 'reason' => $reason, 'created_by' => $actor,
                'original_rows' => $group->map->toArray()->values()->all(),
            ]);
            DB::afterCommit(function () use ($case) {
                try {
                    app(SystemNotificationService::class)->notifyRoles(
                        ['secretary', 'program_head'], 'room_recovery', 'Room or laboratory needs attention',
                        $case->trigger === 'room_closed'
                            ? 'A room was marked unavailable. Its face-to-face classes meet online until a replacement room is assigned in Facilities > Reassign Room Schedule.'
                            : 'Room availability changed. Review affected schedules in Facilities > Reassign Room Schedule.',
                        departmentId: $case->department_id, semesterId: $case->semester_id,
                        remarks: $case->reason, metadata: ['recovery_case_id' => $case->id, 'room_id' => $case->room_id, 'semester_id' => $case->semester_id,
                            'selected_section_ids' => collect($case->original_rows)->pluck('section_id')->filter()->unique()->values()->all()],
                    );
                    $statuses = collect($case->original_rows)->pluck('status');
                    $stages = [];
                    if ($statuses->contains('submitted')) {
                        $stages[] = 'dean';
                    }
                    if ($statuses->intersect(['approved_by_dean', 'conditionally_approved'])->isNotEmpty()) {
                        $stages[] = 'vpaa';
                    }
                    if ($statuses->intersect(SchedulingPolicy::VPAA_VISIBLE_STATUSES)->isNotEmpty()) {
                        $stages = ['approved'];
                    }
                    foreach ($stages as $stage) {
                        app(SystemNotificationService::class)->notifyRoles(
                            $stage === 'approved' ? ['dean', 'vpaa'] : [$stage],
                            'schedule_attention_required', 'Room change affects reviewed schedules',
                            'Room availability changed for schedules '.($stage === 'approved' ? 'already approved by VPAA' : 'awaiting '.strtoupper($stage).' review').'. The department must resolve the affected room assignments.',
                            departmentId: $case->department_id, semesterId: $case->semester_id, remarks: $case->reason,
                            metadata: ['recovery_case_id' => $case->id, 'room_id' => $case->room_id, 'approval_stage' => $stage],
                        );
                    }
                } catch (\Throwable $e) {
                    report($e);
                }
            });
        }
    }

    /** Recovery follows room-management ownership; teaching delegation only grants general schedule reads. */
    public function readable(Request $request)
    {
        $departmentId = $this->authorization->departmentScope($request);

        return $this->authorization->scopeReadableSchedules(Schedule::query(), $request)
            ->when($departmentId !== null, fn ($query) => $query->where('schedules.department_id', $departmentId));
    }

    public function roomProblem(Schedule $row): bool
    {
        return $this->roomProblems(new EloquentCollection([$row]))[$row->id];
    }

    /** Check only room rules, using eager records and a lookup cache limited to this batch. */
    public function roomProblems(EloquentCollection $rows): array
    {
        $rows->loadMissing(['academicSemester', 'section', 'course', 'room']);
        $departments = new DepartmentAssignmentRule(new RuleLookupCache);

        return $rows->mapWithKeys(function (Schedule $row) use ($departments) {
            if ($row->isTemporarilyOnline()) {
                return [$row->id => true];
            }
            if ($row->mode !== 'on-site') {
                return [$row->id => false];
            }
            if ($row->room === null || $row->room->status !== 'available') {
                return [$row->id => true];
            }
            if ($row->course === null || $row->section === null || $row->academicSemester === null) {
                return [$row->id => false];
            }
            $records = new AttemptRecords($row->academicSemester, $row->section, $row->course, $row->room, null, $row->mode);
            $accessProblem = collect($departments->check($row->getAttributes(), $records))->contains('rule', 'room_department_alignment');
            $typeProblem = RoomTypeRule::mismatch($row->course, $row->room, $row->mode, $row->meeting_type, (int) $row->section->department_id) !== null;

            return [$row->id => $accessProblem || $typeProblem];
        })->all();
    }

    public function cases(Request $request, int $semesterId, bool $historical): array
    {
        if ($semesterId === 0) {
            return [];
        }

        $departmentId = $this->authorization->departmentScope($request);
        $cases = RoomRecoveryCase::with(['room', 'semester'])
            ->where('semester_id', $semesterId)
            ->when($departmentId !== null, fn ($query) => $query->where('department_id', $departmentId))
            ->orderByDesc('id')->get();
        $ids = $cases->flatMap(fn ($case) => array_column($case->original_rows, 'id'))->unique()->all();
        if ($ids === []) {
            return [];
        }

        $visible = $this->readable($request)->where('schedules.semester_id', $semesterId)
            ->when($historical, fn ($query) => $query->withTrashed())
            ->whereIn('schedules.id', $ids)->with(['room', 'course', 'section'])->get()->keyBy('id');
        $problems = $historical ? [] : $this->roomProblems($visible);
        $seen = [];

        return $cases->map(function ($case) use ($visible, $problems, $historical, &$seen) {
            $rows = collect($case->original_rows)->map(fn ($row) => $visible->get($row['id']))->filter();
            $meetings = $historical ? $rows : $rows->filter(fn ($row) => ! isset($seen[$row->id]) && ($problems[$row->id] ?? false));
            foreach ($meetings as $row) {
                $seen[$row->id] = true;
            }
            if ($meetings->isEmpty()) {
                return null;
            }

            return ['id' => $case->id, 'room_code' => $case->room?->room_code ?? 'Archived room',
                'reason' => $case->reason, 'trigger' => $case->trigger, 'semester_id' => $case->semester_id,
                'semester_label' => $case->semester?->academic_year.' '.$case->semester?->semester,
                'meeting_count' => $meetings->count(), 'schedule_ids' => $meetings->pluck('id')->all()];
        })->filter()->values()->all();
    }

    public function requiresRevision(Schedule $row): bool
    {
        return ! in_array($row->status, self::TRANSFER_EDITABLE_STATUSES, true);
    }

    /** Schedules not yet submitted for approval are reassigned immediately; submitted ones need Dean and VPAA approval. */
    public static function appliesWithoutApproval(Schedule|array $row): bool
    {
        return in_array(is_array($row) ? ($row['status'] ?? null) : $row->status, Schedule::PLOTTING_EDITABLE_STATUSES, true);
    }

    /** A linked group is applied immediately only when every one of its meetings is still a draft. */
    private static function groupWorkflow(iterable $rows): string
    {
        foreach ($rows as $row) {
            if (! self::appliesWithoutApproval($row)) {
                return self::WORKFLOW_APPROVAL;
            }
        }

        return self::WORKFLOW_APPLY;
    }

    public function authorizeRows(Request $request, Collection $rows, bool $reviewing = false): void
    {
        $ids = $rows->pluck('id')->map('intval')->all();
        $programWritable = $reviewing || $this->authorization->programOperationRowsWritable($request, $rows->map(fn ($row) => $row->getAttributes())->all(), (int) $rows->first()?->department_id);
        if (! $reviewing && $request->user()->hasCapability('schedule.update')
            && $this->authorization->scheduleIdsBelongToDepartment($request, $ids)
            && ! $programWritable) {
            abort(403, $request->user()->isSecretaryOrDirector()
                ? ScheduleAuthorizationService::PROGRAM_HEAD_MANAGED_MESSAGE
                : 'You cannot change these schedules.');
        }
        $canChange = $reviewing
            ? $request->user()->isVpaa() && $request->user()->hasCapability('schedule.approve_vpaa')
            : $request->user()->hasCapability('schedule.update')
                && $this->authorization->scheduleIdsBelongToDepartment($request, $ids)
                && $programWritable;
        abort_unless($canChange, 403, 'You cannot change these schedules.');
        abort_if($rows->contains(fn ($row) => $this->requiresRevision($row)), 422,
            'An affected meeting requires the existing revision workflow before reassignment.');
    }

    private function snapshot(Collection $rows, bool $preferRecentlyUpdatedDepartmentRooms = false): SchedulingSnapshot
    {
        $first = $rows->first();

        return $this->snapshots->capture((int) $first->semester_id, (int) $first->department_id,
            $rows->pluck('section_id')->unique()->sort()->values()->all(),
            $rows->pluck('course_id')->unique()->sort()->values()->all(), replacedClasses: [],
            preferRecentlyUpdatedDepartmentRooms: $preferRecentlyUpdatedDepartmentRooms);
    }

    private function withSundayClasses(SchedulingSnapshot $snapshot): SchedulingSnapshot
    {
        return SchedulingSnapshot::fromArray([
            ...$snapshot->toArray(),
            'fingerprint' => hash('sha256', $snapshot->fingerprint.'|room-transfer-sunday'),
            'department_settings' => [...$snapshot->departmentSettings, 'sunday_classes_enabled' => true],
        ]);
    }

    private function hasFlexibleSundayTransfer(Collection $groups): bool
    {
        return $groups->contains(fn ($group) => ! collect($group['before'])->contains('status', self::ROOM_ONLY_STATUS)
            && in_array('Sunday', array_column($group['after'], 'day'), true));
    }

    public function preview(Request $request, array $input): array
    {
        $targets = $this->readable($request)->whereIn('schedules.id', $input['schedule_ids'])->get();
        abort_unless($targets->count() === count($input['schedule_ids']), 404, 'Some schedules are unavailable.');
        abort_unless($targets->pluck('semester_id')->unique()->count() === 1 && $targets->pluck('department_id')->unique()->count() === 1, 422,
            'Select classes from one department and semester.');
        // Initiating a reassignment follows program ownership too: the Program Head for their program,
        // the department office for programs without one. Readable rows of other programs stay read-only.
        if (! $this->authorization->programOperationRowsWritable($request, $targets->map(fn ($row) => $row->getAttributes())->all(), (int) $targets->first()->department_id)) {
            abort(403, $request->user()->isSecretaryOrDirector()
                ? ScheduleAuthorizationService::PROGRAM_HEAD_MANAGED_MESSAGE
                : 'You cannot change these schedules.');
        }
        abort_unless((int) Semester::current()?->id === (int) $targets->first()->semester_id, 409,
            'The active semester changed. Refresh the room workspace and try again.');
        // Include complete linked meetings even when only one of them lost its room.
        $groups = [];
        foreach ($targets as $target) {
            $key = $target->split_group_id ?? 'single-'.$target->id;
            $groups[$key] = collect([$target, ...$this->partners->groupPartnersFor($target)])->sortBy('id')->values();
        }
        $all = collect($groups)->flatten(1)->unique('id')->values();
        $destinationIds = array_map('intval', $input['destination_room_ids'] ?? []);
        $fixedTimeSnapshot = $this->snapshot($all, preferRecentlyUpdatedDepartmentRooms: $destinationIds === []);
        $sourceFingerprint = $fixedTimeSnapshot->fingerprint;
        $includeSunday = (bool) ($input['allow_time_changes'] ?? false)
            && collect($groups)->contains(fn ($rows) => ! $rows->contains('status', self::ROOM_ONLY_STATUS));
        $snapshot = $includeSunday ? $this->withSundayClasses($fixedTimeSnapshot) : $fixedTimeSnapshot;
        // Linked meetings moved online by the same closure are restored together.
        $targetIds = $all->filter(fn ($row) => $targets->contains('id', $row->id) || $row->isTemporarilyOnline())->pluck('id')->all();
        $targetRooms = $all->whereIn('id', $targetIds)->pluck('room_id', 'id')->all();
        $pending = $this->pendingPlans($snapshot->semesterId)->flatMap(fn ($plan) => collect($plan->payload['groups'])->whereIn('key', $plan->selected_groups));
        $pendingIds = $pending->flatMap(fn ($group) => array_column($group['before'], 'id'))->all();
        $batchValidator = app(BatchConflictValidator::class);
        $roomTypes = array_column($snapshot->roomsById, 'room_type', 'id');
        $conflictsWithPending = $pendingIds === [] ? null
            : $batchValidator->against($pending->flatMap(fn ($group) => $group['after'])->values()->all(), $roomTypes);
        $options = [];
        $matchedRoomIds = [];
        $unresolved = [];
        // A fixed-time search can check the full room pool even when the batch contains many classes.
        $budget = $includeSunday ? 1600 : max(1600, count($snapshot->roomsById) * count($groups));
        $deadline = microtime(true) + 12;
        $candidateDeadline = $deadline - 3;
        $groupsLeft = count($groups);
        $candidateLimitReached = false;
        foreach ($groups as $key => $rows) {
            $share = max(0, intdiv($budget, max(1, $groupsLeft--)));
            $ids = $rows->pluck('id')->all();
            if (array_intersect($ids, $pendingIds) !== []) {
                $unresolved[] = ['schedule_ids' => $ids, 'reason_code' => 'pending_transfer',
                    'reason' => 'A room schedule reassignment for these schedules is already awaiting approval.'];

                continue;
            }
            try {
                $this->authorizeRows($request, $rows);
            } catch (HttpException $e) {
                $unresolved[] = ['schedule_ids' => $ids, 'reason' => $e->getMessage(),
                    'reason_code' => $e->getStatusCode() === 403 ? 'permission_denied' : 'revision_required'];

                continue;
            }
            $groupBudget = $share;
            $candidateLimit = false;
            $allowGroupTimeChanges = $includeSunday && ! $rows->contains('status', self::ROOM_ONLY_STATUS);
            $candidates = $this->candidates($rows, $allowGroupTimeChanges ? $snapshot : $fixedTimeSnapshot, $targetIds, $destinationIds, $allowGroupTimeChanges,
                $groupBudget, $candidateDeadline, $candidateLimit, conflictsWithPending: $conflictsWithPending);
            $budget -= $share - $groupBudget;
            $candidateLimitReached = $candidateLimitReached || $candidateLimit;
            if ($candidates === []) {
                $unresolved[] = ['schedule_ids' => $ids, 'reason_code' => 'no_suitable_room',
                    'reason' => $candidateLimit
                        ? 'No suitable replacement was verified within the search limit. Try selecting fewer classes.'
                        : 'No suitable replacement was found. Check room type, access, instructor availability, bookings and pending transfers.'];
            } else {
                $options[$key] = ['before' => $rows->map->toArray()->all(), 'candidates' => $candidates];
                foreach ($candidates as $candidate) {
                    foreach ($candidate as $row) {
                        if ($row['room_id'] !== null && array_key_exists($row['id'], $targetRooms) && $row['room_id'] !== $targetRooms[$row['id']]) {
                            $matchedRoomIds[$row['room_id']] = true;
                        }
                    }
                }
            }
        }
        uasort($options, fn ($a, $b) => count($a['candidates']) <=> count($b['candidates']));
        $keys = array_keys($options);
        $best = [];
        $nodes = 0;
        $search = function (int $index, array $selected) use (&$search, &$best, &$nodes, $keys, $options, $snapshot, $deadline, $batchValidator, $roomTypes): void {
            if (++$nodes > 2000 || microtime(true) > $deadline) {
                return;
            }
            if (count($selected) > count($best)) {
                $best = $selected;
            }
            if ($index >= count($keys) || count($selected) + count($keys) - $index <= count($best)) {
                return;
            }
            $key = $keys[$index];
            $conflictsWithSelected = $batchValidator->against(array_merge(...array_values($selected)), $roomTypes);
            foreach ($options[$key]['candidates'] as $candidate) {
                if ($conflictsWithSelected($candidate)) {
                    continue;
                }
                $next = [...$selected, $key => $candidate];
                if ($this->validBatch($snapshot, $next)) {
                    $search($index + 1, $next);
                    if (count($best) === count($keys)) {
                        return;
                    }
                }
            }
            $search($index + 1, $selected);
        };
        $search(0, []);
        $planGroups = [];
        foreach ($options as $key => $option) {
            if (! isset($best[$key])) {
                $unresolved[] = ['schedule_ids' => array_column($option['before'], 'id'), 'reason_code' => 'batch_conflict',
                    'reason' => 'These meetings could not be transferred together without a scheduling conflict within the search limit.'];
            } else {
                $planGroups[] = ['key' => (string) $key, 'before' => $option['before'], 'after' => $best[$key],
                    'workflow' => self::groupWorkflow($option['before'])];
            }
        }
        $roomCodes = [];
        foreach ($planGroups as $group) {
            foreach ($group['after'] as $row) {
                $roomId = $row['room_id'];
                if ($roomId !== null && isset($snapshot->roomsById[$roomId])) {
                    $roomCodes[$roomId] = $snapshot->roomsById[$roomId]['room_code'];
                }
            }
        }
        $meetings = $this->readable($request)->whereIn('schedules.id', $all->pluck('id'))->with(['course', 'section', 'room', 'displacedRoom'])->orderBy('schedules.id')->get()
            ->map(fn ($row) => ['id' => $row->id, 'course' => $row->course?->course_code ?? 'Unknown course',
                'section' => $row->section?->section_name ?? 'Unknown section', 'mode' => $row->mode,
                'room_id' => $row->room_id, 'displaced_room_id' => $row->displaced_room_id,
                'temporarily_online' => $row->isTemporarilyOnline(), 'displaced_room' => $row->displacedRoom?->room_code,
                'room' => $row->isTemporarilyOnline() ? self::temporaryOnlineLabel($row->displacedRoom?->room_code)
                    : ($row->mode === 'online' ? 'Online' : ($row->room?->room_code ?? 'Room TBA')),
                'day' => $row->day, 'start_time' => $row->start_time, 'end_time' => $row->end_time])->all();
        $plan = RoomRecoveryPlan::create(['id' => (string) Str::uuid(), 'created_by' => $request->user()->id,
            'semester_id' => $all->first()->semester_id, 'department_id' => $all->first()->department_id,
            'expires_at' => now()->addMinutes(20), 'payload' => ['version' => 1, 'source_ids' => $all->pluck('id')->all(),
                'source_hash' => $this->sourceHash($all), 'fingerprint' => $sourceFingerprint,
                'allow_day_time_changes' => (bool) ($input['allow_time_changes'] ?? false),
                'include_sunday' => $includeSunday, 'groups' => $planGroups, 'meetings' => $meetings]]);

        $matchedRooms = array_intersect_key($snapshot->roomsById, $matchedRoomIds);
        $roomMatches = array_values(array_map(fn ($room) => array_intersect_key($room, array_flip(['id', 'room_code', 'room_type', 'status'])), $matchedRooms));

        return ['plan_id' => $plan->id, 'groups' => $planGroups, 'room_codes' => $roomCodes, 'room_matches' => $roomMatches,
            'meetings' => $meetings, 'unresolved' => $unresolved, 'expires_at' => $plan->expires_at,
            'bounded_search' => true, 'search_limit_reached' => $candidateLimitReached || $budget <= 0 || $nodes > 2000 || microtime(true) > $candidateDeadline];
    }

    /** Custom day pairs describe the actual placement; named/fixed rules remain unchanged. */
    private function transferPattern(array $rows): array
    {
        $pattern = $rows[0]['preferred_pattern'] ?? null;
        if (count($rows) !== 2 || ! is_string($pattern) || preg_match(SchedulingPolicy::CUSTOM_PATTERN_REGEX, $pattern) !== 1
            || ($rows[1]['preferred_pattern'] ?? null) !== $pattern) {
            return $rows;
        }
        $days = array_column($rows, 'day');
        $previous = SchedulingPolicy::allowedDaysForPattern($pattern);
        if (count(array_unique($days)) !== 2 || array_diff($days, $previous) === []) {
            return $rows;
        }
        $updated = 'days:'.SchedulingPolicy::dayIndex($days[0]).'-'.SchedulingPolicy::dayIndex($days[1]);

        return array_map(fn ($row) => [...$row, 'preferred_pattern' => $updated], $rows);
    }

    /** Reserve candidate coverage for every available day before filling further alternatives. */
    private function slotsAcrossDays(array $slots): iterable
    {
        $days = [];
        foreach ($slots as $slot) {
            $days[$slot['day']][] = $slot;
        }
        for ($index = 0; $days !== []; $index++) {
            foreach ($days as $day => $choices) {
                if (isset($choices[$index])) {
                    yield $choices[$index];
                } else {
                    unset($days[$day]);
                }
            }
        }
    }

    private function candidates(Collection $models, SchedulingSnapshot $snapshot, array $targets, array $destinations, bool $allowTime,
        int &$budget, float $deadline, bool &$limitReached, ?Closure $passes = null, ?Closure $conflictsWithPending = null, ?int $maxResults = null): array
    {
        $original = $models->map(fn ($model) => $this->asFaceToFace($model->toArray()))->values()->all();
        $ignore = $models->pluck('id')->map('intval')->all();
        $passes ??= $this->validator->forContext($snapshot, ignoreIds: $ignore);
        if ($conflictsWithPending !== null) {
            $passes = fn ($rows) => ! $conflictsWithPending($rows) && $passes($rows);
        }
        $maxResults ??= $allowTime ? 10 : PHP_INT_MAX;
        $choices = [];
        foreach ($original as $row) {
            if (! in_array($row['id'], $targets, true) || $row['mode'] !== 'on-site') {
                $choices[] = [$row];

                continue;
            }
            $course = $snapshot->coursesById[$row['course_id']] ?? null;
            $rooms = array_values(array_filter($snapshot->roomsById, fn ($room) => is_array($course) && $room['status'] === 'available'
                && ! Rooms::isSharedType($room['room_type']) && (empty($destinations) || in_array((int) $room['id'], $destinations, true))
                && ($room['department_id'] === null || (int) $room['department_id'] === (int) $row['department_id'] || ! empty($room['grant_windows']))
                && RoomTypeRule::mismatch($course, $room, $row['mode'], $row['meeting_type'],
                    $row['department_id'], $snapshot->fieldCourseCodes) === null));
            $choices[] = array_map(fn ($room) => [...$row, 'room_id' => (int) $room['id']], $rooms);
        }
        $results = [];
        $checked = [];
        $roomOnly = $models->contains('status', self::ROOM_ONLY_STATUS);
        $consider = function (array $rows) use (&$results, &$budget, &$checked, $original, $passes, $roomOnly): void {
            $key = implode(',', array_column($rows, 'room_id'));
            if (isset($checked[$key])) {
                return;
            }
            $checked[$key] = true;
            $budget--;
            if (! $roomOnly) {
                $rows = $this->transferPattern($rows);
            }
            if ($rows !== $original && $passes($rows)) {
                $results[] = $rows;
            }
        };
        // For linked meetings, try combinations across the whole room pool before exploring each room's permutations.
        $counts = array_map('count', $choices);
        if ($maxResults === PHP_INT_MAX && count(array_filter($counts, fn ($count) => $count > 1)) > 1 && min($counts) > 0) {
            for ($offset = 0; $offset < max($counts) && $budget > 0 && microtime(true) <= $deadline; $offset++) {
                $consider(array_map(fn ($rows) => $rows[$offset % count($rows)], $choices));
            }
        }
        $walk = function (int $index, array $rows) use (&$walk, &$results, &$budget, &$limitReached, $deadline, $choices, $consider, $maxResults): void {
            if ($budget <= 0 || count($results) >= $maxResults || microtime(true) > $deadline) {
                $limitReached = true;

                return;
            }
            if ($index === count($choices)) {
                $consider($rows);

                return;
            }
            foreach ($choices[$index] as $row) {
                $walk($index + 1, [...$rows, $row]);
                if ($limitReached) {
                    break;
                }
            }
        };
        $walk(0, []);
        // Try changing the affected meeting while keeping already-valid linked partners in place.
        if ($allowTime && count($original) > 1 && count(array_filter($original,
            fn ($row) => $row['mode'] === 'on-site' && in_array($row['id'], $targets, true))) === 1) {
            foreach ($original as $index => $row) {
                if ($row['mode'] !== 'on-site' || ! in_array($row['id'], $targets, true)
                    || $budget <= 0 || count($results) >= 20 || microtime(true) > $deadline) {
                    continue;
                }
                $template = $row;
                if (preg_match(SchedulingPolicy::CUSTOM_PATTERN_REGEX, $row['preferred_pattern'] ?? '') === 1) {
                    $template['preferred_pattern'] = null;
                }
                $kept = array_map(fn ($partner) => array_diff_key($partner, ['id' => true]),
                    array_values(array_filter($original, fn ($partner) => $partner['id'] !== $row['id'])));
                $duration = SchedulingPolicy::timeToMinutes($row['end_time']) - SchedulingPolicy::timeToMinutes($row['start_time']);
                $found = $this->slots->find($snapshot, $row['section_id'], $row['course_id'], intdiv($duration, SchedulingPolicy::SLOT_MINUTES),
                    modes: ['on-site'], tentativeSchedules: $kept, ignoreScheduleIds: $ignore,
                    meetingType: $row['meeting_type'], searchFromDay: $row['day'], rowTemplate: $template,
                    allowedRoomIds: array_column($choices[$index], 'room_id'));
                foreach ($this->slotsAcrossDays($found['slots']) as $slot) {
                    if ($budget <= 0 || count($results) >= 20 || microtime(true) > $deadline) {
                        break;
                    }
                    $candidate = $original;
                    $candidate[$index] = [...$row, ...array_intersect_key($slot, array_flip(['day', 'start_time', 'end_time', 'room_id']))];
                    $candidate[$index]['start_time'] = substr($slot['start_time'], 0, 5);
                    $candidate[$index]['end_time'] = substr($slot['end_time'], 0, 5);
                    $candidate = $this->transferPattern($candidate);
                    $budget--;
                    if ($candidate !== $original && $passes($candidate)) {
                        $results[] = $candidate;
                    }
                }
            }
        }
        // Keep same-time choices first, then same-day alternatives, then other permitted days.
        if ($allowTime && count($original) > 1) {
            $days = SchedulingPolicy::teachingDays((bool) ($snapshot->departmentSettings['sunday_classes_enabled'] ?? false));
            // Same-time pairs and consecutive runs may need their whole group moved together.
            $dayShifts = collect(range(-6, 6))->filter(fn ($shift) => collect($original)->every(
                fn ($row) => in_array(SchedulingPolicy::DAYS[SchedulingPolicy::dayIndex($row['day']) + $shift] ?? null, $days, true),
            ))->sortBy(fn ($shift) => max(array_map(
                fn ($row) => SchedulingPolicy::searchDayRank(SchedulingPolicy::DAYS[SchedulingPolicy::dayIndex($row['day']) + $shift], $row['day']),
                $original,
            )))->all();
            $timeShifts = [0];
            for ($offset = SchedulingPolicy::SLOT_MINUTES; $offset <= 720; $offset += SchedulingPolicy::SLOT_MINUTES) {
                array_push($timeShifts, $offset, -$offset);
            }
            foreach ($dayShifts as $dayShift) {
                foreach ($timeShifts as $shift) {
                    if ($budget <= 0 || count($results) >= 20 || microtime(true) > $deadline) {
                        break 2;
                    }
                    if ($dayShift === 0 && $shift === 0) {
                        continue;
                    }
                    $shifted = $models->map(function ($model) use ($dayShift, $shift) {
                        $copy = clone $model;
                        $copy->day = SchedulingPolicy::DAYS[SchedulingPolicy::dayIndex($copy->day) + $dayShift];
                        $start = SchedulingPolicy::timeToMinutes($copy->start_time) + $shift;
                        $end = SchedulingPolicy::timeToMinutes($copy->end_time) + $shift;
                        if ($start < 0 || $end >= 1440) {
                            return null;
                        }
                        $copy->start_time = sprintf('%02d:%02d', intdiv($start, 60), $start % 60);
                        $copy->end_time = sprintf('%02d:%02d', intdiv($end, 60), $end % 60);

                        return $copy;
                    });
                    if ($shifted->contains(null)) {
                        continue;
                    }
                    $shiftLimit = false;
                    $results = [...$results, ...$this->candidates($shifted, $snapshot, $targets, $destinations, false,
                        $budget, $deadline, $shiftLimit, $passes, maxResults: min(10, 20 - count($results)))];
                }
            }
        }
        if ($allowTime && count($original) === 1 && $original[0]['mode'] === 'on-site' && $budget > 0 && microtime(true) < $deadline) {
            $row = $original[0];
            $duration = SchedulingPolicy::timeToMinutes($row['end_time']) - SchedulingPolicy::timeToMinutes($row['start_time']);
            $found = $this->slots->find($snapshot, $row['section_id'], $row['course_id'], intdiv($duration, SchedulingPolicy::SLOT_MINUTES),
                modes: ['on-site'], ignoreScheduleIds: $ignore, meetingType: $row['meeting_type'], searchFromDay: $row['day'], rowTemplate: $row,
                allowedRoomIds: array_column($choices[0], 'room_id'));
            foreach ($this->slotsAcrossDays($found['slots']) as $slot) {
                if ($budget <= 0 || count($results) >= 20 || microtime(true) > $deadline) {
                    break;
                }
                $budget--;
                $candidate = [...$row, ...array_intersect_key($slot, array_flip(['day', 'start_time', 'end_time', 'room_id']))];
                $candidate['start_time'] = substr($candidate['start_time'], 0, 5);
                $candidate['end_time'] = substr($candidate['end_time'], 0, 5);
                if ($candidate !== $row && $passes([$candidate])) {
                    $results[] = [$candidate];
                }
            }
        }

        return $results;
    }

    private function validBatch(SchedulingSnapshot $snapshot, array $groups): bool
    {
        $flat = array_merge(...array_values($groups ?: [[]]));
        if (app(BatchConflictValidator::class)->validate($flat) !== []) {
            return false;
        }
        $ignore = array_map('intval', array_column($flat, 'id'));
        foreach ($groups as $rows) {
            $ids = array_column($rows, 'id');
            $others = array_values(array_filter($flat, fn ($row) => ! in_array($row['id'], $ids, true)));
            if (! $this->validator->passes($snapshot, $rows, $others, $ignore)) {
                return false;
            }
        }

        return true;
    }

    private function sourceHash(Collection $rows): string
    {
        return hash('sha256', json_encode($rows->sortBy('id')->map(fn ($row) => [...$row->getAttributes(), 'split' => $row->split?->getAttributes()])->values()->all()));
    }

    private function unchangedSource(RoomRecoveryPlan $plan, string $nextStep): Collection
    {
        $source = Schedule::whereIn('id', $plan->payload['source_ids'])->get();
        abort_unless($source->count() === count($plan->payload['source_ids']) && $this->sourceHash($source) === $plan->payload['source_hash'],
            409, 'Source schedules changed. '.$nextStep);

        return $source;
    }

    /** Recheck the proposal against current bookings and rules; unrelated activity elsewhere in the semester does not invalidate it. */
    private function assertProposalCurrent(RoomRecoveryPlan $plan, Collection $groups, Collection $source, string $nextStep): void
    {
        $allowTimeChanges = (bool) ($plan->payload['allow_day_time_changes'] ?? false);
        $sourceById = $source->keyBy('id');
        foreach ($groups as $group) {
            $rows = $sourceById->only(array_column($group['before'], 'id'));
            $roomOnly = $rows->contains('status', self::ROOM_ONLY_STATUS);
            if (! $roomOnly && $allowTimeChanges) {
                continue;
            }

            $proposed = collect($group['after'])->keyBy('id');
            foreach ($rows as $row) {
                $after = $proposed->get($row->id);
                abort_unless($after && $row->day === $after['day']
                    && SchedulingPolicy::normalizeTime($row->start_time) === SchedulingPolicy::normalizeTime($after['start_time'])
                    && SchedulingPolicy::normalizeTime($row->end_time) === SchedulingPolicy::normalizeTime($after['end_time']), 422,
                    $roomOnly ? 'Classes in Reassignment must keep their scheduled day and time.'
                        : 'Day and time changes were not enabled for this transfer. Refresh recommendations with that option enabled.');
                if ($roomOnly) {
                    $mode = $row->isTemporarilyOnline() ? 'on-site' : $row->mode;
                    abort_unless($after['mode'] === $mode && ($after['preferred_pattern'] ?? null) === $row->preferred_pattern
                        && (int) ($after['faculty_id'] ?? 0) === (int) $row->faculty_id
                        && ($mode !== 'online' || $after['room_id'] === $row->room_id), 422,
                        'Classes in Reassignment can only change their physical room.');
                }
            }
        }

        $snapshot = $this->snapshot($source);
        if (($plan->payload['include_sunday'] ?? false) && $this->hasFlexibleSundayTransfer($groups)) {
            $snapshot = $this->withSundayClasses($snapshot);
        }
        abort_unless($this->validBatch($snapshot, $groups->pluck('after')->all()), 409,
            'Room availability, bookings or scheduling rules changed, so the selected transfer is no longer valid. '.$nextStep);
    }

    private function notAwaitingMessage(RoomRecoveryPlan $plan, string $stage): string
    {
        return match (true) {
            str_starts_with($plan->status, 'rejected_') => 'This transfer was rejected and cannot be approved. Create a new proposal.',
            in_array($plan->status, ['approved', 'applied'], true) => 'This transfer was already approved.',
            $plan->status === self::STATUS_APPLIED_DRAFT => 'This reassignment was applied directly to draft schedules and does not need approval.',
            $stage === 'vpaa' && $plan->status === 'pending_dean' => 'Dean approval is required before VPAA approval.',
            $stage === 'dean' && $plan->status === 'pending_vpaa' => 'Dean approval was already recorded.',
            default => 'This transfer has not been submitted for approval.',
        };
    }

    public function submit(Request $request, RoomRecoveryPlan $plan, array $selected, bool $draftOnly = false): array
    {
        // Program ownership decides who reassigns: the Program Head for their program, the office for
        // programs without one. processTransfer re-checks every row with authorizeRows.
        abort_unless($request->user()->isSecretaryOrDirector() || $request->user()->role === 'program_head', 403,
            'Only the department Secretary, Director or Program Head can submit room schedule reassignments.');
        abort_unless((int) $plan->created_by === (int) $request->user()->id, 404);

        return $this->processTransfer($request, $plan, $selected, false, $draftOnly);
    }

    public function approve(Request $request, RoomRecoveryPlan $plan): array
    {
        $stage = $this->reviewStage($request, $plan);
        if ($stage === 'dean') {
            return $this->lock->execute([(int) $plan->semester_id], function () use ($request, $plan) {
                return DB::transaction(function () use ($request, $plan) {
                    RoomWorkflowSemester::assertActive((int) $plan->semester_id);
                    $plan = RoomRecoveryPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
                    if ($plan->dean_reviewed_at && in_array($plan->status, ['pending_vpaa', 'approved', 'rejected_by_vpaa'], true)) {
                        return ['message' => 'Dean approval was already recorded.', 'status' => $plan->status, 'applied' => $plan->applied_at !== null];
                    }
                    abort_unless($plan->status === 'pending_dean', 409, $this->notAwaitingMessage($plan, 'dean'));
                    // Forward only proposals that the VPAA could still apply.
                    $groups = collect($plan->payload['groups'])->whereIn('key', $plan->selected_groups)->values();
                    $nextStep = 'Reject this request and ask for a new proposal.';
                    $this->assertProposalCurrent($plan, $groups, $this->unchangedSource($plan, $nextStep), $nextStep);
                    $plan->update(['status' => 'pending_vpaa', 'dean_reviewed_by' => $request->user()->id, 'dean_reviewed_at' => now()]);
                    $this->recordTransferSignatories($plan);
                    SchedulingAuditLog::create(['user_id' => $request->user()->id, 'semester_id' => $plan->semester_id,
                        'department_id' => $plan->department_id, 'action' => 'room_transfer_dean_approved',
                        'metadata' => ['plan_id' => $plan->id], 'created_at' => now()]);
                    $this->notifyTransfer($request, $plan, 'dean_approved');

                    return ['message' => 'Pending VPAA Approval. Existing schedules are unchanged.', 'status' => 'pending_vpaa', 'applied' => false];
                });
            });
        }

        return $this->processTransfer($request, $plan, [], true);
    }

    private function reviewStage(Request $request, RoomRecoveryPlan $plan): string
    {
        $user = $request->user();
        $stage = $user->role;
        abort_unless(in_array($stage, ['dean', 'vpaa'], true) && $user->hasCapability('schedule.approve_'.$stage), 403);
        abort_unless($stage === 'vpaa' || ($user->department_id !== null && (int) $user->department_id === (int) $plan->department_id), 403,
            'You can review room schedule reassignments only for your department.');

        return $stage;
    }

    private function processTransfer(Request $request, RoomRecoveryPlan $plan, array $selected, bool $approving, bool $draftOnly = false): array
    {
        $result = $this->lock->execute([(int) $plan->semester_id], function () use ($request, $plan, $selected, $approving, $draftOnly) {
            return DB::transaction(function () use ($request, $plan, $selected, $approving, $draftOnly) {
                RoomWorkflowSemester::assertActive((int) $plan->semester_id);
                $plan = RoomRecoveryPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
                if ($approving) {
                    if ($plan->status === 'approved') {
                        return ['message' => 'This transfer was already approved.', 'status' => 'approved', 'applied' => true];
                    }
                    abort_unless($plan->status === 'pending_vpaa' && $plan->dean_reviewed_at !== null, 409, $this->notAwaitingMessage($plan, 'vpaa'));
                    $selected = $plan->selected_groups;
                } else {
                    sort($selected);
                    if ($plan->status === self::STATUS_APPLIED_DRAFT && $plan->selected_groups === $selected) {
                        abort_if($draftOnly && ! array_key_exists('remaining_plan_id', $plan->payload), 409, 'This plan was already submitted. Refresh recommendations.');

                        return ['message' => 'These room schedule reassignments were already applied.', 'status' => self::STATUS_APPLIED_DRAFT, 'applied' => true]
                            + ($draftOnly ? ['remaining_plan_id' => $plan->payload['remaining_plan_id']] : []);
                    }
                    if ($plan->status !== 'preview') {
                        abort_unless(! $draftOnly && in_array($plan->status, ['pending_dean', 'pending_vpaa'], true) && $plan->selected_groups === $selected,
                            409, 'This plan has already been submitted or reviewed. Create a new preview to change the selection.');

                        return ['message' => 'This transfer is already awaiting approval. Existing schedules are unchanged.', 'status' => $plan->status, 'applied' => false];
                    }
                    abort_if($plan->expires_at->isPast(), 409, 'This preview expired. Refresh recommendations.');
                }
                $groups = collect($plan->payload['groups'])->whereIn('key', $selected)->values();
                abort_unless($groups->isNotEmpty() && $groups->count() === count($selected), 422, 'Choose complete groups from this plan.');
                $nextStep = $approving ? 'Reject this request and ask for a new proposal.' : 'Refresh recommendations.';
                // Lock resource facts before eager schedule reads establish a repeatable-read snapshot.
                $department = Departments::whereKey($plan->department_id)->lockForUpdate()->firstOrFail();
                $roomIds = $groups->flatMap(fn ($group) => array_merge(array_column($group['before'], 'room_id'), array_column($group['after'], 'room_id')))->filter()->unique()->sort()->values()->all();
                Rooms::whereIn('id', $roomIds)->orderBy('id')->lockForUpdate()->get();
                $ids = $groups->flatMap(fn ($group) => array_column($group['before'], 'id'))->unique()->all();
                $current = Schedule::whereIn('id', $ids)->lockForUpdate()->get();
                abort_unless($current->count() === count($ids), 409, 'Schedules changed. '.$nextStep);
                $source = $this->unchangedSource($plan, $nextStep);
                $this->authorizeRows($request, $current, reviewing: $approving);
                $this->assertProposalCurrent($plan, $groups, $source, $nextStep);
                if ($approving) {
                    $enableSunday = $this->applyGroups($request, $plan, $groups, $current, $department, 'room_recovery_applied', 'Reviewed room reassignment');
                    $plan->update(['status' => 'approved', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(),
                        'applied_at' => now(), 'applied_groups' => $selected]);
                    $this->recordTransferSignatories($plan);
                    $this->notifyTransfer($request, $plan, 'approved');

                    return ['message' => 'Room schedule reassignment approved and schedule changes applied.'
                        .($enableSunday ? ' Sunday classes were enabled automatically for your department.' : ''), 'status' => 'approved', 'applied' => true];
                }
                $this->assertNoPendingOverlap($plan, $ids, $groups->flatMap(fn ($group) => $group['after'])->values()->all());
                // Each linked group follows its schedules' current submission status; mixed selections never cross workflows.
                $byId = $current->keyBy('id');
                $byWorkflow = $groups->groupBy(fn ($group) => self::groupWorkflow(array_map(fn ($row) => $byId[$row['id']], $group['before'])));
                $direct = $byWorkflow->get(self::WORKFLOW_APPLY, collect())->values();
                $review = $byWorkflow->get(self::WORKFLOW_APPROVAL, collect())->values();
                $draftResult = [];
                if ($draftOnly) {
                    abort_unless($review->isEmpty(), 409, 'Only draft schedules can be reassigned automatically. Refresh recommendations.');
                    // A stale list can still select a draft whose room was already fixed when the preview started.
                    $problems = $this->roomProblems($current);
                    foreach ($direct as $group) {
                        $moved = collect($group['after'])->filter(fn ($row) => $row['room_id'] !== $byId[$row['id']]->room_id);
                        abort_unless($moved->isNotEmpty() && $moved->every(fn ($row) => $problems[$row['id']]),
                            409, 'A class no longer needs a replacement room. Refresh recommendations.');
                    }
                    $remaining = collect($plan->payload['groups'])->whereNotIn('key', $selected)->values();
                    $draftResult = ['remaining_plan_id' => $remaining->isEmpty() ? null : $this->splitPlan($plan, $remaining, $source)->id];
                }
                if ($review->isNotEmpty()) {
                    // Split before applying drafts so the request's source fingerprint covers only its own, still unchanged, schedules.
                    $requestPlan = $direct->isEmpty() ? $plan : $this->splitPlan($plan, $review, $current);
                    $reviewIds = $review->flatMap(fn ($group) => array_column($group['before'], 'id'))->unique()->values()->all();
                    $reviewKeys = $review->pluck('key')->sort()->values()->all();
                    $requestPlan->update(['status' => 'pending_dean', 'selected_groups' => $reviewKeys, 'submitted_at' => now()]);
                    $this->recordTransferSignatories($requestPlan);
                    SchedulingAuditLog::create(['user_id' => $request->user()->id, 'semester_id' => $plan->semester_id,
                        'department_id' => $plan->department_id, 'action' => 'room_transfer_submitted',
                        'metadata' => ['plan_id' => $requestPlan->id, 'schedule_ids' => $reviewIds], 'created_at' => now()]);
                    $this->notifyTransfer($request, $requestPlan, 'submitted');
                }
                if ($direct->isEmpty()) {
                    return ['message' => 'Pending Dean Approval. The Dean has been notified. Existing schedules are unchanged.',
                        'status' => 'pending_dean', 'applied' => false];
                }
                $directKeys = $direct->pluck('key')->sort()->values()->all();
                $enableSunday = $this->applyGroups($request, $plan, $direct, $current, $department,
                    'room_recovery_applied_draft', 'Room reassignment applied to draft schedule');
                $plan->update(['status' => self::STATUS_APPLIED_DRAFT, 'selected_groups' => $selected, 'submitted_at' => now(),
                    'applied_at' => now(), 'applied_groups' => $directKeys, 'payload' => $plan->payload + $draftResult]);
                $sunday = $enableSunday ? ' Sunday classes were enabled for your department.' : '';
                if ($review->isNotEmpty()) {
                    return ['message' => count($directKeys).' draft '.Str::plural('class', count($directKeys)).' reassigned. '
                        .$review->count().' submitted '.Str::plural('class', $review->count()).' sent for Dean approval; those schedules stay unchanged until VPAA approval.'.$sunday,
                        'status' => 'mixed', 'applied' => true, 'applied_count' => count($directKeys), 'pending_count' => $review->count()];
                }

                return ['message' => 'Room schedule reassignment applied to the draft schedule.'.$sunday,
                    'status' => self::STATUS_APPLIED_DRAFT, 'applied' => true] + $draftResult;
            });
        });
        $this->refreshCaches();

        return $result;
    }

    /** Pending requests do not book rooms, so new changes must not touch their schedules or claim the same room, section or instructor time. */
    private function assertNoPendingOverlap(RoomRecoveryPlan $plan, array $ids, array $proposed): void
    {
        foreach ($this->pendingPlans((int) $plan->semester_id) as $other) {
            $otherGroups = collect($other->payload['groups'])->whereIn('key', $other->selected_groups);
            $otherIds = $otherGroups->flatMap(fn ($group) => array_column($group['before'], 'id'))->all();
            abort_if(array_intersect($ids, $otherIds) !== [], 409, 'A room schedule reassignment for these schedules is already awaiting approval.');
            $claimed = $otherGroups->flatMap(fn ($group) => $group['after'])->values()->all();
            abort_if(app(BatchConflictValidator::class)->validate([...$proposed, ...$claimed]) !== [], 409,
                'Another room schedule reassignment awaiting approval already proposes a conflicting room or time. Refresh recommendations.');
        }
    }

    private function pendingPlans(int $semesterId): Collection
    {
        return RoomRecoveryPlan::where('semester_id', $semesterId)->whereIn('status', ['pending_dean', 'pending_vpaa'])
            ->get(['payload', 'selected_groups']);
    }

    /** Carve the submitted groups of a mixed selection into their own approval request. */
    private function splitPlan(RoomRecoveryPlan $plan, Collection $groups, Collection $current): RoomRecoveryPlan
    {
        $ids = $groups->flatMap(fn ($group) => array_column($group['before'], 'id'))->map('intval')->unique()->sort()->values()->all();
        $payload = $plan->payload;

        return RoomRecoveryPlan::create(['id' => (string) Str::uuid(), 'created_by' => $plan->created_by,
            'semester_id' => $plan->semester_id, 'department_id' => $plan->department_id, 'expires_at' => $plan->expires_at,
            'payload' => [...$payload, 'source_ids' => $ids, 'source_hash' => $this->sourceHash($current->whereIn('id', $ids)),
                'groups' => $groups->all(), 'meetings' => array_values(array_filter($payload['meetings'] ?? [], fn ($row) => in_array((int) $row['id'], $ids, true))),
                'split_from' => $plan->id]]);
    }

    /** Write the groups' proposed placements, revalidate the persisted result and record history; any violation rolls back the batch. */
    private function applyGroups(Request $request, RoomRecoveryPlan $plan, Collection $groups, Collection $current, Departments $department, string $action, string $note): bool
    {
        $ids = $groups->flatMap(fn ($group) => array_column($group['before'], 'id'))->unique()->values()->all();
        $enableSunday = ($plan->payload['include_sunday'] ?? false) && ! $department->sunday_classes_enabled
            && $this->hasFlexibleSundayTransfer($groups);
        if ($enableSunday) {
            // Keep the confirmed timetable valid in every existing scheduling validator.
            $department->forceFill(['sunday_classes_enabled' => true])->save();
        }
        $rows = $current->whereIn('id', $ids);
        $before = $rows->map->toArray()->values()->all();
        $byId = $rows->keyBy('id');
        foreach ($groups as $group) {
            $roomOnly = $byId->only(array_column($group['before'], 'id'))->contains('status', self::ROOM_ONLY_STATUS);
            $fields = $roomOnly ? ['room_id', 'mode'] : ['room_id', 'mode', 'day', 'start_time', 'end_time', 'preferred_pattern'];
            foreach ($group['after'] as $row) {
                $model = $byId[$row['id']];
                $model->fill(array_intersect_key($row, array_flip($fields)));
                if ($model->isDirty()) {
                    $model->save();
                }
            }
        }
        // Validate the final persisted state as well; any violation rolls back the entire batch.
        foreach (Schedule::whereIn('id', $ids)->get() as $row) {
            $violations = (new RuleEngine)->validate([...$row->toArray(), 'ignore_schedule_id' => (int) $row->id]);
            if ($violations !== []) {
                throw ValidationException::withMessages(['plan' => array_column($violations, 'message')]);
            }
        }
        $after = Schedule::whereIn('id', $ids)->get();
        $this->history->record($action, $before, $after, $request->user()->id,
            $plan->semester_id, $plan->department_id, 'room_recovery', $note, ['plan_id' => $plan->id]);
        SchedulingAuditLog::create(['user_id' => $request->user()->id, 'semester_id' => $plan->semester_id, 'department_id' => $plan->department_id,
            'action' => $action, 'metadata' => ['plan_id' => $plan->id, 'schedule_ids' => $ids,
                'sunday_classes_enabled_automatically' => $enableSunday], 'created_at' => now()]);

        return $enableSunday;
    }

    public function reject(Request $request, RoomRecoveryPlan $plan, string $reason): array
    {
        $stage = $this->reviewStage($request, $plan);

        return $this->lock->execute([(int) $plan->semester_id], function () use ($request, $plan, $reason, $stage) {
            return DB::transaction(function () use ($request, $plan, $reason, $stage) {
                RoomWorkflowSemester::assertActive((int) $plan->semester_id);
                $plan = RoomRecoveryPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
                $rejected = 'rejected_by_'.$stage;
                if ($plan->status === $rejected) {
                    return ['message' => 'This transfer was already rejected.', 'status' => $rejected, 'applied' => false];
                }
                abort_unless($plan->status === 'pending_'.$stage && ($stage === 'dean' || $plan->dean_reviewed_at !== null),
                    409, 'This transfer is not awaiting your approval.');
                $plan->update(['status' => $rejected, 'reviewed_by' => $request->user()->id,
                    'reviewed_at' => now(), 'rejection_reason' => $reason,
                    ...($stage === 'dean' ? ['dean_reviewed_by' => $request->user()->id, 'dean_reviewed_at' => now()] : [])]);
                $this->recordTransferSignatories($plan);
                SchedulingAuditLog::create(['user_id' => $request->user()->id, 'semester_id' => $plan->semester_id,
                    'department_id' => $plan->department_id, 'action' => 'room_transfer_rejected',
                    'metadata' => ['plan_id' => $plan->id, 'reason' => $reason, 'stage' => $stage], 'created_at' => now()]);
                $this->notifyTransfer($request, $plan, 'rejected');

                return ['message' => 'Room schedule reassignment rejected. Existing schedules are unchanged.', 'status' => $rejected, 'applied' => false];
            });
        });
    }

    private function notifyTransfer(Request $request, RoomRecoveryPlan $plan, string $action): void
    {
        $notifications = app(SystemNotificationService::class);
        $reference = substr($plan->id, 0, 8);
        $metadata = ['plan_id' => $plan->id, 'semester_id' => $plan->semester_id, 'event_id' => (string) Str::uuid(),
            'selected_section_ids' => collect($plan->payload['groups'] ?? [])
                ->flatMap(fn (array $group): array => [...($group['before'] ?? []), ...($group['after'] ?? [])])
                ->pluck('section_id')->filter()->unique()->values()->all()];
        // Persist the in-app notification with the decision; realtime delivery is flushed after the request.
        if (in_array($action, ['submitted', 'dean_approved'], true)) {
            $approver = $action === 'submitted' ? 'Dean' : 'VPAA';
            $notifications->notifyRoles([$action === 'submitted' ? 'dean' : 'vpaa'], 'room_transfer_'.$action, 'Room schedule reassignment pending '.$approver.' approval',
                "Room schedule reassignment {$reference} requires {$approver} approval. Review the proposed changes in Schedule Approval.",
                actor: $request->user(), departmentId: $plan->department_id, semesterId: $plan->semester_id, metadata: $metadata);
        } else {
            $reviewer = $request->user()->isVpaa() ? 'VPAA' : 'Dean';
            // The office tracks department outcomes; Program Heads can open only their own requests.
            $roles = User::withDepartmentOffice($reviewer === 'VPAA' ? ['secretary', 'dean'] : ['secretary']);
            $recipients = User::query()->where('department_id', $plan->department_id)
                ->where(fn ($query) => $query->whereIn('role', $roles)
                    ->orWhere(fn ($creator) => $creator->whereKey($plan->created_by)->where('role', 'program_head')))->get();
            $notifications->createForUsers($recipients, 'room_transfer_'.$action,
                'Room schedule reassignment '.$action, "Room schedule reassignment {$reference} was {$action} by the {$reviewer}. "
                    .($action === 'approved' ? 'Schedule changes have been applied.' : 'Existing schedules are unchanged.'),
                actor: $request->user(), departmentId: $plan->department_id, semesterId: $plan->semester_id,
                remarks: $plan->rejection_reason, metadata: $metadata);
        }
    }

    private function transferSignatories(RoomRecoveryPlan $plan): array
    {
        $sections = collect($plan->payload['groups'] ?? [])->flatMap(fn ($group) => array_column($group['after'], 'section_id'))->unique()->values()->all();
        $block = app(ScheduleSignatories::class)->initial((int) $plan->department_id, (int) $plan->semester_id, $sections);
        $creator = $plan->actor_snapshots['created_by'] ?? null;
        $block['prepared'] = [['program_id' => null, 'user_id' => $plan->created_by, 'name' => $creator['name'] ?? 'Not recorded',
            'title' => $creator ? AdministrativeRoleSlots::roleLabel($creator['role']) : 'Schedule preparer',
            'role' => $creator['role'] ?? null]];
        foreach (['reviewed' => ['dean_reviewed_by', 'dean_reviewed_at', 'Dean'],
            'recommended' => ['reviewed_by', 'reviewed_at', 'Vice-President for Academic Affairs']] as $slot => [$column, $time, $title]) {
            if ($plan->{$time} === null || ($slot === 'recommended' && ! in_array($plan->status, ['approved', 'rejected_by_vpaa'], true))) {
                continue;
            }
            $actor = $plan->actor_snapshots[$column] ?? null;
            $block[$slot] = ['user_id' => $plan->{$column}, 'name' => $actor['name'] ?? 'Not recorded', 'title' => $title,
                'role' => $actor['role'] ?? null, 'acted_at' => $plan->{$time}->toISOString(), 'action_actor' => $actor];
        }
        $block['frozen'] = ! in_array($plan->status, ['pending_dean', 'pending_vpaa'], true);
        if ($plan->status === 'approved') {
            $block['approved']['acted_at'] = $plan->reviewed_at?->toISOString();
            $block['approved']['action_kind'] = 'document_signatory';
            $block['approved']['action_actor'] = $plan->actor_snapshots['reviewed_by'] ?? null;
        }

        return $block;
    }

    private function recordTransferSignatories(RoomRecoveryPlan $plan): void
    {
        $snapshots = $plan->actor_snapshots ?? [];
        $snapshots['signatories'] = $this->transferSignatories($plan);
        $plan->forceFill(['actor_snapshots' => $snapshots])->save();
    }

    public function transfers(Request $request, ?int $semesterId, ?string $planId = null): array
    {
        $user = $request->user();
        if ($semesterId === 0 || (! $user->isVpaa() && $user->department_id === null)) {
            return [];
        }
        $plans = RoomRecoveryPlan::with(['creator', 'department', 'semester'])
            ->whereIn('status', ['pending_dean', 'pending_vpaa', 'approved', 'applied', 'rejected_by_dean', 'rejected_by_vpaa'])
            ->when($user->isVpaa(), fn ($query) => $query->whereNotIn('status', ['pending_dean', 'rejected_by_dean']))
            ->when(! $user->isVpaa(), fn ($query) => $query->where('department_id', $user->department_id))
            ->when($user->role === 'program_head', fn ($query) => $query->where('created_by', $user->id))
            ->when($semesterId !== null, fn ($query) => $query->where('semester_id', $semesterId))
            ->when($planId !== null, fn ($query) => $query->whereKey($planId))
            ->orderByDesc('submitted_at')->get();
        $proposed = $plans->flatMap(fn ($plan) => collect($plan->payload['groups'])->flatMap(fn ($group) => $group['after']));
        $rooms = Rooms::whereIn('id', $proposed->pluck('room_id')->filter()->unique())->pluck('room_code', 'id');
        $courses = Course::whereIn('id', $proposed->pluck('course_id')->unique())
            ->get(['id', 'course_code', 'course_name', 'lecture_hours', 'lab_hours', 'units', 'course_category'])->keyBy('id');
        $sections = Sections::with('program:id,code,name,major')->whereIn('id', $proposed->pluck('section_id')->unique())
            ->get(['id', 'section_name', 'year_level', 'semester', 'department_id', 'program_id', 'semester_id', 'status'])->keyBy('id');
        $signatories = User::query()->where('is_active', true)
            ->where(fn ($query) => $query
                ->where(fn ($scope) => $scope->whereIn('department_id', $plans->pluck('department_id')->unique())
                    ->whereIn('role', [...User::DEPARTMENT_OFFICE_ROLES, 'program_head', 'dean']))
                ->orWhere('role', 'vpaa'))
            ->latest()->get(['id', 'name', 'role', 'department_id', 'program_id']);
        // Requests print as complete section timetables, like Schedule Approval, including linked online sessions.
        $timetables = Schedule::with(['course:id,course_code,course_name,lecture_hours,lab_hours,units,course_category', 'room:id,room_code'])
            ->whereIn('section_id', $sections->keys())->whereIn('semester_id', $plans->pluck('semester_id')->unique())
            ->orderBy('id')->get()->groupBy('section_id');

        return $plans->map(function ($plan) use ($rooms, $courses, $sections, $signatories, $timetables) {
            // Transfers applied before the approval workflow recorded only their applied groups.
            $groups = collect($plan->payload['groups'])->whereIn('key', $plan->selected_groups ?? $plan->applied_groups ?? []);
            $meetings = collect($plan->payload['meetings'] ?? [])->keyBy('id');
            $changes = $groups->flatMap(function ($group) use ($meetings, $rooms, $courses, $sections) {
                $before = collect($group['before'])->keyBy('id');

                // Linked online sessions stay listed beside the meeting they belong to.
                return collect($group['after'])->map(function ($row) use ($before, $meetings, $rooms, $courses, $sections) {
                    $original = $before[$row['id']];
                    $meeting = $meetings->get($row['id']);
                    $placement = fn ($value, $room) => ['room' => $room, 'day' => $value['day'],
                        'start_time' => $value['start_time'], 'end_time' => $value['end_time']];
                    $proposedRoom = $row['mode'] === 'online' ? 'Online' : ($rooms[$row['room_id']] ?? 'Room TBA');

                    return ['schedule_id' => $row['id'], 'mode' => $row['mode'], 'temporarily_online' => (bool) ($meeting['temporarily_online'] ?? false),
                        'course' => $meeting['course'] ?? 'Unknown course',
                        'section' => $meeting['section'] ?? 'Unknown section',
                        'before' => $placement($original, $meeting['room'] ?? 'Room TBA'),
                        'after' => $placement($row, $proposedRoom),
                        'preview_schedule' => [...array_intersect_key($row, array_flip(['id', 'semester_id', 'section_id', 'course_id',
                            'department_id', 'room_id', 'day', 'start_time', 'end_time', 'mode', 'status', 'is_hybrid', 'meeting_type', 'meeting_index'])),
                            'course' => $courses->get($row['course_id']), 'section' => $sections->get($row['section_id']),
                            'room' => $row['mode'] === 'online' ? null : ['room_code' => $proposedRoom]]];
                });
            })->values()->all();
            $proposals = $groups->flatMap(fn ($group) => $group['after'])->keyBy('id');
            $previewSchedules = $proposals->pluck('section_id')->unique()
                ->flatMap(fn ($sectionId) => $timetables->get($sectionId, collect()))->where('semester_id', $plan->semester_id)
                ->map(function (Schedule $row) use ($proposals, $rooms, $sections) {
                    $proposal = $proposals->get($row->id);
                    $roomId = $proposal['room_id'] ?? $row->room_id;
                    $roomCode = $proposal ? ($rooms[$roomId] ?? null) : $row->room?->room_code;
                    $mode = $proposal['mode'] ?? $row->mode;

                    return [...$row->only(['id', 'semester_id', 'section_id', 'course_id', 'department_id', 'room_id', 'day', 'start_time', 'end_time',
                        'mode', 'status', 'is_hybrid', 'split_group_id', 'meeting_type', 'meeting_index']),
                        ...($proposal ? array_intersect_key($proposal, array_flip(['room_id', 'mode', 'day', 'start_time', 'end_time'])) : []),
                        'course' => $row->course, 'section' => $sections->get($row->section_id),
                        'room' => $roomId === null || $mode === 'online' ? null : ['room_code' => $roomCode ?? 'Room TBA']];
                })->values()->all();

            return ['id' => $plan->id, 'status' => $plan->status, 'department_id' => $plan->department_id, 'department' => $plan->department?->department_name,
                'semester_id' => $plan->semester_id, 'semester_label' => $plan->semester?->academic_year.' '.$plan->semester?->semester,
                'preview_semester' => $plan->semester?->only(['id', 'academic_year', 'semester', 'is_active']),
                'preview_department' => $plan->department?->only(['id', 'department_name', 'department_code', 'logo']),
                'preview_users' => $signatories->filter(fn ($official) => $official->role === 'vpaa'
                    || (int) $official->department_id === (int) $plan->department_id)->values()->all(),
                'signatories' => in_array($plan->status, ['pending_dean', 'pending_vpaa'], true) ? $this->transferSignatories($plan) : ($plan->actor_snapshots['signatories'] ?? null),
                'submitted_by' => $plan->actor_snapshots['created_by']['name'] ?? 'Submitter unavailable', 'submitted_at' => ($plan->submitted_at ?? $plan->applied_at)?->toISOString(),
                'dean_reviewed_at' => $plan->dean_reviewed_at?->toISOString(),
                'reviewed_at' => $plan->reviewed_at?->toISOString(), 'rejection_reason' => $plan->rejection_reason,
                'schedule_ids' => $groups->flatMap(fn ($group) => array_column($group['before'], 'id'))->unique()->values()->all(),
                'enables_sunday' => in_array($plan->status, ['pending_dean', 'pending_vpaa'], true) && ($plan->payload['include_sunday'] ?? false)
                    && ! $plan->department?->sunday_classes_enabled && $this->hasFlexibleSundayTransfer($groups),
                'changes' => $changes, 'preview_schedules' => $previewSchedules];
        })->all();
    }

    public static function temporaryOnlineLabel(?string $roomCode): string
    {
        return 'Online (temporary'.($roomCode ? ', '.$roomCode.' unavailable' : '').')';
    }

    public function refreshCaches(): void
    {
        try {
            ApiCache::forgetGroups(['rooms.index', 'departments.index', 'initial.data', 'schedules.index', 'instructor_assignments.index', 'faculty.index']);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
