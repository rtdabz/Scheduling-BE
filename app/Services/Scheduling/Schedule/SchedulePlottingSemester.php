<?php

namespace App\Services\Scheduling\Schedule;

use App\Models\Semester;
use Illuminate\Http\Request;

final class SchedulePlottingSemester
{
    /** Call inside the write transaction, before locking workflow or schedule rows. */
    public static function lock(Request $request): int
    {
        $validated = $request->validate(['expected_active_semester_id' => ['sometimes', 'required', 'integer', 'min:1']]);
        $active = Semester::lockPeriods()->where('is_active', true);
        abort_unless($active->count() === 1, 422, 'Activate an academic semester before changing a timetable.');

        $id = (int) $active->first()->id;
        self::ensureTarget((int) ($validated['expected_active_semester_id'] ?? $id), $id);

        return $id;
    }

    public static function ensureTarget(int $targetSemesterId, int $activeSemesterId): void
    {
        abort_unless($targetSemesterId === $activeSemesterId, 409,
            'The active semester changed. Refresh this page and review the current semester before saving.');
    }
}
