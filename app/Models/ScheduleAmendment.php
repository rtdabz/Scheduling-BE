<?php

namespace App\Models;

use App\Models\Concerns\PreservesApprovalActors;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class ScheduleAmendment extends Model
{
    use PreservesApprovalActors;

    public const RECORDED_ACTORS = [
        'submitted_by' => 'submitted_at',
        'dean_reviewed_by' => 'dean_reviewed_at',
        'vpaa_reviewed_by' => 'vpaa_reviewed_at',
    ];

    public const REPEATABLE_ACTORS = [];

    public const PENDING = ['pending_dean', 'pending_vpaa'];

    protected $fillable = [
        'original_submission_id', 'semester_id', 'department_id', 'section_id', 'course_id',
        'history_version_id', 'status', 'meetings', 'course_snapshot', 'actor_snapshots',
        'signatories', 'reason', 'decision_notes', 'submitted_by', 'submitted_at',
        'dean_reviewed_by', 'dean_reviewed_at', 'vpaa_reviewed_by', 'vpaa_reviewed_at',
    ];

    protected $casts = [
        'meetings' => 'array',
        'course_snapshot' => 'array',
        'actor_snapshots' => 'array',
        'signatories' => 'array',
        'submitted_at' => 'datetime',
        'dean_reviewed_at' => 'datetime',
        'vpaa_reviewed_at' => 'datetime',
    ];

    public function section()
    {
        return $this->belongsTo(Sections::class);
    }

    public function department()
    {
        return $this->belongsTo(Departments::class);
    }

    public function sectionProposals(): HasMany
    {
        return $this->hasMany(ScheduleAmendmentSection::class)->orderBy('section_id');
    }

    /** Historical requests stored their original single-section proposal on the parent. */
    public function proposals(): Collection
    {
        if ($this->sectionProposals->isNotEmpty()) {
            return $this->sectionProposals;
        }

        return collect([
            (new ScheduleAmendmentSection($this->only(['section_id', 'original_submission_id', 'meetings', 'course_snapshot'])))
                ->setRelation('section', $this->section),
        ]);
    }

    public function scopeIncludingSections(Builder $query, array $sectionIds): Builder
    {
        return $query->where(fn (Builder $scope) => $scope->whereIn('section_id', $sectionIds)
            ->orWhereHas('sectionProposals', fn (Builder $children) => $children->whereIn('section_id', $sectionIds)));
    }

    public function scopeForReviewer(Builder $query, User $user, int $semesterId): Builder
    {
        return $query->where('semester_id', $semesterId)
            ->when($user->role === 'dean', fn (Builder $scope) => $scope->where('department_id', $user->department_id));
    }
}
