<?php

namespace App\Http\Resources;

use App\Models\SystemReleaseUpdate;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SystemReleaseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'version' => $this->version,
            'title' => $this->title,
            'release_date' => $this->release_date->toDateString(),
            'summary' => $this->summary,
            'published_at' => $this->published_at?->toISOString(),
            'modules' => $this->whenLoaded('updates', fn () => $this->updates->groupBy('module_name')
                ->map(fn (Collection $updates) => [
                    'name' => $updates->first()->module_name,
                    'changes' => $updates->map(fn (SystemReleaseUpdate $update) => [
                        'category' => $update->category,
                        'description' => $update->description,
                    ])->values(),
                ])->values()),
        ];
    }
}
