<?php

namespace App\Services\Archive;

use App\Models\AuthenticationAuditLog;
use App\Models\SchedulingAuditLog;
use App\Support\ArchiveAuditRecorder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** Looks up the stored archive event, or a uniquely corroborated legacy event. */
final class ArchiveProvenance
{
    public function __construct(private readonly ArchiveCatalog $catalog) {}

    /** @return array<string, mixed> */
    public function for(string $type, Model $record): array
    {
        if ($type === 'buildings' && ($lastRoom = $this->catalog->lastArchivedBuildingRoom($record)) !== null) {
            $type = 'rooms';
            $record = $lastRoom;
        }
        /** @var Carbon|null $archivedAt */
        $archivedAt = $record->getAttribute('deleted_at');
        $linkedId = $record->getAttribute('archive_audit_log_id');
        $event = $archivedAt === null ? null : $this->event($type, (int) $record->getKey(), $archivedAt, $linkedId);

        return [
            'archived_at' => $archivedAt?->toIso8601String(),
            'recorded' => $event !== null,
            'actor' => $event?->recorded_actor,
            'event' => $event instanceof AuthenticationAuditLog ? $event->event : $event?->action,
            'event_id' => $event?->id,
            'source' => $event === null ? 'unavailable' : ($linkedId === null ? 'legacy_exact' : 'linked'),
            'note' => match (true) {
                $event === null => null,
                $linkedId === null => 'Matched the archive event by record and exact archive time.',
                default => 'Linked to the event recorded by this archive operation.',
            },
            'reason' => null,
        ];
    }

    private function event(string $type, int $id, Carbon $archivedAt, ?int $linkedId): AuthenticationAuditLog|SchedulingAuditLog|null
    {
        $query = $type === 'users'
            ? AuthenticationAuditLog::query()->where('event', 'user_archived')->where('subject_user_id', $id)
            : SchedulingAuditLog::query()->where('action', ArchiveAuditRecorder::ACTION)
                ->where('metadata->type', $type)->where('metadata->id', $id);

        if ($linkedId !== null) {
            $event = $query->find($linkedId);

            return $event !== null && data_get($event->metadata, 'archived_at') === $archivedAt->toIso8601String()
                ? $event : null;
        }

        $candidates = $query->whereNull('metadata->archived_at')->where('created_at', $archivedAt)->limit(2)->get();
        if ($candidates->count() !== 1) {
            return null;
        }

        $candidate = $candidates->first();
        $restored = SchedulingAuditLog::query()->where('action', 'record_restored')
            ->where('metadata->type', $type)->where('metadata->id', $id)
            ->where('created_at', '>=', $archivedAt)
            ->when($candidate instanceof SchedulingAuditLog, fn ($query) => $query->where('id', '>', $candidate->id))
            ->exists();

        return $restored ? null : $candidate;
    }
}
