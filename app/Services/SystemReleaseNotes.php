<?php

namespace App\Services;

use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use JsonException;

class SystemReleaseNotes
{
    public function read(string $path): array
    {
        $manifest = $this->readObject($path);
        if (($manifest['status'] ?? null) !== 'published') {
            return $manifest;
        }

        $modulePaths = File::glob(substr($path, 0, -strlen('.json')).'/*.json');
        if ($modulePaths === false) {
            throw new FileNotFoundException('Could not list the release note files.');
        }
        if ($modulePaths === []) {
            return $manifest;
        }

        $updates = Validator::make(['updates' => Arr::get($manifest, 'updates', [])], [
            'updates' => ['array', 'list'],
        ])->validate()['updates'];

        foreach ($modulePaths as $modulePath) {
            $module = Validator::make($this->readObject($modulePath), [
                'module' => ['required', 'string'],
                'changes' => ['required', 'array', 'list'],
                'changes.*' => ['required', 'array:category,description,roles'],
            ])->validate();

            foreach ($module['changes'] as $change) {
                $updates[] = ['module' => $module['module'], ...$change];
            }
        }

        $manifest['updates'] = $updates;

        return $manifest;
    }

    private function readObject(string $path): array
    {
        try {
            $data = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new JsonException(basename($path).': '.$exception->getMessage(), previous: $exception);
        }

        if (! is_array($data) || array_is_list($data)) {
            throw new JsonException(basename($path).': Expected a JSON object.');
        }

        return $data;
    }
}
