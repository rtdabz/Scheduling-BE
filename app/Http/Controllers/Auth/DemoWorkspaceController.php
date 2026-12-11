<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Curriculum;
use App\Models\Rooms;
use App\Models\Sections;
use App\Models\Semester;
use App\Models\User;
use App\Support\DemoAccess;
use Illuminate\Http\JsonResponse;

class DemoWorkspaceController extends Controller
{
    public function __invoke(): JsonResponse
    {
        abort_unless(DemoAccess::enabled(), 404);

        $accounts = DemoAccess::accounts();
        $departments = $accounts->pluck('department')->filter()->unique('id')->sortBy('department_name')->values();
        $departmentIds = $departments->pluck('id');
        $semester = Semester::current();
        $curricula = Curriculum::active()->whereIn('department_id', $departmentIds)
            ->get(['id', 'department_id', 'program_id', 'name', 'code'])->groupBy('department_id');
        $sectionCounts = $semester === null ? collect() : Sections::query()
            ->where('semester_id', $semester->id)->where('status', 'active')
            ->whereIn('curriculum_id', $curricula->flatten(1)->pluck('id'))
            ->selectRaw('department_id, curriculum_id, year_level, count(*) as total')
            ->groupBy('department_id', 'curriculum_id', 'year_level')->get()->groupBy('department_id');
        $availableRooms = Rooms::query()->where('status', 'available')
            ->where(fn ($query) => $query->whereIn('department_id', $departmentIds)
                ->orWhere(fn ($shared) => $shared->whereNull('department_id')->whereIn('room_type', Rooms::SHARED_ROOM_TYPES)))
            ->get(['department_id', 'room_type']);

        return response()->json([
            'accounts' => $accounts->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => DemoAccess::accountName($user->role, $user->department?->department_name)['name'],
                'role' => $user->role,
                'department_id' => $user->department_id,
                'program' => $user->program?->only(['id', 'code', 'name', 'major']),
            ]),
            'departments' => $departments->map(function ($department) use ($curricula, $sectionCounts, $availableRooms): array {
                $active = $curricula->get($department->id, collect());
                $curriculum = $active->count() === 1 ? $active->first() : null;
                $counts = $sectionCounts->get($department->id, collect());
                $byYear = fn ($rows) => array_map(fn (int $year): int => (int) $rows->where('year_level', $year)->sum('total'), range(1, 4));
                $rooms = $availableRooms->where('department_id', $department->id)->countBy('room_type');

                return [
                    'id' => $department->id,
                    'code' => $department->department_code,
                    'name' => $department->department_name,
                    'curriculum' => $curriculum?->only(['name', 'code']),
                    'curricula' => $active->map(fn (Curriculum $item): array => $item->only(['name', 'code', 'program_id']) + [
                        'sections_by_year' => $byYear($counts->where('curriculum_id', $item->id)),
                    ])->values(),
                    'active_curricula' => $active->count(),
                    'sections_by_year' => $byYear($counts),
                    'room_counts' => ['lecture' => $rooms->get('lecture', 0), 'laboratory' => $rooms->get('laboratory', 0)],
                ];
            }),
            'shared_rooms' => $availableRooms->whereNull('department_id')->count(),
            'semester' => $semester?->only(['academic_year', 'semester']),
        ])->header('Cache-Control', 'no-store');
    }
}
