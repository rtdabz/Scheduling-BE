<?php

namespace App\Services\Scheduling\History;

use App\Models\ScheduleHistoryItem;
use App\Models\ScheduleHistoryVersion;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Resolves historical signatures from immutable evidence without modifying the original snapshots. */
final class ArchiveSignatories
{
    public function resolve(ScheduleHistoryVersion $version, Collection $rows): Collection
    {
        $legacyIds = $rows->filter(fn (array $row): bool => ! array_key_exists('signatories', $row['snapshot']))
            ->pluck('original_schedule_id')->filter()->unique();
        $approvals = collect();
        if ($version->action === ApprovedScheduleHistory::SEMESTER_SNAPSHOT
            && $version->semester_id !== null && $version->department_id !== null
            && $version->signatories === null && $legacyIds->isNotEmpty()) {
            $approvals = $this->priorApprovals($version, $legacyIds);
        }

        return $rows->mapWithKeys(function (array $row) use ($version, $approvals): array {
            $signature = $row['snapshot']['signatories'] ?? $version->signatories;
            $source = $signature === null ? null : $version->id;
            $status = $signature === null ? 'unavailable' : 'recorded';
            if ($signature === null && ! array_key_exists('signatories', $row['snapshot'])) {
                $approval = $approvals->get($row['original_schedule_id']);
                $signature = $approval === null ? null : $this->verifiedSignatories($version, $approval, $row['snapshot']);
                if ($signature !== null) {
                    $source = (int) $approval->history_version_id;
                    $status = 'recovered_from_approval';
                }
            }

            return [$row['item_id'] => ['signatories' => $signature, 'source_history_version_id' => $source, 'status' => $status]];
        });
    }

    private function priorApprovals(ScheduleHistoryVersion $version, Collection $ids): Collection
    {
        return ScheduleHistoryItem::query()
            ->join('schedule_history_versions as approval', 'approval.id', '=', 'schedule_history_items.history_version_id')
            ->where('approval.action', ApprovedScheduleHistory::VPAA_APPROVED)
            ->where('approval.source', 'department_workflow')
            ->where('approval.department_id', $version->department_id)
            ->where('approval.semester_id', $version->semester_id)
            ->where('approval.id', '<', $version->id)
            ->where('approval.created_at', '<=', $version->created_at)
            ->whereIntegerInRaw('schedule_history_items.original_schedule_id', $ids->all())
            ->orderByDesc('approval.created_at')->orderByDesc('approval.id')->orderByDesc('schedule_history_items.id')
            ->get([
                'schedule_history_items.original_schedule_id', 'schedule_history_items.history_version_id',
                'schedule_history_items.before_snapshot', 'schedule_history_items.after_snapshot',
                'approval.academic_year as approval_year', 'approval.semester as approval_term',
                'approval.signatories as approval_signatories', 'approval.created_at as approval_time',
            ])->unique('original_schedule_id')->keyBy('original_schedule_id');
    }

    private function verifiedSignatories(ScheduleHistoryVersion $version, ScheduleHistoryItem $approval, array $archived): ?array
    {
        $snapshot = $approval->after_snapshot ?: $approval->before_snapshot ?: [];
        foreach (['section_id', 'course_id'] as $key) {
            if (empty($archived[$key]) || (int) $archived[$key] !== (int) ($snapshot[$key] ?? 0)) {
                return null;
            }
        }
        if (($approval->approval_year !== null && $version->academic_year !== null && $approval->approval_year !== $version->academic_year)
            || ($approval->approval_term !== null && $version->semester !== null && $approval->approval_term !== $version->semester)) {
            return null;
        }

        $signature = $snapshot['signatories'] ?? json_decode((string) $approval->approval_signatories, true);
        if (! is_array($signature) || $signature === []) {
            return null;
        }

        try {
            $approvedAt = Carbon::parse($approval->approval_time)->getTimestamp();
            foreach (['reviewed', 'recommended', 'approved'] as $key) {
                $actedAt = $signature[$key]['acted_at'] ?? null;
                if ($actedAt && Carbon::parse($actedAt)->getTimestamp() > $approvedAt) {
                    return null;
                }
            }
        } catch (InvalidFormatException) {
            return null;
        }

        return $signature;
    }
}
