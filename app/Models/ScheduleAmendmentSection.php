<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScheduleAmendmentSection extends Model
{
    use AppendOnly;

    public $timestamps = false;

    protected $fillable = ['section_id', 'original_submission_id', 'meetings', 'course_snapshot'];

    protected $casts = ['meetings' => 'array', 'course_snapshot' => 'array'];

    public function section(): BelongsTo
    {
        return $this->belongsTo(Sections::class);
    }
}
