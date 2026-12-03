<?php

namespace App\Services\Archive;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Bounded archive listing. Each archived type contributes a minimal identity projection
 * (type, id, archived time) with filters and search applied in SQL; the database orders and
 * pages the combined rows, and only the requested page is hydrated afterwards.
 */
final class ArchiveListQuery
{
    /**
     * table, department column, program column, semester column, searchable columns, joins.
     */
    private const SPECS = [
        'users' => ['users', 'r.department_id', 'r.program_id', null, ['r.name', 'r.username', 'r.email']],
        'departments' => ['departments', 'r.id', null, null, ['r.department_name', 'r.department_code']],
        'programs' => ['programs', 'r.department_id', 'r.id', null, ['r.code', 'r.name', 'r.major']],
        'rooms' => ['rooms', 'r.department_id', 'r.home_program_id', null, ['r.room_code', 'r.building']],
        'buildings' => ['rooms', 'r.department_id', 'r.home_program_id', null, ['r.building', 'r.building_key', 'r.room_code']],
        'faculties' => ['faculties', 'r.department_id', 'r.program_id', null, ['r.first_name', 'r.middle_name', 'r.last_name']],
        'designations' => ['designations', null, null, null, ['r.name', 'r.code']],
        'courses' => ['courses', 'r.department_id', 'r.program_id', null, ['r.course_code', 'r.course_name']],
        'semesters' => ['semesters', null, null, 'r.id', ['r.academic_year', 'r.semester']],
    ];

    public const SORTS = ['archived_at', 'type'];

    /**
     * Counts per type for every filter except the type filter. With a module scope, only the
     * scope's types are counted and returned.
     *
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $scope
     * @return array<string, int>
     */
    public function counts(array $filters, ?array $scope = null): array
    {
        $types = $this->scopedTypes($scope);
        $found = DB::query()
            ->fromSub($this->union($types, $filters), 'archive_rows')
            ->select('archive_type')
            ->selectRaw('COUNT(*) AS aggregate')
            ->groupBy('archive_type')
            ->pluck('aggregate', 'archive_type');

        return collect($types)->mapWithKeys(fn (string $type): array => [$type => (int) ($found[$type] ?? 0)])->all();
    }

    /**
     * @param  list<string>|null  $scope
     * @return list<string>
     */
    private function scopedTypes(?array $scope): array
    {
        return $scope === null
            ? array_keys(self::SPECS)
            : array_values(array_filter(array_keys(self::SPECS), fn (string $type): bool => in_array($type, $scope, true)));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, object{archive_type: string, archive_id: int|string, archived_at: string}>
     */
    public function page(array $filters, string $sort, string $direction, int $page, int $perPage): Collection
    {
        $type = $filters['type'] ?? null;
        $types = $type === null ? $this->scopedTypes($filters['types'] ?? null) : [$type];
        $query = DB::query()->fromSub($this->union($types, $filters), 'archive_rows');

        if ($sort === 'type') {
            $query->orderBy('archive_type', $direction)->orderByDesc('archived_at');
        } else {
            $query->orderBy('archived_at', $direction)->orderBy('archive_type');
        }

        return $query->orderBy('archive_id', $direction)
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get();
    }

    /**
     * @param  list<string>  $types
     * @param  array<string, mixed>  $filters
     */
    private function union(array $types, array $filters): Builder
    {
        $queries = array_map(fn (string $type): Builder => $this->projection($type, $filters), $types);
        $union = array_shift($queries);
        foreach ($queries as $query) {
            $union->unionAll($query);
        }

        return $union;
    }

    /** @param array<string, mixed> $filters */
    private function projection(string $type, array $filters): Builder
    {
        if ($type === 'buildings') {
            return $this->buildings($filters);
        }
        [$table, $department, $program, $semester, $searchable] = self::SPECS[$type];
        $query = DB::table("{$table} as r")->whereNotNull('r.deleted_at')
            ->selectRaw("'{$type}' AS archive_type, r.id AS archive_id, r.deleted_at AS archived_at");
        if ($type === 'rooms') {
            $query->where(fn (Builder $rooms) => $rooms->whereNull('r.building_key')->orWhereExists(fn (Builder $live) => $live
                ->from('rooms as live')->whereNull('live.deleted_at')->whereColumn('live.building_key', 'r.building_key')));
        }

        $this->applyRecordFilters($query, $filters, $department, $program, $semester, $searchable);

        return $this->applyDateFilters($query, $filters, 'r.deleted_at');
    }

    private function buildings(array $filters): Builder
    {
        // Compute identity and date before applying filters to the whole group.
        $groups = DB::table('rooms')->whereNotNull('building_key')->groupBy('building_key')
            ->selectRaw('building_key, MIN(id) AS archive_id, MAX(deleted_at) AS archived_at')
            ->havingRaw('COUNT(*) = COUNT(deleted_at)');
        $query = DB::query()->fromSub($groups, 'buildings')
            ->selectRaw("'buildings' AS archive_type, archive_id, archived_at");

        if (array_intersect_key($filters, array_flip(['department_id', 'program_id', 'semester_id', 'search'])) !== []) {
            $query->whereExists(function (Builder $rooms) use ($filters): void {
                $rooms->from('rooms as r')->whereColumn('r.building_key', 'buildings.building_key');
                [, $department, $program, $semester, $searchable] = self::SPECS['buildings'];
                $this->applyRecordFilters($rooms, $filters, $department, $program, $semester, $searchable);
            });
        }

        return $this->applyDateFilters($query, $filters, 'archived_at');
    }

    private function applyRecordFilters(Builder $query, array $filters, ?string $department, ?string $program, ?string $semester, array $searchable): void
    {
        foreach (['department_id' => $department, 'program_id' => $program, 'semester_id' => $semester] as $filter => $column) {
            if (! isset($filters[$filter])) {
                continue;
            }
            $column === null ? $query->whereRaw('1 = 0') : $query->where($column, (int) $filters[$filter]);
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->where(function (Builder $query) use ($searchable, $pattern): void {
                foreach ($searchable as $column) {
                    $query->orWhereRaw("{$column} LIKE ? ESCAPE '!'", [$pattern]);
                }
            });
        }
    }

    private function applyDateFilters(Builder $query, array $filters, string $column): Builder
    {
        if (isset($filters['archived_from'])) {
            $query->where($column, '>=', Carbon::parse($filters['archived_from'])->startOfDay());
        }
        if (isset($filters['archived_to'])) {
            $query->where($column, '<', Carbon::parse($filters['archived_to'])->startOfDay()->addDay());
        }
        return $query;
    }
}
