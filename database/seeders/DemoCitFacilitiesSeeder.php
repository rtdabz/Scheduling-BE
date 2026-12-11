<?php

namespace Database\Seeders;

use App\Models\Departments;
use App\Models\Rooms;
use App\Services\Scheduling\Support\DepartmentCourseRules;
use App\Services\Scheduling\Support\SchedulingPolicy;
use App\Support\DemoAccess;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DemoCitFacilitiesSeeder extends Seeder
{
    public function run(): void
    {
        if (! DemoAccess::enabled()) {
            throw new RuntimeException('CIT demo facilities require APP_ENV=demo and a separate SQLite database.');
        }

        DB::transaction(function (): void {
            $cit = Departments::query()->where('department_code', 'CIT')->sole();
            $rooms = [
                'IT 105' => ['Building 4', 'lecture', 'not available'],
                'NB 1' => ['New Building', 'lecture', 'available'],
                'NEE 204' => ['NEE Building', 'lecture', 'available'],
                'CompLab1' => ['Building 4', 'laboratory', 'available'],
                'CompLab2' => ['Building 4', 'laboratory', 'available'],
                'CompLab3' => ['Building 4', 'laboratory', 'available'],
                'CompLab4' => ['Building 4', 'laboratory', 'available'],
            ];

            foreach ($rooms as $code => [$building, $type, $status]) {
                $cit->rooms()->updateOrCreate(['room_code' => $code], [
                    'building' => $building,
                    'room_type' => $type,
                    'status' => $status,
                    'allow_lecture_usage' => $type === 'laboratory',
                ]);
            }
            Rooms::firstOrCreate(['room_code' => 'FIELD'], ['room_type' => 'field', 'status' => 'available']);

            $bsit = $cit->programs()->where('code', 'BSIT')->sole();
            foreach (['PATH FIT 1', 'PRAC 101'] as $code) {
                $course = $bsit->courses()->where('course_code', $code)->sole();
                DepartmentCourseRules::put($cit->id, $course->id, null, ['is_field' => true]);
            }
        });

        SchedulingPolicy::clearFieldCourseCache();
    }
}
