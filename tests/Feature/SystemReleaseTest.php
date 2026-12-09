<?php

namespace Tests\Feature;

use App\Models\SystemRelease;
use App\Models\User;
use App\Services\SystemReleasePublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class SystemReleaseTest extends TestCase
{
    use RefreshDatabase;

    private const RELEASES = '/api/system-releases';

    private array $manifestFiles = [];

    private array $moduleFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $files = File::partialMock();
        $files->shouldReceive('glob')->with(base_path('releases/v*.json'))
            ->andReturnUsing(fn () => array_keys($this->manifestFiles));
        $files->shouldReceive('glob')->withArgs(fn (string $pattern) => str_ends_with($pattern, '/*.json'))
            ->andReturnUsing(fn (string $pattern) => array_values(array_filter(array_keys($this->moduleFiles),
                fn (string $path) => str_starts_with($path, substr($pattern, 0, -strlen('*.json'))))));
        $files->shouldReceive('get')->withArgs(fn (string $path) => isset($this->manifestFiles[$path]) || isset($this->moduleFiles[$path]))
            ->andReturnUsing(fn (string $path) => $this->manifestFiles[$path] ?? $this->moduleFiles[$path]);
    }

    public function test_the_sign_in_check_publishes_a_finalized_manifest_shipped_with_the_backend(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'dean']), 'sanctum');
        $draft = $this->manifest('1.2.0', [['Schedule Management', 'new', 'Added a generation option.', ['dean']]], 'draft');
        $this->bundle($draft);
        $this->getJson(self::RELEASES.'/pending')->assertExactJson(['data' => null]);
        $this->assertDatabaseCount('system_releases', 0);

        $invalid = $draft;
        $invalid['status'] = 'published';
        $invalid['updates'][0]['roles'] = ['invalid_role'];
        $this->bundle($invalid);
        $this->bundle([...$invalid, 'version' => '1.2.1', 'updates' => []]);
        $this->getJson(self::RELEASES.'/pending')->assertExactJson(['data' => null]);
        $this->assertDatabaseCount('system_releases', 0);

        $final = [...$draft, 'status' => 'published'];
        $this->bundle($final);
        $this->getJson(self::RELEASES.'/pending')->assertOk()->assertJsonPath('data.version', 'v1.2.0');
        $release = SystemRelease::query()->sole();
        $this->assertSame('published', $release->status);
        $this->assertNotNull($release->published_at);

        $this->putJson(self::RELEASES.'/'.$release->id.'/acknowledgment')->assertNoContent();
        $this->travel(1)->minute();
        $this->bundle($final);
        $this->getJson(self::RELEASES.'/pending')->assertExactJson(['data' => null]);
        $this->bundle([...$final, 'title' => 'Different notes for an existing version']);
        $this->getJson(self::RELEASES.'/pending')->assertExactJson(['data' => null]);
        $this->assertSame($release->title, $release->fresh()->title);
        $this->assertDatabaseCount('system_releases', 1);
        $this->assertDatabaseCount('system_release_updates', 1);
        $this->assertDatabaseCount('system_release_acknowledgments', 1);
        $this->assertSame($release->published_at->timestamp, $release->fresh()->published_at->timestamp);
    }

    public function test_pending_updates_publish_a_batch_in_release_order(): void
    {
        $changes = [['Schedule Management', 'improved', 'Improved schedule validation.', ['dean']]];
        $this->bundle($this->manifest('1.10.0', $changes));
        $this->bundle($this->manifest('1.2.0', $changes));
        $this->bundle($this->manifest('1.3.0', $changes), filenameVersion: 'v1.4.0');
        $this->actingAs(User::factory()->create(['role' => 'dean']), 'sanctum');

        $this->assertDatabaseCount('system_releases', 0);
        $latest = $this->getJson(self::RELEASES.'/pending')->assertOk()
            ->assertJsonPath('data.version', 'v1.10.0')->json('data.id');
        $this->putJson(self::RELEASES.'/'.$latest.'/acknowledgment')->assertNoContent();
        $this->getJson(self::RELEASES.'/pending')->assertOk()->assertJsonPath('data.version', 'v1.2.0');
        $this->assertDatabaseCount('system_releases', 2);
    }

    public function test_bundled_module_files_are_assembled_into_role_filtered_release_notes(): void
    {
        $draft = $this->manifest('1.5.0', [], 'draft');
        unset($draft['updates']);
        $this->bundle($draft);
        $this->bundleModule('v1.5.0', 'schedule-management', [
            'module' => 'Schedule Management',
            'changes' => [
                ['category' => 'improved', 'description' => 'See which classes still need a time.', 'roles' => ['secretary']],
                ['category' => 'fixed', 'description' => 'Return a schedule for changes from the review page.', 'roles' => ['dean']],
            ],
        ]);
        $this->bundleModule('v1.5.0', 'schedule-reminder', [
            'module' => 'schedule management',
            'changes' => [
                ['category' => 'new', 'description' => 'See when a schedule is ready to review.', 'roles' => ['dean']],
            ],
        ]);

        $this->actingAs(User::factory()->create(['role' => 'dean']), 'sanctum');
        $this->getJson(self::RELEASES.'/pending')->assertExactJson(['data' => null]);
        $this->bundle([...$draft, 'status' => 'published']);
        $this->getJson(self::RELEASES.'/pending')->assertOk()->assertJsonPath('data.version', 'v1.5.0')
            ->assertJsonCount(1, 'data.modules')->assertJsonPath('data.modules.0.name', 'Schedule Management')
            ->assertJsonCount(2, 'data.modules.0.changes')
            ->assertJsonPath('data.modules.0.changes.1.description', 'See when a schedule is ready to review.')
            ->assertDontSee('See which classes still need a time.');
        $this->assertDatabaseCount('system_releases', 1);
        $this->assertDatabaseCount('system_release_updates', 3);
    }

    public function test_a_malformed_module_file_leaves_the_entire_release_unpublished(): void
    {
        $this->bundle($this->manifest('1.6.0', [
            ['Schedule Management', 'improved', 'See which classes still need a time.', ['dean']],
        ]));
        $this->moduleFiles[base_path('releases/v1.6.0/invalid.json')] = '{"module":';
        $this->actingAs(User::factory()->create(['role' => 'dean']), 'sanctum');

        $this->getJson(self::RELEASES.'/pending')->assertExactJson(['data' => null]);
        $this->assertDatabaseCount('system_releases', 0);
        $this->assertDatabaseCount('system_release_updates', 0);

        $this->bundleModule('v1.6.0', 'invalid', [
            'module' => 'Schedule Management',
            'changes' => [
                ['category' => 'fixed', 'description' => 'Keep the times you already set.', 'roles' => ['dean']],
            ],
        ]);
        $this->getJson(self::RELEASES.'/pending')->assertOk()->assertJsonCount(2, 'data.modules.0.changes');
    }

    public function test_pending_updates_and_acknowledgments_enforce_each_changes_role(): void
    {
        $this->getJson(self::RELEASES.'/pending')->assertUnauthorized();
        $this->putJson(self::RELEASES.'/1/acknowledgment')->assertUnauthorized();

        $mixed = $this->publish('1.0.0', [
            ['Schedule Management', 'new', 'Added a generation option.', ['vpaa', 'dean']],
            ['schedule   management', 'improved', 'Improved conflict detection.', ['dean', 'secretary']],
            ['Departments', 'fixed', 'Restored department approval.', ['vpaa']],
            ['Room Management', 'changed', 'Updated department room assignments.', ['secretary', 'director']],
        ]);
        $deanOnly = $this->publish('1.1.0', [['Schedule Approval', 'changed', 'Updated dean review.', ['dean']]]);
        $this->publish('1.2.0', [['Courses', 'fixed', 'Fixed program course filtering.', ['program_head']]]);

        $this->actingAs(User::factory()->create(['role' => 'dean']), 'sanctum');
        $this->getJson(self::RELEASES.'/pending')->assertOk()->assertJsonPath('data.id', $deanOnly->id);
        $this->putJson(self::RELEASES.'/'.$deanOnly->id.'/acknowledgment')->assertNoContent();
        $this->getJson(self::RELEASES.'/pending')->assertOk()->assertJsonPath('data.id', $mixed->id)->assertJsonCount(1, 'data.modules')
            ->assertJsonCount(2, 'data.modules.0.changes')->assertJsonPath('data.modules.0.name', 'Schedule Management')
            ->assertJsonPath('data.modules.0.changes.1.category', 'improved')
            ->assertDontSee('Restored department approval.')->assertDontSee('Updated department room assignments.');

        $this->actingAs(User::factory()->create(['role' => 'secretary']), 'sanctum');
        $this->getJson(self::RELEASES.'/pending')->assertOk()->assertJsonPath('data.id', $mixed->id)
            ->assertJsonCount(1, 'data.modules.0.changes')->assertJsonPath('data.modules.0.changes.0.category', 'improved')
            ->assertDontSee('Added a generation option.');
        $this->putJson(self::RELEASES.'/'.$deanOnly->id.'/acknowledgment')->assertNotFound();

        $this->actingAs(User::factory()->create(['role' => 'director']), 'sanctum');
        $this->getJson(self::RELEASES.'/pending')->assertOk()->assertJsonPath('data.id', $mixed->id)->assertJsonCount(1, 'data.modules')
            ->assertJsonPath('data.modules.0.name', 'Room Management');
        $this->assertDatabaseCount('system_release_acknowledgments', 1);
    }

    public function test_acknowledgments_are_per_user_and_per_release(): void
    {
        $user = User::factory()->create(['role' => 'secretary']);
        $another = User::factory()->create(['role' => 'secretary']);
        $update = [['Schedule Management', 'new', 'Added a generation option.', ['secretary']]];
        $older = $this->publish('1.0.0', $update);
        $newer = $this->publish('1.1.0', $update);

        $this->actingAs($user, 'sanctum');
        $this->getJson(self::RELEASES.'/pending')->assertJsonPath('data.id', $newer->id);
        $acknowledgment = self::RELEASES.'/'.$newer->id.'/acknowledgment';
        $this->putJson($acknowledgment)->assertNoContent();
        $record = DB::table('system_release_acknowledgments')->sole();
        $this->assertSame($user->id, $record->user_id);
        $this->assertNotNull($record->acknowledged_at);

        $this->travel(1)->minute();
        $this->putJson($acknowledgment)->assertNoContent();
        $this->assertDatabaseCount('system_release_acknowledgments', 1);
        $this->assertDatabaseHas('system_release_acknowledgments', (array) $record);
        $this->getJson(self::RELEASES.'/pending')->assertJsonPath('data.id', $older->id);
        $this->putJson(self::RELEASES.'/'.$older->id.'/acknowledgment')->assertNoContent();
        $this->getJson(self::RELEASES.'/pending')->assertExactJson(['data' => null]);
        $this->assertDatabaseCount('system_releases', 2);

        $this->actingAs($another, 'sanctum');
        $this->getJson(self::RELEASES.'/pending')->assertJsonPath('data.id', $newer->id);
    }

    public function test_unpublished_releases_are_hidden_even_when_the_role_matches(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'vpaa']), 'sanctum');
        $this->postJson('/api/admin/system-releases')->assertNotFound();

        $release = $this->publish('1.2.0', [['Dashboard', 'improved', 'Updated dashboard metrics.', ['vpaa']]]);
        foreach (['draft', 'unpublished'] as $status) {
            $release->update(['status' => $status]);
            $this->getJson(self::RELEASES.'/pending')->assertExactJson(['data' => null]);
            $this->putJson(self::RELEASES.'/'.$release->id.'/acknowledgment')->assertNotFound();
        }
    }

    public function test_release_history_endpoints_are_unavailable(): void
    {
        $release = $this->publish('1.0.0', [['Dashboard', 'improved', 'Updated dashboard metrics.', ['vpaa']]]);
        $this->actingAs(User::factory()->create(['role' => 'vpaa']), 'sanctum');

        $this->getJson(self::RELEASES)->assertNotFound();
        $this->getJson(self::RELEASES.'/'.$release->id)->assertNotFound();
    }

    public function test_refreshing_the_initial_release_copy_does_not_reset_acknowledgments(): void
    {
        $release = $this->publish('1.0.0', [
            ['System Updates', 'new', 'See updates that apply to you when you sign in. To read them again, open Release History from your profile menu.', ['secretary']],
            ['Instructor Assignment', 'fixed', 'Online classes now show Online in the room field on Instructor Assignment.', ['secretary']],
        ]);
        $this->actingAs(User::factory()->create(['role' => 'secretary']), 'sanctum');
        $this->putJson(self::RELEASES.'/'.$release->id.'/acknowledgment')->assertNoContent();

        $migration = require database_path('migrations/2026_12_09_100001_simplify_initial_system_release_notes.php');
        $migration->up();
        $migration = require database_path('migrations/2026_12_09_100002_refresh_initial_system_update_description.php');
        $migration->up();

        $this->assertSame([
            'See updates for your role when you sign in. Select Got it to mark an update as read.',
            'The room field now says Online for classes that meet online.',
        ], $release->updates()->pluck('description')->all());
        $this->getJson(self::RELEASES.'/pending')->assertExactJson(['data' => null]);
        $this->assertSame($release->published_at->timestamp, $release->fresh()->published_at->timestamp);
    }

    private function publish(string $version, array $rows): SystemRelease
    {
        $this->bundle($this->manifest($version, $rows));
        app(SystemReleasePublisher::class)->publishBundled();

        return SystemRelease::query()->where('version', 'v'.$version)->sole();
    }

    private function bundle(array $manifest, ?string $filenameVersion = null): void
    {
        $filenameVersion ??= 'v'.$manifest['version'];
        $this->manifestFiles[base_path("releases/{$filenameVersion}.json")] = json_encode($manifest, JSON_THROW_ON_ERROR);
    }

    private function bundleModule(string $version, string $filename, array $module): void
    {
        $this->moduleFiles[base_path("releases/{$version}/{$filename}.json")] = json_encode($module, JSON_THROW_ON_ERROR);
    }

    private function manifest(string $version, array $rows, string $status = 'published'): array
    {
        return [
            'version' => $version,
            'title' => 'Scheduling updates',
            'release_date' => '2026-12-09',
            'summary' => 'Changes across scheduling and related workflows.',
            'status' => $status,
            'updates' => array_map(fn (array $row) => array_combine(['module', 'category', 'description', 'roles'], $row), $rows),
        ];
    }
}
