<?php

namespace App\Console\Commands;

use App\Models\Course;
use App\Models\Curriculum;
use App\Models\Departments;
use App\Models\Faculty;
use App\Models\Program;
use App\Models\Rooms;
use App\Models\Sections;
use App\Models\Semester;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProvisionDemoAccess extends Command
{
    protected $signature = 'demo:provision';

    protected $description = 'Create five role accounts and sample data in a freshly migrated demo database';

    public function handle(RoleSeeder $roles): int
    {
        if (! app()->environment('demo') || DB::getDriverName() !== 'sqlite') {
            $this->error('Demo provisioning requires APP_ENV=demo and a separate SQLite database.');

            return self::FAILURE;
        }

        $credentials = DB::transaction(function () use ($roles): ?array {
            if (User::withTrashed()->exists() || Departments::withTrashed()->exists() || Semester::withTrashed()->exists()) {
                return null;
            }

            $roles->run();

            $semester = Semester::create([
                'academic_year' => '2026-2027',
                'semester' => '1st',
                'is_active' => true,
            ]);
            $computing = Departments::create(['department_code' => 'DCOMP', 'department_name' => 'Demo College of Computing']);
            $engineering = Departments::create(['department_code' => 'DENG', 'department_name' => 'Demo College of Engineering']);

            $informationTechnology = $this->createSampleProgram($computing, $semester, 'BSIT', 'Information Technology', 'Programming Fundamentals', 'Alex');
            $this->createSampleProgram($computing, $semester, 'BSIS', 'Information Systems', 'Business Information Systems', 'Casey');
            $this->createSampleProgram($engineering, $semester, 'BSCE', 'Civil Engineering', 'Engineering Drawing', 'Morgan');

            $accounts = [
                ['vpaa', 'VPAA', null, null],
                ['dean', 'Dean', $computing, null],
                ['secretary', 'Secretary', $computing, null],
                ['program_head', 'Program Head', $computing, $informationTechnology],
                ['director', 'Director', $engineering, null],
            ];

            $credentials = [];
            foreach ($accounts as [$role, $label, $department, $program]) {
                $username = 'demo.'.str_replace('_', '-', $role);
                $password = Str::random(24);
                User::create([
                    'name' => "Demo {$label}",
                    'first_name' => 'Demo',
                    'last_name' => $label,
                    'username' => $username,
                    'password' => $password,
                    'role' => $role,
                    'department_id' => $department?->id,
                    'program_id' => $program?->id,
                    'is_active' => true,
                ]);
                $credentials[] = [$label, $username, $password];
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

    private function createSampleProgram(
        Departments $department,
        Semester $semester,
        string $code,
        string $name,
        string $courseName,
        string $instructorName,
    ): Program {
        $program = $department->programs()->create(['code' => $code, 'name' => $name]);
        $scope = ['department_id' => $department->id, 'program_id' => $program->id];
        $curriculum = Curriculum::create($scope + [
            'name' => "{$name} Demo Curriculum",
            'code' => "DEMO-{$code}",
            'effective_school_year' => $semester->academic_year,
            'status' => 'active',
        ]);
        $course = Course::create($scope + [
            'course_code' => "{$code} 101",
            'course_name' => $courseName,
            'course_category' => 'major',
            'units' => 3,
            'lecture_hours' => 3,
            'year_level' => '1',
            'semester' => $semester->semester,
        ]);
        $curriculum->courses()->attach($course, ['year_level' => 1, 'semester' => 1, 'lecture_units' => 3]);

        Sections::create($scope + [
            'section_name' => "{$code} 1A",
            'year_level' => '1',
            'semester' => $semester->semester,
            'semester_id' => $semester->id,
            'curriculum_id' => $curriculum->id,
            'status' => 'active',
        ]);
        Faculty::create($scope + [
            'first_name' => $instructorName,
            'last_name' => 'Sample',
            'employment_type' => 'full-time',
        ]);
        Rooms::create([
            'department_id' => $department->id,
            'building' => 'Demo Academic Building',
            'room_code' => "{$code} 101",
            'room_type' => 'lecture',
        ]);

        return $program;
    }
}
