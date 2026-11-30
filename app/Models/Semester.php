<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Semester extends Model
{
    use SoftDeletes;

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
