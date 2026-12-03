<?php

namespace App\Services\Archive;

use App\Models\Course;
use App\Models\Departments;
use App\Models\Designation;
use App\Models\Faculty;
use App\Models\Program;
use App\Models\Rooms;
use App\Models\Semester;
use App\Models\User;
use App\Services\AdministrativeRoleSlots;
use App\Services\DesignationHierarchy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Known restore preconditions, shared by the archive list, the detail view, and the restore
 * itself. Previews run unlocked and can go stale; the restore re-runs them under its locks.
 */
final class ArchiveRestoreChecks
{
    private array $duplicates = [];

    private ?Collection $designations = null;

    private ?Collection $roleHolders = null;

    public function __construct(
        private readonly ArchiveCatalog $catalog,
        private readonly AdministrativeRoleSlots $roleSlots,
    ) {}

    /** Load the preview checks in batches. Write-side checks use fresh reads under locks. */
    public function prepare(Collection $records): void
    {
        $buildings = $records->get('buildings', collect());
        $this->catalog->loadBuildingRooms($buildings);
        $rooms = $records->get('rooms', collect())->concat($buildings->flatMap($this->catalog->archivedBuildingRooms(...)));

        foreach ([
            ['rooms', $rooms, ['room_code']],
            ['programs', $records->get('programs', collect()), ['department_id', 'code', 'major']],
            ['semesters', $records->get('semesters', collect()), ['academic_year', 'semester']],
            ['designations', $records->get('designations', collect()), ['name', 'parent_id']],
        ] as [$table, $rows, $columns]) {
            if ($rows->isEmpty()) {
                continue;
            }
            $this->duplicates[$table] = DB::table($table.' as archived')
                ->join($table.' as live', function (JoinClause $join) use ($columns): void {
                    $join->whereNull('live.deleted_at');
                    foreach ($columns as $column) {
                        $join->where(fn ($scope) => $scope->whereColumn('live.'.$column, 'archived.'.$column)
                            ->orWhere(fn ($nulls) => $nulls->whereNull('live.'.$column)->whereNull('archived.'.$column)));
                    }
                })
                ->whereIn('archived.id', $rows->pluck('id')->unique()->all())
                ->distinct()->pluck('archived.id')->flip();
        }

        $designations = $records->get('designations', collect());
        if ($designations->isNotEmpty()) {
            $this->designations = Designation::withTrashed()->withCount(['children', 'faculties'])
                ->whereKey($designations->pluck('id')->concat($designations->pluck('parent_id'))->filter()->unique()->all())->get()->keyBy('id');
        }
        if ($records->get('users', collect())->whereIn('role', User::SLOT_ROLES)->isNotEmpty()) {
            $this->roleHolders = User::query()->where('is_active', true)->whereIn('role', User::SLOT_ROLES)
                ->get(['id', 'name', 'username', 'role', 'department_id', 'program_id'])
                ->keyBy($this->roleSlot(...));
        }
    }

    /** @return list<array<string, mixed>> */
    public function blockers(string $type, Model $record, bool $locked = false): array
    {
        if ($type === 'buildings') {
            return $this->buildingBlockers($this->catalog->archivedBuildingRooms($record), $locked);
        }

        $blockers = [...$this->archivedParents($record, $locked)];

        $specific = match ($type) {
            'users' => $this->roleBlocker($record, $locked),
            'designations' => $this->designationBlockers($record, $locked),
            'programs' => $this->liveDuplicate(
                $record, $locked,
                Program::query()->where('department_id', $record->getAttribute('department_id'))
                    ->where('code', $record->getAttribute('code'))
                    ->when($record->getAttribute('major') === null, fn ($query) => $query->whereNull('major'), fn ($query) => $query->where('major', $record->getAttribute('major'))),
                'An active program in this department already uses this code and major. Rename or archive it first.',
            ),
            'rooms' => $this->liveDuplicate(
                $record, $locked,
                Rooms::query()->where('room_code', $record->getAttribute('room_code')),
                'An active room already uses this room code. Rename or archive it first.',
            ),
            'semesters' => $this->liveDuplicate(
                $record, $locked,
                Semester::query()->where('academic_year', $record->getAttribute('academic_year'))->where('semester', $record->getAttribute('semester')),
                'An active semester already covers this academic year and term.',
            ),
            default => [],
        };

        return [...$blockers, ...$specific];
    }

    /**
     * A building restores all of its archived rooms together, so any room's blocker blocks it.
     * Room-specific problems name the room; a shared archived parent is listed once.
     *
     * @param  iterable<Rooms>  $rooms
     * @return list<array<string, mixed>>
     */
    public function buildingBlockers(iterable $rooms, bool $locked = false): array
    {
        $blockers = [];
        foreach ($rooms as $room) {
            foreach ($this->blockers('rooms', $room, $locked) as $blocker) {
                if ($blocker['code'] !== 'archived_parent') {
                    $blocker['message'] = "Room {$room->room_code}: {$blocker['message']}";
                }
                $blockers[$blocker['message']] = $blocker;
            }
        }

        return array_values($blockers);
    }

    /** @return list<array<string, mixed>> */
    private function archivedParents(Model $record, bool $locked): array
    {
        $departmentColumns = $record instanceof Course ? ['department_id', 'teaching_department_id'] : ['department_id'];
        if ($record instanceof Departments || $record instanceof Designation || $record instanceof Semester) {
            $departmentColumns = [];
        }
        $programColumns = match (true) {
            $record instanceof Program, $record instanceof Departments, $record instanceof Designation, $record instanceof Semester => [],
            $record instanceof Rooms => ['home_program_id'],
            $record instanceof Course => ['program_id', 'teaching_program_id', 'teaching_source_program_id'],
            default => ['program_id'],
        };

        $blockers = [];
        foreach ($departmentColumns as $column) {
            $parent = $this->archived(Departments::class, $record->getAttribute($column), $locked);
            if ($parent !== null) {
                $blockers[] = $this->parentBlocker('departments', $parent, "Restore the {$parent->department_name} department from Archives first.");
            }
        }
        foreach ($programColumns as $column) {
            $parent = $this->archived(Program::class, $record->getAttribute($column), $locked);
            if ($parent !== null) {
                $blockers[] = $this->parentBlocker('programs', $parent, "Restore the {$parent->code} program from Archives first.");
            }
        }

        return $blockers;
    }

    /** @return list<array<string, mixed>> */
    private function roleBlocker(Model $user, bool $locked): array
    {
        $role = (string) $user->getAttribute('role');
        // Existing rule: an archived holder stays archived while the slot is filled, even if inactive.
        if (! in_array($role, AdministrativeRoleSlots::ROLES, true)) {
            return [];
        }

        $departmentId = $user->getAttribute('department_id') === null ? null : (int) $user->getAttribute('department_id');
        $programId = $user->getAttribute('program_id') === null ? null : (int) $user->getAttribute('program_id');
        $holder = $locked
            ? $this->roleSlots->lockedHolder($role, $departmentId, $programId, (int) $user->getKey())
            : ($this->roleHolders === null
                ? User::activeRoleHolder($role, $departmentId, $programId, (int) $user->getKey())
                : $this->roleHolders->get($this->roleSlot($user)));
        if ($holder === null) {
            return [];
        }

        // Name the holder's actual role: a Director blocks a Secretary restore (and vice versa).
        $label = AdministrativeRoleSlots::roleLabel((string) $holder->role);
        $shared = in_array($role, User::DEPARTMENT_OFFICE_ROLES, true)
            ? ' A department has one Secretary or one Director, not both.'
            : '';

        return [[
            'code' => 'role_occupied',
            'message' => "{$holder->name} (@{$holder->username}) is already the active {$label} for this scope.{$shared} Deactivate or archive that account first.",
            'record' => ['type' => 'users', 'id' => (int) $holder->id, 'label' => $holder->name, 'archived' => false],
        ]];
    }

    private function roleSlot(Model $user): string
    {
        $role = (string) $user->getAttribute('role');
        $scope = $user->getAttribute($role === 'program_head' ? 'program_id' : 'department_id');

        return implode('/', User::slotRolesFor($role)).':'.$scope;
    }

    /** @return list<array<string, mixed>> */
    private function designationBlockers(Model $designation, bool $locked): array
    {
        $parentId = $designation->getAttribute('parent_id');
        $parent = $parentId === null ? null : $this->designation($parentId, $locked);
        if ($parent?->trashed()) {
            return [$this->parentBlocker('designations', $parent, 'Restore its parent designation from Archives first.')];
        }
        $child = $this->designation((int) $designation->getKey(), $locked);
        $problem = DesignationHierarchy::parentProblem($parentId, $parent, $child);
        if ($problem === null && $child?->children_count > 0 && $child->faculties_count > 0) {
            $problem = 'Clear the instructor assignments from this designation before restoring it as a heading.';
        }
        if ($problem !== null) {
            return [['code' => 'designation_hierarchy', 'message' => $problem]];
        }

        return $this->liveDuplicate(
            $designation, $locked,
            Designation::query()->withSiblingName($designation->getAttribute('name'), $parentId),
            'A designation with this name already exists here. Rename it first.',
        );
    }

    /** @return list<array<string, mixed>> */
    private function designation(int $id, bool $locked): ?Designation
    {
        return ! $locked && $this->designations !== null
            ? $this->designations->get($id)
            : Designation::withTrashed()->withCount(['children', 'faculties'])->find($id);
    }

    /** @return list<array<string, mixed>> */
    private function liveDuplicate(Model $record, bool $locked, Builder $query, string $message): array
    {
        $ids = $locked ? null : ($this->duplicates[$record->getTable()] ?? null);
        $duplicate = $ids === null ? $query->exists() : $ids->has($record->getKey());

        return $duplicate ? [['code' => 'unique_conflict', 'message' => $message]] : [];
    }

    /** @return array<string, mixed> */
    private function parentBlocker(string $type, Model $parent, string $message): array
    {
        return [
            'code' => 'archived_parent',
            'message' => $message,
            'record' => [...$this->catalog->reference($type, $parent), 'archived' => $parent->trashed()],
        ];
    }

    /** @param class-string<Model> $modelClass */
    private function archived(string $modelClass, mixed $id, bool $locked): ?Model
    {
        if ($id === null) {
            return null;
        }
        if (! $locked) {
            $parent = $this->catalog->referenceData()[$modelClass === Departments::class ? 'departments' : 'programs']->get($id);

            return $parent?->trashed() ? $parent : null;
        }

        return $modelClass::onlyTrashed()->whereKey($id)->sharedLock()->first();
    }
}
