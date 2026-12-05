<?php

namespace App\Services\Scheduling\History;

use App\Models\ScheduleHistoryVersion;
use App\Models\ScheduleSplit;
use App\Models\SchedulingAuditLog;
use App\Models\User;
use App\Services\Scheduling\Support\SchedulingPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The history versions that record an officially approved department schedule.
 *
 * These events qualify:
 *  - `schedule_approved_by_vpaa` (source `department_workflow`): the final approval itself.
 *  - `schedule_modified_by_vpaa` (source `schedule_modification`): a confirmed placement change.
 *  - `schedule_semester_archived` (source `semester_change`): the end-of-semester snapshot, which
 *    only ever contains rows in a VPAA-approved status (see ScheduleSemesterArchiver).
 *
 * Dean decisions, returns, recalls and pending submissions never reach final approval, so they are
 * excluded from Schedule History, JSON export and reuse.
 */
final class ApprovedScheduleHistory
{
    public const VPAA_APPROVED = 'schedule_approved_by_vpaa';

    public const VPAA_MODIFIED = 'schedule_modified_by_vpaa';

    public const SEMESTER_SNAPSHOT = 'schedule_semester_archived';

    /** Filter keys accepted by GET /schedule-history?type= */
    public const TYPES = [
        'approved' => [self::VPAA_APPROVED, self::VPAA_MODIFIED],
        'archived' => [self::SEMESTER_SNAPSHOT],
    ];

    /** @param  list<string>|null  $actions */
    public static function query(?array $actions = null): Builder
    {
        $actions ??= [self::VPAA_APPROVED, self::VPAA_MODIFIED, self::SEMESTER_SNAPSHOT];

        return ScheduleHistoryVersion::query()
            ->whereIn('action', $actions)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $approval) => $approval->whereIn('source', ['department_workflow', 'schedule_amendment'])->where('action', self::VPAA_APPROVED))
                ->orWhere(fn (Builder $modification) => $modification->where('source', 'schedule_modification')->where('action', self::VPAA_MODIFIED))
                ->orWhere(fn (Builder $archive) => $archive->where('source', 'semester_change')->where('action', self::SEMESTER_SNAPSHOT)));
    }

    /** The VPAA reads every department; everyone else reads only their own. */
    public static function visibleTo(Builder $query, ?User $user): Builder
    {
        return $user?->role === 'vpaa'
            ? $query
            : $query->where('department_id', $user?->department_id ?? 0);
    }

    public static function find(int $versionId, ?User $user): ?ScheduleHistoryVersion
    {
        return self::visibleTo(self::query(), $user)
            ->with(['items', 'department', 'semesterRecord'])
            ->find($versionId);
    }

    /** Snapshot rows recorded by the version; legacy approval rows are enriched with live split data. */
    public static function rows(ScheduleHistoryVersion $version): Collection
    {
        $items = $version->items->sortBy('id')->values();
        $missingSplit = $items
            ->filter(fn ($item) => ! array_key_exists('split_group_id', (array) ($item->after_snapshot ?: $item->before_snapshot)))
            ->pluck('original_schedule_id')->filter()->all();
        $splits = $missingSplit === []
            ? collect()
            : ScheduleSplit::withTrashed()->whereIn('schedule_id', $missingSplit)->get()->keyBy('schedule_id');

        return $items->map(function ($item) use ($splits): array {
            $snapshot = (array) ($item->after_snapshot ?: $item->before_snapshot);
            if (! array_key_exists('split_group_id', $snapshot) && ($split = $splits->get($item->original_schedule_id)) !== null) {
                $snapshot += [
                    'split_group_id' => $split->split_group_id,
                    'meeting_type' => $split->meeting_type,
                    'meeting_index' => $split->meeting_index,
                ];
            }

            return [
                'item_id' => (int) $item->id,
                'original_schedule_id' => $item->original_schedule_id === null ? null : (int) $item->original_schedule_id,
                'snapshot' => $snapshot,
                'metadata' => (array) ($item->snapshot_metadata ?? []),
            ];
        })->values();
    }

    public static function academicYear(ScheduleHistoryVersion $version): ?string
    {
        return $version->academic_year ?? $version->semesterRecord?->academic_year;
    }

    public static function term(ScheduleHistoryVersion $version): ?string
    {
        return $version->semester ?? $version->semesterRecord?->semester;
    }

    /** Source entries for meetings that still carry their original reused draft IDs. */
    public static function reuseSourceIds(int $semesterId, int $departmentId, Collection $scheduleIds): array
    {
        $ids = array_fill_keys($scheduleIds->all(), true);

        return SchedulingAuditLog::query()
            ->where('semester_id', $semesterId)
            ->where('department_id', $departmentId)
            ->where('action', 'schedule_created')
            ->where('metadata->source', 'schedule_history_reuse')
            ->get(['metadata'])
            ->filter(fn (SchedulingAuditLog $log): bool => array_intersect_key($ids, array_flip($log->metadata['schedule_ids'] ?? [])) !== [])
            ->map(fn (SchedulingAuditLog $log): int => (int) ($log->metadata['reused_history_version_id'] ?? 0))
            ->filter()->unique()->sort()->values()->all();
    }

    /**
     * Period labels for retained approved classes. An old snapshot for a reused semester ID
     * is evidence for its own class IDs only. Use its label for an entire semester only
     * when every retained approved class belongs to that one recorded period.
     *
     * @param  list<int>  $semesterIds
     * @return Collection<int, ScheduleHistoryVersion>
     */
    public static function retainedPeriods(array $semesterIds): Collection
    {
        if ($semesterIds === []) {
            return collect();
        }

        $periodColumns = ['schedule_history_versions.semester_id', 'schedule_history_versions.academic_year', 'schedule_history_versions.semester'];
        $periods = self::query()
            ->join('schedule_history_items', 'schedule_history_items.history_version_id', '=', 'schedule_history_versions.id')
            ->join('schedules', 'schedules.id', '=', 'schedule_history_items.original_schedule_id')
            ->whereIntegerInRaw('schedule_history_versions.semester_id', $semesterIds)
            ->whereNotNull('schedule_history_versions.academic_year')
            ->whereNotNull('schedule_history_versions.semester')
            ->whereColumn('schedules.semester_id', 'schedule_history_versions.semester_id')
            ->whereColumn('schedules.department_id', 'schedule_history_versions.department_id')
            ->whereNull('schedules.deleted_at')
            ->whereIn('schedules.status', SchedulingPolicy::INSTRUCTOR_ASSIGNED_STATUSES)
            ->select($periodColumns)
            ->selectRaw('COUNT(DISTINCT schedules.id) AS recorded_count')
            ->groupBy($periodColumns)
            ->get()
            ->groupBy('semester_id')
            ->filter(fn (Collection $versions): bool => $versions->count() === 1)
            ->map(fn (Collection $versions): ScheduleHistoryVersion => $versions->first());

        if ($periods->isEmpty()) {
            return $periods;
        }

        $totals = DB::table('schedules')
            ->whereIntegerInRaw('semester_id', $periods->keys()->map('intval')->all())
            ->whereNull('deleted_at')
            ->whereIn('status', SchedulingPolicy::INSTRUCTOR_ASSIGNED_STATUSES)
            ->groupBy('semester_id')
            ->selectRaw('semester_id, COUNT(*) AS approved_count')
            ->pluck('approved_count', 'semester_id');

        return $periods->filter(
            fn (ScheduleHistoryVersion $version): bool => (int) $version->recorded_count === (int) $totals->get($version->semester_id),
        );
    }
}
