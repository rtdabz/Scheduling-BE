<?php

namespace App\Support;

use App\Models\Departments;
use App\Models\SchedulingAuditLog;
use App\Services\Archive\ArchiveCatalog;
use Illuminate\Database\Eloquent\Model;

final class ArchiveAuditRecorder
{
    public const ACTION = 'record_archived';

    public static function record(Model $record): SchedulingAuditLog
    {
        $type = ArchiveCatalog::typeOf($record);

        return SchedulingAuditLog::create([
            'user_id' => request()?->user()?->id,
            'department_id' => $record instanceof Departments ? $record->getKey() : $record->getAttribute('department_id'),
            'action' => self::ACTION,
            'metadata' => [
                'type' => $type,
                'id' => (int) $record->getKey(),
                'label' => app(ArchiveCatalog::class)->label($type, $record),
                'archived_at' => $record->deleted_at->toIso8601String(),
            ],
        ]);
    }
}
