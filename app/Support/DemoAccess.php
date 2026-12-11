<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class DemoAccess
{
    public const TOKEN_NAME = 'wicars-demo';

    public const ROSTER_ROLES = ['dean', 'secretary', 'program_head'];

    public const ROSTER_USERNAME_PREFIX = 'demo.roster.';

    public const USERNAMES = [
        'vpaa' => 'demo.vpaa',
        'dean' => 'demo.dean',
        'secretary' => 'demo.secretary',
        'program_head' => 'demo.program-head',
        'director' => 'demo.director',
    ];

    public static function enabled(): bool
    {
        if (DemoRuntime::active()) {
            return DB::getDefaultConnection() === DemoDatabase::CONNECTION && DB::getDriverName() === 'mysql';
        }

        return app()->environment('demo') && DB::getDriverName() === 'sqlite';
    }

    public static function campusSnapshot(): array
    {
        return json_decode(File::get(database_path('seeders/fixtures/demo-campus.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return Collection<int, User> */
    public static function accounts(?int $accountId = null, ?string $role = null): Collection
    {
        $predefined = array_column(self::campusSnapshot()['accounts'], 'role', 'username');
        $usernames = $role === null ? array_keys($predefined) : [self::USERNAMES[$role]];

        return User::query()
            ->where(function ($query) use ($usernames, $role): void {
                $query->whereIn('username', $usernames);
                if ($role === null || in_array($role, self::ROSTER_ROLES, true)) {
                    $query->orWhere(fn ($roster) => $roster->where('username', 'like', self::ROSTER_USERNAME_PREFIX.'%')
                        ->whereIn('role', self::ROSTER_ROLES));
                }
            })
            ->whereIn('role', array_keys(self::USERNAMES))
            ->where('is_active', true)
            ->when($role !== null, fn ($query) => $query->where('role', $role))
            ->when($accountId !== null, fn ($query) => $query->whereKey($accountId))
            ->with(['department:id,department_code,department_name', 'program:id,code,name,major,department_id', 'roles:id,name,guard_name'])
            ->orderBy('id')
            ->get()
            ->filter(function (User $user) use ($predefined): bool {
                if (isset($predefined[$user->username]) && $predefined[$user->username] !== $user->role) {
                    return false;
                }

                if (! $user->roles->contains(fn ($role): bool => $role->name === $user->role && $role->guard_name === 'api')) {
                    return false;
                }

                return match ($user->role) {
                    'vpaa' => $user->department_id === null && $user->program_id === null,
                    'program_head' => $user->department !== null && $user->program?->department_id === $user->department_id,
                    default => $user->department !== null && $user->program_id === null,
                };
            })->values();
    }
}
