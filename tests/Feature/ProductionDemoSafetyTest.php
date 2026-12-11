<?php

namespace Tests\Feature;

use App\Support\DemoRuntime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductionDemoSafetyTest extends TestCase
{
    public function test_preflight_rejects_a_production_schema_before_opening_any_connection(): void
    {
        config([
            'demo.enabled' => true,
            'database.connections.mysql.url' => 'mysql://prod-user:prod-pass@127.0.0.1/actual_records',
            'database.connections.demo.database' => 'actual_records',
            'database.connections.demo.username' => 'isolated_demo',
            'database.connections.demo.password' => 'fixture-only',
        ]);
        DB::shouldReceive('connection')->never();

        $this->artisan('demo:reset', ['--check' => true])
            ->expectsOutput('The demo database name, user, and password must differ from production.')
            ->assertFailed();
    }

    public function test_reset_is_disabled_without_explicit_enablement(): void
    {
        config(['demo.enabled' => false]);
        DB::shouldReceive('connection')->never();

        $this->artisan('demo:reset')
            ->expectsOutput('Enable the demo and configure its dedicated MySQL database and credentials.')
            ->assertFailed();
    }

    public function test_demo_mount_preserves_external_url_and_routes_to_the_existing_api(): void
    {
        $request = Request::create('https://api.example.test/demo-api/api/demo/workspaces?page=2',
            server: ['SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => '/public/index.php']);
        $mounted = DemoRuntime::mount($request, $this->app);

        $this->assertSame('/demo-api', $mounted->getBaseUrl());
        $this->assertSame('/api/demo/workspaces', $mounted->getPathInfo());
        $this->assertSame('https://api.example.test/demo-api/api/demo/workspaces?page=2', $mounted->fullUrl());
        $regular = Request::create('https://api.example.test/api/me');
        $this->assertSame($regular, DemoRuntime::mount($regular, $this->app));
    }
}
