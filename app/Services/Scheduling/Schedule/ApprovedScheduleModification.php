<?php

namespace App\Services\Scheduling\Schedule;

use App\Exceptions\ScheduleConflictException;
use App\Models\Rooms;
use App\Models\Schedule;
use App\Models\ScheduleAmendment;
use App\Models\ScheduleModificationDraft;
use App\Models\ScheduleSubmission;
use App\Models\SchedulingAuditLog;
use App\Models\Semester;
use App\Services\ScheduleHistoryRecorder;
use App\Services\Scheduling\Engine\RuleEngine;
use App\Services\Scheduling\History\ApprovedScheduleHistory;
use App\Services\Scheduling\Lock\SchedulingScopeLock;
use App\Services\Scheduling\ScheduleSignatories;
use App\Services\Scheduling\Submission\ScheduleDescriptors;
use App\Services\Scheduling\Support\SchedulingPolicy;
use App\Support\ApiCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ApprovedScheduleModification
{
    private const PLACEMENT = ['day', 'start_time', 'end_time', 'room_id'];

    public function __construct(
        private readonly SchedulingScopeLock $lock,
        private readonly BatchConflictValidator $batchConflicts,
        private readonly BatchConflictMessages $conflictMessages,
        private readonly ScheduleHistoryRecorder $history,
        private readonly ScheduleDescriptors $descriptors,
        private readonly ScheduleSignatories $signatories,
    ) {}

    public function start(Request $request, ScheduleSubmission $submission): array
    {
        return $this->inApprovedScope($request, $submission, function ($submission, $semester, $meetings, $token) use ($request): array {
            $this->drafts($request, $submission)->delete();
            $draft = ScheduleModificationDraft::create([
                'schedule_submission_id' => $submission->id,
                'user_id' => $request->user()->id,
                'base_token' => $token,
                'revision' => 0,
                'placements' => [],
            ]);

            return $this->draftState($draft) + [
                'semester' => $semester->only(['id', 'academic_year', 'semester']),
                'schedules' => $meetings->values()->load(Schedule::RESPONSE_RELATIONS)
                    ->makeHidden(['split', 'creator_identity', 'created_at', 'updated_at', 'deleted_at']),
                'rooms' => Rooms::query()->where('status', 'available')->orderBy('room_code')
                    ->get(['id', 'room_code', 'building', 'room_type']),
            ];
        });
    }

    public function move(Request $request, ScheduleSubmission $submission, string $draftId, array $input): array
    {
        return $this->inApprovedScope($request, $submission, function ($submission, $semester, $meetings, $token) use ($request, $draftId, $input): array {
            $draft = $this->checkedDraft($request, $submission, $draftId, (int) $input['revision'], $token);
            $original = $meetings->map(fn (Schedule $row): array => $this->snapshot($row));
            $proposed = $original->map(fn (array $row, int $id): array => array_replace($row, $draft->placements[$id] ?? []));
            $this->moveMeeting($proposed, $input['meeting']);
            $placements = $proposed->map(fn (array $row): array => Arr::only($row, self::PLACEMENT))
                ->filter(fn (array $placement, int $id): bool => $placement !== Arr::only($original[$id], self::PLACEMENT));
            $this->validate($proposed, $placements->keys()->all());
            $draft->update(['placements' => $placements->all(), 'revision' => $draft->revision + 1]);

            return $this->draftState($draft);
        });
    }

    public function confirm(Request $request, ScheduleSubmission $submission, string $draftId, array $input): array
    {
        return $this->inApprovedScope($request, $submission, function ($submission, $semester, $meetings, $token) use ($request, $draftId, $input): array {
            $draft = $this->checkedDraft($request, $submission, $draftId, (int) $input['revision'], $token);
            abort_if($draft->placements === [], 422, 'Move at least one class before confirming.');
            $reason = trim($input['reason']);
            abort_if($reason === '', 422, 'Enter the reason for the modification.');

            $before = $meetings->map(fn (Schedule $row): array => $this->snapshot($row));
            $proposed = $before->map(fn (array $row, int $id): array => array_replace($row, $draft->placements[$id] ?? []));
            $this->validate($proposed, array_keys($draft->placements));

            $beforeLabels = $this->descriptors->for($before);
            foreach ($draft->placements as $id => $placement) {
                $meetings[$id]->update($placement);
            }
            $submissionSignatories = $this->signatories->frozenCopy($submission);
            $additions = ScheduleAmendment::query()->whereKey($meetings->pluck('schedule_amendment_id')->filter()->unique()->values()->all())
                ->get(['id', 'signatories'])->keyBy('id');
            $rowSignatories = fn (Schedule $row): ?array => $row->schedule_amendment_id === null
                ? $submissionSignatories : $additions->get($row->schedule_amendment_id)?->signatories;
            $before = $before->map(fn (array $row, int $id): array => $row + ['signatories' => $rowSignatories($meetings[$id])]);
            $after = $meetings->map(fn (Schedule $row): array => $this->snapshot($row) + ['signatories' => $rowSignatories($row)]);
            $afterLabels = $this->descriptors->for($meetings);
            $changes = collect($draft->placements)->map(function (array $after, int $id) use ($before, $beforeLabels, $afterLabels): array {
                return [
                    'schedule_id' => $id,
                    'course_code' => $afterLabels[$id]['course_code'],
                    'section_name' => $afterLabels[$id]['section_name'],
                    'before' => Arr::only($before[$id], self::PLACEMENT) + ['room_name' => $beforeLabels[$id]['room_name']],
                    'after' => $after + ['room_name' => $afterLabels[$id]['room_name']],
                ];
            })->values()->all();
            $version = $this->history->record(
                ApprovedScheduleHistory::VPAA_MODIFIED, $before, $after, $request->user()->id,
                $semester->id, $submission->department_id, 'schedule_modification', $reason,
                ['original_submission_id' => $submission->id, 'placement_changes' => $changes],
                $afterLabels,
            );
            SchedulingAuditLog::create([
                'user_id' => $request->user()->id,
                'semester_id' => $semester->id,
                'department_id' => $submission->department_id,
                'schedule_submission_id' => $submission->id,
                'history_version_id' => $version->id,
                'action' => ApprovedScheduleHistory::VPAA_MODIFIED,
                'metadata' => ['reason' => $reason, 'schedule_ids' => array_keys($draft->placements)],
                'created_at' => now(),
            ]);
            $draft->delete();
            DB::afterCommit(function (): void {
                try {
                    ApiCache::forgetGroups(['initial.data', 'initial.data.schedule_submissions', 'instructor_assignments.index', 'faculty.index']);
                } catch (\Throwable $error) {
                    report($error);
                }
            });

            return ['history_version_id' => $version->id];
        });
    }

    public function discard(Request $request, ScheduleSubmission $submission, string $draftId): void
    {
        $this->drafts($request, $submission)->whereKey($draftId)->delete();
    }

    private function drafts(Request $request, ScheduleSubmission $submission): Builder
    {
        return ScheduleModificationDraft::query()->where('user_id', $request->user()->id)
            ->where('schedule_submission_id', $submission->id);
    }

    private function checkedDraft(Request $request, ScheduleSubmission $submission, string $id, int $revision, string $token): ScheduleModificationDraft
    {
        $draft = $this->drafts($request, $submission)->whereKey($id)->lockForUpdate()->first();
        abort_unless($draft && $draft->revision === $revision && hash_equals($draft->base_token, $token), 409,
            'The timetable or draft changed. Start a new modification from the current approved schedule.');

        return $draft;
    }

    /** Use the same semester lock as timetable writes and the active-period check used by approvals. */
    private function inApprovedScope(Request $request, ScheduleSubmission $target, callable $operation): array
    {
        return $this->lock->execute([(int) $target->semester_id], fn () => DB::transaction(function () use ($request, $target, $operation) {
            $semesterId = SchedulePlottingSemester::lock($request);
            SchedulePlottingSemester::ensureTarget((int) $target->semester_id, $semesterId);
            $submission = ScheduleSubmission::query()->lockForUpdate()->findOrFail($target->id);
            abort_unless($submission->status === 'approved'
                || ($submission->status === 'partially_withdrawn' && $submission->vpaa_reviewed_at !== null), 409,
                'Only a currently approved schedule can be modified.');

            $semester = Semester::query()->findOrFail($semesterId);
            $sectionIds = $submission->sections()->wherePivot('state', 'included')
                ->where('sections.semester_id', $semesterId)->where('sections.department_id', $submission->department_id)
                ->where('sections.status', 'active')->orderBy('sections.id')->pluck('sections.id');
            $meetings = Schedule::query()->where('semester_id', $semesterId)->where('department_id', $submission->department_id)
                ->whereIn('section_id', $sectionIds)->whereIn('status', SchedulingPolicy::VPAA_VISIBLE_STATUSES)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($meetings->isNotEmpty()
                && $meetings->whereNull('schedule_amendment_id')->pluck('section_id')->unique()->count() === $sectionIds->count(), 409,
                'The approved timetable is no longer available for this submission.');

            $latestModification = $submission->audits()->where('action', ApprovedScheduleHistory::VPAA_MODIFIED)->max('id');
            $token = hash('sha256', json_encode([
                $semester->getRawOriginal(), $submission->getRawOriginal(), $sectionIds,
                $latestModification, $meetings->map(fn (Schedule $row): array => $this->snapshot($row)),
            ], JSON_THROW_ON_ERROR));

            return $operation($submission, $semester, $meetings, $token);
        }));
    }

    private function snapshot(Schedule $row): array
    {
        return $row->getAttributes() + [
            'split_group_id' => $row->split_group_id,
            'meeting_type' => $row->meeting_type,
            'meeting_index' => $row->meeting_index,
        ];
    }

    private function draftState(ScheduleModificationDraft $draft): array
    {
        return ['id' => $draft->id, 'revision' => $draft->revision, 'placements' => (object) $draft->placements];
    }

    private function moveMeeting(Collection $rows, array $input): void
    {
        $target = $rows->get((int) $input['id']);
        abort_unless($target !== null, 422, 'That class is outside this approved schedule.');
        $roomId = $input['room_id'] === null ? null : (int) $input['room_id'];
        abort_if($target['mode'] === 'online' && $roomId !== ($target['room_id'] === null ? null : (int) $target['room_id']), 422,
            'An online class cannot change classrooms.');

        $minutes = SchedulingPolicy::timeToMinutes(...);
        $timeShift = $minutes($input['start_time']) - $minutes($target['start_time']);
        $isRun = SchedulingPolicy::consecutiveDayCount($target['preferred_pattern']) !== null;
        $days = array_flip(SchedulingPolicy::PERSISTABLE_DAYS);
        $dayShift = $days[$input['day']] - $days[$target['day']];
        $partners = $target['split_group_id'] === null ? collect() : $rows->where('split_group_id', $target['split_group_id']);
        $sameTime = $isRun || SchedulingPolicy::isFixedMeetingPattern($target['preferred_pattern'])
            || ($target['is_hybrid'] && $partners->count() === 2 && $partners->every(fn (array $row): bool => $row['meeting_type'] === 'lecture'));

        foreach ($sameTime ? $partners->union($rows->only([$target['id']])) : $rows->only([$target['id']]) as $id => $row) {
            $day = $days[$row['day']] + ($isRun || $id === $target['id'] ? $dayShift : 0);
            $start = $minutes($row['start_time']) + $timeShift;
            $end = $minutes($row['end_time']) + $timeShift;
            abort_unless(isset(SchedulingPolicy::PERSISTABLE_DAYS[$day]) && $start >= 0 && $end < 24 * 60, 422,
                'The class and its linked meetings must fit within the same week and day.');
            $rows[$id] = array_replace($row, [
                'day' => SchedulingPolicy::PERSISTABLE_DAYS[$day],
                'start_time' => $timeShift === 0 ? $row['start_time'] : gmdate('H:i:s', $start * 60),
                'end_time' => $timeShift === 0 ? $row['end_time'] : gmdate('H:i:s', $end * 60),
                'room_id' => $id === $target['id'] ? $roomId : $row['room_id'],
            ]);
        }
    }

    private function validate(Collection $proposed, array $changedIds): void
    {
        if ($changedIds === []) {
            return;
        }

        $changed = $proposed->only($changedIds);
        $groupIds = $changed->pluck('split_group_id')->filter()->unique();
        $groups = $proposed->whereIn('split_group_id', $groupIds)->groupBy('split_group_id');
        $attempts = $changed->map(fn (array $row): array => $row + ['ignore_schedule_id' => $changedIds])->all();
        $rules = new RuleEngine;
        $violations = [
            ...$this->conflictMessages->describe($this->batchConflicts->validate($attempts), $attempts),
            ...$rules->validateConfiguredMeetingGroups($groups->collapse()->all()),
        ];
        foreach ($groups as $group) {
            $first = $group->first();
            if (SchedulingPolicy::consecutiveDayCount($first['preferred_pattern']) !== null) {
                $departmentId = (int) $first['department_id'];
                $courseId = (int) $first['course_id'];
                $rule = SchedulingPolicy::consecutiveDayRuleMap($departmentId, (int) $first['section_id'], [$courseId])[$courseId] ?? null;
                $sunday = (bool) DB::table('departments')->where('id', $departmentId)->value('sunday_classes_enabled');
                $days = $group->sortBy('meeting_index')->pluck('day')->all();
                if ($rule === null || ! in_array($days, SchedulingPolicy::consecutiveRuleRuns($rule, $sunday), true)) {
                    $violations[] = ['rule' => 'consecutive_days', 'message' => 'The linked meetings must follow the configured Consecutive Days rule.'];
                }
            }
        }
        foreach ($attempts as $id => $row) {
            foreach ($rules->validate($row, array_values(Arr::except($attempts, [$id]))) as $violation) {
                $violations[] = $violation + ['schedule_id' => $id];
            }
        }
        if ($violations !== []) {
            throw new ScheduleConflictException($violations, 'The proposed placement violates scheduling rules.');
        }
    }
}
