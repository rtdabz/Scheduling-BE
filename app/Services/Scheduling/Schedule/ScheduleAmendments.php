<?php

namespace App\Services\Scheduling\Schedule;

use App\Exceptions\ScheduleConflictException;
use App\Models\Course;
use App\Models\Curriculum;
use App\Models\Rooms;
use App\Models\Schedule;
use App\Models\ScheduleAmendment;
use App\Models\ScheduleSubmission;
use App\Models\SchedulingAuditLog;
use App\Models\Sections;
use App\Models\User;
use App\Services\ScheduleHistoryRecorder;
use App\Services\Scheduling\Engine\RuleEngine;
use App\Services\Scheduling\History\ApprovedScheduleHistory;
use App\Services\Scheduling\Lock\SchedulingScopeLock;
use App\Services\Scheduling\Recommendations\SessionAlternativePolicy;
use App\Services\Scheduling\ScheduleSignatories;
use App\Services\Scheduling\Submission\ScheduleDescriptors;
use App\Services\Scheduling\Support\SchedulingPolicy;
use App\Services\SystemNotificationService;
use App\Support\ActorIdentity;
use App\Support\ApiCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ScheduleAmendments
{
    public const MEETING_FORMATS = ['regular', 'split', 'hybrid_split', 'integrated', 'field', 'consecutive'];

    public function __construct(
        private readonly SchedulingScopeLock $lock,
        private readonly ScheduleAuthorizationService $authorization,
        private readonly BatchConflictValidator $batchConflicts,
        private readonly BatchConflictMessages $conflictMessages,
        private readonly ScheduleHistoryRecorder $history,
        private readonly ScheduleSignatories $signatories,
        private readonly SystemNotificationService $notifications,
    ) {}

    public function approvedSubmission(Sections $section): ?ScheduleSubmission
    {
        $submissionId = ScheduleSubmission::claimingSections((int) $section->semester_id, [$section->id])
            ->where('submission.department_id', $section->department_id)
            ->where(fn ($scope) => $scope->where('submission.status', 'approved')
                ->orWhere(fn ($partial) => $partial->where('submission.status', 'partially_withdrawn')
                    ->whereNotNull('submission.vpaa_reviewed_at')))
            ->latest('submission.revision_number')->value('submission.id');

        return $submissionId === null ? null : ScheduleSubmission::find($submissionId);
    }

    public function eligibleCourses(Sections $section): Builder
    {
        return $this->curriculumCourses($section)->whereNotIn('id', Schedule::query()
            ->where('section_id', $section->id)->where('semester_id', $section->semester_id)->select('course_id'));
    }

    public function cohortCourses(Sections $section): Builder
    {
        $missingSections = $this->cohortQuery($section)->select('sections.id')
            ->whereDoesntHave('schedules', fn (Builder $rows) => $rows->whereColumn('schedules.course_id', 'courses.id')
                ->where('semester_id', $section->semester_id));

        return $this->curriculumCourses($section)->whereExists($missingSections->toBase());
    }

    private function curriculumCourses(Sections $section): Builder
    {
        $period = match ($section->semester) {
            '1st' => 1,
            '2nd' => 2,
            'summer' => 3,
            default => 0,
        };
        $catalog = DB::table('curriculum_course')
            ->where('curriculum_id', $section->curriculum_id)
            ->where('year_level', $section->year_level)
            ->where('semester', $period)
            ->select('course_id');
        $excluded = app(ProgramCourseVisibility::class)->excludedCourseIdsForProgram(
            $section->program_id === null ? null : (int) $section->program_id, (int) $section->semester_id,
        );

        return Course::query()->whereIn('id', $catalog)
            ->whereNotIn('id', $excluded)->where('status', 'active');
    }

    public function cohortQuery(Sections $anchor): Builder
    {
        return Sections::query()->where([
            'status' => 'active',
            'department_id' => $anchor->department_id,
            'program_id' => $anchor->program_id,
            'curriculum_id' => $anchor->curriculum_id,
            'semester_id' => $anchor->semester_id,
            'semester' => $anchor->semester,
            'year_level' => $anchor->year_level,
        ]);
    }

    public function affectedSections(Sections $anchor, int $courseId, bool $lock = false): Collection
    {
        return $this->cohortQuery($anchor)->whereDoesntHave('schedules', fn (Builder $rows) => $rows->where('course_id', $courseId)
            ->where('semester_id', $anchor->semester_id))
            ->orderBy('id')->when($lock, fn (Builder $sections) => $sections->lockForUpdate())->get();
    }

    public function hasPendingAddition(Collection $sections, int $courseId): bool
    {
        return ScheduleAmendment::query()->includingSections($sections->pluck('id')->all())->where('course_id', $courseId)
            ->whereIn('status', ScheduleAmendment::PENDING)->exists();
    }

    public function submit(Request $request, Sections $section, array $input): ScheduleAmendment
    {
        return $this->lock->execute([(int) $section->semester_id], fn () => DB::transaction(function () use ($request, $section, $input) {
            SchedulePlottingSemester::ensureTarget((int) $section->semester_id, SchedulePlottingSemester::lock($request));
            $section = Sections::query()->lockForUpdate()->findOrFail($section->id);
            abort_unless($section->status === 'active'
                && $this->authorization->payloadBelongsToDepartment($request, (int) $section->department_id)
                && $this->authorization->programIsWritable($request, $section->program_id), 403);
            abort_unless(User::query()->where('role', 'dean')->where('department_id', $section->department_id)
                ->where('is_active', true)->exists(), 422, 'Assign a Department Dean before submitting a Schedule Addition.');
            $course = $this->eligibleCourse($section, (int) $input['course_id'], lock: true, cohort: isset($input['section_placements']));
            $sections = $this->affectedSections($section, (int) $course->id, lock: true);
            abort_if($this->hasPendingAddition($sections, (int) $course->id), 409, 'An affected section already has this Course Addition awaiting review.');
            $placements = collect($input['section_placements'] ?? [[
                'section_id' => $section->id,
                'meetings' => $input['meetings'],
                'meeting_format' => $input['meeting_format'] ?? null,
            ]])->keyBy('section_id');
            abort_unless($sections->pluck('id')->all() === $placements->keys()->sort()->values()->all(),
                409, 'The request must cover every affected section. Refresh the placements.');
            $rows = [];
            $proposals = $sections->mapWithKeys(function (Sections $affected) use ($course, $placements, &$rows): array {
                $original = $this->approvedSubmission($affected);
                abort_if($original === null, 409, "{$affected->section_name} needs a recorded VPAA approval before this request can be submitted.");
                $placement = $placements->get($affected->id);
                $meetings = $this->normalizeMeetings($placement['meetings'], $placement['meeting_format'] ?? null);
                $rows = [...$rows, ...$this->validateMeetings($affected, $course, $meetings, checkRules: false)];

                return [$affected->id => [
                    'section_id' => $affected->id,
                    'original_submission_id' => $original->id,
                    'meetings' => $meetings,
                    'course_snapshot' => $this->courseSnapshot($affected, $course),
                ]];
            });
            $this->validateRows($rows);
            $now = now();
            $actor = $request->user();
            $signatories = $this->signatories->initial((int) $section->department_id, (int) $section->semester_id, [], $now);
            $signatories['prepared'] = [[
                'program_id' => $section->program_id,
                'user_id' => $actor->id,
                'name' => $actor->name,
                'title' => match ($actor->role) {
                    'program_head' => ScheduleSignatories::PREPARED_TITLE,
                    'secretary' => 'Program Head/Secretary',
                    'director' => 'Department Director',
                    default => 'Schedule preparer',
                },
                'role' => $actor->role,
                'creator_identity' => ActorIdentity::snapshot($actor),
                'provenance' => 'recorded_creator',
            ]];
            $amendment = ScheduleAmendment::create([
                ...($proposals->get($section->id) ?? $proposals->first()),
                'semester_id' => $section->semester_id,
                'department_id' => $section->department_id,
                'course_id' => $course->id,
                'status' => 'pending_dean',
                'reason' => $input['reason'],
                'submitted_by' => $actor->id,
                'submitted_at' => $now,
                'signatories' => $signatories,
            ]);
            $amendment->sectionProposals()->createMany($proposals->values()->all());
            $amendment->load('sectionProposals.section');
            $this->recordDecision($amendment, $actor, 'schedule_amendment_submitted', ['dean']);

            return $amendment;
        }));
    }

    public function review(Request $request, ScheduleAmendment $target, string $stage, array $input): ScheduleAmendment
    {
        $actor = $request->user();
        abort_unless($actor->role === $stage && ($stage === 'vpaa' || (int) $actor->department_id === (int) $target->department_id), 403);

        return $this->lock->execute([(int) $target->semester_id], fn () => DB::transaction(function () use ($request, $target, $stage, $input) {
            SchedulePlottingSemester::ensureTarget((int) $target->semester_id, SchedulePlottingSemester::lock($request));
            $amendment = ScheduleAmendment::query()->with('sectionProposals.section')->lockForUpdate()->findOrFail($target->id);
            if ($amendment->status !== 'pending_'.$stage
                || (isset($input['review_token']) && ! hash_equals($this->reviewToken($amendment), $input['review_token']))) {
                throw new HttpResponseException(response()->json([
                    'message' => 'This Schedule Addition changed or has already been reviewed. Refresh the queue.',
                    'error_code' => 'submission_stage_changed',
                ], 409));
            }

            $actor = $request->user();
            $now = now();
            $approved = $input['decision'] === 'approve';
            $change = [
                'status' => $approved ? ($stage === 'dean' ? 'pending_vpaa' : 'approved') : 'rejected_by_'.$stage,
                $stage.'_reviewed_at' => $now,
                $stage.'_reviewed_by' => $actor->id,
                'decision_notes' => $input['notes'] ?? null,
            ];

            if ($approved) {
                $rows = $this->validateReviewedAddition($amendment, lock: true);
                $final = $stage === 'vpaa';
                $change['signatories'] = $this->signatories->stamp($amendment, $final ? ['recommended', 'approved'] : ['reviewed'], $actor, $final, $now);

                if ($final) {
                    $previouslyReady = $this->notifications->staffableTeachingHandoffs((int) $amendment->department_id, (int) $amendment->semester_id);
                    $published = collect($rows)->map(function (array $row) use ($amendment): Schedule {
                        $schedule = new Schedule([...$row, 'status' => 'faculty_assignment']);
                        $schedule->schedule_amendment_id = $amendment->id;
                        $schedule->created_by = $amendment->submitted_by;
                        $schedule->save();

                        return $schedule;
                    });
                    $version = $this->history->record(ApprovedScheduleHistory::VPAA_APPROVED, [], $published, $actor->id,
                        (int) $amendment->semester_id, (int) $amendment->department_id, 'schedule_amendment', $amendment->reason,
                        $this->approvalReferences($amendment),
                        app(ScheduleDescriptors::class)->for($published),
                        signatories: $change['signatories']);
                    $change['history_version_id'] = $version->id;
                    $this->notifications->queueReadyTeachingHandoffs($amendment->department, (int) $amendment->semester_id, $actor, $previouslyReady);
                    DB::afterCommit(fn () => ApiCache::forgetGroups(['initial.data', 'faculty.index', 'instructor_assignments.index']));
                }
            }
            $amendment->update($change);
            $roles = $approved && $stage === 'dean' ? ['vpaa'] : ['secretary', 'program_head'];
            $this->recordDecision($amendment, $actor, 'schedule_amendment_'.$change['status'], $roles);

            return $amendment;
        }));
    }

    public function reviewToken(ScheduleAmendment $amendment): string
    {
        $snapshot = $amendment->getRawOriginal();
        if ($amendment->sectionProposals->isNotEmpty()) {
            $snapshot['sections'] = $amendment->sectionProposals->map->getRawOriginal()->all();
        }

        return hash_hmac('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function validateReviewedAddition(ScheduleAmendment $amendment, bool $lock = false): array
    {
        $proposals = $amendment->proposals();
        $sections = Sections::query()->whereKey($proposals->pluck('section_id')->all())->orderBy('id')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->get()->keyBy('id');
        if ($amendment->sectionProposals->isNotEmpty()) {
            $anchor = $sections->get($amendment->section_id);
            abort_unless($anchor && $this->affectedSections($anchor, (int) $amendment->course_id, $lock)->pluck('id')->all()
                === $proposals->pluck('section_id')->all(), 409, 'The affected section scope changed. Return this request and submit a new Schedule Addition.');
        }
        $rows = [];
        foreach ($proposals as $proposal) {
            $section = $sections->get($proposal->section_id);
            abort_unless($section && $section->status === 'active'
                && (int) $section->semester_id === (int) $amendment->semester_id
                && (int) $section->department_id === (int) $amendment->department_id
                && (int) $this->approvedSubmission($section)?->id === (int) $proposal->original_submission_id,
                409, 'An original approved timetable changed. Return this request and submit a new Schedule Addition.');
            $course = $this->eligibleCourse($section, (int) $amendment->course_id, $lock);
            abort_unless($this->courseSnapshot($section, $course) == $proposal->course_snapshot, 409,
                "{$section->section_name} has a different course or curriculum placement. Return this request and submit a new Schedule Addition.");
            $rows = [...$rows, ...$this->validateMeetings($section, $course, $proposal->meetings, checkRules: false)];
        }
        $this->validateRows($rows);

        return $rows;
    }

    private function eligibleCourse(Sections $section, int $courseId, bool $lock, bool $cohort = false): Course
    {
        $curriculum = Curriculum::query()->where('status', 'active')
            ->when($lock, fn ($query) => $query->lockForUpdate())->find($section->curriculum_id);
        abort_if($curriculum === null, 422, 'The section needs an active curriculum.');
        $courses = $cohort ? $this->cohortCourses($section) : $this->eligibleCourses($section);
        $course = $courses->when($lock, fn ($query) => $query->lockForUpdate())->find($courseId);
        abort_if($course === null, 409, 'The course must be an unscheduled, active course in this section’s curriculum and term.');
        $this->ensureCourseCanBePlotted($section, $course);

        return $course;
    }

    public function ensureCourseCanBePlotted(Sections $section, Course $course): void
    {
        $delegationRefusal = app(DelegatedCourseSchedules::class)->refusal((int) $course->id, (int) $section->department_id,
            (int) $section->semester_id, $section->program_id === null ? null : (int) $section->program_id);
        abort_if($delegationRefusal !== null, 422, $delegationRefusal);
    }

    private function courseSnapshot(Sections $section, Course $course): array
    {
        $placement = DB::table('curriculum_course')->where('curriculum_id', $section->curriculum_id)
            ->where('course_id', $course->id)->first();

        return [
            ...$course->only(ApprovedCourseProtection::ACADEMIC_FIELDS),
            ...$course->forSemester((int) $section->semester_id)->only(['teaching_department_id', 'teaching_program_id']),
            'curriculum_id' => (int) $section->curriculum_id,
            'program_id_at_submission' => (int) $section->program_id,
            'placement' => collect((array) $placement)->only(Curriculum::PLACEMENT_COLUMNS)->all(),
        ];
    }

    public function courseConfiguration(Sections $section, Course $course): array
    {
        $departmentId = (int) $section->department_id;
        $placed = SchedulingPolicy::placedCourse($course, (int) $section->curriculum_id);
        $total = SchedulingPolicy::courseDurationMinutes($placed);
        $roomType = SchedulingPolicy::effectiveRoomType($placed, $departmentId);
        $formats = [];
        $meeting = static fn (int $minutes, string $roomType, array $modes, ?string $type = null): array => [
            'minutes' => $minutes,
            'room_type' => $roomType,
            'modes' => $modes,
            'meeting_type' => $type,
        ];

        $run = $this->consecutiveRule($section, $course);
        if ($run !== null) {
            $count = (int) $run['day_count'];
            $slots = SchedulingPolicy::consecutiveMeetingSlots($placed, $count);
            $modes = match (true) {
                $roomType === 'field' => ['field'],
                SchedulingPolicy::allowsOnlineRoomFallback($placed, $departmentId) => ['on-site', 'online'],
                default => ['on-site'],
            };

            return [
                'required_minutes' => $total * $count,
                'meeting_formats' => $slots === null ? [] : ['consecutive' => array_fill(0, $count, $meeting(
                    $slots * SchedulingPolicy::SLOT_MINUTES, $roomType, $modes,
                ))],
            ];
        }
        if ($total > 0 && $roomType !== 'field') {
            $allowsOnline = SchedulingPolicy::allowsOnlineRoomFallback($placed, $departmentId);
            $modes = $allowsOnline ? ['on-site', 'online'] : ['on-site'];
            $formats['regular'] = [$meeting($total, $roomType, $modes)];
            if ($roomType === 'lecture' && $total % (2 * SchedulingPolicy::SLOT_MINUTES) === 0
                && SchedulingPolicy::balancedSplitEligible($placed, SchedulingPolicy::balancedSplitSettings($section->department))) {
                $half = $meeting(intdiv($total, 2), 'lecture', $modes, 'lecture');
                $formats['split'] = [$half, $half];
            }
            if ($allowsOnline && SchedulingPolicy::hybridSplitEligible($placed)) {
                $formats['hybrid_split'] = array_map(static fn (array $component): array => $meeting(
                    $component['duration_slots'] * SchedulingPolicy::SLOT_MINUTES, 'lecture', $component['modes'], $component['meeting_type'],
                ), SessionAlternativePolicy::hybridSplitMeetings());
            }
            if (SchedulingPolicy::hasLectureAndLaboratoryComponents($placed, $departmentId)) {
                $formats['integrated'] = [
                    $meeting(SchedulingPolicy::componentMinutes($placed, 'lecture'), 'lecture', ['on-site', 'online'], 'lecture'),
                    $meeting(SchedulingPolicy::componentMinutes($placed, 'laboratory'), 'laboratory', ['on-site'], 'laboratory'),
                ];
            }
        }
        if ($total > 0 && SchedulingPolicy::isFieldSchedulingEligible($placed)) {
            $formats['field'] = [$meeting($total, 'field', ['field'])];
        }

        return ['required_minutes' => $total, 'meeting_formats' => $formats];
    }

    public function deliveryPlans(string $format, array $plan): array
    {
        if ($format === 'hybrid_split') {
            return ['hybrid' => $plan];
        }
        if ($format === 'integrated') {
            return [
                'on-site' => [[...$plan[0], 'modes' => ['on-site']], $plan[1]],
                'hybrid' => [[...$plan[0], 'modes' => ['online']], $plan[1]],
            ];
        }

        $plans = [];
        foreach ($plan[0]['modes'] as $mode) {
            $plans[$mode] = array_map(static fn (array $meeting): array => [...$meeting, 'modes' => [$mode]], $plan);
        }

        return $plans;
    }

    private function consecutiveRule(Sections $section, Course $course): ?array
    {
        return SchedulingPolicy::consecutiveDayRuleMap((int) $section->department_id, (int) $section->id, [(int) $course->id])[$course->id] ?? null;
    }

    public function validateProposal(Sections $section, Course $course, array $meetings, ?string $format): array
    {
        $normalized = $this->normalizeMeetings($meetings, $format);
        $this->validateMeetings($section, $course, $normalized);

        return $normalized;
    }

    private function normalizeMeetings(array $meetings, ?string $format): array
    {
        $group = count($meetings) > 1 || isset($meetings[0]['meeting_type']) ? (string) Str::uuid() : null;
        $roomNames = Rooms::query()->whereKey(array_filter(array_column($meetings, 'room_id')))->pluck('room_code', 'id');
        $pattern = $format === 'consecutive' ? SchedulingPolicy::consecutivePattern(count($meetings)) : null;
        if (in_array($format, ['split', 'hybrid_split'], true)) {
            $days = array_column($meetings, 'day');
            sort($days);
            foreach (SchedulingPolicy::FIXED_MEETING_PATTERNS as $key => $pair) {
                sort($pair);
                if ($days === $pair) {
                    $pattern = $key;
                    break;
                }
            }
        }

        return array_map(static fn (array $meeting, int $index): array => [
            ...$meeting,
            ...($format === null ? [] : ['meeting_format' => $format]),
            ...(in_array($format, ['hybrid_split', 'integrated'], true)
                ? ['is_hybrid' => $format === 'hybrid_split' || $meetings[0]['mode'] === 'online'] : []),
            ...($pattern === null ? [] : ['preferred_pattern' => $pattern]),
            'room_id' => $meeting['mode'] === 'online' ? null : ($meeting['room_id'] ?? null),
            'room_name' => $meeting['mode'] === 'online' ? null : $roomNames[$meeting['room_id'] ?? 0] ?? null,
            'split_group_id' => $group,
            'meeting_index' => $group === null ? null : $index + 1,
        ], $meetings, array_keys($meetings));
    }

    private function validateMeetings(Sections $section, Course $course, array $meetings, bool $checkRules = true): array
    {
        $rows = array_map(fn (array $meeting): array => [
            ...Arr::except($meeting, ['room_name', 'meeting_format']),
            'section_id' => (int) $section->id,
            'course_id' => (int) $course->id,
            'semester_id' => (int) $section->semester_id,
            'department_id' => (int) $section->department_id,
            'program_id' => $section->program_id,
            'curriculum_id' => $section->curriculum_id,
        ], $meetings);
        $placed = SchedulingPolicy::placedCourse($course, (int) $section->curriculum_id);
        $duration = static fn (array $row): int => SchedulingPolicy::timeToMinutes($row['end_time']) - SchedulingPolicy::timeToMinutes($row['start_time']);
        $format = $meetings[0]['meeting_format'] ?? null;
        $run = $this->consecutiveRule($section, $course);
        abort_if($run !== null && $format !== 'consecutive', 422, "{$section->section_name} requires its configured Consecutive Days.");
        if ($format !== null) {
            $shape = $this->courseConfiguration($section, $course)['meeting_formats'][$format] ?? [];
            abort_unless(count($shape) === count($rows), 422, 'Choose a meeting format supported by this course and enter all its meetings.');
            foreach ($rows as $index => $row) {
                $expected = $shape[$index];
                abort_unless(($row['meeting_type'] ?? null) === $expected['meeting_type']
                    && in_array($row['mode'], $expected['modes'], true)
                    && $duration($row) === $expected['minutes'], 422,
                    sprintf('Meeting %d must use the selected format and cover %d minutes.', $index + 1, $expected['minutes']));
            }
            if (in_array($format, ['split', 'hybrid_split'], true)) {
                abort_unless($rows[0]['start_time'] === $rows[1]['start_time'] && $rows[0]['end_time'] === $rows[1]['end_time'],
                    422, 'Split meetings must use the same start and end times on both days.');
                abort_if($format === 'split' && $rows[0]['mode'] !== $rows[1]['mode'], 422, 'Split meetings must use the same delivery mode on both days.');
                abort_if($format === 'hybrid_split' && empty($rows[0]['preferred_pattern']), 422, 'Hybrid Split meetings must use an allowed day pair.');
            }
            if ($format === 'consecutive') {
                abort_if($run === null, 422, 'The configured Consecutive Days rule changed.');
                $allowed = SchedulingPolicy::consecutiveRuleRuns($run,
                    (bool) data_get($section->department, 'sunday_classes_enabled', false));
                abort_unless(in_array(array_column($rows, 'day'), $allowed, true), 422,
                    'The meetings must follow the configured Consecutive Days rule.');
            }
        }
        $components = collect($rows)->groupBy(fn (array $row): string => $row['meeting_type'] ?? 'regular');
        $regular = $components->has('regular');
        abort_if($regular && $components->count() > 1, 422, 'Use either regular meetings or separate lecture and laboratory meetings.');
        $total = SchedulingPolicy::courseDurationMinutes($placed);
        $required = $regular ? ['regular' => $total * (($format ?? null) === 'consecutive' ? count($rows) : 1)] : [
            'lecture' => SchedulingPolicy::componentMinutes($placed, 'lecture'),
            'laboratory' => SchedulingPolicy::componentMinutes($placed, 'laboratory'),
        ];
        foreach ($required as $type => $minutes) {
            abort_unless($components->get($type, collect())->sum($duration) === $minutes, 422,
                sprintf('The %s meetings must cover %d minutes per week.', $type, $minutes));
        }

        foreach ($rows as $row) {
            abort_if($row['mode'] !== 'online' && $row['room_id'] === null, 422, 'Select a room for every in-person meeting.');
            abort_if($row['mode'] === 'field' && ! SchedulingPolicy::isFieldSchedulingEligible($placed),
                422, 'This course requires a laboratory and cannot use field delivery.');
        }
        if ($checkRules) {
            $this->validateRows($rows);
        }

        return $rows;
    }

    private function validateRows(array $rows): void
    {
        $rules = new RuleEngine;
        $violations = [
            ...$this->conflictMessages->describe($this->batchConflicts->validate($rows), $rows),
            ...$rules->validateConfiguredMeetingGroups($rows),
        ];
        foreach ($rows as $index => $row) {
            foreach ($rules->validate($row, array_values(array_diff_key($rows, [$index => true]))) as $violation) {
                $violations[] = [...$violation, 'operation_index' => $index];
            }
        }
        if ($violations !== []) {
            $sectionIds = array_unique(array_column($rows, 'section_id'));
            if (count($sectionIds) > 1) {
                $names = Sections::query()->whereKey($sectionIds)->pluck('section_name', 'id');
                $sectionByGroup = collect($rows)->filter(fn (array $row): bool => ! empty($row['split_group_id']))
                    ->pluck('section_id', 'split_group_id');
                $violations = array_map(static function (array $violation) use ($rows, $names, $sectionByGroup): array {
                    $sectionId = $rows[$violation['operation_index'] ?? -1]['section_id']
                        ?? $sectionByGroup->get($violation['split_group_id'] ?? '');
                    $name = $names->get($sectionId);

                    return $name ? [...$violation, 'section_id' => $sectionId, 'message' => "{$name} · {$violation['message']}"] : $violation;
                }, $violations);
            }
            throw new ScheduleConflictException($violations);
        }
    }

    private function approvalReferences(ScheduleAmendment $amendment): array
    {
        $proposals = $amendment->proposals();

        return [
            'schedule_amendment_id' => $amendment->id,
            'original_submission_id' => $amendment->original_submission_id,
            'original_approvals' => $proposals->map->only(['section_id', 'original_submission_id'])->all(),
        ];
    }

    private function recordDecision(ScheduleAmendment $amendment, User $actor, string $action, array $roles): void
    {
        $proposals = $amendment->proposals();
        $metadata = [
            ...$this->approvalReferences($amendment),
            'section_id' => $amendment->section_id,
            'program_ids' => $proposals->pluck('section.program_id')->filter()->unique()->values()->all(),
            'decision_notes' => $amendment->decision_notes,
        ];
        SchedulingAuditLog::create([
            'user_id' => $actor->id,
            'action' => $action,
            'semester_id' => $amendment->semester_id,
            'department_id' => $amendment->department_id,
            'section_id' => $amendment->section_id,
            'history_version_id' => $amendment->history_version_id,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
        $title = match ($amendment->status) {
            'pending_dean' => 'Course Addition ready for Dean review',
            'pending_vpaa' => 'Course Addition ready for VPAA review',
            'approved' => 'Course Addition approved',
            default => 'Course Addition returned',
        };
        $sectionNames = $proposals->pluck('section.section_name')->implode(', ');
        $this->notifications->queueDecisionNotice($roles, $action, $title,
            sprintf('Course Addition for %s covers %s.', $amendment->course_snapshot['course_code'], $sectionNames),
            $actor, (int) $amendment->department_id, (int) $amendment->semester_id, $amendment->decision_notes, $metadata);
    }
}
