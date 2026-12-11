<?php

namespace App\Console\Commands;

use App\Models\Course;
use App\Models\CourseTeachingAssignment;
use App\Models\Curriculum;
use App\Models\Departments;
use App\Models\Faculty;
use App\Models\Rooms;
use App\Models\Sections;
use App\Models\Semester;
use App\Models\User;
use App\Support\DemoAccess;
use Database\Seeders\DemoCitFacilitiesSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class ProvisionDemoAccess extends Command
{
    protected $signature = 'demo:provision';

    protected $description = 'Create campus demo accounts and catalog data in a freshly migrated demo database';

    public function handle(RoleSeeder $roles, DemoCitFacilitiesSeeder $citFacilities): int
    {
        if (! DemoAccess::enabled()) {
            $this->error('Demo provisioning requires the isolated demo runtime or a standalone SQLite demo.');

            return self::FAILURE;
        }

        $credentials = DB::transaction(function () use ($roles, $citFacilities): ?array {
            if (User::withTrashed()->exists() || Departments::withTrashed()->exists() || Semester::withTrashed()->exists()) {
                return null;
            }

            $roles->run();
            $campus = DemoAccess::campusSnapshot();
            $catalog = json_decode(File::get(database_path('seeders/fixtures/demo-curricula.json')), true, flags: JSON_THROW_ON_ERROR);
            $semester = Semester::create($campus['semester'] + ['is_active' => true]);

            $departments = [];
            foreach ($campus['departments'] as ['code' => $code, 'name' => $name]) {
                $departments[$code] = Departments::create(['department_code' => $code, 'department_name' => $name]);
            }

            $programs = [];
            foreach ($campus['programs'] as $item) {
                $programs[$item['key']] = $departments[$item['department']]->programs()->create([
                    'code' => $item['code'], 'name' => $item['name'], 'major' => $item['major'],
                ]);
            }

            $curricula = $this->createCurricula($catalog, $departments, $programs, $semester);
            $this->createSchedulingSample($campus, $catalog, $curricula, $departments, $programs, $semester);
            $citFacilities->run();

            $credentials = [];
            foreach ($campus['accounts'] as $account) {
                $password = Str::random(24);
                User::create([
                    'name' => 'Demo '.$account['label'],
                    'first_name' => 'Demo',
                    'last_name' => $account['label'],
                    'username' => $account['username'],
                    'password' => $password,
                    'role' => $account['role'],
                    'department_id' => ($departments[$account['department']] ?? null)?->id,
                    'program_id' => ($programs[$account['program']] ?? null)?->id,
                    'is_active' => true,
                ]);
                $credentials[] = [$account['label'], $account['username'], $password];
            }

            return $credentials;
        });

        if ($credentials === null) {
            $this->error('Use a freshly migrated demo database with no accounts, departments, or academic terms.');

            return self::FAILURE;
        }

        $this->table(['Role', 'Username', 'Password'], $credentials);
        $this->info('Save the demo passwords now. They are displayed only during provisioning.');

        return self::SUCCESS;
    }

    private function createCurricula(array $catalog, array $departments, array $programs, Semester $semester): array
    {
        $curricula = [];
        foreach ($catalog as $key => $entry) {
            $department = $departments[$entry['department']];
            $program = $programs[$entry['program']] ?? null;
            $scope = ['department_id' => $department->id, 'program_id' => $program?->id];
            $curriculum = Curriculum::create($scope + ['status' => 'active'] + $entry['curriculum']);

            foreach ($entry['courses'] as $item) {
                $placement = $item['placement'];
                $course = Course::create($scope + $item['course'] + [
                    'year_level' => (string) $placement['year_level'],
                    'semester' => [1 => '1st', 2 => '2nd', 3 => 'summer'][$placement['semester']],
                ]);
                if (isset($placement['conversion_snapshot'])) {
                    $placement['conversion_snapshot']['offering_department_id'] = $department->id;
                    $placement['conversion_snapshot'] = json_encode($placement['conversion_snapshot'], JSON_THROW_ON_ERROR);
                }
                $curriculum->courses()->attach($course, $placement);

                if (isset($item['teaching'])) {
                    $teaching = $item['teaching'];
                    CourseTeachingAssignment::create([
                        'course_id' => $course->id,
                        'semester_id' => $semester->id,
                        'teaching_department_id' => $departments[$teaching['department']]->id,
                        'teaching_program_id' => ($programs[$teaching['program']] ?? null)?->id,
                        'teaching_source_program_id' => $program?->id,
                    ]);
                }
            }

            $curricula[$key] = $curriculum;
        }

        return $curricula;
    }

    private function createSchedulingSample(array $campus, array $catalog, array $curricula, array $departments, array $programs, Semester $semester): void
    {
        foreach ($campus['rooms'] as $item) {
            $room = Rooms::create([
                'room_code' => $item['code'],
                'building' => $item['building'],
                'room_type' => $item['type'],
                'status' => $item['status'],
                'allow_lecture_usage' => $item['allow_lecture_usage'],
                'department_id' => ($departments[$item['department']] ?? null)?->id,
            ]);
            if ($item['program'] !== null) {
                $room->homeProgram()->associate($programs[$item['program']])->save();
            }
        }

        $term = ['1st' => 1, '2nd' => 2, 'summer' => 3][$semester->semester];
        $sectionCounts = [];
        foreach (collect($campus['programs'])->groupBy('department') as $department => $members) {
            foreach (range(1, 4) as $year) {
                $eligible = $members->filter(function (array $item) use ($catalog, $department, $term, $year): bool {
                    $entry = $catalog[$item['key']] ?? $catalog[$department] ?? null;

                    return $entry !== null && collect($entry['courses'])->contains(
                        fn (array $course): bool => $course['course']['status'] === 'active'
                            && $course['placement']['year_level'] === $year && $course['placement']['semester'] === $term,
                    );
                })->values();

                foreach ($eligible as $index => $item) {
                    $program = $programs[$item['key']];
                    $curriculum = $curricula[$item['key']] ?? $curricula[$department];
                    $count = intdiv(5, $eligible->count()) + (int) ($index < 5 % $eligible->count());
                    foreach (array_slice(range('A', 'E'), 0, $count) as $letter) {
                        Sections::create([
                            'department_id' => $program->department_id,
                            'program_id' => $program->id,
                            'section_name' => "{$program->shortLabel()} {$year}{$letter}",
                            'year_level' => (string) $year,
                            'semester' => $semester->semester,
                            'semester_id' => $semester->id,
                            'curriculum_id' => $curriculum->id,
                            'status' => 'active',
                        ]);
                    }
                    $sectionCounts[$item['key']] = ($sectionCounts[$item['key']] ?? 0) + $count;
                }
            }
        }

        foreach ($sectionCounts as $key => $count) {
            $program = $programs[$key];
            for ($number = 1; $number <= $count; $number++) {
                Faculty::create([
                    'department_id' => $program->department_id,
                    'program_id' => $program->id,
                    'first_name' => 'Demo',
                    'last_name' => "{$program->shortLabel()} Instructor {$number}",
                    'employment_type' => 'full-time',
                ]);
            }
        }
        foreach (range(1, 4) as $number) {
            $departments['NSTP']->faculties()->create([
                'first_name' => 'Demo',
                'last_name' => "NSTP Instructor {$number}",
                'employment_type' => 'full-time',
            ]);
        }
    }
}
