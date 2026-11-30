<?php

namespace App\Services;

use App\Models\Semester;

final class RoomWorkflowSemester
{
    /** Call inside the write transaction before changing room workflow records. */
    public static function assertActive(int $semesterId): void
    {
        $active = Semester::lockPeriods()->where('is_active', true);
        abort_unless($active->count() === 1 && (int) $active->first()->id === $semesterId, 409,
            'The active semester changed. Refresh the room workspace and try again.');
    }
}
