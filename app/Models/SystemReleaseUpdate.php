<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

class SystemReleaseUpdate extends Model
{
    protected $fillable = ['module_name', 'category', 'description'];

    #[Scope]
    protected function forRole(Builder $query, string $role): void
    {
        $query->whereExists(fn (QueryBuilder $recipients) => $recipients
            ->selectRaw('1')
            ->from('system_release_update_roles')
            ->whereColumn('system_release_update_id', 'system_release_updates.id')
            ->where('role', $role));
    }
}
