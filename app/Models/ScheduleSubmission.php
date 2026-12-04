<?php

namespace App\Models;

use App\Models\Concerns\PreservesApprovalActors;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ScheduleSubmission extends Model
{
    use PreservesApprovalActors;

    public const RECORDED_ACTORS = ['submitted_by' => 'submitted_at', 'dean_reviewed_by' => 'dean_reviewed_at', 'vpaa_reviewed_by' => 'vpaa_reviewed_at', 'withdrawn_by' => 'withdrawn_at'];

    public const REPEATABLE_ACTORS = ['withdrawn_by'];

    public const CLAIMING_STATUSES = ['pending_dean', 'pending_vpaa', 'approved', 'partially_withdrawn'];

    public static function claimingSections(int $semesterId, array $sectionIds): Builder
    {
        return DB::table('schedule_submission_sections as membership')
            ->join('schedule_submissions as submission', 'submission.id', '=', 'membership.schedule_submission_id')
            ->where('submission.semester_id', $semesterId)
            ->whereIn('submission.status', self::CLAIMING_STATUSES)
            ->where('membership.state', 'included')
            ->whereIn('membership.section_id', $sectionIds);
    }

    protected $fillable = [
        'department_id',
        'semester_id',
        'parent_submission_id',
        'revision_number',
        'status',
        'section_count',
        'subject_count',
        'snapshot_version_id',
        'submitted_by',
        'submitted_at',
        'dean_reviewed_by',
        'dean_reviewed_at',
        'vpaa_reviewed_by',
        'vpaa_reviewed_at',
        'withdrawn_by',
        'withdrawn_at',
        'rejection_reason',
        'approval_override',
        'approval_override_reason',
        'signatories',
    ];

    protected $casts = [
        'actor_snapshots' => 'array',
        'submitted_at' => 'datetime',
        'dean_reviewed_at' => 'datetime',
        'vpaa_reviewed_at' => 'datetime',
        'withdrawn_at' => 'datetime',
        'approval_override' => 'boolean',
        'signatories' => 'array',
        'section_count' => 'integer',
        'subject_count' => 'integer',
    ];

    public function department()
    {
        return $this->belongsTo(Departments::class);
    }

    public function academicSemester()
    {
        return $this->belongsTo(Semester::class, 'semester_id');
    }

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_submission_id');
    }

    public function snapshotVersion()
    {
        return $this->belongsTo(ScheduleHistoryVersion::class, 'snapshot_version_id');
    }

    public function sections()
    {
        return $this->belongsToMany(
            Sections::class,
            'schedule_submission_sections',
            'schedule_submission_id',
            'section_id',
        )
            ->withPivot('state')
            ->withTimestamps();
    }

    public function submitter()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function deanReviewer()
    {
        return $this->belongsTo(User::class, 'dean_reviewed_by');
    }

    public function vpaaReviewer()
    {
        return $this->belongsTo(User::class, 'vpaa_reviewed_by');
    }

    public function withdrawer()
    {
        return $this->belongsTo(User::class, 'withdrawn_by');
    }

    public function audits()
    {
        return $this->hasMany(SchedulingAuditLog::class);
    }
}
