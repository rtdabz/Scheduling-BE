<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Curriculum;
use App\Models\Departments;
use App\Models\Program;
use App\Models\Rooms;
use App\Models\Semester;
use App\Models\User;
use App\Services\Scheduling\Support\SchedulingPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class DemoProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_provisioning_refuses_other_environments_and_databases_with_archived_accounts(): void
    {
        $this->artisan('demo:provision')->assertFailed();
        $this->assertDatabaseEmpty('users');

        $this->app['env'] = 'demo';
        $user = User::factory()->create();
        $user->delete();

        $this->artisan('demo:provision')->assertFailed();
        $this->assertDatabaseCount('users', 1);
        $this->assertSoftDeleted($user);
        $this->assertDatabaseEmpty('departments');
    }

    public function test_demo_accounts_authenticate_with_their_normal_program_scopes(): void
    {
        $this->app['env'] = 'demo';
        $this->assertSame(0, Artisan::call('demo:provision'));
        $credentials = Artisan::output();

        $programIds = Program::pluck('id', 'code');
        $accounts = [
            'demo.vpaa' => ['vpaa', null, null, [], true],
            'demo.dean' => ['dean', 'CIT', null, [], true],
            'demo.secretary' => ['secretary', 'CIT', null, [$programIds['BSIT']], true],
            'demo.program-head' => ['program_head', 'CAS', 'BAS', [$programIds['BAS']], true],
            'demo.director' => ['director', 'NSTP', null, [], false],
            'demo.dean.cas' => ['dean', 'CAS', null, [], true],
            'demo.secretary.cas' => ['secretary', 'CAS', null, [], true],
            'demo.program-head.bscd' => ['program_head', 'CAS', 'BSCD', [$programIds['BSCD']], true],
        ];

        foreach ($accounts as $username => [$role, $department, $program, $writablePrograms, $schedulingReady]) {
            $pattern = '/\|\s*'.preg_quote($username, '/').'\s*\|\s*([A-Za-z0-9]{24})\s*\|/';
            $this->assertSame(1, preg_match($pattern, $credentials, $matches));

            $response = $this->postJson('/api/login', ['username' => $username, 'password' => $matches[1]])
                ->assertOk()
                ->assertJsonPath('user.role', $role)
                ->assertJsonPath('user.department.department_code', $department)
                ->assertJsonPath('user.program.code', $program)
                ->assertJsonPath('user.scheduling_ready', $schedulingReady)
                ->assertJsonPath('user.can_edit_program_ids', $writablePrograms);

            $this->assertEqualsCanonicalizing(config("capabilities.role_defaults.{$role}"), $response->json('user.permissions'));
        }

        $this->artisan('demo:provision')->assertFailed();
        $this->assertDatabaseCount('users', 25);
        $this->assertDatabaseCount('sections', 160);
    }

    public function test_demo_seeds_the_active_curricula_and_five_sections_per_year_level(): void
    {
        $this->app['env'] = 'demo';
        $this->artisan('demo:provision')->assertSuccessful();

        $semester = Semester::current();
        $curricula = [];
        foreach (['BSIT' => [60, range('A', 'E')], 'BAS' => [47, range('A', 'C')], 'BSCD' => [49, range('A', 'B')]] as $code => [$courseCount, $letters]) {
            $curriculum = Curriculum::query()->whereHas('program', fn ($query) => $query->where('code', $code))
                ->where('status', 'active')->sole();
            $this->assertSame($courseCount, $curriculum->courses()->count());
            $this->assertTrue($curriculum->courses()->wherePivot('semester', 2)->wherePivot('year_level', 4)->exists());
            foreach (range(1, 4) as $yearLevel) {
                $sectionNames = $curriculum->sections()->where('semester_id', $semester->id)
                    ->where('year_level', (string) $yearLevel)->where('status', 'active')->orderBy('section_name')->pluck('section_name');
                $this->assertSame(array_map(fn (string $letter): string => "{$code} {$yearLevel}{$letter}", $letters), $sectionNames->all());
                $this->assertTrue($curriculum->courses()->wherePivot('semester', 1)->wherePivot('year_level', $yearLevel)->exists());
            }
            $curricula[$code] = $curriculum;
        }

        $curriculum = $curricula['BSIT'];
        $this->assertSame('CMO-25-2015-2', $curriculum->code);
        $this->assertSame(6, $curriculum->courses()->wherePivot('semester', 3)->count());
        $courses = $curriculum->courses()->wherePivot('semester', 1)->wherePivot('year_level', 1)->get()->keyBy('course_code');
        $this->assertCount(6, $courses);
        $expected = [
            'GEC 1' => ['Understanding the Self', 'minor', 3, 3, 0],
            'IT 101' => ['Introduction to Computing', 'major', 3, 2, 1],
            'IT 102' => ['Computer Programming 1', 'major', 3, 2, 1],
            'IT 103' => ['Integrated Application Software', 'major', 3, 2, 1],
            'PATH FIT 1' => ['Movement Competency Training', 'minor', 2, 2, 0],
            'ROTC/CWTS 101' => ['Basic Army Science/CWTS', 'minor', 3, 3, 0],
        ];
        $actual = $courses->map(fn (Course $course): array => [
            $course->course_name, $course->course_category, $course->units, $course->lecture_hours, $course->lab_hours,
        ])->all();
        $this->assertEquals($expected, $actual);
        $this->assertSame(180, $courses['IT 101']->pivot->laboratory_minutes);

        $nstp = Departments::query()->where('department_code', 'NSTP')->sole();
        $this->assertDatabaseHas('course_teaching_assignments', [
            'course_id' => $courses['ROTC/CWTS 101']->id,
            'semester_id' => $semester->id,
            'teaching_department_id' => $nstp->id,
            'teaching_program_id' => null,
            'teaching_source_program_id' => $curriculum->program_id,
        ]);
    }

    public function test_passwordless_demo_sessions_are_limited_to_the_demo_environment_and_accounts(): void
    {
        $this->app['env'] = 'demo';
        $this->artisan('demo:provision')->assertSuccessful();

        $this->app['env'] = 'production';
        $this->getJson('/api/demo/workspaces')->assertNotFound();
        $this->postJson('/api/demo/session', ['role' => 'vpaa'])->assertNotFound();
        $this->assertDatabaseEmpty('personal_access_tokens');

        $this->app['env'] = 'demo';
        $this->postJson('/api/demo/session', ['role' => 'admin'])->assertUnprocessable();
        $this->postJson('/api/demo/session', ['username' => 'demo.vpaa'])->assertUnprocessable();

        User::query()->where('username', 'demo.director')->update(['is_active' => false]);
        $this->postJson('/api/demo/session', ['role' => 'director'])->assertServiceUnavailable();
        $this->assertDatabaseEmpty('personal_access_tokens');
    }

    public function test_demo_directory_lists_only_predefined_accounts_and_uses_existing_inventory(): void
    {
        $this->app['env'] = 'demo';
        $this->artisan('demo:provision')->assertSuccessful();
        $cas = Departments::query()->where('department_code', 'CAS')->sole();
        $cit = Departments::query()->where('department_code', 'CIT')->sole();
        $other = Departments::create(['department_code' => 'OTHER', 'department_name' => 'Other Department']);
        $ordinary = User::factory()->create(['username' => 'institutional-user', 'role' => 'dean', 'department_id' => $other->id]);
        $unlisted = User::factory()->create([
            'username' => 'demo.program-head.unlisted',
            'role' => 'program_head',
            'department_id' => $cit->id,
            'program_id' => Program::query()->where('code', 'BSIT')->value('id'),
        ]);
        $legacyAccount = User::query()->where('username', 'demo.vpaa')->sole();
        $legacyAccount->forceFill(['name' => 'Legacy Personal Name'])->save();
        $directory = $this->getJson('/api/demo/workspaces')->assertOk()
            ->assertJsonCount(25, 'accounts')->assertJsonCount(9, 'departments')->assertJsonPath('shared_rooms', 2)
            ->assertJsonMissing(['name' => 'Legacy Personal Name'])
            ->assertJsonFragment(['id' => $legacyAccount->id, 'name' => 'DEMO VPAA'])
            ->assertJsonMissing(['id' => $ordinary->id, 'name' => $ordinary->name])
            ->assertJsonMissing(['id' => $unlisted->id, 'name' => $unlisted->name])->json();

        $this->assertCount(8, collect($directory['accounts'])->where('role', 'dean'));
        $this->assertCount(8, collect($directory['accounts'])->where('role', 'secretary'));
        $this->assertCount(2, collect($directory['accounts'])->where('role', 'program_head')->where('department_id', $cas->id));
        $this->assertArrayNotHasKey('username', $directory['accounts'][0]);
        $this->assertArrayNotHasKey('email', $directory['accounts'][0]);
        $departments = collect($directory['departments'])->keyBy('code');
        $this->assertSame([5, 5, 5, 5], $departments['CIT']['sections_by_year']);
        $this->assertSame(['lecture' => 2, 'laboratory' => 4], $departments['CIT']['room_counts']);
        $this->assertSame(2, $departments['CAS']['active_curricula']);
        $this->assertSame([5, 5, 5, 5], $departments['COED']['sections_by_year']);
        $this->assertCount(5, $departments['COED']['curricula']);
        $this->assertSame(['lecture' => 0, 'laboratory' => 0], $departments['CCJPS']['room_counts']);
        $this->assertNull($departments['NSTP']['curriculum']);

        foreach ($directory['accounts'] as $index => $account) {
            $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.'.($index + 2)]);
            $session = $this->postJson('/api/demo/session', ['account_id' => $account['id']])->assertOk()
                ->assertJsonPath('user.id', $account['id'])->assertJsonPath('user.role', $account['role'])
                ->assertJsonPath('user.department_id', $account['department_id'])
                ->assertJsonPath('user.program.code', $account['program']['code'] ?? null);
            if ($account['role'] === 'program_head') {
                $programCurriculum = Curriculum::active()->where('program_id', $account['program']['id'])->sole();
                $this->withToken($session->json('token'))->getJson('/api/curriculum?status=active')
                    ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $programCurriculum->id);
                $this->flushHeaders();
                $this->app['auth']->forgetGuards();
            }
        }
        foreach ([$ordinary, $unlisted] as $user) {
            $this->postJson('/api/demo/session', ['account_id' => $user->id])->assertServiceUnavailable();
        }

        $this->assertDatabaseCount('sections', 160);
        $this->assertDatabaseCount('rooms', 43);
        $this->assertDatabaseCount('curriculum', 13);
    }

    public function test_director_session_uses_existing_permissions_and_cannot_be_used_outside_demo(): void
    {
        $this->app['env'] = 'demo';
        $this->artisan('demo:provision')->assertSuccessful();
        $director = User::where('role', 'director')->sole();
        $response = $this->postJson('/api/demo/session', ['account_id' => $director->id])->assertOk()
            ->assertJsonPath('user.scheduling_ready', false)->assertJsonPath('user.can_edit_program_ids', []);
        $this->assertEqualsCanonicalizing(config('capabilities.role_defaults.secretary'), $response->json('user.permissions'));

        $this->withToken($response->json('token'))->getJson('/api/activity-log')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/me')->assertOk()->assertJsonPath('department.department_code', 'NSTP');

        $this->app['env'] = 'production';
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/me')->assertUnauthorized();
    }

    public function test_demo_refuses_a_second_active_curriculum_for_the_same_department(): void
    {
        $this->app['env'] = 'demo';
        $this->artisan('demo:provision')->assertSuccessful();
        $secretary = User::where('username', 'demo.secretary')->sole();
        $payload = ['name' => 'Another Curriculum', 'code' => 'ANOTHER', 'effective_school_year' => '2026-2027'];
        $token = $this->postJson('/api/demo/session', ['account_id' => $secretary->id])->assertOk()->json('token');

        $this->withToken($token)->postJson('/api/curriculum', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame(1, Curriculum::active()->where('department_id', $secretary->department_id)->count());

        $this->app['env'] = 'production';
        Curriculum::create($payload + ['department_id' => $secretary->department_id, 'status' => 'active']);
        $this->assertSame(2, Curriculum::active()->where('department_id', $secretary->department_id)->count());
    }

    public function test_demo_uses_cit_facilities_and_field_scheduling(): void
    {
        $this->app['env'] = 'demo';
        $this->artisan('demo:provision')->assertSuccessful();

        $cit = Departments::query()->where('department_code', 'CIT')->sole();
        $rooms = $cit->rooms()->get()->keyBy('room_code');
        $this->assertEqualsCanonicalizing(['IT 105', 'NB 1', 'NEE 204', 'CompLab1', 'CompLab2', 'CompLab3', 'CompLab4'], $rooms->keys()->all());
        $this->assertSame('not available', $rooms['IT 105']->status);
        $this->assertSame('New Building', $rooms['NB 1']->building);
        foreach (range(1, 4) as $number) {
            $lab = $rooms["CompLab{$number}"];
            $this->assertSame('laboratory', $lab->room_type);
            $this->assertTrue($lab->allow_lecture_usage);
        }

        $field = Rooms::query()->where('room_code', 'FIELD')->sole();
        $this->assertNull($field->department_id);
        $this->assertSame('field', $field->room_type);
        $this->assertSame('available', $field->status);

        $bsit = $cit->programs()->where('code', 'BSIT')->sole();
        foreach (['PATH FIT 1', 'PRAC 101'] as $code) {
            $course = $bsit->courses()->where('course_code', $code)->sole();
            $this->assertSame('field', SchedulingPolicy::effectiveRoomType($course, $cit->id));
        }
    }

    public function test_passwordless_sessions_keep_concurrent_visitors_signed_in(): void
    {
        $this->app['env'] = 'demo';
        $this->artisan('demo:provision')->assertSuccessful();

        $first = $this->postJson('/api/demo/session', ['role' => 'secretary'])
            ->assertOk()->assertJsonPath('user.role', 'secretary')->json('token');
        $second = $this->postJson('/api/demo/session', ['role' => 'secretary'])
            ->assertOk()->assertJsonPath('user.role', 'secretary')->json('token');

        $this->assertNotSame($first, $second);
        $this->withToken($first)->getJson('/api/me')->assertOk()->assertJsonPath('role', 'secretary');
        $this->app['auth']->forgetGuards();
        $this->withToken($first)->postJson('/api/logout')->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->app['auth']->forgetGuards();
        $this->withToken($second)->getJson('/api/me')->assertOk()->assertJsonPath('role', 'secretary');
    }
}
