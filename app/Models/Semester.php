<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\RecordsArchive;

class Semester extends Model
{
    use RecordsArchive;

    protected $table = 'semesters';

    protected $fillable = [
        'academic_year',
        'semester',
        'is_active',
        'is_enabled',
    ];

    public static function current(): ?self
    {
        $active = static::query()->where('is_active', true)->limit(2)->get();

        return $active->count() === 1 ? $active->first() : null;
    }

    /** @return Collection<int, self> */
    public static function lockPeriods(): Collection
    {
        return static::query()->orderBy('id')->lockForUpdate()->get();
    }

    /** Active or enabled upcoming periods. A reactivated period is operational again. */
    public function scopeOperational(Builder $query, ?self $active): Builder
    {
        $order = ['1st', '2nd', 'summer'];
        $laterSemesters = $active ? array_slice($order, array_search($active->semester, $order, true) + 1) : [];

        return $query->where(fn (Builder $periods) => $periods->where('is_active', true)->orWhere(
            fn (Builder $upcoming) => $upcoming->where('is_enabled', true)
                ->whereNotIn('semesters.id', SchedulingAuditLog::query()->where('action', 'semester_ended')
                    ->whereNotNull('semester_id')->select('semester_id'))
                ->when($active, fn (Builder $query) => $query->where(
                    fn (Builder $later) => $later->where('academic_year', '>', $active->academic_year)
                        ->orWhere(fn (Builder $sameYear) => $sameYear->where('academic_year', $active->academic_year)
                            ->whereIn('semester', $laterSemesters)),
                )),
        ));
    }

    public static function boot()
    {
        parent::boot();

        static::saving(function ($semester) {
            if ($semester->is_active) {
                static::where('id', '!=', $semester->id)
                    ->where('is_active', true)
                    ->update(['is_active' => false]);
            }
        });
    }
}
