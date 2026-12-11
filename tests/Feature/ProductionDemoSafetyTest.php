<?php

namespace Tests\Feature;

use App\Support\DemoRuntime;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ProductionDemoSafetyTest extends TestCase
{
    public function test_legacy_demo_schema_stays_offline_until_rebuilt_without_names(): void
    {
        $directory = sys_get_temp_dir().'/wicars-demo-ready-'.bin2hex(random_bytes(8));
        File::makeDirectory($directory, 0700);
        config([
            'demo.state_directory' => $directory,
            'database.connections.demo.host' => '127.0.0.1',
            'database.connections.demo.port' => '3306',
            'database.connections.demo.database' => 'demo_fixture',
            'database.connections.demo.username' => 'demo_fixture_user',
        ]);

        try {
            DemoRuntime::markSchemaOwned();
            File::copy($directory.'/demo-db.owned', $directory.'/demo-db.ready');

            $this->assertTrue(DemoRuntime::ownsSchema());
            $this->assertFalse(DemoRuntime::ready());

            DemoRuntime::markReady(true);

            $this->assertTrue(DemoRuntime::ready());
        } finally {
            File::delete([$directory.'/demo-db.owned', $directory.'/demo-db.ready']);
            rmdir($directory);
        }
    }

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

    public function test_disabled_demo_returns_json_even_with_a_bearer_token(): void
    {
        $app = require base_path('bootstrap/app.php');
        $app->afterBootstrapping(LoadConfiguration::class, static function ($app): void {
            $app['config']->set('demo.enabled', false);
        });
        $request = Request::create('https://api.example.test/demo-api/api/me', server: [
            'SCRIPT_NAME' => '/index.php',
            'SCRIPT_FILENAME' => '/public/index.php',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer 1|fixture',
        ]);

        $response = $app->make(Kernel::class)->handle(DemoRuntime::mount($request, $app));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(['message' => 'Demo access is disabled.'], json_decode($response->getContent(), true));
    }
}
