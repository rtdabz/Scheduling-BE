<?php

namespace App\Models;

use App\Models\Concerns\PreservesApprovalActors;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class RoomRequest extends Model
{
    use PreservesApprovalActors;

    public const RECORDED_ACTORS = ['requested_by' => null, 'reviewed_by' => 'reviewed_at'];

    public const REPEATABLE_ACTORS = [];

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_REVOKED = 'revoked';

    protected $fillable = [
        'room_id',
        'semester_id',
        'requesting_department_id',
        'requesting_program_id',
        'owner_department_id',
        'status',
        'purpose',
        'review_remarks',
        'requested_by',
        'reviewed_by',
        'reviewed_at',
    ];

    protected $casts = [
        'actor_snapshots' => 'array',
        'reviewed_at' => 'datetime',
    ];

    public function room()
    {
        return $this->belongsTo(Rooms::class, 'room_id')->withTrashed();
    }

    public function academicSemester()
    {
        return $this->belongsTo(Semester::class, 'semester_id');
    }

    public function requestingDepartment()
    {
        return $this->belongsTo(Departments::class, 'requesting_department_id');
    }

    public function requestingProgram()
    {
        return $this->belongsTo(Program::class, 'requesting_program_id')->withTrashed();
    }

    public function ownerDepartment()
    {
        return $this->belongsTo(Departments::class, 'owner_department_id');
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function windows()
    {
        return $this->hasMany(RoomRequestWindow::class)->orderBy('day')->orderBy('start_time');
    }

    public function scopeRequestedByProgram(Builder $query, int $departmentId, int $programId): Builder
    {
        return $query->where('requesting_department_id', $departmentId)
            ->where('requesting_program_id', $programId);
    }

    /**
     * Pending requests and approved grants in a live term that can still be scheduled:
     * the active semester or an enabled upcoming one. Closed requests and
     * requests in past, ended, disabled, or archived periods never block.
     */
    public function scopeUnresolvedOperational(Builder $query): Builder
    {
        $active = Semester::current();
        $order = ['1st', '2nd', 'summer'];
        $laterSemesters = $active ? array_slice($order, array_search($active->semester, $order, true) + 1) : [];

        return $query
            ->whereIn('status', [self::STATUS_PENDING, self::STATUS_APPROVED])
            ->whereHas('academicSemester', fn ($semester) => $semester->where(
                fn ($periods) => $periods->where('is_active', true)->orWhere(
                    fn ($upcoming) => $upcoming->where('is_enabled', true)
                        ->whereNotIn('semesters.id', SchedulingAuditLog::query()->where('action', 'semester_ended')
                            ->whereNotNull('semester_id')->select('semester_id'))
                        ->when($active, fn ($query) => $query->where(
                            fn ($later) => $later->where('academic_year', '>', $active->academic_year)
                                ->orWhere(fn ($sameYear) => $sameYear->where('academic_year', $active->academic_year)
                                    ->whereIn('semester', $laterSemesters)),
                        )),
                ),
            ));
    }
}
