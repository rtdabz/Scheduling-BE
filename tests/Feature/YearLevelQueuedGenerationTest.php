<?php

namespace Tests\Feature;

use App\Exceptions\YearLevelGenerationException;
use App\Jobs\GenerateYearLevelSchedulePreview;
use App\Models\Course;
use App\Models\Curriculum;
use App\Models\Departments;
use App\Models\Program;
use App\Models\Rooms;
use App\Models\Schedule;
use App\Models\ScheduleGenerationRun;
use App\Models\Sections;
use App\Models\Semester;
use App\Models\User;
use App\Services\Scheduling\Recommendations\GenerationRecommendationPolicy;
use App\Services\Scheduling\Support\GenerationCancellationToken;
use App\Services\Scheduling\YearLevel\YearLevelScheduleGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class YearLevelQueuedGenerationTest extends TestCase
{
    use RefreshDatabase;

    public function test_fully_plotted_returned_sections_do_not_start_a_generation_run(): void
    {
        Queue::fake();
        [$semester, $department, $section, $course, $user] = $this->generationFixture();
        $schedule = Schedule::create([
            'semester_id' => $semester->id, 'section_id' => $section->id, 'course_id' => $course->id,
            'room_id' => Rooms::query()->value('id'), 'department_id' => $department->id,
            'day' => 'Monday', 'start_time' => '08:00', 'end_time' => '11:00', 'mode' => 'on-site',
            'status' => 'rejected_by_dean',
        ]);
        foreach (['rejected_by_dean', 'rejected'] as $status) {
            $schedule->update(['status' => $status]);
            $payload = [
                'semester_id' => $semester->id, 'department_id' => $department->id, 'year_level' => 1,
                'section_ids' => [$section->id],
                'section_configs' => [['section_id' => $section->id, 'course_ids' => [$course->id]]],
            ];
            $this->actingAs($user)->postJson('/api/schedule-recommendations/year-level-preview', $payload)
                ->assertOk()->assertJsonPath('status', 'nothing_to_generate')->assertJsonCount(0, 'schedules');
            $this->assertSame($status, $schedule->refresh()->status, 'Preview must leave the returned working copy unchanged.');
            $this->actingAs($user)->postJson('/api/schedule-recommendations/year-level-preview/queue', $payload)
                ->assertOk()->assertJsonPath('generation_scope.courses_excluded', 1);
        }
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('schedule_generation_runs', 0);
    }

    public function test_year_level_preview_can_be_queued_and_polled(): void
    {
        Queue::fake();

        [$semester, $department, $section, $course, $user] = $this->generationFixture();

        $response = $this->actingAs($user)->postJson('/api/schedule-recommendations/year-level-preview/queue', [
            'semester_id' => $semester->id,
            'department_id' => $department->id,
            'year_level' => 1,
            'section_configs' => [[
                'section_id' => $section->id,
                'course_ids' => [$course->id],
            ]],
        ]);

        $response->assertAccepted()->assertJsonStructure(['run_id', 'status']);
        $runId = (string) $response->json('run_id');

        Queue::assertPushedOn('scheduling', GenerateYearLevelSchedulePreview::class);
        $this->assertDatabaseHas('schedule_generation_runs', [
            'run_id' => $runId,
            'requested_by' => $user->id,
            'status' => 'queued',
        ]);

        $legacy = [['id' => 'stored-advice', 'impact' => 'medium', 'adjustments' => []]];
        $current = GenerationRecommendationPolicy::withSelectionMetadata($legacy);
        foreach ([$legacy, $current] as $recommendations) {
            ScheduleGenerationRun::query()->where('run_id', $runId)->update([
                'status' => 'completed',
                'result' => ['schedules' => [], 'recommendations' => $recommendations],
                'finished_at' => now(),
            ]);

            $this->actingAs($user)
                ->getJson("/api/schedule-recommendations/generation-runs/{$runId}")
                ->assertOk()
                ->assertJsonPath('status', 'completed')
                ->assertJsonPath('result.schedules', [])
                ->assertJsonPath('result.recommendations', $recommendations);
        }
    }

    public function test_generation_and_save_fill_only_missing_courses_in_a_mixed_year_level(): void
    {
        [$semester, $department, $full, $course, $user] = $this->generationFixture();
        $curriculum = Curriculum::query()->firstOrFail();
        $second = $course->replicate();
        $second->course_code = 'IT 102';
        $second->save();
        $curriculum->courses()->attach($second->id, ['year_level' => 1, 'semester' => 1]);
        $partial = $full->replicate()->fill(['section_name' => 'IT 1B']);
        $partial->save();
        $empty = $full->replicate()->fill(['section_name' => 'IT 1C']);
        $empty->save();
        $plot = fn (Sections $section, Course $offering, string $day): Schedule => Schedule::create([
            'semester_id' => $semester->id, 'section_id' => $section->id, 'course_id' => $offering->id,
            'department_id' => $department->id, 'room_id' => Rooms::query()->value('id'),
            'day' => $day, 'start_time' => '08:00', 'end_time' => '11:00', 'mode' => 'on-site', 'status' => 'draft',
        ]);
        $preserved = [$plot($full, $course, 'Friday'), $plot($full, $second, 'Tuesday'), $plot($partial, $course, 'Monday')];
        $originalRows = array_map(fn (Schedule $row): array => $row->refresh()->getAttributes(), $preserved);
        $payload = [
            'semester_id' => $semester->id, 'department_id' => $department->id, 'year_level' => 1,
            'section_configs' => array_map(fn (Sections $section): array => [
                'section_id' => $section->id, 'curriculum_id' => $section->curriculum_id, 'course_ids' => [$course->id, $second->id],
                // Monday has an existing meeting in the partial section. The new meeting must fit around it.
                'allowed_days' => ['Monday'],
            ], [$full, $partial, $empty]),
        ];
        $this->actingAs($user);
        $path = '/api/schedule-recommendations/year-level-preview';
        $scope = $this->postJson($path.'/scope', $payload)->assertOk()
            ->assertJsonPath('generation_scope.sections_evaluated', 3)
            ->assertJsonPath('generation_scope.sections_with_existing_courses', 2)
            ->assertJsonPath('generation_scope.sections_eligible', 2)
            ->assertJsonPath('generation_scope.courses_excluded', 3)
            ->assertJsonPath('generation_scope.courses_remaining', 3)
            ->assertJsonPath('generation_scope.sections.1.eligible_course_ids', [$second->id]);
        $payload['scope_token'] = $scope->json('generation_scope.token');

        $runId = $this->postJson($path.'/queue', $payload)->assertAccepted()->json('run_id');
        $run = $this->getJson('/api/schedule-recommendations/generation-runs/'.$runId)->assertOk();
        $this->assertSame('completed', $run->json('status'), $run->getContent());
        $rows = $run->assertJsonCount(3, 'result.schedules')->json('result.schedules');
        $this->assertSame([], collect($rows)->where('section_id', $full->id)->all());
        $partialRows = collect($rows)->where('section_id', $partial->id)->values();
        $this->assertSame([$second->id], $partialRows->pluck('course_id')->all());
        $this->assertGreaterThanOrEqual('11:00', substr($partialRows[0]['start_time'], 0, 5));
        $this->assertEqualsCanonicalizing([$course->id, $second->id], collect($rows)->where('section_id', $empty->id)->pluck('course_id')->all());
        $this->assertDatabaseCount('schedules', 3);

        $operations = array_map(function (array $row) use ($curriculum): array {
            $row['curriculum_id'] = $curriculum->id;
            $row['start_time'] = substr($row['start_time'], 0, 5);
            $row['end_time'] = substr($row['end_time'], 0, 5);

            return $row;
        }, $rows);
        $batch = ['operations' => $operations, 'preserve_existing' => true, 'expected_active_semester_id' => $semester->id];
        $collision = $batch;
        $collision['operations'] = [array_replace($partialRows[0], ['start_time' => '08:00', 'end_time' => '11:00'])];
        $this->postJson('/api/schedules/batch', $collision)->assertUnprocessable()->assertJsonStructure(['violations']);
        $this->assertDatabaseCount('schedules', 3);
        $this->postJson('/api/schedules/batch', $batch)->assertSuccessful()->assertJsonCount(3, 'schedules');
        $this->postJson('/api/schedules/batch', $batch)->assertConflict();
        $this->postJson($path.'/queue', $payload)->assertConflict();
        $this->postJson($path.'/queue', array_diff_key($payload, ['scope_token' => true]))->assertOk()
            ->assertJsonPath('status', 'nothing_to_generate');
        $this->assertDatabaseCount('schedules', 6);
        $this->assertSame($originalRows, array_map(fn (Schedule $row): array => $row->refresh()->getAttributes(), $preserved));
    }

    public function test_scope_only_counts_existing_courses_in_the_active_term_and_section_curriculum(): void
    {
        [$semester, $department, $section, $course, $user] = $this->generationFixture();
        $otherTerm = Semester::create(['academic_year' => '2025-2026', 'semester' => '1st', 'is_active' => false]);
        $otherCurriculum = $section->curriculum()->firstOrFail()->replicate()->fill(['code' => 'IT-2025']);
        $otherCurriculum->save();
        $meeting = [
            'section_id' => $section->id, 'course_id' => $course->id, 'department_id' => $department->id,
            'day' => 'Monday', 'start_time' => '08:00', 'end_time' => '11:00', 'mode' => 'online', 'status' => 'draft',
        ];
        Schedule::create($meeting + ['semester_id' => $otherTerm->id, 'curriculum_id' => $section->curriculum_id]);
        Schedule::create($meeting + ['semester_id' => $semester->id, 'curriculum_id' => $otherCurriculum->id]);

        $this->actingAs($user)->postJson('/api/schedule-recommendations/year-level-preview/scope', [
            'semester_id' => $semester->id, 'department_id' => $department->id, 'year_level' => 1,
            'section_configs' => [['section_id' => $section->id, 'course_ids' => [$course->id]]],
        ])->assertOk()->assertJsonPath('generation_scope.courses_excluded', 0)
            ->assertJsonPath('generation_scope.sections.0.eligible_course_ids', [$course->id]);
    }

    public function test_worker_skips_a_course_plotted_after_queueing(): void
    {
        Queue::fake();
        [$semester, $department, $section, $course, $user] = $this->generationFixture();
        $runId = $this->actingAs($user)->postJson('/api/schedule-recommendations/year-level-preview/queue', [
            'semester_id' => $semester->id, 'department_id' => $department->id, 'year_level' => 1,
            'section_configs' => [['section_id' => $section->id, 'course_ids' => [$course->id]]],
        ])->assertAccepted()->json('run_id');
        Schedule::create([
            'semester_id' => $semester->id, 'section_id' => $section->id, 'course_id' => $course->id,
            'room_id' => Rooms::query()->value('id'), 'department_id' => $department->id,
            'day' => 'Monday', 'start_time' => '08:00', 'end_time' => '11:00', 'mode' => 'on-site', 'status' => 'draft',
        ]);

        $generator = Mockery::mock(YearLevelScheduleGenerationService::class);
        $generator->shouldNotReceive('preview');
        Queue::pushed(GenerateYearLevelSchedulePreview::class)->sole()->handle($generator);
        $this->getJson('/api/schedule-recommendations/generation-runs/'.$runId)->assertOk()
            ->assertJsonPath('status', 'completed')->assertJsonPath('result.status', 'nothing_to_generate');
        $this->assertDatabaseCount('schedules', 1);
    }

    public function test_a_new_section_can_be_generated_alone_beside_a_submitted_one(): void
    {
        Queue::fake();

        [$semester, $department, $section, $course, $user] = $this->generationFixture();
        Schedule::create([
            'semester_id' => $semester->id,
            'section_id' => $section->id,
            'course_id' => $course->id,
            'room_id' => Rooms::query()->value('id'),
            'department_id' => $department->id,
            'day' => 'Monday',
            'start_time' => '08:00',
            'end_time' => '11:00',
            'mode' => 'on-site',
            'status' => 'submitted',
        ]);
        $newSection = Sections::create([
            'section_name' => 'IT 1B',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $department->id,
            'program_id' => $section->program_id,
            'semester_id' => $semester->id,
            'status' => 'active',
        ]);
        $payload = [
            'semester_id' => $semester->id,
            'department_id' => $department->id,
            'year_level' => 1,
            'section_configs' => [[
                'section_id' => $newSection->id,
                'course_ids' => [$course->id],
            ]],
        ];

        // Whole-year requests still require a configuration for each selected section.
        $this->actingAs($user)
            ->postJson('/api/schedule-recommendations/year-level-preview/queue', $payload)
            ->assertStatus(422);

        // The new section can be generated on its own.
        $this->actingAs($user)
            ->postJson('/api/schedule-recommendations/year-level-preview/queue', $payload + ['section_ids' => [$newSection->id]])
            ->assertAccepted();

        Queue::assertPushed(
            GenerateYearLevelSchedulePreview::class,
            fn (GenerateYearLevelSchedulePreview $job): bool => $job->sectionIds === [(int) $newSection->id]
                && array_keys($job->configsBySectionId) === [(int) $newSection->id],
        );

        // It can also be generated in a whole-year run alongside the submitted section.
        $this->actingAs($user)
            ->postJson('/api/schedule-recommendations/year-level-preview/queue', [
                ...$payload,
                'section_ids' => [$section->id, $newSection->id],
                'section_configs' => [
                    ['section_id' => $section->id, 'course_ids' => [$course->id]],
                    ['section_id' => $newSection->id, 'course_ids' => [$course->id]],
                ],
            ])
            ->assertAccepted()
            ->assertJsonPath('generation_scope.sections_evaluated', 2)
            ->assertJsonPath('generation_scope.sections_eligible', 1)
            ->assertJsonPath('generation_scope.sections.0.existing_course_ids', [$course->id]);
    }

    public function test_queued_generation_persists_structured_failure_without_retrying_domain_failure(): void
    {
        [$semester, $department, $section, $course, $user] = $this->generationFixture();
        $runId = (string) Str::uuid();

        ScheduleGenerationRun::create([
            'run_id' => $runId,
            'requested_by' => $user->id,
            'semester_id' => $semester->id,
            'department_id' => $department->id,
            'year_level' => 1,
            'status' => 'queued',
        ]);

        $generator = Mockery::mock(YearLevelScheduleGenerationService::class);
        $generator->shouldReceive('preview')
            ->once()
            ->andThrow(new YearLevelGenerationException(
                'No valid timetable was found.',
                YearLevelGenerationException::STAGE_SEARCH,
                attempts: [['strategy' => 'baseline', 'outcome' => 'failed']],
            ));

        $job = new GenerateYearLevelSchedulePreview(
            $runId,
            [(int) $section->id],
            [(int) $section->id => ['course_ids' => [(int) $course->id]]],
        );
        $job->handle($generator);

        $run = ScheduleGenerationRun::query()->where('run_id', $runId)->firstOrFail();
        $this->assertSame('failed', $run->status);
        $this->assertSame('year_level_generation_failed', $run->result['error_code']);
        $this->assertSame('search', $run->result['stage']);
        $this->assertSame('No valid timetable was found.', $run->error_message);
    }

    public function test_generation_runs_under_the_job_time_limit_when_the_worker_cannot_enforce_it(): void
    {
        [$semester, $department, $section, $course, $user] = $this->generationFixture();
        $runId = (string) Str::uuid();
        ScheduleGenerationRun::create([
            'run_id' => $runId,
            'requested_by' => $user->id,
            'semester_id' => $semester->id,
            'department_id' => $department->id,
            'year_level' => 1,
            'status' => 'queued',
        ]);

        $workerLimit = ini_get('max_execution_time');
        $limitDuringGeneration = null;
        $generator = Mockery::mock(YearLevelScheduleGenerationService::class);
        $generator->shouldReceive('preview')->once()->andReturnUsing(function () use (&$limitDuringGeneration) {
            $limitDuringGeneration = ini_get('max_execution_time');

            throw new YearLevelGenerationException('No valid timetable was found.', YearLevelGenerationException::STAGE_SEARCH);
        });

        $job = new GenerateYearLevelSchedulePreview(
            $runId,
            [(int) $section->id],
            [(int) $section->id => ['course_ids' => [(int) $course->id]]],
        );
        $job->handle($generator);

        // Without pcntl the worker's --timeout never fires, so the job bounds itself.
        $this->assertSame(extension_loaded('pcntl') ? $workerLimit : (string) $job->timeout, $limitDuringGeneration);
        $this->assertSame($workerLimit, ini_get('max_execution_time'));
    }

    public function test_worker_failure_marks_an_active_run_failed(): void
    {
        [$semester, $department, $section, $course, $user] = $this->generationFixture();
        $runId = (string) Str::uuid();
        $run = ScheduleGenerationRun::create([
            'run_id' => $runId,
            'requested_by' => $user->id,
            'semester_id' => $semester->id,
            'department_id' => $department->id,
            'year_level' => 3,
            'status' => 'running',
            'started_at' => now(),
        ]);

        (new GenerateYearLevelSchedulePreview($runId, [(int) $section->id], []))
            ->failed(new \RuntimeException('Maximum execution time exceeded'));

        $this->assertDatabaseHas('schedule_generation_runs', [
            'id' => $run->id,
            'status' => 'failed',
            'error_message' => 'Maximum execution time exceeded',
        ]);
    }

    public function test_poll_reconciles_an_orphaned_running_run(): void
    {
        [$semester, $department, $section, $course, $user] = $this->generationFixture();
        $runId = (string) Str::uuid();
        ScheduleGenerationRun::create([
            'run_id' => $runId,
            'requested_by' => $user->id,
            'semester_id' => $semester->id,
            'department_id' => $department->id,
            'year_level' => 3,
            'status' => 'running',
            'started_at' => now()->subSeconds(181),
        ]);

        $this->actingAs($user)
            ->getJson("/api/schedule-recommendations/generation-runs/{$runId}")
            ->assertOk()
            ->assertJsonPath('status', 'failed');
    }

    public function test_active_run_lookup_recovers_generation_started_before_a_reload(): void
    {
        [$semester, $department, $section, $course, $user] = $this->generationFixture();
        $runId = (string) Str::uuid();
        ScheduleGenerationRun::create([
            'run_id' => $runId,
            'requested_by' => $user->id,
            'semester_id' => $semester->id,
            'department_id' => $department->id,
            'year_level' => 2,
            'status' => 'running',
            'started_at' => now(),
        ]);

        $this->actingAs($user)
            ->getJson("/api/schedule-recommendations/active-generation-run?department_id={$department->id}&semester_id={$semester->id}")
            ->assertOk()
            ->assertJsonPath('run.run_id', $runId)
            ->assertJsonPath('run.year_level', 2);
    }

    public function test_active_run_lookup_reports_no_run_for_an_orphaned_generation(): void
    {
        [$semester, $department, $section, $course, $user] = $this->generationFixture();
        ScheduleGenerationRun::create([
            'run_id' => (string) Str::uuid(),
            'requested_by' => $user->id,
            'semester_id' => $semester->id,
            'department_id' => $department->id,
            'year_level' => 2,
            'status' => 'running',
            'started_at' => now()->subSeconds(181),
        ]);

        $this->actingAs($user)
            ->getJson("/api/schedule-recommendations/active-generation-run?department_id={$department->id}&semester_id={$semester->id}")
            ->assertOk()
            ->assertJsonPath('run', null);
    }

    public function test_active_run_lookup_ignores_a_finished_run(): void
    {
        [$semester, $department, $section, $course, $user] = $this->generationFixture();
        ScheduleGenerationRun::create([
            'run_id' => (string) Str::uuid(),
            'requested_by' => $user->id,
            'semester_id' => $semester->id,
            'department_id' => $department->id,
            'year_level' => 2,
            'status' => 'completed',
            'result' => ['schedules' => []],
            'finished_at' => now(),
        ]);

        $this->actingAs($user)
            ->getJson("/api/schedule-recommendations/active-generation-run?department_id={$department->id}&semester_id={$semester->id}")
            ->assertOk()
            ->assertJsonPath('run', null);
    }

    public function test_cancelling_a_running_run_marks_it_cancelled(): void
    {
        [$semester, $department, $section, $course, $user] = $this->generationFixture();
        $runId = (string) Str::uuid();
        ScheduleGenerationRun::create([
            'run_id' => $runId,
            'requested_by' => $user->id,
            'semester_id' => $semester->id,
            'department_id' => $department->id,
            'year_level' => 1,
            'status' => 'running',
            'started_at' => now(),
        ]);

        $this->actingAs($user)
            ->postJson("/api/schedule-recommendations/generation-runs/{$runId}/cancel")
            ->assertOk()
            ->assertJsonPath('status', 'cancelled');

        $run = ScheduleGenerationRun::query()->where('run_id', $runId)->firstOrFail();
        $this->assertNotNull($run->finished_at);
    }

    public function test_cancelling_a_queued_run_removes_its_unreserved_queue_job(): void
    {
        // The real queue table is what the cancel endpoint prunes, so this
        // case cannot run on the synchronous test driver.
        config(['queue.default' => 'database']);
        [$semester, $department, $section, $course, $user] = $this->generationFixture();

        $response = $this->actingAs($user)->postJson('/api/schedule-recommendations/year-level-preview/queue', [
            'semester_id' => $semester->id,
            'department_id' => $department->id,
            'year_level' => 1,
            'section_configs' => [[
                'section_id' => $section->id,
                'course_ids' => [$course->id],
            ]],
        ]);
        $runId = (string) $response->assertAccepted()->json('run_id');
        $this->assertSame(1, DB::table('jobs')->where('queue', 'scheduling')->count());

        $this->actingAs($user)
            ->postJson("/api/schedule-recommendations/generation-runs/{$runId}/cancel")
            ->assertOk()
            ->assertJsonPath('status', 'cancelled');

        $this->assertSame(0, DB::table('jobs')->where('queue', 'scheduling')->count());
    }

    public function test_cancelling_a_finished_run_is_a_no_op(): void
    {
        [$semester, $department, $section, $course, $user] = $this->generationFixture();
        $runId = (string) Str::uuid();
        ScheduleGenerationRun::create([
            'run_id' => $runId,
            'requested_by' => $user->id,
            'semester_id' => $semester->id,
            'department_id' => $department->id,
            'year_level' => 1,
            'status' => 'completed',
            'result' => ['schedules' => []],
            'finished_at' => now(),
        ]);

        $this->actingAs($user)
            ->postJson("/api/schedule-recommendations/generation-runs/{$runId}/cancel")
            ->assertOk()
            ->assertJsonPath('status', 'completed');
    }

    public function test_another_user_cannot_cancel_a_run(): void
    {
        [$semester, $department, $section, $course, $user] = $this->generationFixture();
        $runId = (string) Str::uuid();
        ScheduleGenerationRun::create([
            'run_id' => $runId,
            'requested_by' => $user->id,
            'semester_id' => $semester->id,
            'department_id' => $department->id,
            'year_level' => 1,
            'status' => 'running',
            'started_at' => now(),
        ]);
        // A department has one active secretary, so the other same-department user is its dean.
        $other = $this->grantCapabilities(User::factory()->create([
            'role' => 'dean',
            'department_id' => $department->id,
            'is_active' => true,
        ]));

        $this->actingAs($other)
            ->postJson("/api/schedule-recommendations/generation-runs/{$runId}/cancel")
            ->assertForbidden();

        $this->assertDatabaseHas('schedule_generation_runs', ['run_id' => $runId, 'status' => 'running']);
    }

    public function test_a_cancelled_run_is_not_overwritten_by_the_worker(): void
    {
        [$semester, $department, $section, $course, $user] = $this->generationFixture();
        $runId = (string) Str::uuid();
        ScheduleGenerationRun::create([
            'run_id' => $runId,
            'requested_by' => $user->id,
            'semester_id' => $semester->id,
            'department_id' => $department->id,
            'year_level' => 1,
            'status' => 'queued',
        ]);

        // The generator notices the cancellation at its next placement
        // boundary and unwinds; the worker must leave the run terminal.
        $generator = Mockery::mock(YearLevelScheduleGenerationService::class);
        $generator->shouldReceive('preview')
            ->once()
            ->andReturnUsing(function (array $sections, array $configs, GenerationCancellationToken $cancellation) use ($runId) {
                ScheduleGenerationRun::query()->where('run_id', $runId)->update(['status' => 'cancelled']);
                $cancellation->abortIfCancelled();

                return [];
            });

        (new GenerateYearLevelSchedulePreview(
            $runId,
            [(int) $section->id],
            [(int) $section->id => ['course_ids' => [(int) $course->id]]],
        ))->handle($generator);

        $run = ScheduleGenerationRun::query()->where('run_id', $runId)->firstOrFail();
        $this->assertSame('cancelled', $run->status);
        $this->assertNotNull($run->finished_at);
    }

    public static function queuedAuthorizationChanges(): array
    {
        return array_map(fn ($change) => [$change], ['program_move', 'role_change', 'permission_revoked', 'new_program_head']);
    }

    #[DataProvider('queuedAuthorizationChanges')]
    public function test_a_queued_preview_rechecks_current_capabilities_and_program_ownership(string $change): void
    {
        [$semester, $department, $section, $course, $user] = $this->generationFixture();
        if ($change === 'program_move') {
            $user->update(['role' => 'program_head', 'program_id' => $section->program_id]);
        }
        $run = ScheduleGenerationRun::create(['run_id' => (string) Str::uuid(), 'requested_by' => $user->id,
            'semester_id' => $semester->id, 'department_id' => $department->id, 'year_level' => 1, 'status' => 'queued']);
        $identity = $run->actor_snapshots;
        match ($change) {
            'program_move' => $user->update(['program_id' => Program::create(['department_id' => $department->id, 'code' => 'NEW', 'name' => 'New Program'])->id]),
            'role_change' => $user->update(['role' => 'dean']),
            'permission_revoked' => [$user->syncRoles([]), $user->syncPermissions([])],
            'new_program_head' => User::factory()->create(['role' => 'program_head', 'department_id' => $department->id, 'program_id' => $section->program_id]),
        };
        $generator = Mockery::mock(YearLevelScheduleGenerationService::class);
        $generator->shouldNotReceive('preview');

        (new GenerateYearLevelSchedulePreview($run->run_id, [(int) $section->id],
            [(int) $section->id => ['course_ids' => [(int) $course->id]]]))->handle($generator);

        $run->refresh();
        $this->assertSame('cancelled', $run->status);
        $this->assertStringContainsString('no longer authorized', $run->error_message);
        $this->assertNotNull($run->finished_at);
        $this->assertSame($identity, $run->actor_snapshots);
        $this->assertSame($user->id, $run->requested_by);
        $this->assertDatabaseCount('schedules', 0);
    }

    /** @return array{Semester, Departments, Sections, Course, User} */
    private function generationFixture(): array
    {
        $semester = Semester::create([
            'academic_year' => '2026-2027',
            'semester' => '1st',
            'is_active' => true,
            'is_enabled' => true,
        ]);
        $department = Departments::create([
            'department_name' => 'Information Technology',
            'department_code' => 'IT',
        ]);
        // Schedule capabilities and section scheduling both require the
        // department to own a program.
        $departmentProgram = Program::create([
            'department_id' => $department->id,
            'code' => 'P'.$department->id,
            'name' => 'Program '.$department->id,
        ]);
        $section = Sections::create([
            'section_name' => 'IT 1A',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $department->id, 'program_id' => $departmentProgram->id,
            'semester_id' => $semester->id,
            'status' => 'active',
        ]);
        $course = Course::create([
            'course_code' => 'IT 101',
            'course_name' => 'Introduction to Computing',
            'lecture_hours' => 3,
            'lab_hours' => 0,
            'units' => 3,
            'course_category' => 'major',
            'room_type_required' => 'lecture',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $department->id,
            'status' => 'active',
        ]);
        $curriculum = Curriculum::create([
            'name' => 'IT Curriculum',
            'department_id' => $department->id,
            'code' => 'IT-2026',
            'effective_school_year' => '2026-2027',
            'status' => 'active',
        ]);
        $curriculum->courses()->attach($course->id, ['year_level' => 1, 'semester' => 1]);
        $section->update(['curriculum_id' => $curriculum->id]);
        Rooms::create([
            'room_code' => 'IT 101',
            'building' => 'IT Building',
            'room_type' => 'lecture',
            'status' => 'available',
            'department_id' => $department->id,
        ]);
        $user = $this->grantCapabilities(User::factory()->create([
            'role' => 'secretary',
            'department_id' => $department->id,
            'is_active' => true,
        ]));

        return [$semester, $department, $section, $course, $user];
    }
}
