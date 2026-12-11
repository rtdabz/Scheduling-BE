<?php

namespace Tests\Feature;

use App\Models\Program;
use App\Models\User;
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
            'vpaa' => [],
            'dean' => [],
            'secretary' => [$programIds['BSIS']],
            'program_head' => [$programIds['BSIT']],
            'director' => [$programIds['BSCE']],
        ];

        foreach ($accounts as $role => $writablePrograms) {
            $username = 'demo.'.str_replace('_', '-', $role);
            $pattern = '/\|\s*'.preg_quote($username, '/').'\s*\|\s*([A-Za-z0-9]{24})\s*\|/';
            $this->assertSame(1, preg_match($pattern, $credentials, $matches));

            $response = $this->postJson('/api/login', ['username' => $username, 'password' => $matches[1]])
                ->assertOk()
                ->assertJsonPath('user.role', $role)
                ->assertJsonPath('user.scheduling_ready', true)
                ->assertJsonPath('user.can_edit_program_ids', $writablePrograms);

            $this->assertEqualsCanonicalizing(config("capabilities.role_defaults.{$role}"), $response->json('user.permissions'));
        }

        $this->artisan('demo:provision')->assertFailed();
        $this->assertDatabaseCount('users', 5);
        $this->assertDatabaseCount('sections', 3);
    }
}
