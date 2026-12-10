<?php

namespace App\Services\Scheduling\Schedule;

use App\Models\Schedule;
use App\Services\Scheduling\Support\SchedulingPolicy;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;

class InstructorAssignmentMeetings
{
    /** @return Collection<int, Schedule> */
    public function linked(Schedule $schedule): Collection
    {
        $schedule->loadMissing('split');
        $query = Schedule::query()
            ->where('semester_id', $schedule->semester_id)
            ->where('section_id', $schedule->section_id)
            ->where('course_id', $schedule->course_id)
            ->where('department_id', $schedule->department_id);

        if ($schedule->split_group_id !== null) {
            $query->whereHas('split', fn ($split) => $split->where('split_group_id', $schedule->split_group_id));
        } else {
            // Legacy classes fall back to their saved pattern. Explicit groups stay separate.
            $query->whereDoesntHave('split', fn ($split) => $split->whereNotNull('split_group_id'))
                ->where('is_hybrid', (bool) $schedule->is_hybrid)
                ->when(! $schedule->is_hybrid, fn ($rows) => $rows->where('preferred_pattern', $schedule->preferred_pattern));
        }

        return $query->orderBy('schedules.id')->lockForUpdate()->get();
    }

    /**
     * @param  iterable<Schedule>  $seeds
     * @return list<Collection<int, Schedule>>
     */
    public function groups(iterable $seeds): array
    {
        $groups = [];
        $seen = [];
        foreach ($seeds as $schedule) {
            if (isset($seen[$schedule->id])) {
                continue;
            }
            $group = $this->linked($schedule);
            $groups[] = $group;
            foreach ($group as $meeting) {
                $seen[$meeting->id] = true;
            }
        }

        return $groups;
    }

    /**
     * @param  iterable<Schedule>  $seeds
     * @return Collection<int, Schedule>
     */
    public function expandLinked(iterable $seeds): Collection
    {
        return new Collection(collect($this->groups($seeds))->flatten(1)->all());
    }

    /** @param BaseCollection<int, Schedule> $schedules */
    public function forWorkspace(BaseCollection $schedules): BaseCollection
    {
        $unstaffed = $this->classesWithUnavailableInstructors($schedules)->keyBy(self::classKey(...));

        return $schedules->map(function (Schedule $schedule) use ($unstaffed): Schedule {
            if (! $unstaffed->has(self::classKey($schedule))) {
                return $schedule;
            }

            $row = clone $schedule;
            if (! $row->hasAssignedInstructor()) {
                $row->faculty_id = null;
                $row->setRelation('faculty', null);
                $row->pro_bono = false;
                $row->pro_bono_confirmed = false;
            }
            if (in_array($row->status, SchedulingPolicy::INSTRUCTOR_ASSIGNABLE_STATUSES, true)) {
                $row->faculty_assignment_done = false;
            }

            return $row;
        });
    }

    /** Reopen affected classes when staffing is changed. Call inside the assignment write transaction. */
    public function reopenUnavailableAssignments(Collection $meetings): void
    {
        $classes = $this->classesWithUnavailableInstructors($meetings);
        if ($classes->isEmpty()) {
            return;
        }

        Schedule::query()->whereIn('status', SchedulingPolicy::INSTRUCTOR_ASSIGNABLE_STATUSES)
            ->where('faculty_assignment_done', true)
            ->where(function ($query) use ($classes): void {
                foreach ($classes as $class) {
                    $query->orWhere(fn ($classRows) => $classRows->where($class->only(['semester_id', 'department_id', 'section_id', 'course_id'])));
                }
            })->update(['faculty_assignment_done' => false]);

        $affected = $classes->keyBy(self::classKey(...));
        foreach ($meetings as $meeting) {
            if (in_array($meeting->status, SchedulingPolicy::INSTRUCTOR_ASSIGNABLE_STATUSES, true)
                && $affected->has(self::classKey($meeting))) {
                $meeting->faculty_assignment_done = false;
            }
        }
    }

    /**
     * @param  BaseCollection<int, Schedule>  $schedules
     * @return Collection<int, Schedule>
     */
    private function classesWithUnavailableInstructors(BaseCollection $schedules): Collection
    {
        if ($schedules->isEmpty()) {
            return new Collection;
        }

        $keys = $schedules->map(self::classKey(...))->flip();

        return Schedule::query()->whereIn('semester_id', $schedules->pluck('semester_id')->filter()->unique())
            ->whereIn('section_id', $schedules->pluck('section_id')->filter()->unique())
            ->whereIn('course_id', $schedules->pluck('course_id')->filter()->unique())
            ->whereNotNull('faculty_id')->whereDoesntHave('activeFaculty')
            ->distinct()->get(['semester_id', 'department_id', 'section_id', 'course_id'])
            ->filter(fn (Schedule $schedule): bool => $keys->has(self::classKey($schedule)));
    }

    public static function classKey(Schedule $schedule): string
    {
        return implode(':', [$schedule->semester_id, $schedule->department_id, $schedule->section_id, $schedule->course_id]);
    }
}
