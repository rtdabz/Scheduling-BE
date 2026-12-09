<?php

namespace App\Http\Controllers;

use App\Http\Resources\SystemReleaseResource;
use App\Models\SystemRelease;
use App\Services\SystemReleasePublisher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class SystemReleaseController extends Controller
{
    public function __construct(private readonly SystemReleasePublisher $publisher) {}

    public function pending(Request $request): JsonResponse
    {
        $this->publisher->publishBundled();

        $release = $this->publishedReleases($request)
            ->unacknowledgedBy($request->user()->id)
            ->latestPublication()->withUpdatesForRole($this->role($request))->first();

        return response()->json(['data' => $release ? new SystemReleaseResource($release) : null]);
    }

    public function acknowledge(Request $request, int $release): Response
    {
        DB::transaction(function () use ($request, $release): void {
            $this->publishedReleases($request)->sharedLock()->findOrFail($release);

            // Retrying the same acknowledgment preserves its original timestamp.
            DB::table('system_release_acknowledgments')->upsert([
                'user_id' => $request->user()->id,
                'system_release_id' => $release,
                'acknowledged_at' => now(),
            ], ['user_id', 'system_release_id'], ['user_id']);
        }, attempts: 3);

        return response()->noContent();
    }

    private function publishedReleases(Request $request): Builder
    {
        return SystemRelease::query()->publishedForRole($this->role($request))
            ->select('id', 'version', 'title', 'release_date', 'summary', 'published_at');
    }

    private function role(Request $request): string
    {
        return strtolower((string) $request->user()->role);
    }
}
