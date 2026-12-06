<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Curriculum;
use App\Models\CurriculumClassificationRule;
use App\Models\CurriculumImport;
use App\Models\Departments;
use App\Models\Program;
use App\Models\Schedule;
use App\Models\Sections;
use App\Models\Semester;
use App\Models\User;
use App\Services\Curriculum\CurriculumImportService;
use App\Services\Curriculum\CurriculumImportSettings;
use App\Services\Curriculum\CurriculumImportValidator;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CurriculumImportTest extends TestCase
{
    use RefreshDatabase;

    /** The department office role under test; the tests/Feature/DirectorParity subclasses override it. */
    protected string $officeRole = 'secretary';

    private Departments $department;

    private Program $program;

    private User $secretary;

    protected function setUp(): void
    {
        parent::setUp();

        $this->department = Departments::create(['department_name' => 'Computer Studies', 'department_code' => 'CCS']);
        $this->program = Program::create(['department_id' => $this->department->id, 'code' => 'BSIT', 'name' => 'Information Technology']);
        $this->secretary = User::factory()->create(['role' => $this->officeRole, 'department_id' => $this->department->id]);
        $this->secretary->assignRole($this->officeRole);
        $this->secretary = $this->secretary->fresh();
    }

    /** Draft exported from the TCC BSIT reference PDF by the frontend extractor (src/lib/curriculumImport). */
    private function fixture(): array
    {
        $payload = json_decode((string) file_get_contents(base_path('tests/Fixtures/tcc_bsit_import_draft.json')), true);
        $payload['metadata']['program_id'] = $this->program->id;

        return $payload;
    }

    private function saveRules(array $rules, int $lecture = 60, int $lab = 180, bool $acknowledge = false): void
    {
        $revision = (int) $this->department->fresh()->curriculum_import_settings_revision;
        app(CurriculumImportSettings::class)->update($this->department, [
            'expected_revision' => $revision,
            'lecture_minutes_per_unit' => $lecture,
            'laboratory_minutes_per_unit' => $lab,
            'rules' => $rules,
            'acknowledge_overlaps' => $acknowledge,
        ]);
    }

    private function createProgramHead(): User
    {
        return User::factory()->create([
            'role' => 'program_head', 'department_id' => $this->department->id, 'program_id' => $this->program->id,
        ])->fresh();
    }

    private function tccRules(array $exceptions = []): void
    {
        $this->saveRules([
            ['match_value' => 'IT', 'category' => 'major'],
            ['match_value' => 'PRAC', 'category' => 'major'],
            ['match_value' => 'GEC', 'category' => 'minor'],
            ['match_value' => 'GEE', 'category' => 'minor'],
            ['match_value' => 'PATH', 'category' => 'minor'],
            ['match_value' => 'ROTC', 'category' => 'minor'],
            ...$exceptions,
        ]);
    }

    /** Look-alike codes corrected as the reviewer would. */
    private function reviewedFixture(): array
    {
        $payload = $this->fixture();
        foreach ($payload['rows'] as &$row) {
            // Reviewer corrections of look-alike codes; the source values stay in source.code.
            $row['code'] = ['I1 125' => 'IT 125', 'PATH FITt 2' => 'PATH FIT 2', 'PATH FiIT3' => 'PATH FIT 3'][$row['code']] ?? $row['code'];
        }
        unset($row);

        return $payload;
    }

    private function validateDraft(array $payload): TestResponse
    {
        return $this->actingAs($this->secretary)->postJson('/api/curriculum-imports/validate', $payload)->assertOk();
    }

    /** A corrected draft needs no reasons: it only has to be free of errors. */
    private function withoutErrors(array $payload): array
    {
        $issues = collect($this->validateDraft($payload)->json('issues'));
        $this->assertSame(0, $issues->where('severity', 'error')->count(), $issues->where('severity', 'error')->pluck('message')->implode("\n"));

        return $payload;
    }

    /** The one final confirmation, bound to the reviewed outcome's fingerprint. */
    private function commitPayload(array $payload, string $key = 'import-key-0001'): array
    {
        $validation = $this->validateDraft($payload);
        $this->assertTrue($validation->json('valid'), collect($validation->json('issues'))->where('severity', 'error')->pluck('message')->implode("\n"));

        return $payload + [
            'request_key' => $key,
            'fingerprint' => $validation->json('fingerprint'),
            'expected_settings_revision' => $validation->json('settings_revision'),
            'confirmed' => true,
        ];
    }

    public function test_reference_pdf_draft_surfaces_totals_discrepancy_and_blocking_reviews(): void
    {
        $this->tccRules();

        $response = $this->validateDraft($this->fixture());
        $issues = collect($response->json('issues'))->keyBy('key');

        $response->assertJsonPath('valid', false)
            ->assertJsonPath('totals.row_count', 59)
            ->assertJsonPath('totals.populated_groups', 10)
            ->assertJsonPath('totals.calculated', ['lec' => 147, 'lab' => 29, 'tu' => 176])
            ->assertJsonPath('totals.reported_sum.tu', 173);

        $this->assertSame('notice', $issues['group_total_mismatch:3-2']['severity']);
        $this->assertStringContainsString('TU printed 27 vs calculated 30', $issues['group_total_mismatch:3-2']['message']);
        $this->assertSame(1, collect($response->json('issues'))->where('code', 'group_total_mismatch')->count());

        // A block of hours in a title ("Practicum (486 Hours)") asks for nothing: every course is scheduled weekly.
        $practicum = collect($this->fixture()['rows'])->firstWhere('code', 'Prac 101')['row_id'];
        $this->assertSame([], collect($response->json('issues'))->where('row_id', $practicum)->whereIn('code', ['scheduling_basis_required', 'total_hours_required', 'nonweekly_basis'])->all());

        // Extraction flags are no longer tasks: each appears once, in its field's comparison.
        $changes = collect($response->json('changes'));
        foreach (['I1 125', 'PATH FITt 2', 'PATH FiIT3'] as $code) {
            $rowId = collect($this->fixture()['rows'])->firstWhere('code', $code)['row_id'];
            $entries = $changes->where('row_id', $rowId)->where('field', 'code');
            $this->assertCount(1, $entries);
            $this->assertContains('suspicious_code', $entries->first()['flags']);
        }
        $this->assertSame([], collect($response->json('issues'))->whereIn('code', ['extraction_flag', 'source_correction'])->values()->all());
        $this->assertSame([], collect($response->json('issues'))->filter(fn (array $issue): bool => str_starts_with($issue['code'], 'prerequisite'))->values()->all());
        $this->assertSame(['I1 125 matches no classification rule. Choose Major or Minor.'], collect($response->json('issues'))->where('code', 'unclassified')->pluck('message')->values()->all());
        $this->assertSame(0, Curriculum::count());
        $this->assertSame(0, Course::count());
    }

    public function test_reviewed_reference_pdf_imports_atomically_as_active_alongside_the_existing_curriculum(): void
    {
        $existing = Curriculum::create([
            'name' => 'Existing BSIT', 'code' => 'BSIT-2015', 'effective_school_year' => '2015-2016',
            'department_id' => $this->department->id, 'program_id' => $this->program->id, 'status' => 'active',
        ]);
        $this->tccRules();
        $payload = $this->commitPayload($this->withoutErrors($this->reviewedFixture()));

        $response = $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $payload)
            ->assertCreated()
            ->assertJsonPath('curriculum.status', 'active')
            ->assertJsonPath('curriculum.code', 'CMO-25-2015')
            ->assertJsonPath('curriculum.cmo_number', '25')
            ->assertJsonPath('curriculum.cmo_series', 2015)
            ->assertJsonPath('curriculum.effective_school_year', '2020-2021')
            ->assertJsonPath('created_count', 59)
            ->assertJsonPath('reused_count', 0)
            ->assertJsonPath('replayed', false);

        $curriculum = Curriculum::findOrFail($response->json('curriculum.id'));
        $this->assertSame('active', $curriculum->status);
        $this->assertSame('active', $existing->fresh()->status);
        $this->assertSame($this->program->id, (int) $curriculum->program_id);
        $this->assertSame(59, $curriculum->courses()->count());
        $this->assertSame([1, 2, 3], $curriculum->courses()->where('curriculum_course.year_level', 2)->pluck('curriculum_course.semester')->map(fn ($s) => (int) $s)->unique()->sort()->values()->all());
        $this->assertSame(0, $curriculum->courses()->where('curriculum_course.year_level', 1)->where('curriculum_course.semester', 3)->count());

        $practicum = $curriculum->courses()->where('course_code', 'PRAC 101')->firstOrFail();
        // Weekly from its 6 lecture credits at the recorded rate, like every other course.
        $snapshot = json_decode($practicum->pivot->conversion_snapshot, true);
        $this->assertSame(6 * (int) $snapshot['lecture_minutes_per_unit'], (int) $practicum->pivot->lecture_minutes);
        $this->assertSame('weekly', $snapshot['basis']);
        $this->assertArrayNotHasKey('total_hours', $snapshot);
        $this->assertSame(6, (int) $practicum->units);
        $this->assertSame('100% Completed Core Courses', $practicum->pivot->prerequisites_text);

        $programming = $curriculum->courses()->where('course_code', 'IT 105')->firstOrFail();
        $this->assertSame([120, 180], [(int) $programming->pivot->lecture_minutes, (int) $programming->pivot->laboratory_minutes]);
        $this->assertSame([2, 1, 3], [(int) $programming->lecture_hours, (int) $programming->lab_hours, (int) $programming->units]);
        $this->assertSame('laboratory', $programming->room_type_required);

        $this->assertSame('IT108/109/110', $curriculum->courses()->where('course_code', 'IT 113')->firstOrFail()->pivot->prerequisites_text);
        $this->assertSame('none', $curriculum->courses()->where('course_code', 'IT 101')->firstOrFail()->pivot->prerequisites_text);

        $record = CurriculumImport::sole();
        $this->assertSame($curriculum->id, $record->curriculum_id);
        $this->assertSame('3ba201472f92e08b13cb09dea39b483abb298269337c103b7b1a978c0fc66496', $record->source_sha256);
        // The audit records the outcome and the confirmation; no reasons were asked for or invented.
        $this->assertArrayNotHasKey('acknowledged', $record->record);
        $this->assertSame($payload['fingerprint'], $record->record['confirmation']['fingerprint']);
        $this->assertSame($this->secretary->id, $record->record['confirmation']['user_id']);
        $this->assertNotEmpty($record->record['confirmation']['confirmed_at']);
        $this->assertContains('group_total_mismatch:3-2', array_column($record->record['issues'], 'key'));
        $this->assertSame(['code', 'I1 125', 'IT 125', 'correction'], (function () use ($record): array {
            $entry = collect($record->record['changes'])->first(fn (array $change): bool => $change['field'] === 'code' && $change['original'] === 'I1 125');

            return [$entry['field'], $entry['original'], $entry['imported'], $entry['kind']];
        })());
        $corrected = collect($record->record['draft_rows'])->firstWhere('source.code', 'I1 125');
        $this->assertSame('IT 125', $corrected['code']);
        $this->assertTrue($curriculum->courses()->where('course_code', 'IT 125')->exists());

        $this->actingAs($this->secretary)->getJson('/api/curriculum/'.$curriculum->id.'/full')
            ->assertOk()
            ->assertJsonPath('curriculum.cmo_number', '25');
    }

    public function test_a_review_from_before_imports_started_active_requires_revalidation(): void
    {
        $this->tccRules();
        $payload = $this->commitPayload($this->reviewedFixture());
        $decisions = array_map(fn (array $row) => [$row['row_id'], 'create', null, null, null], $payload['rows']);
        $payload['fingerprint'] = CurriculumImportValidator::fingerprint($payload, $payload['expected_settings_revision'], $decisions);

        $this->postJson('/api/curriculum-imports', $payload)->assertConflict()
            ->assertJsonPath('message', 'The reviewed import outcome changed after validation. Validate the draft again before importing.');
        $this->assertSame(0, Curriculum::count());
    }

    public function test_retries_replay_the_recorded_outcome_and_a_reused_key_with_another_body_conflicts(): void
    {
        $this->tccRules();
        $payload = $this->commitPayload($this->withoutErrors($this->reviewedFixture()));

        $first = $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $payload)->assertCreated();
        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $payload, ['Idempotency-Key' => 'different-transport-key'])
            ->assertOk()
            ->assertJsonPath('replayed', true)
            ->assertJsonPath('curriculum.id', $first->json('curriculum.id'));

        $changed = $payload;
        $changed['metadata']['name'] = 'Another name';
        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $changed)->assertStatus(409);

        $this->assertSame(1, Curriculum::count());
        $this->assertSame(1, CurriculumImport::count());
        $this->assertSame(59, Course::count());
    }

    public function test_a_retry_replays_an_import_committed_while_it_waits_for_the_department_lock(): void
    {
        $this->tccRules();
        $payload = $this->commitPayload($this->reviewedFixture());
        $committed = null;

        DB::listen(function ($query) use (&$committed, $payload): void {
            if ($committed !== null || ! str_starts_with($query->sql, 'select')
                || ! str_contains($query->sql, 'curriculum_imports') || ! str_contains($query->sql, 'request_key')) {
                return;
            }

            // Commit the first request after the retry's initial lookup missed its record.
            $committed = [];
            $committed = app(CurriculumImportService::class)->commit($payload, $this->department, $this->secretary);
        });

        $retry = $this->postJson('/api/curriculum-imports', $payload)->assertOk();
        $this->assertSame(201, $committed['status']);
        $retry->assertJsonPath('replayed', true)->assertJsonPath('curriculum.id', $committed['body']['curriculum']['id']);
        $this->assertSame(1, CurriculumImport::count());
        $this->assertSame(1, Curriculum::active()->count());
    }

    public function test_import_confirmation_keeps_the_original_official_after_account_replacement(): void
    {
        $this->tccRules();
        $payload = $this->commitPayload($this->withoutErrors($this->reviewedFixture()));
        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $payload)->assertCreated();
        $import = CurriculumImport::sole();
        $confirmation = $import->record['confirmation'];
        $identity = $import->actor_snapshots;
        $this->secretary->update(['name' => 'Renamed Former Official', 'is_active' => false]);
        $this->secretary->delete();
        $replacement = User::factory()->create(['role' => $this->officeRole, 'department_id' => $this->department->id]);

        $this->actingAs($replacement)->postJson('/api/curriculum-imports', $payload)
            ->assertOk()->assertJsonPath('replayed', true)
            ->assertJsonPath('confirmation.user_id', $this->secretary->id)
            ->assertJsonPath('confirmation.user_name', $confirmation['user_name']);
        $this->assertSame($identity, $import->fresh()->actor_snapshots);
        $this->assertSame($confirmation, $import->fresh()->record['confirmation']);
        $this->assertSame($this->officeRole, $identity['user_id']['role']);

        $forgedSummary = $import->summary;
        $forgedSummary['confirmation']['user_id'] = $replacement->id;
        foreach ([['user_id' => $replacement->id], ['actor_snapshots' => '{}'], ['record' => '{}'], ['summary' => json_encode($forgedSummary)], null] as $changes) {
            try {
                $query = DB::table('curriculum_imports')->where('id', $import->id);
                $changes === null ? $query->delete() : $query->update($changes);
                $this->fail('The database allowed import confirmation evidence to be replaced or deleted.');
            } catch (QueryException) {
                $this->assertSame($confirmation, $import->fresh()->record['confirmation']);
                $this->assertSame($identity, $import->fresh()->actor_snapshots);
            }
        }
    }

    public function test_the_internal_code_is_assigned_automatically_and_cannot_be_supplied(): void
    {
        $this->tccRules();
        Curriculum::create(['name' => 'Older BSIT', 'code' => 'BSIT-2020', 'effective_school_year' => '2020-2021', 'department_id' => $this->department->id]);

        // Without a CMO reference the program and start year name the code.
        $payload = $this->reviewedFixture();
        $payload['metadata']['cmo_number'] = null;
        $payload['metadata']['cmo_series'] = null;
        $payload = $this->withoutErrors($payload);
        $this->validateDraft($payload)->assertJsonPath('metadata.code', 'BSIT-2020-2');
        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $this->commitPayload($payload))
            ->assertCreated()
            ->assertJsonPath('curriculum.code', 'BSIT-2020-2');

        $supplied = $payload;
        $supplied['metadata']['code'] = 'MY-CODE';
        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports/validate', $supplied)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('metadata.code');
        $this->assertFalse(Curriculum::where('code', 'MY-CODE')->exists());

        $this->program->forceFill(['major' => 'Data Science'])->save();
        $this->validateDraft($payload)->assertJsonPath('metadata.code', 'BSIT-DATA-SCIENCE-2020');
        $payload['metadata']['program_id'] = null;
        $this->validateDraft($payload)->assertJsonPath('metadata.code', 'CCS-2020');
    }

    public function test_the_cmo_reference_names_the_code_with_suffixes_across_departments_and_archived_records(): void
    {
        $this->tccRules();
        $payload = $this->withoutErrors($this->reviewedFixture());
        $this->validateDraft($payload)
            ->assertJsonPath('metadata.code', 'CMO-25-2015')
            ->assertJsonPath('metadata.cmo_number', '25')
            ->assertJsonPath('metadata.cmo_series', 2015);

        // Codes are global: another department's curriculum and an archived one both keep their codes reserved.
        $other = Departments::create(['department_name' => 'Engineering', 'department_code' => 'COE']);
        Curriculum::create(['name' => 'Engineering', 'code' => 'CMO-25-2015', 'effective_school_year' => '2015-2016', 'department_id' => $other->id]);
        Curriculum::create(['name' => 'Old BSIT', 'code' => 'CMO-25-2015-2', 'effective_school_year' => '2016-2017', 'department_id' => $this->department->id, 'status' => 'archived']);
        $this->validateDraft($payload)->assertJsonPath('metadata.code', 'CMO-25-2015-3');

        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $this->commitPayload($payload))
            ->assertCreated()
            ->assertJsonPath('curriculum.code', 'CMO-25-2015-3')
            ->assertJsonPath('curriculum.cmo_number', '25')
            ->assertJsonPath('curriculum.cmo_series', 2015);
        $this->assertSame('CMO-25-2015', Curriculum::where('department_id', $other->id)->value('code'));
        $this->assertSame('archived', Curriculum::where('code', 'CMO-25-2015-2')->value('status'));
    }

    public function test_cmo_numbers_are_normalized_in_the_code_but_stored_as_entered(): void
    {
        $payload = $this->reviewedFixture();
        $payload['metadata']['cmo_number'] = 'no-25a';
        $payload['metadata']['cmo_series'] = 2017;

        $this->validateDraft($payload)
            ->assertJsonPath('metadata.code', 'CMO-NO-25A-2017')
            ->assertJsonPath('metadata.cmo_number', 'no-25a');

        $payload['metadata']['cmo_number'] = 'CMO 25';
        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports/validate', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('metadata.cmo_number');
        $payload['metadata']['cmo_number'] = '25';
        $payload['metadata']['cmo_series'] = 1800;
        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports/validate', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('metadata.cmo_series');
    }

    public function test_a_partial_cmo_reference_blocks_the_import_until_completed_or_cleared(): void
    {
        $this->tccRules();
        $payload = $this->reviewedFixture();

        $payload['metadata']['cmo_series'] = null;
        $issue = collect($this->validateDraft($payload)->json('issues'))->firstWhere('code', 'cmo_incomplete');
        $this->assertSame(['error', 'metadata.cmo_series'], [$issue['severity'], $issue['field']]);

        $payload['metadata']['cmo_series'] = 2015;
        $payload['metadata']['cmo_number'] = null;
        $response = $this->validateDraft($payload);
        $issue = collect($response->json('issues'))->firstWhere('code', 'cmo_incomplete');
        $this->assertSame(['error', 'metadata.cmo_number'], [$issue['severity'], $issue['field']]);
        $this->assertFalse($response->json('valid'));

        $payload['metadata']['cmo_series'] = null;
        $response = $this->validateDraft($this->withoutErrors($payload));
        $this->assertNull(collect($response->json('issues'))->firstWhere('code', 'cmo_incomplete'));
        $response->assertJsonPath('metadata.code', 'BSIT-2020');
    }

    public function test_a_code_taken_concurrently_reruns_the_import_and_a_recurring_collision_is_a_conflict(): void
    {
        $this->tccRules();
        $payload = $this->commitPayload($this->withoutErrors($this->reviewedFixture()));
        $other = Departments::create(['department_name' => 'Engineering', 'department_code' => 'COE']);

        // Another department claims the same CMO code between this import's check and its insert.
        $attempts = 0;
        $collideOn = [1];
        Curriculum::creating(function (Curriculum $curriculum) use (&$attempts, &$collideOn, $other): void {
            if ($curriculum->name === 'Concurrent') {
                return;
            }
            if (in_array(++$attempts, $collideOn, true)) {
                Curriculum::create(['name' => 'Concurrent', 'code' => $curriculum->code, 'effective_school_year' => '2015-2016', 'department_id' => $other->id]);
            }
        });

        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $payload)
            ->assertCreated()
            ->assertJsonPath('curriculum.code', 'CMO-25-2015');
        $this->assertSame(2, $attempts);
        $this->assertSame(1, CurriculumImport::count());
        $this->assertSame(59, Course::count());

        // A collision on every attempt ends as a conflict after the bounded retries, never as a success.
        $attempts = 0;
        $collideOn = [1, 2, 3, 4];
        $retry = $this->commitPayload($this->withoutErrors($this->reviewedFixture()), 'import-key-0002');
        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $retry)->assertStatus(409);
        $this->assertSame(3, $attempts);
        $this->assertSame(1, CurriculumImport::count());
        $this->assertSame(1, Curriculum::where('name', '!=', 'Concurrent')->count());
    }

    public function test_an_unresolved_row_blocks_the_whole_import(): void
    {
        $this->tccRules();
        $payload = $this->commitPayload($this->withoutErrors($this->reviewedFixture()));
        // A direct API call cannot confirm its way past an error.
        $payload['rows'][0]['total_units'] = $payload['rows'][0]['lecture_units'] + $payload['rows'][0]['lab_units'] + 1;

        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('validation.valid', false);

        $this->assertSame(0, Curriculum::count());
        $this->assertSame(0, Course::count());
        $this->assertSame(0, DB::table('curriculum_course')->count());
    }

    public function test_one_confirmation_replaces_reasons_and_stale_clients_cannot_bypass_it(): void
    {
        $this->tccRules();
        $payload = $this->commitPayload($this->withoutErrors($this->reviewedFixture()));

        $unconfirmed = $payload;
        unset($unconfirmed['confirmed']);
        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $unconfirmed)->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        // Reasons from an older client are refused, not silently dropped or treated as consent.
        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', array_replace($payload, ['acknowledgements' => ['group_total_mismatch:3-2' => 'ok']]))
            ->assertUnprocessable()->assertJsonValidationErrors('acknowledgements');
        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports/validate', $this->reviewedFixture() + ['confirmed' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('confirmed');

        // An edit after validation makes the confirmed outcome stale.
        $edited = $payload;
        $edited['rows'][0]['title'] = 'Introduction to Computing (revised)';
        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $edited)->assertStatus(409);
        $this->assertSame(0, Curriculum::count());

        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $payload)->assertCreated()
            ->assertJsonPath('confirmation.fingerprint', $payload['fingerprint'])
            ->assertJsonMissingPath('acknowledged');
    }

    public function test_the_review_compares_each_field_once_using_the_current_draft(): void
    {
        $this->tccRules();
        $existing = Course::create([
            'course_code' => 'GEC 1', 'course_name' => 'understanding  the SELF', 'lecture_hours' => 3, 'lab_hours' => 0, 'units' => 3,
            'course_category' => 'minor', 'year_level' => '1', 'semester' => '1st', 'department_id' => $this->department->id,
            'program_id' => $this->program->id,
        ]);
        $payload = $this->reviewedFixture();
        $index = fn (string $code): int => collect($payload['rows'])->search(fn (array $row): bool => $row['code'] === $code);
        $payload['rows'][$index('IT 101')]['category'] = 'minor';

        $response = $this->validateDraft($payload);
        $changes = collect($response->json('changes'));
        // A corrected, flagged code is one comparison carrying its flag, not a correction plus an extraction task.
        $this->assertSame($changes->count(), $changes->unique(fn (array $change): string => $change['row_id'].'|'.$change['field'].'|'.$change['kind'])->count());
        $code = $changes->firstWhere('original', 'I1 125');
        $this->assertSame(['code', 'IT 125', 'correction', ['suspicious_code']], [$code['field'], $code['imported'], $code['kind'], $code['flags']]);

        $gec = collect($response->json('rows'))->firstWhere('code', 'GEC 1');
        $this->assertSame('create', $gec['catalog']['action']);
        $this->assertSame('Understanding the Self', $gec['title']);
        $title = $changes->first(fn (array $change): bool => $change['row_id'] === $gec['row_id'] && $change['field'] === 'title');
        $this->assertNull($title);

        $category = $changes->first(fn (array $change): bool => $change['code'] === 'IT 101' && $change['field'] === 'category');
        $this->assertSame(['Rule suggests Major (prefix "IT")', 'Minor'], [$category['original'], $category['imported']]);
        $this->assertSame([], collect($response->json('issues'))->whereIn('code', ['category_override', 'catalog_title_mismatch', 'extraction_flag', 'source_correction'])->values()->all());

        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $this->commitPayload($payload))->assertCreated()->assertJsonPath('reused_count', 0);
        $this->assertSame('understanding  the SELF', $existing->fresh()->course_name);
        $this->assertSame('minor', Course::where('course_code', 'IT 101')->value('course_category'));
    }

    public function test_a_catalog_title_edit_after_validation_does_not_change_the_reviewed_draft(): void
    {
        $this->tccRules();
        $existing = Course::create([
            'course_code' => 'GEC 1', 'course_name' => 'Understanding the Self', 'lecture_hours' => 3, 'lab_hours' => 0, 'units' => 3,
            'course_category' => 'minor', 'year_level' => '1', 'semester' => '1st', 'department_id' => $this->department->id,
            'program_id' => $this->program->id,
        ]);
        $payload = $this->commitPayload($this->withoutErrors($this->reviewedFixture()));
        $existing->update(['course_name' => 'Self and Society']);

        $result = $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $payload)->assertCreated();
        $curriculum = Curriculum::findOrFail($result->json('curriculum.id'));
        $this->assertSame('Understanding the Self', $curriculum->courses()->where('course_code', 'GEC 1')->sole()->course_name);
        $this->assertSame('Self and Society', $existing->fresh()->course_name);
    }

    public function test_historical_imports_with_reasons_stay_readable_and_replay(): void
    {
        $this->tccRules();
        $payload = $this->commitPayload($this->withoutErrors($this->reviewedFixture()), 'legacy-import-0001');
        $curriculum = Curriculum::create(['name' => 'Legacy', 'code' => 'LEGACY-1', 'effective_school_year' => '2020-2021', 'department_id' => $this->department->id]);
        $legacy = CurriculumImport::create([
            'curriculum_id' => $curriculum->id, 'department_id' => $this->department->id, 'user_id' => $this->secretary->id,
            'request_key' => 'legacy-import-0001', 'payload_hash' => CurriculumImportService::payloadHash($payload),
            'source_format' => 'pdf', 'source_filename' => 'old.pdf', 'source_sha256' => str_repeat('a', 64), 'extractor_version' => 'old',
            'record' => ['acknowledged' => ['group_total_mismatch:3-2' => ['reason' => 'Matches the registrar copy', 'message' => 'Totals differ']]],
            'summary' => ['curriculum' => ['id' => $curriculum->id], 'acknowledged' => ['group_total_mismatch:3-2' => ['reason' => 'Matches the registrar copy', 'message' => 'Totals differ']]],
        ]);

        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $payload)->assertOk()
            ->assertJsonPath('replayed', true)
            ->assertJsonPath('acknowledged.group_total_mismatch:3-2.reason', 'Matches the registrar copy');
        $this->assertSame('Matches the registrar copy', $legacy->fresh()->record['acknowledged']['group_total_mismatch:3-2']['reason']);
        $this->assertSame(1, Curriculum::count());
    }

    public function test_a_catalog_course_created_after_validation_does_not_block_import(): void
    {
        $this->tccRules();
        $payload = $this->commitPayload($this->withoutErrors($this->reviewedFixture()));

        Course::create([
            'course_code' => 'GEC 1', 'course_name' => 'Understanding the Self', 'lecture_hours' => 3, 'lab_hours' => 0,
            'units' => 3, 'course_category' => 'minor', 'year_level' => '1', 'semester' => '1st', 'department_id' => $this->department->id,
            'program_id' => $this->program->id,
        ]);

        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $payload)->assertCreated();
        $this->assertSame(2, Course::where('course_code', 'GEC 1')->count());
    }

    public function test_settings_changed_since_validation_reject_the_commit(): void
    {
        $this->tccRules();
        $payload = $this->commitPayload($this->withoutErrors($this->reviewedFixture()));
        $this->saveRules([['match_value' => 'IT', 'category' => 'major']]);

        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $payload)->assertStatus(409);
        $this->assertSame(0, Curriculum::count());
    }

    public function test_same_program_imports_keep_their_own_rules_courses_and_approved_schedule(): void
    {
        $this->saveRules([['match_value' => 'GEE', 'category' => 'minor']]);
        $rows = collect($this->fixture()['rows']);
        $payload = $this->fixture();
        $payload['rows'] = [$rows->firstWhere('code', 'GEE 4')];
        $payload['groups'] = [];
        $payload['notes'] = [];
        $payload['draft_settings'] = [
            'basis_revision' => (int) $this->department->fresh()->curriculum_import_settings_revision,
            'lecture_minutes_per_unit' => 60,
            'laboratory_minutes_per_unit' => 180,
            'rules' => [['match_kind' => 'prefix', 'match_value' => 'GEE', 'category' => 'minor']],
        ];
        $previousImport = $this->postJson('/api/curriculum-imports', $this->commitPayload($payload))->assertCreated();
        $previousCurriculum = Curriculum::findOrFail($previousImport->json('curriculum.id'));
        $previousCourse = $previousCurriculum->courses()->sole();
        $semester = Semester::create(['academic_year' => '2026-2027', 'semester' => '1st', 'is_active' => true, 'is_enabled' => true]);
        $section = Sections::create([
            'section_name' => 'BSIT 1A', 'year_level' => '1', 'semester' => '1st', 'status' => 'active',
            'department_id' => $this->department->id, 'program_id' => $this->program->id,
            'semester_id' => $semester->id, 'curriculum_id' => $previousCurriculum->id,
        ]);
        $schedule = Schedule::create([
            'course_id' => $previousCourse->id, 'semester_id' => $semester->id, 'section_id' => $section->id,
            'department_id' => $this->department->id, 'program_id' => $this->program->id, 'curriculum_id' => $previousCurriculum->id,
            'day' => 'Monday', 'start_time' => '08:00', 'end_time' => '09:00', 'status' => 'faculty_assignment',
        ])->refresh();
        $previousRecord = CurriculumImport::findOrFail($previousImport->json('import_id'))->record;

        $payload['draft_settings']['rules'][0]['category'] = 'major';
        $payload['draft_settings']['lecture_minutes_per_unit'] = 90;
        $this->validateDraft($payload)->assertJsonPath('valid', true)
            ->assertJsonPath('rows.0.category', 'major')->assertJsonPath('rows.0.lecture_minutes', 270)
            ->assertJsonPath('rows.0.catalog.action', 'create');
        $commit = $this->commitPayload($payload, 'import-same-program-draft-two');
        $edited = $commit;
        $edited['draft_settings']['rules'][0]['category'] = 'minor';
        $this->postJson('/api/curriculum-imports', $edited)->assertConflict();

        // A change to the shared defaults after review cannot change this draft.
        $this->saveRules([['match_value' => 'GEE', 'category' => 'minor']], 120, 180);
        $import = $this->postJson('/api/curriculum-imports', $commit)->assertCreated()
            ->assertJsonPath('created_count', 1)->assertJsonPath('reused_count', 0);
        $newCurriculum = Curriculum::findOrFail($import->json('curriculum.id'));
        $newCourse = $newCurriculum->courses()->sole();
        $this->assertNotSame($previousCourse->id, $newCourse->id);
        $this->assertSame('GEE 4', $newCourse->course_code);
        $this->assertSame('major', $newCourse->course_category);
        $this->assertSame(270, (int) $newCourse->pivot->lecture_minutes);
        $this->assertSame('minor', $previousCourse->fresh()->course_category);
        $this->assertSame(180, (int) $previousCurriculum->courses()->sole()->pivot->lecture_minutes);
        $this->assertSame($previousRecord, CurriculumImport::findOrFail($previousImport->json('import_id'))->record);
        $this->assertSame($schedule->getAttributes(), $schedule->fresh()->getAttributes());
        $record = CurriculumImport::findOrFail($import->json('import_id'))->record;
        $this->assertSame('major', $record['settings']['rules'][0]['category']);
        $this->assertSame(90, $record['settings']['lecture_minutes_per_unit']);

        unset($payload['draft_settings']);
        $this->validateDraft($payload)->assertJsonPath('rows.0.category', 'minor')
            ->assertJsonPath('rows.0.lecture_minutes', 360)->assertJsonPath('rows.0.catalog.action', 'create');
    }

    public function test_invalid_draft_classification_settings_are_rejected(): void
    {
        $payload = $this->fixture();
        $payload['draft_settings'] = [
            'basis_revision' => 1,
            'lecture_minutes_per_unit' => 60,
            'laboratory_minutes_per_unit' => 180,
            'rules' => [
                ['match_kind' => 'prefix', 'match_value' => 'GEE', 'category' => 'major'],
                ['match_kind' => 'prefix', 'match_value' => ' gee ', 'category' => 'minor'],
            ],
        ];
        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports/validate', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('draft_settings.rules.1.match_value');
    }


    public function test_new_program_import_is_independent_of_a_legacy_course_handoff(): void
    {
        $this->tccRules();
        $source = Program::create(['department_id' => $this->department->id, 'code' => 'BSCS', 'name' => 'Computer Science']);
        $education = Departments::create(['department_name' => 'Education', 'department_code' => 'COED']);
        $receiver = Program::create(['department_id' => $education->id, 'code' => 'BPED', 'name' => 'Physical Education']);
        $semester = Semester::create(['academic_year' => '2026-2027', 'semester' => '1st', 'is_active' => true, 'is_enabled' => true]);
        $legacyCurriculum = Curriculum::create([
            'name' => 'Existing Computer Science Curriculum', 'code' => 'LEGACY-BSCS', 'department_id' => $this->department->id,
            'program_id' => $source->id, 'effective_school_year' => '2026-2027', 'status' => 'active',
        ]);
        $legacy = Course::create([
            'course_code' => 'PATH FIT 1', 'course_name' => 'Movement Competency Training',
            'lecture_hours' => 2, 'lab_hours' => 0, 'units' => 2, 'course_category' => 'minor',
            'year_level' => '1', 'semester' => '1st', 'department_id' => $this->department->id,
            'teaching_department_id' => $education->id, 'teaching_program_id' => $receiver->id,
            'teaching_source_program_id' => $source->id,
        ]);
        $legacyCurriculum->courses()->attach($legacy, ['year_level' => 1, 'semester' => 1]);

        $payload = $this->fixture();
        $payload['rows'] = [collect($payload['rows'])->firstWhere('code', 'PATH FIT 1')];
        $payload['groups'] = [];
        $payload['notes'] = [];
        $result = $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $this->commitPayload($payload))
            ->assertCreated()->assertJsonPath('created_count', 1)->assertJsonPath('reused_count', 0);
        $curriculum = Curriculum::findOrFail($result->json('curriculum.id'));
        $newCourse = $curriculum->courses()->sole();
        $this->assertNotSame($legacy->id, $newCourse->id);
        $this->assertSame($this->program->id, $newCourse->program_id);
        $this->assertSame('PATH FIT 1', $newCourse->course_code);
        $this->assertFalse($newCourse->teachingAssignments()->exists());
        $this->assertSame($legacy->id, $legacyCurriculum->courses()->sole()->id);
        $this->assertSame($receiver->id, $legacy->forSemester($semester->id)->teaching_program_id);
        $this->validateDraft($payload)->assertJsonPath('rows.0.catalog.action', 'create');

        Sections::create([
            'section_name' => 'BSIT 1A', 'year_level' => '1', 'semester' => '1st', 'department_id' => $this->department->id,
            'program_id' => $this->program->id, 'curriculum_id' => $curriculum->id, 'semester_id' => $semester->id, 'status' => 'active',
        ]);
        foreach ([$source, $receiver] as $program) {
            User::factory()->create(['role' => 'program_head', 'department_id' => $program->department_id, 'program_id' => $program->id]);
        }
        $head = $this->grantCapabilities(User::factory()->create([
            'role' => 'program_head', 'department_id' => $this->department->id, 'program_id' => $this->program->id,
        ]));
        $data = $this->actingAs($head)->getJson('/api/initial-data?include=courses,sections')->assertOk();
        $this->assertSame([$newCourse->id], collect($data->json('courses'))->where('course_code', 'PATH FIT 1')->pluck('id')->all());
        $this->getJson('/api/courses?curriculum_id='.$curriculum->id)->assertOk()->assertJsonPath('0.id', $newCourse->id);
    }

    public function test_classification_prefers_exact_codes_then_the_longest_literal_prefix(): void
    {
        $rules = collect([
            (object) ['id' => 1, 'match_kind' => 'prefix', 'match_value' => 'IT', 'category' => 'major'],
            (object) ['id' => 2, 'match_kind' => 'prefix', 'match_value' => 'IT ELEC', 'category' => 'minor'],
            (object) ['id' => 3, 'match_kind' => 'prefix', 'match_value' => 'IT ELEC 2', 'category' => 'major'],
            (object) ['id' => 4, 'match_kind' => 'prefix', 'match_value' => 'GEC', 'category' => 'minor'],
            (object) ['id' => 5, 'match_kind' => 'prefix', 'match_value' => 'ITE', 'category' => 'minor'],
            (object) ['id' => 6, 'match_kind' => 'exact', 'match_value' => 'IT ELEC 2', 'category' => 'minor'],
        ]);

        $this->assertSame(1, CurriculumImportSettings::classify('IT 101', $rules)['id']);
        $this->assertSame(1, CurriculumImportSettings::classify('IT101', $rules)['id']);
        $this->assertSame(2, CurriculumImportSettings::classify('IT ELEC 1', $rules)['id']);
        $this->assertSame(6, CurriculumImportSettings::classify('IT ELEC 2', $rules)['id']);
        $this->assertSame('exact', CurriculumImportSettings::classify('IT ELEC 2', $rules)['match_kind']);
        $this->assertSame(3, CurriculumImportSettings::classify('IT ELEC 20', $rules)['id']);
        $this->assertSame(4, CurriculumImportSettings::classify('GEC 1', $rules)['id']);
        $this->assertSame(5, CurriculumImportSettings::classify(CurriculumImportSettings::normalizeCode('  item  101 '), $rules)['id']);
        $this->assertSame(1, CurriculumImportSettings::classify('ITLAB 101', $rules)['id']);
        $this->assertNull(CurriculumImportSettings::classify('PATH FIT 1', $rules));
    }

    public function test_rule_match_types_are_saved_and_can_share_a_value(): void
    {
        $this->actingAs($this->createProgramHead());
        $base = ['lecture_minutes_per_unit' => 60, 'laboratory_minutes_per_unit' => 180];
        $put = fn (array $rules) => $this->putJson('/api/curriculum-import-settings', $base + [
            'expected_revision' => (int) $this->department->fresh()->curriculum_import_settings_revision,
            'rules' => $rules,
        ]);

        // Settings can still be written without a match type for prefix rules.
        $put([
            ['match_kind' => 'exact', 'match_value' => 'it', 'category' => 'minor', 'enabled' => false],
            ['match_kind' => 'prefix', 'match_value' => 'IT', 'category' => 'major'],
            ['match_value' => 'GEC', 'category' => 'minor'],
        ])->assertOk()
            ->assertJsonPath('rules.0.match_value', 'GEC')
            ->assertJsonPath('rules.0.match_kind', 'prefix')
            ->assertJsonPath('rules.1.match_value', 'IT')
            ->assertJsonPath('rules.1.match_kind', 'exact')
            ->assertJsonPath('rules.2.match_kind', 'prefix')
            ->assertJsonMissingPath('rules.1.enabled')
            ->assertJsonCount(0, 'overlaps');
        $this->assertDatabaseHas('curriculum_classification_rules', [
            'department_id' => $this->department->id, 'match_kind' => 'exact', 'match_value' => 'IT', 'category' => 'minor', 'enabled' => true,
        ]);

        $put([['match_value' => 'IT', 'category' => 'minor']])->assertConflict();
        $this->assertDatabaseHas('curriculum_classification_rules', [
            'department_id' => $this->department->id, 'match_kind' => 'exact', 'match_value' => 'IT',
        ]);

        $put([
            ['match_kind' => 'prefix', 'match_value' => 'IT', 'category' => 'minor'],
            ['match_kind' => 'prefix', 'match_value' => 'ROTC', 'category' => 'minor'],
        ])->assertOk();
        $this->assertSame(['IT' => 'minor', 'ROTC' => 'minor'], CurriculumClassificationRule::query()->where('department_id', $this->department->id)->orderBy('match_value')->pluck('category', 'match_value')->all());

        $put([
            ['match_kind' => 'exact', 'match_value' => 'IT 101', 'category' => 'major'],
            ['match_kind' => 'exact', 'match_value' => ' it   101 ', 'category' => 'minor'],
        ])->assertUnprocessable()->assertJsonValidationErrors('rules.1.match_value');

        $put([['match_kind' => 'regex', 'match_value' => 'IT', 'category' => 'major']])
            ->assertUnprocessable()->assertJsonValidationErrors('rules.0.match_kind');

        $completeCode = 'IT '.str_repeat('X', 252);
        $put([['match_kind' => 'exact', 'match_value' => $completeCode, 'category' => 'major']])
            ->assertOk()->assertJsonPath('rules.0.match_value', $completeCode);
        $put([['match_kind' => 'prefix', 'match_value' => $completeCode, 'category' => 'major']])
            ->assertUnprocessable()->assertJsonValidationErrors('rules.0.match_value');
    }

    public function test_import_saves_exact_exceptions_and_uses_the_prefix_for_other_codes(): void
    {
        $this->tccRules([
            ['match_kind' => 'exact', 'match_value' => ' it  101 ', 'category' => 'minor'],
            ['match_kind' => 'exact', 'match_value' => 'IT 102', 'category' => 'minor'],
        ]);
        $draft = $this->reviewedFixture();
        foreach ($draft['rows'] as &$row) {
            if ($row['code'] === 'IT 104') {
                $row['code'] = 'IT 1010';
            }
        }
        unset($row);

        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $this->commitPayload($draft))->assertCreated();
        $codes = ['IT 101' => 'minor', 'IT 1010' => 'major', 'IT 102' => 'minor', 'IT 103' => 'major'];
        $this->assertSame($codes, Course::query()->whereIn('course_code', array_keys($codes))
            ->orderBy('course_code')->pluck('course_category', 'course_code')->all());

        $rules = collect($this->getJson('/api/curriculum-import-settings')->assertOk()->json('rules'));
        $this->assertSame(['IT 101'], $rules->firstWhere('match_value', 'IT 101')['sample_matches']);
    }

    public function test_existing_exact_and_disabled_rules_become_enabled_prefixes(): void
    {
        $other = Departments::create(['department_name' => 'Engineering', 'department_code' => 'ENG']);
        $now = now();
        DB::table('curriculum_classification_rules')->insert([
            ['department_id' => $this->department->id, 'match_kind' => 'prefix', 'match_value' => 'IT', 'category' => 'major', 'enabled' => true, 'created_at' => $now, 'updated_at' => $now],
            ['department_id' => $this->department->id, 'match_kind' => 'exact', 'match_value' => 'IT', 'category' => 'minor', 'enabled' => true, 'created_at' => $now, 'updated_at' => $now],
            ['department_id' => $this->department->id, 'match_kind' => 'exact', 'match_value' => 'PATH FIT 1', 'category' => 'minor', 'enabled' => true, 'created_at' => $now, 'updated_at' => $now],
            ['department_id' => $this->department->id, 'match_kind' => 'prefix', 'match_value' => 'GEC', 'category' => 'minor', 'enabled' => false, 'created_at' => $now, 'updated_at' => $now],
            ['department_id' => $other->id, 'match_kind' => 'prefix', 'match_value' => 'ENG', 'category' => 'major', 'enabled' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
        $revision = (int) $this->department->fresh()->curriculum_import_settings_revision;
        $otherRevision = (int) $other->fresh()->curriculum_import_settings_revision;

        (require database_path('migrations/2026_11_06_110000_normalize_curriculum_classification_rules.php'))->up();

        $rules = CurriculumClassificationRule::query()->where('department_id', $this->department->id)->orderBy('match_value')->get();
        $this->assertSame(
            [['GEC', 'prefix', 'minor', true], ['IT', 'prefix', 'major', true], ['PATH FIT 1', 'prefix', 'minor', true]],
            $rules->map(fn ($rule) => [$rule->match_value, $rule->match_kind, $rule->category, $rule->enabled])->all(),
        );
        $this->assertSame($revision + 1, (int) $this->department->fresh()->curriculum_import_settings_revision);
        $this->assertSame($otherRevision, (int) $other->fresh()->curriculum_import_settings_revision);
    }

    public function test_unclassified_rows_are_never_defaulted_to_major(): void
    {
        $this->saveRules([['match_value' => 'IT', 'category' => 'major']]);
        $issues = collect($this->validateDraft($this->reviewedFixture())->json('issues'));

        $this->assertTrue($issues->where('code', 'unclassified')->isNotEmpty());
        $this->assertFalse($issues->where('code', 'unclassified')->pluck('message')->contains(fn ($message) => str_contains($message, 'IT 101')));
    }

    public function test_hours_per_unit_set_in_configure_replace_the_department_rate_for_that_course_only(): void
    {
        $this->tccRules();
        $payload = $this->reviewedFixture();
        foreach ($payload['rows'] as &$row) {
            if ($row['code'] === 'IT 101') {
                $row['lecture_minutes_per_unit'] = 90;
                $row['laboratory_minutes_per_unit'] = 120;
            }
        }
        unset($row);

        $rows = collect($this->validateDraft($payload)->json('rows'))->keyBy('code');
        // IT 101 is 2 lec + 1 lab: 2 × 90 + 1 × 120.
        $this->assertSame([180, 120, 300, 'custom'], [$rows['IT 101']['lecture_minutes'], $rows['IT 101']['laboratory_minutes'], $rows['IT 101']['weekly_contact_minutes'], $rows['IT 101']['hours_source']]);
        $this->assertSame([60, 180, 'import'], [$rows['IT 102']['lecture_minutes_per_unit'], $rows['IT 102']['laboratory_minutes_per_unit'], $rows['IT 102']['hours_source']]);

        $response = $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $this->commitPayload($payload))->assertCreated();
        $course = Curriculum::findOrFail($response->json('curriculum.id'))->courses()->where('course_code', 'IT 101')->firstOrFail();
        $snapshot = json_decode($course->pivot->conversion_snapshot, true);
        $this->assertSame(['custom', 90, 120], [$snapshot['source'], $snapshot['lecture_minutes_per_unit'], $snapshot['laboratory_minutes_per_unit']]);
        $this->assertSame([180, 120], [(int) $course->pivot->lecture_minutes, (int) $course->pivot->laboratory_minutes]);

        // Rates off the scheduling grid or out of range are rejected like in the hours editor.
        $payload['rows'][0]['lecture_minutes_per_unit'] = 45;
        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports/validate', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('rows.0.lecture_minutes_per_unit');
    }

    public function test_conversion_minutes_follow_department_rates_without_double_multiplication(): void
    {
        $this->tccRules();
        $rows = collect($this->validateDraft($this->reviewedFixture())->json('rows'))->keyBy('code');
        $this->assertSame([120, 180, 300, 3], [$rows['IT 101']['lecture_minutes'], $rows['IT 101']['laboratory_minutes'], $rows['IT 101']['weekly_contact_minutes'], $rows['IT 101']['total_credits']]);

        $this->saveRules([['match_value' => 'IT', 'category' => 'major']], 60, 120);
        $response = $this->validateDraft($this->reviewedFixture());
        $rows = collect($response->json('rows'))->keyBy('code');
        $this->assertSame([120, 120, 240], [$rows['IT 101']['lecture_minutes'], $rows['IT 101']['laboratory_minutes'], $rows['IT 101']['weekly_contact_minutes']]);
        $this->assertFalse(collect($response->json('issues'))->contains('key', 'conversion_rates_not_scheduled'));

        // A department without laboratories sets the laboratory rate to 0: laboratory units then carry no class time.
        $this->saveRules([['match_value' => 'IT', 'category' => 'major']], 60, 0);
        $rows = collect($this->validateDraft($this->reviewedFixture())->json('rows'))->keyBy('code');
        $this->assertSame([120, 0, 120], [$rows['IT 101']['lecture_minutes'], $rows['IT 101']['laboratory_minutes'], $rows['IT 101']['weekly_contact_minutes']]);
    }

    public function test_settings_are_editable_by_the_secretary_and_program_head_and_read_only_for_the_director(): void
    {
        $officeCanManage = $this->officeRole === 'secretary';
        $head = $this->createProgramHead();
        $this->actingAs($this->secretary)->getJson('/api/curriculum-import-settings')
            ->assertOk()->assertJsonPath('can_manage', $officeCanManage);
        $this->putJson('/api/curriculum-import-settings', [
            'expected_revision' => 1, 'lecture_minutes_per_unit' => 60, 'laboratory_minutes_per_unit' => 120,
            'rules' => [['match_value' => 'IT', 'category' => 'major']],
        ])->assertStatus($officeCanManage ? 200 : 403);

        $revision = $officeCanManage ? 2 : 1;
        $this->actingAs($head)->getJson('/api/curriculum-import-settings')
            ->assertOk()->assertJsonPath('can_manage', true)->assertJsonPath('revision', $revision);
        $saved = $this->putJson('/api/curriculum-import-settings', [
            'expected_revision' => $revision, 'lecture_minutes_per_unit' => 90, 'laboratory_minutes_per_unit' => 150,
            'rules' => [['match_value' => 'IT', 'category' => 'minor']],
        ])->assertOk()->assertJsonPath('revision', $revision + 1)->assertJsonPath('can_manage', true);

        $this->actingAs($this->secretary)->getJson('/api/curriculum-import-settings')
            ->assertOk()->assertJsonPath('lecture_minutes_per_unit', 90)
            ->assertJsonPath('laboratory_minutes_per_unit', 150)->assertJsonPath('rules', $saved->json('rules'));
    }

    public function test_settings_reject_duplicates_unacknowledged_overlaps_and_stale_revisions(): void
    {
        $this->actingAs($this->createProgramHead());
        $base = ['expected_revision' => 1, 'lecture_minutes_per_unit' => 60, 'laboratory_minutes_per_unit' => 180];
        $this->putJson('/api/curriculum-import-settings', $base + ['rules' => [
            ['match_value' => 'IT', 'category' => 'major'],
            ['match_value' => ' it ', 'category' => 'minor'],
        ]])->assertUnprocessable();

        $this->putJson('/api/curriculum-import-settings', array_replace($base, ['lecture_minutes_per_unit' => 75, 'rules' => []]))
            ->assertUnprocessable()->assertJsonValidationErrors('lecture_minutes_per_unit');
        $this->putJson('/api/curriculum-import-settings', array_replace($base, ['laboratory_minutes_per_unit' => -30, 'rules' => []]))
            ->assertUnprocessable()->assertJsonValidationErrors('laboratory_minutes_per_unit');

        $overlapping = $base + ['rules' => [
            ['match_value' => 'IT', 'category' => 'major'],
            ['match_value' => 'IT Elec 1', 'category' => 'minor'],
        ]];
        $this->putJson('/api/curriculum-import-settings', $overlapping)
            ->assertUnprocessable()->assertJsonValidationErrors('acknowledge_overlaps');
        $this->putJson('/api/curriculum-import-settings', $overlapping + ['acknowledge_overlaps' => true])
            ->assertOk()->assertJsonPath('revision', 2)->assertJsonPath('overlaps.0.specific', 'IT ELEC 1');

        $this->putJson('/api/curriculum-import-settings', $overlapping + ['acknowledge_overlaps' => true])
            ->assertStatus(409);
    }

    public function test_rate_changes_never_rewrite_existing_placements_or_courses(): void
    {
        $this->tccRules();
        $payload = $this->commitPayload($this->withoutErrors($this->reviewedFixture()));
        $curriculumId = $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $payload)->assertCreated()->json('curriculum.id');
        $before = DB::table('curriculum_course')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $courses = Course::query()->orderBy('id')->get(['id', 'lecture_hours', 'lab_hours', 'units', 'course_category'])->toArray();

        $head = $this->createProgramHead();
        $settings = $this->actingAs($head)->getJson('/api/curriculum-import-settings')->assertOk()->json();
        $this->putJson('/api/curriculum-import-settings', [
            'expected_revision' => $settings['revision'],
            'lecture_minutes_per_unit' => 90,
            'laboratory_minutes_per_unit' => 120,
            'rules' => $settings['rules'],
        ])->assertOk();

        $this->assertSame($before, DB::table('curriculum_course')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
        $this->assertSame($courses, Course::query()->orderBy('id')->get(['id', 'lecture_hours', 'lab_hours', 'units', 'course_category'])->toArray());

        $copy = $this->postJson('/api/curriculum/'.$curriculumId.'/duplicate')->assertCreated();
        $copied = DB::table('curriculum_course')->where('curriculum_id', $copy->json('id'))->get()->keyBy('course_id');
        foreach (DB::table('curriculum_course')->where('curriculum_id', $curriculumId)->get() as $original) {
            $this->assertSame($original->conversion_snapshot, $copied[$original->course_id]->conversion_snapshot);
            $this->assertSame($original->lecture_minutes, $copied[$original->course_id]->lecture_minutes);
        }
    }

    public function test_program_heads_import_only_into_their_own_program_and_deans_cannot_import(): void
    {
        $other = Program::create(['department_id' => $this->department->id, 'code' => 'BSCS', 'name' => 'Computer Science']);
        $head = User::factory()->create(['role' => 'program_head', 'department_id' => $this->department->id, 'program_id' => $other->id])->fresh();
        $this->tccRules();

        $payload = $this->withoutErrors($this->reviewedFixture());
        $validation = $this->actingAs($head)->postJson('/api/curriculum-imports/validate', $payload)->assertOk();
        $validation->assertJsonPath('metadata.program_id', $other->id);

        $dean = User::factory()->create(['role' => 'dean', 'department_id' => $this->department->id]);
        $dean->assignRole('dean');
        $this->actingAs($dean->fresh())->postJson('/api/curriculum-imports/validate', $payload)->assertForbidden();
        $this->actingAs($dean->fresh())->getJson('/api/curriculum-import-settings')->assertForbidden();
    }

    public function test_prerequisites_are_stored_as_reference_text_without_review_or_validation(): void
    {
        $this->tccRules();
        $payload = $this->reviewedFixture();
        $byCode = fn (string $code): int => collect($payload['rows'])->search(fn (array $row): bool => $row['code'] === $code);

        // Text that once needed classification: self, cross-term and unknown references, a condition, blanks.
        $payload['rows'][$byCode('IT 101')]['prerequisites'] = 'IT 101 / IT 999 or 3rd Year Standing';
        $payload['rows'][$byCode('IT 102')]['prerequisites'] = 'Prac 101';
        $payload['rows'][$byCode('IT 103')]['prerequisites'] = '';
        $payload['rows'][$byCode('GEC 1')]['prerequisites'] = null;
        // A corrected extraction error; the document's value stays in source.prerequisites.
        $payload['rows'][$byCode('IT 113')]['prerequisites'] = 'IT 108/109/110';

        $issues = collect($this->validateDraft($payload)->json('issues'));
        $this->assertSame([], $issues->filter(fn (array $issue): bool => str_starts_with($issue['code'], 'prerequisite') || $issue['field'] === 'prerequisites')->values()->all());

        $response = $this->actingAs($this->secretary)->postJson('/api/curriculum-imports', $this->commitPayload($this->withoutErrors($payload)))->assertCreated();

        $placements = Curriculum::findOrFail($response->json('curriculum.id'))->courses()->get()->keyBy('course_code');
        $this->assertSame('IT 101 / IT 999 or 3rd Year Standing', $placements['IT 101']->pivot->prerequisites_text);
        $this->assertSame('Prac 101', $placements['IT 102']->pivot->prerequisites_text);
        $this->assertNull($placements['IT 103']->pivot->prerequisites_text);
        $this->assertNull($placements['GEC 1']->pivot->prerequisites_text);
        $this->assertSame('IT 108/109/110', $placements['IT 113']->pivot->prerequisites_text);

        $recorded = collect(CurriculumImport::sole()->record['draft_rows'])->firstWhere('code', 'IT 113');
        $this->assertSame('IT108/109/110', $recorded['source']['prerequisites']);
    }

    public function test_draft_level_rules_reject_duplicates_and_fractions(): void
    {
        $this->tccRules();
        $payload = $this->reviewedFixture();
        $first = $payload['rows'][0];
        $second = $payload['rows'][1];

        $payload['rows'][1]['code'] = $first['code'];
        $issues = collect($this->validateDraft($payload)->json('issues'));
        $this->assertTrue($issues->contains('key', 'duplicate_code:'.$first['row_id']));
        $this->assertTrue($issues->contains('key', 'duplicate_code:'.$second['row_id']));

        $fractional = $this->reviewedFixture();
        $fractional['rows'][0]['lecture_units'] = 1.5;
        $this->actingAs($this->secretary)->postJson('/api/curriculum-imports/validate', $fractional)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rows.0.lecture_units');
    }
}
