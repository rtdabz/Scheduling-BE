<?php

namespace App\Services;

use App\Models\SystemRelease;
use App\Support\CapabilityRegistry;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use JsonException;

class SystemReleasePublisher
{
    public function __construct(private readonly CapabilityRegistry $capabilities, private readonly SystemReleaseNotes $notes) {}

    public function publishBundled(): void
    {
        $paths = File::glob(base_path('releases/v*.json'));
        if (! $paths) {
            return;
        }

        $pathsByVersion = array_combine(array_map(fn (string $path) => basename($path, '.json'), $paths), $paths);
        $storedVersions = SystemRelease::query()->whereIn('version', array_keys($pathsByVersion))->pluck('version')->all();
        $newPaths = array_diff_key($pathsByVersion, array_fill_keys($storedVersions, true));

        $manifests = [];
        foreach ($newPaths as $version => $path) {
            try {
                $manifest = $this->readManifest($path, $version);
                if ($manifest !== null) {
                    $manifests[] = $manifest;
                }
            } catch (FileNotFoundException|JsonException|ValidationException $error) {
                Log::warning('Skipped an invalid system release manifest.', [
                    'file' => basename($path),
                    'error' => $error->getMessage(),
                ]);
            }
        }

        // Publish a batch oldest first so release IDs also order releases published in the same second.
        usort($manifests, fn (array $first, array $second) => strcmp($first['release_date'], $second['release_date'])
            ?: version_compare(substr($first['version'], 1), substr($second['version'], 1)));
        foreach ($manifests as $manifest) {
            $this->publish($manifest);
        }
    }

    private function readManifest(string $path, string $version): ?array
    {
        $manifest = $this->notes->read($path);
        if (($manifest['status'] ?? null) === 'draft') {
            return null;
        }

        $roles = array_keys($this->capabilities->roleDefaults());
        if (is_string($manifest['version'] ?? null)) {
            $manifest['version'] = 'v'.Str::chopStart(Str::lower(trim($manifest['version'])), 'v');
        }

        $validated = Validator::make($manifest, [
            'version' => ['required', 'string', 'max:64', 'regex:/\Av(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)(?:-[a-z0-9]+(?:[.-][a-z0-9]+)*)?\z/'],
            'title' => ['required', 'string', 'max:160'],
            'release_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:9999-12-31'],
            'summary' => ['required', 'string', 'max:500'],
            'status' => ['required', Rule::in(['published'])],
            'updates' => ['required', 'array', 'list', 'max:250'],
            'updates.*' => ['required', 'array:module,category,description,roles'],
            'updates.*.module' => ['required', 'string', 'max:100'],
            'updates.*.category' => ['required', Rule::in(['new', 'improved', 'fixed', 'changed'])],
            'updates.*.description' => ['required', 'string', 'max:2000'],
            'updates.*.roles' => ['required', 'array', 'list', 'max:'.count($roles)],
            'updates.*.roles.*' => ['required', 'string', Rule::in($roles)],
        ])->validate();

        if ($validated['version'] !== $version) {
            throw ValidationException::withMessages(['version' => 'The version must match the manifest filename.']);
        }

        $modules = [];
        foreach ($validated['updates'] as $index => &$update) {
            $module = Str::squish($update['module']);
            if ($module === '') {
                throw ValidationException::withMessages(["updates.{$index}.module" => 'Enter a module name.']);
            }

            $update['module'] = $modules[Str::lower($module)] ??= $module;
            $update['description'] = trim($update['description']);
            $update['roles'] = array_values(array_unique($update['roles']));
            sort($update['roles'], SORT_STRING);
        }
        unset($update);

        $validated['title'] = trim($validated['title']);
        $validated['summary'] = trim($validated['summary']);

        return $validated;
    }

    private function publish(array $manifest): void
    {
        $updates = array_map(fn (array $update) => [
            'module_name' => $update['module'],
            'category' => $update['category'],
            'description' => $update['description'],
            'roles' => $update['roles'],
        ], $manifest['updates']);
        $fields = Arr::only($manifest, ['version', 'title', 'release_date', 'summary']);
        ksort($fields);
        $hash = hash('sha256', json_encode([$fields, $updates], JSON_THROW_ON_ERROR));

        DB::transaction(function () use ($fields, $hash, $updates): void {
            $release = SystemRelease::query()->createOrFirst(['version' => $fields['version']], [
                ...$fields,
                'status' => 'published',
                'published_at' => now(),
                'manifest_hash' => $hash,
            ]);

            if (! $release->wasRecentlyCreated) {
                if ($release->manifest_hash !== $hash) {
                    Log::warning('Skipped conflicting system release notes for an existing version.', ['version' => $release->version]);
                }

                return;
            }

            foreach ($updates as $update) {
                $change = $release->updates()->create(Arr::except($update, ['roles']));
                DB::table('system_release_update_roles')->insert(array_map(fn (string $role) => [
                    'system_release_update_id' => $change->id,
                    'role' => $role,
                ], $update['roles']));
            }
        }, attempts: 3);
    }
}
