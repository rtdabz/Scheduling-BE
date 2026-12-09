<?php

namespace App\Jobs;

use App\Exceptions\GenerationCancelledException;
use App\Exceptions\ScheduleGenerationPreflightException;
use App\Exceptions\YearLevelGenerationException;
use App\Models\ScheduleGenerationRun;
use App\Models\Sections;
use App\Models\Semester;
use App\Models\User;
use App\Services\Scheduling\Generation\GenerationCourseSelection;
use App\Services\Scheduling\Schedule\ScheduleAuthorizationService;
use App\Services\Scheduling\Support\DepartmentCourseRules;
use App\Services\Scheduling\Support\GenerationCancellationToken;
use App\Services\Scheduling\YearLevel\YearLevelGenerationEligibilityService;
use App\Services\Scheduling\YearLevel\YearLevelScheduleGenerationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class GenerateYearLevelSchedulePreview implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 180;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly string $runId,
        public readonly array $sectionIds,
        public readonly array $configsBySectionId,
        public readonly ?array $ruleOverrides = null,
    ) {}

    public function handle(YearLevelScheduleGenerationService $generator): void
    {
        // The worker's --timeout relies on pcntl, which Windows PHP lacks, so a runaway
        // job would hold the only worker forever. There, bound the job with PHP's own
        // limit (wall-clock time on Windows) and restore the worker's limit afterwards
        // so its idle loop is never cut off. A job that hits it kills the worker
        // process; the supervised worker restarts and the poll fails the run.
        $enforceOwnLimit = ! extension_loaded('pcntl');
        $workerLimit = (int) ini_get('max_execution_time');
        if ($enforceOwnLimit) {
            set_time_limit($this->timeout);
        }

        try {
            $this->generate($generator);
        } finally {
            if ($enforceOwnLimit) {
                set_time_limit($workerLimit);
            }
        }
    }

    private function generate(YearLevelScheduleGenerationService $generator): void
    {
        $claimed = ScheduleGenerationRun::query()
            ->where('run_id', $this->runId)
            ->where('status', 'queued')
            ->whereNull('finished_at')
            ->update([
                'status' => 'running',
                'started_at' => now(),
                'error_message' => null,
            ]);

        if ($claimed === 0) {
            return;
        }

        $run = ScheduleGenerationRun::query()->where('run_id', $this->runId)->firstOrFail();
        $requester = User::query()->find($run->requested_by);
        if (! $requester?->is_active || ! $requester->hasCapability('schedule.generate')
            || ($requester->role !== 'vpaa' && (int) $requester->department_id !== (int) $run->department_id)) {
            $run->update(['status' => 'cancelled', 'error_message' => 'Requester is no longer authorized.', 'finished_at' => now()]);

            return;
        }
        $semester = Semester::current();
        if ((int) $semester?->id !== (int) $run->semester_id) {
            $run->update(['status' => 'cancelled', 'error_message' => 'The selected academic semester is no longer active.', 'finished_at' => now()]);

            return;
        }
        try {
            $sections = Sections::query()
                ->with('department')
                ->whereIn('id', array_map('intval', $this->sectionIds))
                ->where('semester_id', $run->semester_id)
                ->where('department_id', $run->department_id)
                ->where('year_level', (string) $run->year_level)
                ->where('semester', (string) $semester->semester)
                ->where('status', 'active')
                ->orderBy('section_name')
                ->get();

            $writablePrograms = app(ScheduleAuthorizationService::class)->writableProgramIdsFor($requester);
            if ($sections->contains(fn (Sections $section): bool => ! in_array((int) $section->program_id, $writablePrograms, true))) {
                $run->update(['status' => 'cancelled', 'error_message' => 'Requester is no longer authorized for every selected program.', 'finished_at' => now()]);

                return;
            }

            if ($sections->count() !== count($this->sectionIds) || $sections->contains(function (Sections $section): bool {
                $config = $this->configsBySectionId[$section->id] ?? [];

                return array_key_exists('curriculum_id', $config) && (int) $config['curriculum_id'] !== (int) $section->curriculum_id;
            })) {
                $this->finalize(['status' => 'cancelled', 'error_message' => 'The selected sections or their curricula changed. Review the generation scope again.']);

                return;
            }

            $scope = app(YearLevelGenerationEligibilityService::class)->summarize(
                $sections, (int) $run->semester_id, array_map(fn (array $config): array => $config['course_ids'], $this->configsBySectionId),
            );
            $configs = [];
            foreach ($scope['sections'] as $section) {
                if ($section['eligible_course_ids'] !== []) {
                    $configs[$section['section_id']] = GenerationCourseSelection::onlyCourses(
                        $this->configsBySectionId[$section['section_id']], $section['eligible_course_ids'],
                    );
                }
            }
            if ($configs === []) {
                $locked = $scope['courses_remaining'] > 0;
                $this->finalize([
                    'status' => $locked ? 'failed' : 'completed',
                    'result' => ['status' => 'nothing_to_generate', 'schedules' => [], 'message' => YearLevelGenerationEligibilityService::NOTHING_TO_GENERATE],
                    'error_message' => $locked ? YearLevelGenerationEligibilityService::BLOCKED_MESSAGE : null,
                ]);

                return;
            }

            $result = DepartmentCourseRules::withOverride((int) $run->department_id, $this->ruleOverrides, fn () => $generator->preview(
                $sections->filter(fn (Sections $section): bool => isset($configs[$section->id]))->values()->all(),
                $configs,
                new GenerationCancellationToken(fn (): bool => ScheduleGenerationRun::query()
                    ->where('run_id', $this->runId)
                    ->where('status', 'cancelled')
                    ->exists()),
                fn (array $report) => ScheduleGenerationRun::query()
                    ->where('run_id', $this->runId)
                    ->where('status', 'running')
                    ->update(['result' => $report]),
            ));
            $this->finalize([
                'status' => 'completed',
                'result' => $result + ['section_curricula' => $sections->pluck('curriculum_id', 'id')->all()],
                'error_message' => null,
            ]);
        } catch (GenerationCancelledException) {
            ScheduleGenerationRun::query()
                ->where('run_id', $this->runId)
                ->whereNull('finished_at')
                ->update(['finished_at' => now()]);
        } catch (YearLevelGenerationException $exception) {
            $this->finalize([
                'status' => 'failed',
                'result' => $exception->payload(),
                'error_message' => $exception->getMessage(),
            ]);
        } catch (ScheduleGenerationPreflightException $exception) {
            $this->finalize([
                'status' => 'failed',
                'result' => $exception->payload(),
                'error_message' => $exception->getMessage(),
            ]);
        } catch (Throwable $exception) {
            $this->finalize(['status' => 'failed', 'error_message' => $exception->getMessage()]);
            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function finalize(array $attributes): void
    {
        ScheduleGenerationRun::query()
            ->where('run_id', $this->runId)
            ->whereIn('status', ['queued', 'running'])
            ->update($attributes + ['finished_at' => now()]);
    }

    public function failed(?Throwable $exception): void
    {
        ScheduleGenerationRun::query()
            ->where('run_id', $this->runId)
            ->whereIn('status', ['queued', 'running'])
            ->update([
                'status' => 'failed',
                'error_message' => $exception?->getMessage() ?? 'Year-level generation job failed.',
                'finished_at' => now(),
            ]);
    }
}
