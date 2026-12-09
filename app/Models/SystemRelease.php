<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;

class SystemRelease extends Model
{
    protected $fillable = ['version', 'title', 'release_date', 'summary', 'status', 'published_at', 'manifest_hash'];

    protected function casts(): array
    {
        return ['release_date' => 'date:Y-m-d', 'published_at' => 'datetime'];
    }

    public function updates(): HasMany
    {
        return $this->hasMany(SystemReleaseUpdate::class)->orderBy('id');
    }

    #[Scope]
    protected function publishedForRole(Builder $query, string $role): void
    {
        $query->where('status', 'published')->whereNotNull('published_at')
            ->whereHas('updates', fn (Builder $updates) => $updates->forRole($role));
    }

    #[Scope]
    protected function withUpdatesForRole(Builder $query, string $role): void
    {
        $query->with(['updates' => fn (HasMany $updates) => $updates->forRole($role)]);
    }

    #[Scope]
    protected function latestPublication(Builder $query): void
    {
        $query->orderByDesc('published_at')->orderByDesc('id');
    }

    #[Scope]
    protected function unacknowledgedBy(Builder $query, int $userId): void
    {
        $query->whereNotExists(fn (QueryBuilder $acknowledgments) => $acknowledgments
            ->selectRaw('1')
            ->from('system_release_acknowledgments')
            ->where('user_id', $userId)
            ->whereColumn('system_release_id', 'system_releases.id'));
    }
}
