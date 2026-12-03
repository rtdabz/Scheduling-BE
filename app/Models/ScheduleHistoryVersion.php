<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Support\ActorIdentity;
use Illuminate\Database\Eloquent\Model;

class ScheduleHistoryVersion extends Model
{
    use AppendOnly;

    protected static function booted(): void
    {
        static::creating(fn (self $version) => ActorIdentity::capture($version, 'actor_user_id', 'change_summary'));
    }

    public function getRecordedActorAttribute(): ?array
    {
        return ActorIdentity::recorded($this->change_summary, $this->actor_user_id);
    }

    protected $fillable = [
        'semester_id', 'academic_year', 'semester', 'department_id', 'actor_user_id', 'action', 'source', 'reason', 'change_summary', 'signatories',
    ];

    protected $casts = ['change_summary' => 'array', 'signatories' => 'array'];

    public function getScheduleIdAttribute(): ?int
    {
        if ($this->relationLoaded('items')) {
            return $this->items->first()?->original_schedule_id;
        }

        return $this->items()->value('original_schedule_id');
    }

    public function getChangesAttribute(): array
    {
        return $this->change_summary ?? [];
    }

    public function items()
    {
        return $this->hasMany(ScheduleHistoryItem::class, 'history_version_id');
    }

    public function auditLogs()
    {
        return $this->hasMany(SchedulingAuditLog::class, 'history_version_id');
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function department()
    {
        return $this->belongsTo(Departments::class, 'department_id');
    }

    public function semesterRecord()
    {
        return $this->belongsTo(Semester::class, 'semester_id')->withTrashed();
    }
}
