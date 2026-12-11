<?php

namespace App\Console\Commands;

use App\Models\Departments;
use App\Models\User;
use App\Support\ApiCache;
use App\Support\DemoAccess;
use App\Support\DemoRuntime;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class SyncDemoRoster extends Command
{
    protected $signature = 'demo:sync-roster {--export : Export registered appointments from the regular application}';

    protected $description = 'Refresh demo accounts from the registered academic appointments';

    public function handle(): int
    {
        $export = (bool) $this->option('export');
        if ($export ? app()->environment('demo') || DemoRuntime::active() : ! DemoAccess::enabled()) {
            $this->error('Export from the regular application and import into the isolated demo.');

            return self::FAILURE;
        }

        $path = config('demo.roster_path') ?: storage_path('app/private/demo-roster.json');
        if (! $export && ! File::isFile($path)) {
            $this->error('The demo roster file is missing.');

            return self::FAILURE;
        }

        try {
            $count = $export ? $this->exportRoster($path) : $this->importRoster($path);
        } catch (Throwable) {
            $this->error('Could not synchronize the demo roster. Check the roster file and academic appointment slots.');

            return self::FAILURE;
        }

        $this->info(($export ? 'Exported' : 'Synced')." {$count} registered appointments.");

        return self::SUCCESS;
    }

    private function exportRoster(string $path): int
    {
        $accounts = User::query()->where('is_active', true)->whereIn('role', DemoAccess::ROSTER_ROLES)
            ->whereHas('department')
            ->where(fn ($query) => $query->where('role', '!=', 'program_head')->orWhereHas('program',
                fn ($program) => $program->whereColumn('programs.department_id', 'users.department_id'),
            ))
            ->with(['department:id,department_code,department_name', 'program:id,code,name,major'])
            ->orderBy('id')->get(['id', 'name', 'role', 'department_id', 'program_id']);

        $rows = $accounts->map(fn (User $user): array => [
            'source_id' => $user->id,
            'name' => $user->name,
            'role' => $user->role,
            'department' => $user->department->only(['department_code', 'department_name']),
            'program' => $user->role === 'program_head' ? $user->program->only(['code', 'name', 'major']) : null,
        ]);

        File::replace($path, json_encode(['accounts' => $rows], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 0600);

        return $rows->count();
    }

    private function importRoster(string $path): int
    {
        $roster = Validator::make(json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR), [
            'accounts' => ['present', 'array', 'list'],
            'accounts.*.source_id' => ['required', 'integer', 'min:1', 'distinct'],
            'accounts.*.name' => ['required', 'string', 'max:255'],
            'accounts.*.role' => ['required', Rule::in(DemoAccess::ROSTER_ROLES)],
            'accounts.*.department' => ['required', 'array:department_code,department_name'],
            'accounts.*.department.department_code' => ['required', 'string', 'max:255'],
            'accounts.*.department.department_name' => ['required', 'string', 'max:255'],
            'accounts.*.program' => ['required_if:accounts.*.role,program_head', 'nullable', 'array:code,name,major'],
            'accounts.*.program.code' => ['required_with:accounts.*.program', 'string', 'max:255'],
            'accounts.*.program.name' => ['nullable', 'string', 'max:255'],
            'accounts.*.program.major' => ['nullable', 'string', 'max:255'],
        ])->validate()['accounts'];

        $starters = collect(DemoAccess::campusSnapshot()['accounts'])->whereIn('role', DemoAccess::ROSTER_ROLES)->pluck('username');

        $changed = DB::transaction(function () use ($roster, $starters): bool {
            $managed = User::withTrashed()->where(fn ($query) => $query->whereIn('username', $starters)
                ->orWhere('username', 'like', DemoAccess::ROSTER_USERNAME_PREFIX.'%'))->get()->keyBy('username');
            $pending = [];
            $changed = false;

            foreach ($roster as $row) {
                $department = Departments::firstOrCreate(
                    ['department_code' => $row['department']['department_code']],
                    ['department_name' => $row['department']['department_name']],
                );
                $program = $row['role'] === 'program_head' ? $department->programs()->firstOrCreate(
                    ['code' => $row['program']['code'], 'major' => $row['program']['major'] ?? ''],
                    ['name' => $row['program']['name'] ?? null],
                ) : null;
                $username = DemoAccess::ROSTER_USERNAME_PREFIX.hash_hmac('sha256', (string) $row['source_id'], (string) config('app.key'));
                $account = $managed->pull($username) ?? new User(['username' => $username, 'password' => Str::random(64)]);
                $scope = ['role' => $row['role'], 'department_id' => $department->id, 'program_id' => $program?->id];
                if ($account->exists && $account->is_active && array_diff_assoc($scope, $account->only(array_keys($scope))) !== []) {
                    $this->deactivate($account);
                }
                $pending[] = [$account, $scope + ['name' => $row['name'], 'is_active' => true, 'allow_google_login' => false]];
            }

            foreach ($managed as $account) {
                if ($account->is_active) {
                    $this->deactivate($account);
                    $changed = true;
                }
            }

            foreach ($pending as [$account, $attributes]) {
                $account->fill($attributes);
                if ($account->trashed()) {
                    $account->restore();
                    $changed = true;
                } elseif ($account->isDirty()) {
                    $account->save();
                    $changed = true;
                }
            }

            return $changed;
        }, 3);

        if ($changed) {
            ApiCache::forgetGroups(['initial.data', 'departments.index', 'faculty.index']);
        }

        return count($roster);
    }

    private function deactivate(User $account): void
    {
        $account->forceFill(['is_active' => false, 'remember_token' => null])->save();
        $account->tokens()->delete();
    }
}
