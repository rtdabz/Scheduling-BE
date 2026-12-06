<?php

namespace App\Http\Controllers\Rooms;

use App\Http\Controllers\Controller;
use App\Models\RoomRecoveryPlan;
use App\Models\Rooms;
use App\Models\Schedule;
use App\Models\Semester;
use App\Services\RoomRecoveryService;
use App\Services\Scheduling\Schedule\ScheduleAuthorizationService;
use App\Services\Scheduling\Support\RoomAccessPolicy;
use App\Services\Scheduling\Support\SchedulingPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

class RoomRecoveryController extends Controller
{
    public function __construct(private readonly RoomRecoveryService $recovery) {}

    public function index(Request $request)
    {
        $input = $request->validate(['semester_id' => 'nullable|integer|exists:semesters,id', 'include_schedules' => 'sometimes|boolean']);
        $activeId = (int) Semester::current()?->id;
        $semesterId = (int) ($input['semester_id'] ?? $activeId);
        $historical = $semesterId > 0 && $semesterId !== $activeId;
        $auth = app(ScheduleAuthorizationService::class);
        $roomData = $this->reachableRooms($request, $semesterId)->orderBy('room_code')
            ->get(['id', 'room_code', 'room_type', 'status', 'department_id', 'created_at']);
        $models = $semesterId > 0
            ? $this->recovery->readable($request)->where('schedules.semester_id', $semesterId)
                // Temporarily online classes still need a room after closure or grant revocation.
                ->where(fn ($query) => $query->where('mode', 'on-site')->orWhereNotNull('schedules.displaced_room_id'))
                ->with(['course', 'section', 'room', 'displacedRoom'])->orderBy('schedules.id')->get()
            : new Collection;
        $problems = $this->recovery->roomProblems($models);
        // On-site classes left as Room TBA need a room even without a closure incident.
        $roomTbaCount = $models->filter(fn ($row) => $problems[$row->id] && $row->mode === 'on-site' && $row->room_id === null && ! $row->isTemporarilyOnline())->count();
        $transfers = $this->recovery->transfers($request, $semesterId);
        $pending = [];
        foreach ($transfers as $transfer) {
            if ($transfer['status'] === 'pending_dean') {
                foreach ($transfer['schedule_ids'] as $id) {
                    $pending[$id] = ['id' => $transfer['id'], 'status' => $transfer['status']];
                }
            }
        }
        // Who may reassign each row follows program ownership (the Program Head's program, or for
        // the office the programs without one); other rows are listed read-only.
        $writable = collect($auth->writableScheduleIdsAmong($request, $models))->flip();
        $rows = $request->boolean('include_schedules')
            ? $models->map(function ($row) use ($problems, $pending, $writable, $historical) {
                $needsAttention = $problems[$row->id];
                $reason = ! $needsAttention ? null : match (true) {
                    $row->isTemporarilyOnline() => 'Temporarily online: room unavailable',
                    $row->room === null => 'Room TBA: room required',
                    $row->room->status !== 'available' => 'Room unavailable',
                    default => 'Room access or type needs review',
                };

                return [
                    'id' => $row->id, 'course' => $row->course?->course_code, 'section' => $row->section?->section_name,
                    'room' => $row->isTemporarilyOnline() ? RoomRecoveryService::temporaryOnlineLabel($row->displacedRoom?->room_code)
                        : ($row->room?->room_code ?? 'Room TBA'),
                    'room_id' => $row->room_id, 'displaced_room_id' => $row->displaced_room_id,
                    'mode' => $row->mode, 'temporarily_online' => $row->isTemporarilyOnline(),
                    'original_room' => $row->displacedRoom?->room_code, 'displaced_at' => $row->displaced_at?->toISOString(),
                    'day' => $row->day, 'start_time' => $row->start_time,
                    'end_time' => $row->end_time, 'meeting_type' => $row->meeting_type, 'status' => $row->status,
                    'department_id' => $row->department_id, 'needs_attention' => $needsAttention,
                    'revision_required' => $this->recovery->requiresRevision($row),
                    'can_reassign' => ! $historical && $writable->has((int) $row->id),
                    'pending_transfer_id' => $pending[$row->id]['id'] ?? null,
                    'pending_transfer_status' => $pending[$row->id]['status'] ?? null,
                    'room_status' => $row->isTemporarilyOnline() ? $row->displacedRoom?->status : $row->room?->status, 'attention_reason' => $reason,
                    'required_room_type' => $row->course
                        ? SchedulingPolicy::effectiveRoomType($row->course, $row->department_id, $row->meeting_type)
                        : null,
                ];
            })->all() : [];

        return response()->json(['cases' => $this->recovery->cases($request, $semesterId, $historical),
            'semester_id' => $semesterId, 'active_semester_id' => $activeId, 'transfers' => $transfers,
            'pending_count' => count(array_filter($problems)), 'room_tba_count' => $roomTbaCount,
            'semesters' => Semester::withTrashed()->orderByDesc('academic_year')->orderByDesc('id')
                ->get(['id', 'academic_year', 'semester', 'is_active', 'deleted_at']),
            'rooms' => $roomData, 'new_rooms' => $roomData->filter(fn ($room) => $room->status === 'available' && $room->created_at?->gte(now()->subDays(14)))->values(),
            'schedules' => $rows]);
    }

    public function occupancy(Request $request, int $room)
    {
        $input = $request->validate(['semester_id' => 'required|integer|exists:semesters,id']);
        $semesterId = (int) $input['semester_id'];
        $this->reachableRooms($request, $semesterId)->findOrFail($room, ['id']);

        $bookings = $this->roomBookings($room, $semesterId)
            ->get(['id', 'day', 'start_time', 'end_time']);
        $visible = $this->recovery->readable($request)->whereKey($bookings->modelKeys())
            ->with(['course:id,course_code', 'section:id,section_name'])
            ->get(['schedules.id', 'course_id', 'section_id'])->keyBy('id');

        return response()->json($bookings->map(function (Schedule $booking) use ($visible): array {
            $schedule = $visible->get($booking->id);
            $label = trim(($schedule?->course?->course_code ?? '').' '.($schedule?->section?->section_name ?? ''));

            return [
                'id' => $schedule?->id,
                'day' => $booking->day,
                'start_time' => $booking->start_time,
                'end_time' => $booking->end_time,
                'label' => $label !== '' ? $label : 'Occupied',
            ];
        }));
    }

    public function transferRoom(Request $request, RoomRecoveryPlan $plan, int $room)
    {
        $this->recovery->authorizeReview($request, $plan);
        abort_unless(in_array($plan->status, RoomRecoveryPlan::PENDING_STATUSES, true), 404);

        $proposals = collect($plan->payload['groups'])->whereIn('key', $plan->selected_groups ?? [])->flatMap(fn ($group) => $group['after']);
        $roomProposals = $proposals->filter(fn ($row) => (int) $row['room_id'] === $room && $row['mode'] === 'on-site');
        abort_if($roomProposals->isEmpty(), 404);

        $roomRecord = Rooms::with('department:id,department_name,department_code,logo')->findOrFail($room);
        // The proposed placements replace the current placements of all selected meetings in the batch.
        $bookings = $this->roomBookings($room, (int) $plan->semester_id)->whereNotIn('id', $proposals->pluck('id'))
            ->get(['id', 'semester_id', 'room_id', 'day', 'start_time', 'end_time']);
        $visible = $this->recovery->readable($request)->whereKey([...$bookings->modelKeys(), ...$roomProposals->pluck('id')])
            ->with([
                'course:id,course_code,course_name,course_category,units,lecture_hours,lab_hours',
                'section:id,section_name',
                'faculty:id,first_name,last_name,middle_name,suffix,honorific_prefix,credentials',
            ])
            ->get(['schedules.id', 'course_id', 'section_id', 'department_id', 'mode', 'status', 'faculty_id'])->keyBy('id');

        return response()->json([
            'room' => $roomRecord,
            'proposed_instructors' => (object) $roomProposals->mapWithKeys(fn ($row) => [$row['id'] => $visible->get($row['id'])?->faculty])->all(),
            'schedules' => $bookings->map(function (Schedule $booking) use ($visible) {
                $schedule = $visible->get($booking->id);

                return $booking->only(['semester_id', 'room_id', 'day', 'start_time', 'end_time']) + [
                    'id' => $schedule?->id, 'section_id' => $schedule?->section_id, 'course_id' => $schedule?->course_id,
                    'department_id' => $schedule?->department_id, 'faculty_id' => $schedule?->faculty_id, 'mode' => $schedule?->mode ?? 'on-site',
                    'status' => $schedule?->status ?? '', 'meeting_type' => $schedule?->meeting_type,
                    'section' => $schedule?->section, 'course' => $schedule?->course, 'faculty' => $schedule?->faculty, 'is_masked' => $schedule === null,
                ];
            }),
        ]);
    }

    private function roomBookings(int $room, int $semesterId): Builder
    {
        return Schedule::query()->where('room_id', $room)->where('semester_id', $semesterId)
            ->where('mode', '!=', 'online')->orderBy('day')->orderBy('start_time')->orderBy('id');
    }

    private function reachableRooms(Request $request, int $semesterId): Builder
    {
        $auth = app(ScheduleAuthorizationService::class);
        $rooms = Rooms::query()->whereNotIn('room_type', Rooms::SHARED_ROOM_TYPES);
        $auth->scopeRoomsToProgram($rooms, $request);
        if (($departmentId = $auth->departmentScope($request)) !== null) {
            app(RoomAccessPolicy::class)->scopeReachableRooms($rooms, $departmentId, $semesterId);
        }

        return $rooms;
    }

    public function close(Request $request, Rooms $room)
    {
        $input = $request->validate(['reason' => 'required|string|max:1000']);
        abort_if(trim($input['reason']) === '', 422, 'A closure reason is required.');
        $this->recovery->close($room, trim($input['reason']), $request->user()->id);

        return response()->json(['message' => 'Room marked unavailable. Its face-to-face classes now meet online until a replacement room is assigned in Reassign Room Schedule.']);
    }

    public function preview(Request $request)
    {
        $input = $request->validate([
            'schedule_ids' => 'required|array|min:1|max:30', 'schedule_ids.*' => 'required|integer|distinct|min:1',
            'destination_room_ids' => 'sometimes|array|max:50', 'destination_room_ids.*' => 'integer|distinct|min:1',
            'allow_time_changes' => 'sometimes|boolean',
        ]);

        return response()->json($this->recovery->preview($request, $input));
    }

    public function submit(Request $request, RoomRecoveryPlan $plan)
    {
        $input = $request->validate(['group_keys' => 'required|array|min:1|max:30', 'group_keys.*' => 'required|string|distinct', 'draft_only' => 'sometimes|boolean']);

        return response()->json($this->recovery->submit($request, $plan, $input['group_keys'], (bool) ($input['draft_only'] ?? false)));
    }

    public function transfers(Request $request)
    {
        $input = $request->validate(['semester_id' => 'nullable|integer|exists:semesters,id', 'plan_id' => 'sometimes|uuid']);
        $activeId = (int) Semester::current()?->id;
        $planId = $input['plan_id'] ?? null;
        $semesterId = isset($input['semester_id']) ? (int) $input['semester_id'] : ($planId === null ? $activeId : null);

        return response()->json(['transfers' => $this->recovery->transfers($request, $semesterId, $planId),
            'active_semester_id' => $activeId]);
    }

    public function approve(Request $request, RoomRecoveryPlan $plan)
    {
        return response()->json($this->recovery->approve($request, $plan));
    }

    public function reject(Request $request, RoomRecoveryPlan $plan)
    {
        $input = $request->validate(['reason' => 'required|string|max:1000']);
        abort_if(trim($input['reason']) === '', 422, 'A rejection reason is required.');

        return response()->json($this->recovery->reject($request, $plan, trim($input['reason'])));
    }
}
