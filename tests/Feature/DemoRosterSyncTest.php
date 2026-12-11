<?php

namespace Tests\Feature;

use App\Models\Departments;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class DemoRosterSyncTest extends TestCase
{
    use RefreshDatabase;

    private string $rosterFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rosterFile = tempnam(sys_get_temp_dir(), 'demo-roster-');
        config(['demo.roster_path' => $this->rosterFile]);
    }

    protected function tearDown(): void
    {
        File::delete($this->rosterFile);

        parent::tearDown();
    }

    public function test_export_includes_all_active_eligible_roles_and_only_public_roster_fields(): void
    {
        $department = Departments::create(['department_code' => 'NEW', 'department_name' => 'New Department']);
        $program = $department->programs()->create(['code' => 'BS', 'name' => 'Sample Program', 'major' => 'Sample Major']);
        $dean = User::factory()->create(['role' => 'dean', 'department_id' => $department->id]);
        $secretary = User::factory()->create(['role' => 'secretary', 'department_id' => $department->id]);
        $head = User::factory()->create(['role' => 'program_head', 'department_id' => $department->id, 'program_id' => $program->id]);
        User::factory()->create(['role' => 'dean', 'department_id' => $department->id, 'is_active' => false]);
        User::factory()->create(['role' => 'vpaa']);

        $this->artisan('demo:sync-roster', ['--export' => true])->assertSuccessful();

        $roster = json_decode(File::get($this->rosterFile), true, flags: JSON_THROW_ON_ERROR)['accounts'];
        $this->assertSame([$dean->id, $secretary->id, $head->id], array_column($roster, 'source_id'));
        $this->assertSame(['source_id', 'role', 'department', 'program'], array_keys($roster[0]));
        $this->assertStringNotContainsString($dean->name, File::get($this->rosterFile));
        $this->assertSame(['code' => 'BS', 'name' => 'Sample Program', 'major' => 'Sample Major'], $roster[2]['program']);
        $this->artisan('demo:sync-roster')->assertFailed();
    }

    public function test_demo_sync_lists_new_appointments_and_revokes_removed_accounts(): void
    {
        $this->app['env'] = 'demo';
        $this->artisan('demo:provision')->assertSuccessful();
        $cit = ['department_code' => 'CIT', 'department_name' => 'College of Information Technology'];
        $new = ['department_code' => 'NEW', 'department_name' => 'New Department'];
        // Legacy exports may still contain names. Import uses only the appointment scope.
        $dean = ['source_id' => 700, 'name' => 'Private Dean Name', 'role' => 'dean', 'department' => $cit, 'program' => null];
        $secretary = ['source_id' => 701, 'role' => 'secretary', 'department' => $new, 'program' => null];
        $head = ['source_id' => 702, 'role' => 'program_head', 'department' => $new,
            'program' => ['code' => 'BS', 'name' => 'Sample Program', 'major' => 'Sample Major'],
        ];

        File::put($this->rosterFile, json_encode(['accounts' => [$dean, $secretary, $head]], JSON_THROW_ON_ERROR));
        $this->artisan('demo:sync-roster')->assertSuccessful();
        $roster = collect($this->getJson('/api/demo/workspaces')->assertOk()->assertJsonCount(5, 'accounts')->json('accounts'));
        $account = $roster->firstWhere('name', 'DEMO Dean (College of Information Technology)');
        $this->assertNotNull($account);
        $this->assertTrue($roster->contains('name', 'DEMO Secretary (New Department)'));
        $this->assertTrue($roster->contains('name', 'DEMO VPAA'));
        $this->assertStringStartsWith('DEMO Director (', $roster->firstWhere('role', 'director')['name']);
        $this->assertFalse($roster->contains('name', 'Private Dean Name'));
        $this->assertSame('Sample Major', $roster->firstWhere('name', 'DEMO Program Head (New Department)')['program']['major']);

        $session = $this->postJson('/api/demo/session', ['account_id' => $account['id']])->assertOk()
            ->assertJsonPath('user.department.department_code', 'CIT')->assertJsonPath('user.role', 'dean')->assertJsonPath('user.email', null)
            ->assertJsonPath('user.name', 'DEMO Dean (College of Information Technology)');
        $token = $session->json('token');
        $this->artisan('demo:sync-roster')->assertSuccessful();
        $this->withToken($token)->getJson('/api/me')->assertOk()->assertJsonPath('name', 'DEMO Dean (College of Information Technology)');
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        File::put($this->rosterFile, json_encode(['accounts' => [$secretary, $head]], JSON_THROW_ON_ERROR));
        $this->artisan('demo:sync-roster')->assertSuccessful();
        $this->getJson('/api/demo/workspaces')->assertOk()->assertJsonCount(4, 'accounts');
        $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
        $this->assertDatabaseHas('users', ['id' => $account['id'], 'is_active' => false]);
        $this->assertDatabaseCount('sections', 160);
        $this->assertDatabaseCount('rooms', 43);
    }
}
