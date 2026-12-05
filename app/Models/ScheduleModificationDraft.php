<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ScheduleModificationDraft extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $fillable = ['schedule_submission_id', 'user_id', 'base_token', 'revision', 'placements'];

    protected $casts = ['revision' => 'integer', 'placements' => 'array'];
}
