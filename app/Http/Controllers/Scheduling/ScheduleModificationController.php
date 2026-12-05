<?php

namespace App\Http\Controllers\Scheduling;

use App\Exceptions\ScheduleConflictException;
use App\Http\Controllers\Controller;
use App\Models\ScheduleSubmission;
use App\Services\Scheduling\Schedule\ApprovedScheduleModification;
use App\Services\Scheduling\Support\SchedulingPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ScheduleModificationController extends Controller
{
    public function __construct(private readonly ApprovedScheduleModification $modifications) {}

    public function start(Request $request, ScheduleSubmission $submission): JsonResponse
    {
        $request->validate(['expected_active_semester_id' => 'required|integer|min:1']);

        return $this->respond(fn () => $this->modifications->start($request, $submission), 201);
    }

    public function move(Request $request, ScheduleSubmission $submission, string $draft): JsonResponse
    {
        $placement = $request->validate([
            'expected_active_semester_id' => 'required|integer|min:1',
            'revision' => 'required|integer|min:0',
            'meeting' => 'required|array:id,day,start_time,room_id',
            'meeting.id' => 'required|integer|min:1',
            'meeting.day' => ['required', Rule::in(SchedulingPolicy::PERSISTABLE_DAYS)],
            'meeting.start_time' => 'required|date_format:H:i',
            'meeting.room_id' => 'present|nullable|integer|min:1',
        ]);

        return $this->respond(fn () => $this->modifications->move($request, $submission, $draft, $placement));
    }

    public function confirm(Request $request, ScheduleSubmission $submission, string $draft): JsonResponse
    {
        $input = $request->validate([
            'expected_active_semester_id' => 'required|integer|min:1',
            'revision' => 'required|integer|min:0',
            'reason' => 'required|string|max:2000',
            'confirmed' => 'required|accepted',
        ]);

        return $this->respond(fn () => $this->modifications->confirm($request, $submission, $draft, $input));
    }

    public function discard(Request $request, ScheduleSubmission $submission, string $draft): JsonResponse
    {
        $this->modifications->discard($request, $submission, $draft);

        return response()->json(null, 204);
    }

    private function respond(callable $operation, int $status = 200): JsonResponse
    {
        try {
            return response()->json(['data' => $operation()], $status)->header('Cache-Control', 'no-store, private');
        } catch (ScheduleConflictException $conflict) {
            return response()->json($conflict->payload(), 422);
        }
    }
}
