<?php

namespace App\Services;

use App\Models\Semester;

final class RoomWorkflowSemester
{
    public static function lockCurrent(): ?Semester
    {
        $active = Semester::lockPeriods()->where('is_active', true);
        abort_if($active->count() > 1, 409, 'The active semester could not be verified. Refresh the room workspace and try again.');

        return $active->first();
    }

    /** Call inside the write transaction before changing room workflow records. */
    public static function assertActive(int $semesterId): void
    {
        abort_unless((int) self::lockCurrent()?->id === $semesterId, 409,
            'The active semester changed. Refresh the room workspace and try again.');
    }
}
