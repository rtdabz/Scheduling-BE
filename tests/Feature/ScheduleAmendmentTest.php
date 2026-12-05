<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Curriculum;
use App\Models\Departments;
use App\Models\Faculty;
use App\Models\Program;
use App\Models\Rooms;
use App\Models\Schedule;
use App\Models\ScheduleAmendment;
use App\Models\ScheduleHistoryVersion;
use App\Models\ScheduleSubmission;
use App\Models\Sections;
use App\Models\Semester;
use App\Models\User;
use App\Services\Scheduling\Support\SchedulingPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ScheduleAmendmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_section_migration_restores_the_missing_unique_index_without_replacing_the_table(): void
    {
        $table = 'schedule_amendment_sections';
        $columns = ['schedule_amendment_id', 'section_id'];
        $migration = require database_path('migrations/2026_12_04_100001_create_schedule_amendment_sections.php');
        $needsForeignKeyIndex = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        if ($needsForeignKeyIndex) {
            // InnoDB can use the unique index for the foreign key and discard the implicit index.
            Schema::table($table, fn ($blueprint) => $blueprint->index('schedule_amendment_id', 'amendment_section_test_fk_index'));
        }
        Schema::table($table, fn ($blueprint) => $blueprint->dropUnique('schedule_amendment_section_unique'));
        $this->assertFalse(Schema::hasIndex($table, $columns, 'unique'));

        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasIndex($table, $columns, 'unique'));
        $this->assertCount(3, Schema::getForeignKeys($table));
        if ($needsForeignKeyIndex) {
            Schema::table($table, fn ($blueprint) => $blueprint->dropIndex('amendment_section_test_fk_index'));
        }
    }

    public function test_late_course_is_approved_and_finalized_without_changing_the_original_approval(): void
    {
        $f = $this->fixture();
        $original = $this->approveOriginal($f);
        $old = $f['meeting']->fresh()->getAttributes();
        $approval = $original->fresh()->getAttributes();
        $originalHistory = ScheduleHistoryVersion::query()->where('action', 'schedule_approved_by_vpaa')->sole();
        $historyBefore = $originalHistory->items()->get()->map->getAttributes()->all();
        $url = "/api/sections/{$f['section']->id}/schedule-amendments";
        $this->travel(2)->minutes();

        $this->attach($f, $f['new']);
        $this->getJson($url)->assertOk()->assertJsonPath('unscheduled_courses.0.id', $f['new']->id);
        $this->postJson('/api/schedules', $this->row($f, $f['new']) + ['start_time' => '10:00', 'end_time' => '11:00'])
            ->assertUnprocessable();
        $id = $this->postJson($url, $this->proposal($f))->assertCreated()
            ->assertJsonPath('original_submission_id', $original->id)->json('id');
        $this->postJson($url, $this->proposal($f))->assertConflict();
        $this->assertDatabaseCount('schedules', 1);
        $this->postJson("/api/schedule-amendments/{$id}/dean", ['decision' => 'approve'])->assertForbidden();
        $packageUrl = "/api/schedule-amendments/{$id}/review-package";
        $this->getJson($packageUrl)->assertForbidden();
        $otherDean = User::factory()->create(['role' => 'dean', 'department_id' => Departments::create([
            'department_name' => 'Engineering', 'department_code' => 'COE',
        ])->id]);
        $this->actingAs($otherDean)->getJson('/api/initial-data?include_course_additions=1')
            ->assertOk()->assertJsonCount(0, 'schedule_additions');
        $this->getJson($packageUrl)->assertForbidden();

        $this->actingAs($f['dean'])->getJson('/api/schedule-amendments/dean')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.course_snapshot.course_code', $f['new']->course_code);
        $this->getJson('/api/initial-data?include_course_additions=1')->assertOk()
            ->assertJsonPath('schedule_submissions.0.status', 'approved')
            ->assertJsonPath('schedule_additions.0.id', $id)
            ->assertJsonPath('schedule_additions.0.actor_snapshots.submitted_by.name', $f['secretary']->name)
            ->assertJsonPath('schedule_additions.0.status', 'pending_dean');
        $this->getJson('/api/schedules/pending-department-count')->assertOk()->assertJsonPath('count', 1);
        $this->getJson("/api/schedule-submissions/{$original->id}/snapshot?stage=approved")->assertOk()
            ->assertJsonPath('data.available', true)->assertJsonCount(1, 'data.schedules')
            ->assertJsonPath('data.schedules.0.id', $f['meeting']->id)
            ->assertJsonPath('data.schedules.0.status', 'faculty_assignment');
        $deanToken = $this->getJson($packageUrl)->assertOk()
            ->assertJsonCount(1, 'data.schedules')->assertJsonPath('data.schedules.0.id', "addition-{$id}-1")
            ->assertJsonPath('data.schedules.0.course.course_code', $f['new']->course_code)
            ->assertJsonCount(0, 'data.violations')->json('data.review_token');
        $this->assertIsString($deanToken);
        $this->postJson("/api/schedule-amendments/{$id}/dean", ['decision' => 'approve', 'review_token' => $deanToken])->assertOk()
            ->assertJsonPath('status', 'pending_vpaa');
        $this->assertDatabaseCount('schedules', 1);
        $this->getJson('/api/schedules/pending-department-count')->assertOk()->assertJsonPath('count', 0);

        $this->actingAs($f['vpaa'])->getJson('/api/initial-data?approval_queue=1&include_course_additions=1')->assertOk()
            ->assertJsonPath('schedule_additions.0.status', 'pending_vpaa');
        $this->getJson('/api/schedules/pending-department-count')->assertOk()->assertJsonPath('count', 1);
        $vpaaToken = $this->getJson($packageUrl)->assertOk()->json('data.review_token');
        $this->assertIsString($vpaaToken);
        $this->postJson("/api/schedule-amendments/{$id}/vpaa", ['decision' => 'approve', 'review_token' => $deanToken])
            ->assertConflict()->assertJsonPath('error_code', 'submission_stage_changed');
        $decision = $this->postJson("/api/schedule-amendments/{$id}/vpaa", ['decision' => 'approve', 'review_token' => $vpaaToken])
            ->assertOk()->assertJsonPath('status', 'approved');
        $this->getJson($packageUrl)->assertOk()->assertJsonPath('data.review_token', null);
        $this->getJson('/api/schedules/pending-department-count')->assertOk()->assertJsonPath('count', 0);
        $this->postJson("/api/schedule-amendments/{$id}/vpaa", ['decision' => 'approve'])->assertConflict();
        $this->assertDatabaseCount('schedules', 2);
        $new = Schedule::query()->where('schedule_amendment_id', $id)->sole();
        $this->assertSame('faculty_assignment', $new->status);
        $this->assertNull($new->faculty_id);
        $this->assertSame($f['secretary']->id, $new->created_by);
        $this->getJson("/api/schedule-submissions/{$original->id}/review-package?stage=approved")
            ->assertOk()->assertJsonCount(1, 'data.schedules')->assertJsonPath('data.schedules.0.id', $f['meeting']->id);
        $versionId = $decision->json('history_version_id');
        $version = ScheduleHistoryVersion::query()->findOrFail($versionId);
        $this->getJson("/api/schedule-history/{$versionId}")->assertOk()
            ->assertJsonPath('data.schedule_amendment_id', $id)
            ->assertJsonPath('data.original_submission_id', $original->id);
        $timetable = collect($this->getJson('/api/schedules?with_signatories=1')->assertOk()->json());
        $this->assertSame($f['secretary']->id, data_get($timetable->firstWhere('id', $new->id), 'signatories.prepared.0.user_id'));
        $this->assertSame([$new->id], $version->items()->pluck('original_schedule_id')->all());

        $this->actingAs($f['secretary'])->patchJson("/api/instructor-assignments/{$new->id}", ['faculty_id' => $f['instructor']->id])->assertOk();
        $this->patchJson('/api/schedules/batch-status', ['ids' => [$new->id], 'status' => 'finalized'])->assertOk();
        $this->assertSame('finalized', $new->fresh()->status);
        $this->assertSame($old, $f['meeting']->fresh()->getAttributes());
        $this->assertSame($approval, $original->fresh()->getAttributes());
        $this->assertSame($historyBefore, $originalHistory->items()->get()->map->getAttributes()->all());
    }

    public function test_approved_course_edits_are_rejected_with_section_and_period_details(): void
    {
        $f = $this->fixture();
        $this->approveOriginal($f);
        $response = $this->putJson("/api/courses/{$f['old']->id}", ['course_name' => 'Changed', 'lecture_hours' => 3])
            ->assertConflict()->assertJsonPath('error_code', 'approved_course_locked')
            ->assertJsonPath('affected_sections.0.section_name', $f['section']->section_name)
            ->assertJsonPath('affected_sections.0.academic_year', '2026-2027')
            ->assertJsonPath('affected_sections.0.semester', '1st')
            ->assertJsonPath('affected_sections.0.approval_status', 'approved');
        $this->assertStringContainsString('An authorized revision is required', $response->json('message'));
        $this->putJson("/api/courses/{$f['old']->id}", ['course_name' => $f['old']->course_name])->assertOk();
        $this->putJson("/api/courses/{$f['new']->id}", ['course_name' => 'New title'])->assertOk();
        $this->putJson("/api/curriculum/{$f['curriculum']->id}/courses/{$f['old']->id}/hours", [
            'lecture_minutes_per_unit' => 90, 'laboratory_minutes_per_unit' => 60,
        ])->assertUnprocessable()->assertJsonPath('error_code', 'approved_course_locked');
        $this->patchJson("/api/schedules/{$f['meeting']->id}", ['day' => 'Friday'])->assertUnprocessable()
            ->assertJsonPath('error_code', 'approved_course_locked');
        $this->assertSame('Monday', $f['meeting']->fresh()->day);
        $this->assertSame($f['old']->course_name, $f['old']->fresh()->course_name);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_consolidated_addition_covers_matching_sections_and_resolves_as_one_request(bool $publish): void
    {
        $f = $this->fixture();
        $original = $this->approveOriginal($f);
        $base = "/api/departments/{$f['department']->id}";
        $second = $this->cohortSection($f, 'BSIT 1B');
        $third = $this->cohortSection($f, 'BSIT 1C');
        foreach ([$second, $third] as $index => $section) {
            Schedule::create(array_replace($this->row($f, $f['old']), [
                'section_id' => $section->id, 'day' => $index === 0 ? 'Tuesday' : 'Wednesday',
                'start_time' => '08:00', 'end_time' => '09:00', 'status' => 'completed',
            ]));
        }
        $this->postJson("{$base}/submit-schedules", ['section_ids' => [$second->id, $third->id]])->assertOk();
        $otherApproval = ScheduleSubmission::query()->latest('id')->firstOrFail();
        foreach (['dean', 'vpaa'] as $stage) {
            $this->actingAs($f[$stage])->postJson("{$base}/approve-by-{$stage}", $this->scheduleReviewPayload($otherApproval->id, $stage))->assertOk();
        }
        $this->actingAs($f['secretary']);
        $this->attach($f, $f['new']);
        $this->cohortSection($f, 'BSIT 2A', ['year_level' => '2']);
        $siblingCurriculum = Curriculum::create(array_replace(Arr::except($f['curriculum']->getAttributes(), ['id']), [
            'code' => 'BSIT-EARLIER', 'name' => 'Earlier BSIT curriculum',
        ]));
        $this->cohortSection($f, 'BSIT 1D', ['curriculum_id' => $siblingCurriculum->id]);
        $otherTerm = Semester::create(['academic_year' => '2025-2026', 'semester' => '1st', 'is_enabled' => true]);
        $this->cohortSection($f, 'BSIT 1E', ['semester_id' => $otherTerm->id]);
        $this->cohortSection($f, 'BSIT 1F', ['status' => 'inactive']);
        $siblingCurriculum->courses()->attach($f['new']->id, ['year_level' => 1, 'semester' => 1]);
        $before = Schedule::query()->orderBy('id')->get()->map->getAttributes()->all();
        $approvalsBefore = ScheduleSubmission::query()->orderBy('id')->get()->map->getAttributes()->all();
        $historyBefore = ScheduleHistoryVersion::query()->orderBy('id')->get()->map->getAttributes()->all();
        $anchor = $f['section']->id;
        $url = "/api/sections/{$anchor}/schedule-amendments";
        $search = "{$url}/recommendations?course_id={$f['new']->id}&meeting_format=regular&delivery_mode=on-site&cohort=1";
        $result = $this->getJson($search)->assertOk()->assertJsonCount(3, 'affected_sections')
            ->assertJsonCount(0, 'blockers')->json('recommendations.0.section_placements');
        $this->assertSame([$anchor, $second->id, $third->id], array_column($result, 'section_id'));
        $this->assertSame([$original->id, $otherApproval->id, $otherApproval->id], array_column($result, 'original_submission_id'));
        $placements = array_map(fn (array $row): array => [
            'section_id' => $row['section_id'], 'meeting_format' => $row['meeting_format'],
            'meetings' => array_map(fn (array $meeting): array => Arr::except($meeting, 'room_name'), $row['meetings']),
        ], $result);
        $keys = array_map(fn (array $part): string => implode(':', Arr::only($part['meetings'][0], ['day', 'room_id', 'start_time'])), $placements);
        $this->assertCount(3, array_unique($keys));
        $this->postJson($url, $this->proposal($f))->assertConflict();
        $baseInput = Arr::except($this->proposal($f), 'meetings');
        $overlapping = $placements;
        $overlapping[1]['meetings'] = $placements[0]['meetings'];
        $this->postJson($url, $baseInput + ['section_placements' => $overlapping])->assertUnprocessable();
        $requestId = $this->postJson($url, $baseInput + ['section_placements' => $placements])->assertCreated()
            ->assertJsonCount(3, 'section_proposals')->json('id');
        $this->assertDatabaseCount('schedule_amendments', 1);
        $this->getJson("/api/sections/{$second->id}/schedule-amendments")->assertOk()
            ->assertJsonPath('unscheduled_courses.0.pending', true);

        $package = "/api/schedule-amendments/{$requestId}/review-package";
        $decision = "/api/schedule-amendments/{$requestId}";
        $deanToken = $this->actingAs($f['dean'])->getJson($package)->assertOk()->assertJsonCount(3, 'data.schedules')
            ->assertJsonCount(3, 'data.original_approvals')->json('data.review_token');
        $this->getJson('/api/initial-data?include_course_additions=1')->assertOk()->assertJsonCount(1, 'schedule_additions')
            ->assertJsonCount(3, 'schedule_additions.0.section_proposals');
        $this->postJson("{$decision}/dean", ['decision' => 'approve', 'review_token' => $deanToken])->assertOk();
        $this->assertSame($before, Schedule::query()->orderBy('id')->get()->map->getAttributes()->all());

        $pending = $this->actingAs($f['vpaa'])->getJson($package)->assertOk();
        $vpaaToken = $pending->json('data.review_token');
        $interference = Schedule::create(array_replace($this->row($f, $f['old']), Arr::only($placements[1]['meetings'][0], [
            'room_id', 'day', 'start_time', 'end_time', 'mode',
        ]), ['status' => 'draft']));
        $this->postJson("{$decision}/vpaa", ['decision' => 'approve', 'review_token' => $vpaaToken])->assertUnprocessable();
        $this->assertDatabaseMissing('schedules', ['schedule_amendment_id' => $requestId]);
        $this->assertDatabaseHas('schedule_amendments', ['id' => $requestId, 'status' => 'pending_vpaa']);
        $interference->delete();
        if (! $publish) {
            $this->postJson("{$decision}/vpaa", [
                'decision' => 'reject', 'notes' => 'Review the section placements again.', 'review_token' => $vpaaToken,
            ])->assertOk()->assertJsonPath('status', 'rejected_by_vpaa');
            $this->assertSame($before, Schedule::query()->orderBy('id')->get()->map->getAttributes()->all());
            $this->assertSame($approvalsBefore, ScheduleSubmission::query()->orderBy('id')->get()->map->getAttributes()->all());
            $this->assertSame($historyBefore, ScheduleHistoryVersion::query()->orderBy('id')->get()->map->getAttributes()->all());

            return;
        }
        $versionId = $this->postJson("{$decision}/vpaa", ['decision' => 'approve', 'review_token' => $vpaaToken])->assertOk()->json('history_version_id');
        $this->getJson("/api/schedule-history/{$versionId}")->assertOk()->assertJsonCount(3, 'data.original_approvals');
        $this->assertSame([$anchor, $second->id, $third->id],
            Schedule::query()->where('schedule_amendment_id', $requestId)->orderBy('section_id')->pluck('section_id')->all());
        $this->assertSame($before, Schedule::query()->whereNull('schedule_amendment_id')->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame($approvalsBefore, ScheduleSubmission::query()->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame($historyBefore, ScheduleHistoryVersion::query()->whereKeyNot($versionId)->orderBy('id')->get()->map->getAttributes()->all());
    }

    public function test_unapproved_affected_section_is_reported_and_blocks_consolidation(): void
    {
        $f = $this->fixture();
        $this->approveOriginal($f);
        $unapproved = $this->cohortSection($f, 'BSIT 1B');
        $this->attach($f, $f['new']);
        $url = "/api/sections/{$f['section']->id}/schedule-amendments";
        $this->getJson("{$url}/recommendations?course_id={$f['new']->id}&meeting_format=regular&cohort=1")
            ->assertOk()->assertJsonCount(0, 'recommendations')->assertJsonPath('blockers.0.section_id', $unapproved->id)
            ->assertJsonPath('blockers.0.section_name', 'BSIT 1B')->assertJsonPath('affected_sections.1.status', 'blocked');
        $this->postJson($url, $this->proposal($f))->assertConflict();
        $this->assertDatabaseCount('schedule_amendments', 0);
        $this->assertDatabaseCount('schedules', 1);
    }

    public function test_legacy_pending_addition_keeps_its_original_scope(): void
    {
        $f = $this->fixture();
        $this->approveOriginal($f);
        $this->attach($f, $f['new']);
        $url = "/api/sections/{$f['section']->id}/schedule-amendments";
        $id = $this->postJson($url, $this->proposal($f))->assertCreated()->json('id');
        // Simulate a request recorded before the section-level table existed.
        ScheduleAmendment::query()->findOrFail($id)->sectionProposals()->delete();
        $this->cohortSection($f, 'BSIT 1B');
        $base = "/api/schedule-amendments/{$id}";
        $this->actingAs($f['dean'])->getJson("{$base}/review-package")->assertOk()
            ->assertJsonPath('data.section_ids', [$f['section']->id]);
        $this->postJson("{$base}/dean", ['decision' => 'approve'])->assertOk();
        $this->actingAs($f['vpaa'])->postJson("{$base}/vpaa", ['decision' => 'approve'])->assertOk();
        $this->assertSame($f['section']->id, Schedule::query()->where('schedule_amendment_id', $id)->sole()->section_id);
    }

    public function test_a_selected_section_that_has_the_course_can_start_an_addition_for_siblings(): void
    {
        $f = $this->fixture();
        $this->approveOriginal($f);
        $sibling = $this->cohortSection($f, 'BSIT 1B');
        Schedule::create(array_replace($this->row($f, $f['old']), [
            'section_id' => $sibling->id, 'start_time' => '09:00', 'end_time' => '10:00', 'status' => 'completed',
        ]));
        $base = "/api/departments/{$f['department']->id}";
        $this->postJson("{$base}/submit-schedules", ['section_ids' => [$sibling->id]])->assertOk();
        $original = ScheduleSubmission::query()->latest('id')->firstOrFail();
        foreach (['dean', 'vpaa'] as $stage) {
            $this->actingAs($f[$stage])->postJson("{$base}/approve-by-{$stage}", $this->scheduleReviewPayload($original->id, $stage))->assertOk();
        }
        $this->actingAs($f['secretary']);
        $this->attach($f, $f['new']);
        Schedule::create($this->row($f, $f['new']) + ['start_time' => '10:00', 'end_time' => '11:00', 'status' => 'faculty_assignment']);
        $url = "/api/sections/{$f['section']->id}/schedule-amendments";
        $this->getJson($url)->assertOk()->assertJsonPath('unscheduled_courses.0.id', $f['new']->id);
        $placement = $this->getJson("{$url}/recommendations?course_id={$f['new']->id}&meeting_format=regular&delivery_mode=on-site&cohort=1")
            ->assertOk()->assertJsonCount(1, 'affected_sections')->assertJsonPath('affected_sections.0.section_id', $sibling->id)
            ->json('recommendations.0.section_placements.0');
        $this->postJson($url, Arr::except($this->proposal($f), 'meetings') + ['section_placements' => [[
            ...Arr::only($placement, ['section_id', 'meeting_format']),
            'meetings' => array_map(fn (array $meeting): array => Arr::except($meeting, 'room_name'), $placement['meetings']),
        ]]])->assertCreated()->assertJsonPath('original_submission_id', $original->id)->assertJsonPath('section_id', $sibling->id);
        $this->assertDatabaseCount('schedules', 3);
    }

    public function test_later_approval_rechecks_current_room_and_section_occupancy(): void
    {
        $f = $this->fixture();
        $this->approveOriginal($f);
        $this->attach($f, $f['new']);
        $another = Course::create($this->courseAttributes($f['department'], $f['program'], 'IT 103'));
        $this->attach($f, $another);
        $url = "/api/sections/{$f['section']->id}/schedule-amendments";
        $conflicting = $this->proposal($f);
        $conflicting['meetings'][0]['start_time'] = '08:00';
        $conflicting['meetings'][0]['end_time'] = '09:00';
        $rules = $this->postJson($url, $conflicting)->assertUnprocessable()->json('violations');
        $this->assertContains('section_conflict', array_column($rules, 'rule'));
        $this->assertContains('room_conflict', array_column($rules, 'rule'));
        $input = $this->proposal($f);
        $wednesday = array_replace($input['meetings'][0], ['day' => 'Wednesday']);
        $first = $this->postJson($url, array_replace($input, ['meetings' => [$wednesday]]))->assertCreated()->json('id');
        $split = array_replace($input['meetings'][0], ['end_time' => '10:30', 'meeting_type' => 'lecture']);
        $second = $this->postJson($url, array_replace($input, [
            'course_id' => $another->id, 'meeting_format' => 'split', 'meetings' => [$split, array_replace($split, ['day' => 'Wednesday'])],
        ]))->assertCreated()->json('id');
        $this->actingAs($f['dean']);
        $badgeUrl = '/api/schedules/pending-department-count';
        $this->getJson($badgeUrl)->assertOk()->assertJsonPath('count', 1)->assertJsonPath('approval_badge_count', 2);
        foreach ([$first, $second] as $id) {
            $this->postJson("/api/schedule-amendments/{$id}/dean", ['decision' => 'approve'])->assertOk();
        }
        $this->getJson($badgeUrl)->assertOk()->assertJsonPath('approval_badge_count', 0);
        $this->actingAs($f['vpaa'])->getJson($badgeUrl)->assertOk()->assertJsonPath('approval_badge_count', 2);
        $reviewUrl = "/api/schedule-amendments/{$second}/review-package";
        $token = $this->getJson($reviewUrl)
            ->assertOk()->assertJsonCount(2, 'data.schedules')->assertJsonCount(0, 'data.violations')->json('data.review_token');
        $this->postJson("/api/schedule-amendments/{$first}/vpaa", ['decision' => 'approve'])->assertOk();
        $this->getJson($badgeUrl)->assertOk()->assertJsonPath('approval_badge_count', 1);
        $this->postJson("/api/schedule-amendments/{$second}/vpaa", ['decision' => 'approve', 'review_token' => $token])->assertUnprocessable();
        $this->assertDatabaseHas('schedule_amendments', ['id' => $second, 'status' => 'pending_vpaa']);
        $this->assertDatabaseMissing('schedules', ['course_id' => $another->id]);
        $this->assertNotEmpty($this->getJson($reviewUrl)->assertOk()->json('data.violations'));
        $this->postJson("/api/schedule-amendments/{$second}/vpaa", ['decision' => 'reject', 'notes' => 'Choose another time.', 'review_token' => $token])
            ->assertOk()->assertJsonPath('status', 'rejected_by_vpaa');
        $this->getJson($badgeUrl)->assertOk()->assertJsonPath('approval_badge_count', 0);
        $this->assertDatabaseMissing('schedules', ['course_id' => $another->id]);
        $this->assertDatabaseCount('schedules', 2);
    }

    public function test_new_requirements_cannot_change_a_timetable_under_review(): void
    {
        $f = $this->fixture();
        $this->actingAs($f['secretary'])->postJson("/api/departments/{$f['department']->id}/submit-schedules", [
            'section_ids' => [$f['section']->id],
        ])->assertOk();
        $this->postJson("/api/curriculum/{$f['curriculum']->id}/courses", [
            'course_id' => $f['new']->id, 'year_level' => 1, 'semester' => 1,
        ])->assertConflict();
        $this->assertDatabaseMissing('curriculum_course', ['course_id' => $f['new']->id]);
    }

    public function test_approving_an_amendment_rechecks_its_reviewed_academic_requirements(): void
    {
        $f = $this->fixture();
        $this->approveOriginal($f);
        $this->attach($f, $f['new']);
        $id = $this->postJson("/api/sections/{$f['section']->id}/schedule-amendments", $this->proposal($f))
            ->assertCreated()->json('id');
        $this->actingAs($f['dean'])->postJson("/api/schedule-amendments/{$id}/dean", ['decision' => 'approve'])->assertOk();
        $this->actingAs($f['secretary'])->putJson("/api/courses/{$f['new']->id}", ['course_name' => 'Different title'])->assertOk();
        $this->actingAs($f['vpaa'])->postJson("/api/schedule-amendments/{$id}/vpaa", ['decision' => 'approve'])->assertConflict();
        $this->assertDatabaseMissing('schedules', ['course_id' => $f['new']->id]);
    }

    public function test_lecture_course_can_use_same_time_split_meetings_or_a_field_venue(): void
    {
        $f = $this->fixture();
        $this->approveOriginal($f);
        $fieldCourse = Course::create($this->courseAttributes($f['department'], $f['program'], 'IT 103'));
        $field = Rooms::create(['room_code' => 'CIT Field', 'room_type' => 'field', 'status' => 'available', 'department_id' => $f['department']->id]);
        $this->attach($f, $f['new']);
        $this->attach($f, $fieldCourse);
        $url = "/api/sections/{$f['section']->id}/schedule-amendments";
        $this->getJson($url)->assertOk()
            ->assertJsonMissingPath('unscheduled_courses.0.meeting_formats.integrated')
            ->assertJsonPath('unscheduled_courses.0.meeting_formats.regular.0.room_type', 'lecture')
            ->assertJsonPath('unscheduled_courses.0.meeting_formats.split.1.minutes', 30)
            ->assertJsonPath('unscheduled_courses.0.meeting_formats.field.0.room_type', 'field');

        $input = $this->proposal($f);
        $first = array_replace($input['meetings'][0], ['end_time' => '10:30', 'meeting_type' => 'lecture']);
        $second = array_replace($first, ['day' => 'Wednesday']);
        $this->postJson($url, array_replace($input, [
            'meeting_format' => 'split', 'meetings' => [$first, array_replace($second, ['start_time' => '11:00', 'end_time' => '11:30'])],
        ]))->assertUnprocessable();
        $this->postJson($url, array_replace($input, ['meeting_format' => 'split', 'meetings' => [$first, $second]]))
            ->assertCreated()->assertJsonPath('meetings.0.preferred_pattern', 'MW');

        $fieldOption = $this->getJson("{$url}/recommendations?course_id={$fieldCourse->id}&meeting_format=field")
            ->assertOk()->assertJsonPath('recommendations.0.meetings.0.room_id', $field->id)
            ->json('recommendations.0.meetings.0');
        $this->assertLessThanOrEqual(substr(SchedulingPolicy::fieldDayEndTime(), 0, 5), $fieldOption['end_time']);
        $this->postJson($url, array_replace($input, [
            'course_id' => $fieldCourse->id,
            'meeting_format' => 'field',
            'meetings' => [array_replace($input['meetings'][0], ['mode' => 'field', 'room_id' => $field->id])],
        ]))->assertCreated()->assertJsonPath('meetings.0.room_id', $field->id);
    }

    public function test_laboratory_course_uses_lab_rooms_with_an_optional_separate_lecture(): void
    {
        $f = $this->fixture();
        $this->approveOriginal($f);
        $f['new']->update(['lab_hours' => 1, 'units' => 2, 'room_type_required' => 'laboratory']);
        $lab = Rooms::create(['room_code' => 'CIT Lab', 'room_type' => 'laboratory', 'status' => 'available', 'department_id' => $f['department']->id]);
        $this->attach($f, $f['new']);
        $url = "/api/sections/{$f['section']->id}/schedule-amendments";
        $this->getJson($url)->assertOk()
            ->assertJsonPath('unscheduled_courses.0.meeting_formats.regular.0.room_type', 'laboratory')
            ->assertJsonPath('unscheduled_courses.0.meeting_formats.integrated.0.room_type', 'lecture')
            ->assertJsonPath('unscheduled_courses.0.meeting_formats.integrated.1.room_type', 'laboratory')
            ->assertJsonMissingPath('unscheduled_courses.0.meeting_formats.split')
            ->assertJsonMissingPath('unscheduled_courses.0.meeting_formats.field');

        $input = $this->proposal($f);
        $this->postJson($url, array_replace($input, ['meeting_format' => 'regular', 'meetings' => [
            array_replace($input['meetings'][0], ['end_time' => '12:00']),
        ]]))->assertUnprocessable()->assertJsonFragment(['rule' => 'room_type_match']);

        $lecture = array_replace($input['meetings'][0], ['mode' => 'online', 'room_id' => null, 'meeting_type' => 'lecture']);
        $laboratory = array_replace($input['meetings'][0], [
            'day' => 'Wednesday', 'room_id' => $lab->id, 'meeting_type' => 'laboratory',
        ]);
        $id = $this->postJson($url, array_replace($input, ['meeting_format' => 'integrated', 'meetings' => [$lecture, $laboratory]]))
            ->assertCreated()->json('id');
        $this->actingAs($f['dean'])->postJson("/api/schedule-amendments/{$id}/dean", ['decision' => 'approve'])->assertOk();
        $this->actingAs($f['vpaa'])->postJson("/api/schedule-amendments/{$id}/vpaa", ['decision' => 'approve'])->assertOk();
        $published = Schedule::query()->where('schedule_amendment_id', $id)->orderBy('id')->get();
        $this->assertSame(['lecture', 'laboratory'], $published->pluck('meeting_type')->all());
        $this->assertSame([null, $lab->id], $published->pluck('room_id')->all());
    }

    public function test_recommends_complete_split_placements_without_touching_the_approved_timetable(): void
    {
        $f = $this->fixture();
        $this->approveOriginal($f);
        $f['new']->update(['lecture_hours' => 3, 'units' => 3]);
        $this->attach($f, $f['new']);
        $original = $f['meeting']->fresh()->getAttributes();
        $url = "/api/sections/{$f['section']->id}/schedule-amendments";
        $suggestions = $this->getJson($url.'/recommendations?'.http_build_query([
            'course_id' => $f['new']->id, 'meeting_format' => 'split',
        ]))->assertOk()->json('recommendations');
        $this->assertGreaterThanOrEqual(3, count($suggestions));
        $this->assertContains(['Friday', 'Saturday'], array_map(static function (array $option): array {
            $days = array_column($option['meetings'], 'day');
            sort($days);

            return $days;
        }, $suggestions));
        foreach ($suggestions as $suggestion) {
            [$first, $second] = $suggestion['meetings'];
            $this->assertSame($first['start_time'], $second['start_time']);
            $this->assertSame($first['end_time'], $second['end_time']);
            $this->assertSame(90, SchedulingPolicy::timeToMinutes($first['end_time'])
                - SchedulingPolicy::timeToMinutes($first['start_time']));
            foreach ([$first, $second] as $meeting) {
                if ($meeting['day'] === 'Monday') {
                    $this->assertGreaterThanOrEqual('09:00', $meeting['start_time']);
                }
            }
        }
        $this->assertDatabaseCount('schedules', 1);
        $this->assertDatabaseCount('schedule_amendments', 0);
        $this->postJson($url, array_replace($this->proposal($f), [
            'meeting_format' => $suggestions[0]['meeting_format'],
            'meetings' => array_map(fn (array $meeting) => Arr::except($meeting, ['room_name']), $suggestions[0]['meetings']),
        ]))->assertCreated();
        $this->assertSame($original, $f['meeting']->fresh()->getAttributes());
    }

    public function test_recommends_integrated_components_and_explains_when_the_lab_is_unavailable(): void
    {
        $f = $this->fixture();
        $this->approveOriginal($f);
        $f['new']->update(['lab_hours' => 1, 'units' => 2, 'room_type_required' => 'laboratory']);
        $this->attach($f, $f['new']);
        $search = "/api/sections/{$f['section']->id}/schedule-amendments/recommendations?course_id={$f['new']->id}";
        $this->getJson($search.'&meeting_format=integrated')->assertOk()->assertJsonCount(0, 'recommendations')
            ->assertJsonPath('blockers.0.message', 'No laboratory meeting fits its 60-minute requirement.');

        $lab = Rooms::create(['room_code' => 'CIT Lab', 'room_type' => 'laboratory', 'status' => 'available',
            'department_id' => $f['department']->id]);
        $this->getJson($search)->assertOk()
            ->assertJsonPath('recommendations.0.meeting_format', 'regular')
            ->assertJsonPath('recommendations.0.meetings.0.room_id', $lab->id)
            ->assertJsonPath('recommendations.1.meeting_format', 'integrated')
            ->assertJsonPath('recommendations.1.meetings.0.meeting_type', 'lecture')
            ->assertJsonPath('recommendations.1.meetings.1.room_id', $lab->id);
        $this->getJson($search.'&delivery_mode=online')->assertUnprocessable();
        $this->getJson($search.'&delivery_mode=hybrid')->assertOk()
            ->assertJsonPath('recommendations.0.meeting_format', 'integrated')
            ->assertJsonPath('recommendations.0.delivery_mode', 'hybrid')
            ->assertJsonPath('recommendations.0.meetings.0.mode', 'online')
            ->assertJsonPath('recommendations.0.meetings.0.room_id', null)
            ->assertJsonPath('recommendations.0.meetings.1.mode', 'on-site')
            ->assertJsonPath('recommendations.0.meetings.1.room_id', $lab->id);
        $this->getJson(str_replace("course_id={$f['new']->id}", "course_id={$f['old']->id}", $search))->assertConflict();
    }

    public function test_eligible_course_can_select_online_or_publish_a_hybrid_split(): void
    {
        $f = $this->fixture();
        $this->approveOriginal($f);
        $original = $f['meeting']->fresh()->getAttributes();
        $f['new']->update(['lecture_hours' => 3, 'units' => 3]);
        $this->attach($f, $f['new']);
        $url = "/api/sections/{$f['section']->id}/schedule-amendments";
        $search = "{$url}/recommendations?course_id={$f['new']->id}";

        $this->getJson($url)->assertOk()
            ->assertJsonPath('unscheduled_courses.0.delivery_modes.regular', ['on-site', 'online'])
            ->assertJsonPath('unscheduled_courses.0.delivery_modes.hybrid_split', ['hybrid']);
        $automatic = collect($this->getJson($search)->assertOk()->json('recommendations'));
        $this->assertContains('online', $automatic->pluck('delivery_mode'));
        $this->assertContains('hybrid', $automatic->pluck('delivery_mode'));
        $online = collect($this->getJson($search.'&delivery_mode=online')->assertOk()->json('recommendations'));
        $this->assertContains('regular', $online->pluck('meeting_format'));
        $this->assertContains('split', $online->pluck('meeting_format'));
        $this->assertSame(['online'], $online->pluck('meetings')->collapse()->pluck('mode')->unique()->values()->all());
        $this->assertSame([null], $online->pluck('meetings')->collapse()->pluck('room_id')->unique()->values()->all());

        $selected = $this->getJson($search.'&delivery_mode=hybrid')->assertOk()
            ->assertJsonPath('recommendations.0.meeting_format', 'hybrid_split')
            ->assertJsonPath('recommendations.0.meetings.0.mode', 'on-site')
            ->assertJsonPath('recommendations.0.meetings.0.room_id', $f['room']->id)
            ->assertJsonPath('recommendations.0.meetings.1.mode', 'online')
            ->assertJsonPath('recommendations.0.meetings.1.room_id', null)
            ->json('recommendations.0');
        $meetings = array_map(fn (array $meeting) => Arr::except($meeting, ['room_name']), $selected['meetings']);
        [$physical, $virtual] = $meetings;
        $this->assertNotSame($physical['day'], $virtual['day']);
        $this->assertSame($physical['start_time'], $virtual['start_time']);
        $this->assertSame($physical['end_time'], $virtual['end_time']);
        $this->assertSame(90, SchedulingPolicy::timeToMinutes($virtual['end_time']) - SchedulingPolicy::timeToMinutes($virtual['start_time']));

        $proposal = array_replace($this->proposal($f), ['meeting_format' => 'hybrid_split', 'meetings' => $meetings]);
        $this->postJson($url, array_replace($proposal, ['meetings' => [$physical, array_replace($virtual, ['day' => $physical['day']])]]))
            ->assertUnprocessable();
        $id = $this->postJson($url, $proposal)->assertCreated()->assertJsonPath('meetings.0.is_hybrid', true)->json('id');
        $this->actingAs($f['dean'])->postJson("/api/schedule-amendments/{$id}/dean", ['decision' => 'approve'])->assertOk();
        $this->assertDatabaseCount('schedules', 1);
        $this->actingAs($f['vpaa'])->postJson("/api/schedule-amendments/{$id}/vpaa", ['decision' => 'approve'])->assertOk();
        $published = Schedule::query()->where('schedule_amendment_id', $id)->get()->sortBy('meeting_index')->values();
        $this->assertSame(['on-site', 'online'], $published->pluck('mode')->all());
        $this->assertSame([$f['room']->id, null], $published->pluck('room_id')->all());
        $this->assertSame($original, $f['meeting']->fresh()->getAttributes());
    }

    public function test_configured_consecutive_days_reuse_the_manual_plotting_run_rule(): void
    {
        $f = $this->fixture();
        $this->approveOriginal($f);
        $this->attach($f, $f['new']);
        DB::table('department_course_rules')->insert([
            'department_id' => $f['department']->id,
            'section_id' => $f['section']->id,
            'course_id' => $f['new']->id,
            'consecutive_day_count' => 3,
            'preferred_start_day' => 'Tuesday',
            'meeting_days' => 'Tuesday,Wednesday,Thursday',
        ]);
        $url = "/api/sections/{$f['section']->id}/schedule-amendments";
        $this->getJson($url)->assertOk()->assertJsonPath('unscheduled_courses.0.required_minutes', 180);
        $recommendation = $this->getJson("{$url}/recommendations?course_id={$f['new']->id}&meeting_format=regular&cohort=1")
            ->assertOk()->assertJsonPath('recommendations.0.section_placements.0.meeting_format', 'consecutive')->json('recommendations.0');
        $this->assertSame(['Tuesday', 'Wednesday', 'Thursday'], array_column($recommendation['meetings'], 'day'));
        $this->assertCount(1, array_unique(array_column($recommendation['meetings'], 'start_time')));
        $this->postJson($url, array_replace($this->proposal($f), [
            'meeting_format' => 'consecutive',
            'meetings' => array_map(fn (array $meeting) => Arr::except($meeting, ['room_name']), $recommendation['meetings']),
        ]))->assertCreated()->assertJsonPath('meetings.0.preferred_pattern', 'consecutive:3');
    }

    public function test_vpaa_modification_preserves_assignments_and_records_both_versions(): void
    {
        $f = $this->fixture();
        $submission = $this->approveOriginal($f);
        $meeting = $f['meeting']->refresh();
        $room = Rooms::create(['room_code' => 'IT 202', 'room_type' => 'lecture', 'status' => 'available', 'department_id' => $f['department']->id]);
        $base = "/api/schedule-submissions/{$submission->id}/modification";
        $period = ['expected_active_semester_id' => $f['semester']->id];

        foreach (['secretary', 'dean'] as $role) {
            $this->actingAs($f[$role])->postJson($base, $period)->assertForbidden();
        }
        $start = $this->actingAs($f['vpaa'])->postJson($base, $period)->assertCreated()
            ->assertJsonPath('data.schedules.0.id', $meeting->id)->assertJsonPath('data.schedules.0.day', 'Monday');
        $draft = $base.'/'.$start->json('data.id');
        $placement = ['id' => $meeting->id, 'day' => 'Tuesday', 'start_time' => '09:00', 'room_id' => $room->id];
        $this->patchJson($draft, $period + ['revision' => 0, 'meeting' => $placement + ['faculty_id' => null]])
            ->assertUnprocessable()->assertJsonValidationErrors('meeting');
        $this->patchJson($draft, $period + ['revision' => 0, 'meeting' => $placement])->assertOk()
            ->assertJsonPath('data.revision', 1)->assertJsonPath("data.placements.{$meeting->id}.end_time", '10:00:00');
        $this->assertSame('Monday', $meeting->refresh()->day);
        foreach (['secretary', 'dean'] as $role) {
            $this->actingAs($f[$role])->getJson('/api/initial-data')->assertOk()->assertJsonPath('schedules.0.day', 'Monday');
        }
        $this->actingAs($f['vpaa']);

        $confirmation = $period + ['reason' => 'Move to available classroom.', 'confirmed' => true];
        $this->postJson("{$draft}/confirm", $confirmation + ['revision' => 0])->assertConflict();
        $this->postJson("{$draft}/confirm", $period + ['revision' => 1, 'confirmed' => true])->assertUnprocessable();
        $id = $this->postJson("{$draft}/confirm", $confirmation + ['revision' => 1])->assertOk()->json('data.history_version_id');
        $this->postJson("{$draft}/confirm", $confirmation + ['revision' => 1])->assertConflict();

        $this->assertDatabaseCount('schedules', 1);
        $this->assertDatabaseCount('schedule_submissions', 1);
        $this->assertDatabaseCount('schedule_modification_drafts', 0);
        $this->assertSame('approved', $submission->refresh()->status);
        $this->assertSame('finalized', $meeting->refresh()->status);
        $this->assertEquals($f['instructor']->id, $meeting->faculty_id);
        $this->assertEquals($room->id, $meeting->room_id);
        $this->assertSame('Tuesday', $meeting->day);
        $this->getJson("/api/schedule-submissions/{$submission->id}/review-package?stage=approved")->assertOk()
            ->assertJsonPath('data.schedules.0.day', 'Tuesday');
        $this->getJson('/api/schedule-history?type=approved')->assertOk()
            ->assertJsonPath('data.0.action', 'schedule_modified_by_vpaa')
            ->assertJsonPath('data.1.action', 'schedule_approved_by_vpaa');
        $this->getJson("/api/schedule-history/{$id}")->assertOk()->assertJsonPath('data.modification_reason', $confirmation['reason'])
            ->assertJsonPath('data.actor.name', $f['vpaa']->name)->assertJsonPath('data.snapshots.0.snapshot.day', 'Tuesday');
        $this->getJson("/api/schedule-history/{$id}?placement_version=before")->assertOk()
            ->assertJsonPath('data.snapshots.0.snapshot.day', 'Monday')
            ->assertJsonPath('data.snapshots.0.room_name', $f['room']->room_code);
        $this->getJson("/api/schedule-history/{$id}/export")->assertOk();
        $department = $f['department']->id;
        $this->getJson("/api/reports/departments/{$department}?semester_id=active")
            ->assertOk()->assertJsonPath('schedules.0.day', 'Tuesday')->assertJsonPath('schedules.0.room_id', $room->id);
        foreach (['secretary', 'dean'] as $role) {
            $this->actingAs($f[$role])->getJson('/api/initial-data')->assertOk()->assertJsonPath('schedules.0.day', 'Tuesday');
        }
    }

    public function test_modification_keeps_approved_course_addition_meetings_linked(): void
    {
        $f = $this->fixture();
        $submission = $this->approveOriginal($f);
        $this->attach($f, $f['new']);
        $input = $this->proposal($f);
        $first = array_replace($input['meetings'][0], ['end_time' => '10:30', 'meeting_type' => 'lecture']);
        $addition = $this->postJson("/api/sections/{$f['section']->id}/schedule-amendments", array_replace($input, [
            'meeting_format' => 'split', 'meetings' => [$first, array_replace($first, ['day' => 'Wednesday'])],
        ]))->assertCreated()->json('id');
        $this->actingAs($f['dean'])->postJson("/api/schedule-amendments/{$addition}/dean", ['decision' => 'approve'])->assertOk();
        $this->actingAs($f['vpaa'])->postJson("/api/schedule-amendments/{$addition}/vpaa", ['decision' => 'approve'])->assertOk();
        [$monday, $wednesday] = Schedule::where('schedule_amendment_id', $addition)->orderBy('id')->get()->all();

        $base = "/api/schedule-submissions/{$submission->id}/modification";
        $period = ['expected_active_semester_id' => $f['semester']->id];
        $draft = $base.'/'.$this->postJson($base, $period)->assertCreated()->json('data.id');
        $meeting = ['id' => $monday->id, 'day' => 'Monday', 'start_time' => '11:00', 'room_id' => $f['room']->id];
        $this->patchJson($draft, $period + ['revision' => 0, 'meeting' => array_replace($meeting, ['day' => 'Tuesday'])])->assertUnprocessable();
        $this->patchJson($draft, $period + ['revision' => 0, 'meeting' => $meeting])->assertOk()
            ->assertJsonPath("data.placements.{$wednesday->id}.start_time", '11:00:00');
        $this->postJson("{$draft}/confirm", $period + ['revision' => 1, 'reason' => 'Move both split classes', 'confirmed' => true])->assertOk();
        $this->assertSame($monday->split_group_id, $monday->refresh()->split_group_id);
        $this->getJson("/api/schedule-amendments/{$addition}/review-package")->assertOk()
            ->assertJsonPath('data.schedules.0.id', $monday->id)->assertJsonPath('data.schedules.0.start_time', '11:00:00')
            ->assertJsonPath('data.schedules.1.id', $wednesday->id)->assertJsonPath('data.schedules.1.start_time', '11:00:00');
    }

    public function test_modification_rechecks_conflicts_and_never_publishes_stale_or_discarded_drafts(): void
    {
        $f = $this->fixture();
        $submission = $this->approveOriginal($f);
        $base = "/api/schedule-submissions/{$submission->id}/modification";
        $period = ['expected_active_semester_id' => $f['semester']->id];
        $draft = $base.'/'.$this->actingAs($f['vpaa'])->postJson($base, $period)->assertCreated()->json('data.id');
        $move = $period + ['revision' => 0, 'meeting' => [
            'id' => $f['meeting']->id, 'day' => 'Tuesday', 'start_time' => '09:00', 'room_id' => $f['room']->id,
        ]];

        $blocker = Schedule::create(array_replace($this->row($f, $f['new']), [
            'day' => 'Tuesday', 'start_time' => '09:00', 'end_time' => '10:00', 'status' => 'draft',
        ]));
        $this->patchJson($draft, $move)->assertUnprocessable()->assertJsonStructure(['violations']);
        $blocker->deletePermanently();
        $this->patchJson($draft, $move)->assertOk()->assertJsonPath('data.revision', 1);

        $confirmation = $period + ['revision' => 1, 'reason' => 'Timetable adjustment', 'confirmed' => true];
        $f['room']->update(['status' => 'not available']);
        $this->postJson("{$draft}/confirm", $confirmation)->assertUnprocessable();
        $f['room']->update(['status' => 'available']);
        $f['vpaa']->update(['is_active' => false]);
        $replacement = User::factory()->create(['role' => 'vpaa']);
        $this->actingAs($replacement)->postJson("{$draft}/confirm", $confirmation)->assertConflict();
        $replacement->update(['is_active' => false]);
        $f['vpaa']->update(['is_active' => true]);
        $this->actingAs($f['vpaa']);
        $f['meeting']->update(['start_time' => '08:30', 'end_time' => '09:30']);
        $this->postJson("{$draft}/confirm", $confirmation)->assertConflict();
        $this->deleteJson($draft)->assertNoContent();
        $this->postJson("{$draft}/confirm", $confirmation)->assertConflict();
        $this->assertSame('Monday', $f['meeting']->refresh()->day);
        $this->assertDatabaseMissing('scheduling_audit_logs', ['action' => 'schedule_modified_by_vpaa']);
    }

    private function fixture(): array
    {
        $department = Departments::create(['department_name' => 'Information Technology', 'department_code' => 'CIT']);
        $program = Program::create(['department_id' => $department->id, 'code' => 'BSIT', 'name' => 'Information Technology']);
        $semester = Semester::create(['academic_year' => '2026-2027', 'semester' => '1st', 'is_active' => true, 'is_enabled' => true]);
        $room = Rooms::create(['room_code' => 'IT 101', 'room_type' => 'lecture', 'status' => 'available', 'department_id' => $department->id]);
        $old = Course::create($this->courseAttributes($department, $program, 'IT 101'));
        $new = Course::create($this->courseAttributes($department, $program, 'IT 102'));
        $curriculum = Curriculum::create([
            'department_id' => $department->id, 'program_id' => $program->id, 'name' => 'BSIT Curriculum',
            'code' => 'BSIT-2026', 'effective_school_year' => '2026-2027', 'status' => 'active',
        ]);
        $curriculum->courses()->attach($old->id, ['year_level' => 1, 'semester' => 1]);
        $section = Sections::create([
            'section_name' => 'BSIT 1A', 'year_level' => '1', 'semester' => '1st',
            'semester_id' => $semester->id, 'department_id' => $department->id, 'program_id' => $program->id,
            'curriculum_id' => $curriculum->id, 'status' => 'active',
        ]);
        $instructor = Faculty::create(['first_name' => 'Test', 'last_name' => 'Instructor', 'employment_type' => 'full-time',
            'status' => 'active', 'department_id' => $department->id, 'program_id' => $program->id]);
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => 'secretary', 'department_id' => $department->id]));
        $dean = User::factory()->create(['role' => 'dean', 'department_id' => $department->id]);
        $vpaa = User::factory()->create(['role' => 'vpaa']);
        $f = compact('department', 'program', 'semester', 'room', 'old', 'new', 'curriculum', 'section', 'instructor', 'secretary', 'dean', 'vpaa');
        $meeting = Schedule::create($this->row($f, $old) + [
            'start_time' => '08:00', 'end_time' => '09:00', 'status' => 'completed',
        ]);

        return $f + ['meeting' => $meeting];
    }

    private function cohortSection(array $fixture, string $name, array $overrides = []): Sections
    {
        return Sections::create(array_replace($fixture['section']->getAttributes(), [
            'section_name' => $name,
        ], $overrides));
    }

    private function courseAttributes(Departments $department, Program $program, string $code): array
    {
        return ['department_id' => $department->id, 'program_id' => $program->id,
            'course_code' => $code, 'course_name' => "Course {$code}", 'status' => 'active',
            'course_category' => 'major', 'year_level' => '1', 'semester' => '1st',
            'units' => 1, 'lecture_hours' => 1, 'lab_hours' => 0, 'room_type_required' => 'lecture'];
    }

    private function row(array $f, Course $course): array
    {
        return ['course_id' => $course->id, 'semester_id' => $f['semester']->id, 'department_id' => $f['department']->id,
            'program_id' => $f['program']->id, 'section_id' => $f['section']->id, 'room_id' => $f['room']->id,
            'mode' => 'on-site', 'day' => 'Monday'];
    }

    private function approveOriginal(array $f): ScheduleSubmission
    {
        $base = "/api/departments/{$f['department']->id}";
        $this->actingAs($f['secretary'])->postJson("{$base}/submit-schedules", ['section_ids' => [$f['section']->id]])->assertOk();
        $submission = ScheduleSubmission::query()->sole();
        foreach (['dean', 'vpaa'] as $stage) {
            $this->actingAs($f[$stage])->postJson("{$base}/approve-by-{$stage}", $this->scheduleReviewPayload($submission->id, $stage))->assertOk();
        }
        $this->actingAs($f['secretary'])->patchJson("/api/instructor-assignments/{$f['meeting']->id}", ['faculty_id' => $f['instructor']->id])->assertOk();
        $this->patchJson('/api/schedules/batch-status', ['ids' => [$f['meeting']->id], 'status' => 'finalized'])->assertOk();

        return $submission;
    }

    private function attach(array $f, Course $course): void
    {
        $this->postJson("/api/curriculum/{$f['curriculum']->id}/courses", [
            'course_id' => $course->id, 'year_level' => 1, 'semester' => 1,
        ])->assertOk();
    }

    private function proposal(array $f): array
    {
        return ['course_id' => $f['new']->id, 'reason' => 'New requirement for this section',
            'expected_active_semester_id' => $f['semester']->id, 'meetings' => [
                ['day' => 'Monday', 'start_time' => '10:00', 'end_time' => '11:00', 'mode' => 'on-site', 'room_id' => $f['room']->id],
            ]];
    }
}
