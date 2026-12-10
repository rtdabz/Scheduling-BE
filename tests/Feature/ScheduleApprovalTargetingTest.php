<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Departments;
use App\Models\Faculty;
use App\Models\Program;
use App\Models\Rooms;
use App\Models\Schedule;
use App\Models\ScheduleSubmission;
use App\Models\Sections;
use App\Models\Semester;
use App\Models\SystemNotification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/**
 * A department can hold several submissions awaiting the same reviewer --
 * one per program, or a revision beside a partially recalled cohort. The
 * approval endpoints are keyed by department, so each review has to name the
 * submission it acts on; otherwise the reviewer approves or returns whichever
 * submission happens to be newest.
 */
class ScheduleApprovalTargetingTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_preview_loads_every_meeting_even_when_the_queue_is_truncated(): void
    {
        [$department, $semester, $room, $course, $section, $otherSection] = $this->fixture();
        $vpaa = User::factory()->create(['role' => 'vpaa']);
        $first = $this->schedule($department, $semester, $room, $course, $section, ['status' => 'approved_by_dean']);
        $second = $this->schedule($department, $semester, $room, $course, $section, ['day' => 'Tuesday', 'status' => 'approved_by_dean']);
        $this->schedule($department, $semester, $room, $course, $otherSection, ['day' => 'Wednesday', 'status' => 'finalized']);
        $submission = $this->submission($department, $semester, [$section], 'pending_vpaa');

        $this->actingAs($vpaa)->getJson('/api/initial-data?approval_queue=1&schedule_limit=1')
            ->assertOk()->assertJsonPath('schedules_truncated', true)->assertJsonCount(1, 'schedules');
        $package = $this->getJson("/api/schedule-submissions/{$submission->id}/review-package?stage=vpaa")
            ->assertOk()->assertJsonPath('data.section_ids', [$section->id])->assertJsonCount(2, 'data.schedules')->json('data');
        $this->assertSame([$first->id, $second->id], array_column($package['schedules'], 'id'));

        $url = "/api/departments/{$department->id}/approve-by-vpaa";
        $this->postJson($url, ['schedule_submission_id' => $submission->id])
            ->assertUnprocessable()->assertJsonValidationErrors('review_token');
        $second->update(['day' => 'Friday']);
        $this->postJson($url, ['schedule_submission_id' => $submission->id, 'review_token' => $package['review_token']])
            ->assertConflict()->assertJsonPath('error_code', 'submission_stage_changed');
        $this->assertSame('approved_by_dean', $second->refresh()->status);
    }

    public function test_a_failed_notification_delivery_can_retry_after_approval_commits(): void
    {
        [$department, $semester, $room, $course, $section] = $this->fixture();
        $vpaa = User::factory()->create(['role' => 'vpaa']);
        $secretary = User::factory()->create(['role' => 'secretary', 'department_id' => $department->id]);
        $schedule = $this->schedule($department, $semester, $room, $course, $section, ['status' => 'approved_by_dean']);
        $submission = $this->submission($department, $semester, [$section], 'pending_vpaa');
        $failDelivery = true;
        SystemNotification::creating(function () use (&$failDelivery): void {
            if ($failDelivery) {
                throw new RuntimeException('Notification storage is unavailable.');
            }
        });

        $this->actingAs($vpaa)->postJson("/api/departments/{$department->id}/approve-by-vpaa", $this->scheduleReviewPayload($submission->id, 'vpaa'))
            ->assertOk()->assertJsonPath('schedules_updated', 1);
        $this->assertSame('faculty_assignment', $schedule->refresh()->status);
        $this->assertSame('approved', $submission->refresh()->status);
        $this->assertDatabaseCount('jobs', 1);

        $job = Queue::connection('database')->pop();
        try {
            $job->fire();
            $this->fail('The first delivery attempt should fail.');
        } catch (RuntimeException $error) {
            $this->assertSame('Notification storage is unavailable.', $error->getMessage());
            $job->release(0);
        }
        $this->assertDatabaseMissing('system_notifications', ['type' => 'schedule_approved_by_vpaa']);

        $failDelivery = false;
        $this->artisan('queue:work database --once')->assertSuccessful();
        $this->assertDatabaseHas('system_notifications', ['type' => 'schedule_approved_by_vpaa', 'user_id' => $secretary->id]);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame(1, SystemNotification::where('type', 'schedule_approved_by_vpaa')->count());
    }

    public function test_a_legacy_review_requires_all_reviewed_sections_in_the_current_semester(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        $dean = User::factory()->create(['role' => 'dean', 'department_id' => $department->id]);
        $first = $this->schedule($department, $semester, $room, $course, $firstSection, ['status' => 'submitted']);
        $second = $this->schedule($department, $semester, $room, $course, $secondSection, ['day' => 'Tuesday', 'status' => 'submitted']);
        $url = "/api/departments/{$department->id}/approve-by-dean";
        $expected = ['expected_active_semester_id' => $semester->id];

        $this->actingAs($dean)->postJson($url, $expected + ['section_ids' => [$firstSection->id]])->assertUnprocessable();
        $this->assertDatabaseCount('schedule_submissions', 0);
        $this->postJson($url, $expected + ['section_ids' => [$firstSection->id, $secondSection->id]])
            ->assertOk()->assertJsonPath('schedules_updated', 2);
        $this->assertSame('approved_by_dean', $first->refresh()->status);
        $this->assertSame('approved_by_dean', $second->refresh()->status);
    }

    public function test_dean_return_acts_only_on_the_named_submission(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        $dean = User::factory()->create(['role' => 'dean', 'department_id' => $department->id]);
        $first = $this->schedule($department, $semester, $room, $course, $firstSection, ['status' => 'submitted']);
        $second = $this->schedule($department, $semester, $room, $course, $secondSection, [
            // Another day: two sections in one room at one time is a conflict,
            // and approval refuses a package that still has one.
            'day' => 'Tuesday', 'status' => 'submitted']);
        $older = $this->submission($department, $semester, [$firstSection], 'pending_dean');
        $newer = $this->submission($department, $semester, [$secondSection], 'pending_dean');

        $this->actingAs($dean)
            ->postJson("/api/departments/{$department->id}/return-by-dean", $this->scheduleReviewPayload($older->id, 'dean') + [
                'rejection_reason' => 'Fix the first program.',
            ])
            ->assertOk()
            ->assertJsonPath('schedule_submission_id', $older->id);

        $this->assertSame('rejected_by_dean', $first->refresh()->status);
        $this->assertSame('submitted', $second->refresh()->status);
        $this->assertSame('rejected_by_dean', $older->refresh()->status);
        $this->assertSame('pending_dean', $newer->refresh()->status);
    }

    public function test_dean_and_vpaa_approve_only_the_named_submission(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        $dean = User::factory()->create(['role' => 'dean', 'department_id' => $department->id]);
        $vpaa = User::factory()->create(['role' => 'vpaa', 'department_id' => null]);
        $first = $this->schedule($department, $semester, $room, $course, $firstSection, ['status' => 'submitted']);
        $second = $this->schedule($department, $semester, $room, $course, $secondSection, [
            // Another day: two sections in one room at one time is a conflict,
            // and approval refuses a package that still has one.
            'day' => 'Tuesday', 'status' => 'submitted']);
        $older = $this->submission($department, $semester, [$firstSection], 'pending_dean');
        $this->submission($department, $semester, [$secondSection], 'pending_dean');

        $this->actingAs($dean)
            ->postJson("/api/departments/{$department->id}/approve-by-dean", $this->scheduleReviewPayload($older->id, 'dean'))
            ->assertOk();
        $this->assertSame('approved_by_dean', $first->refresh()->status);
        $this->assertSame('submitted', $second->refresh()->status);
        $this->getJson("/api/schedule-submissions/{$older->id}/review-package?stage=vpaa")
            ->assertOk()->assertJsonPath('data.review_token', null)->assertJsonCount(1, 'data.schedules');

        $this->actingAs($vpaa)
            ->postJson("/api/departments/{$department->id}/approve-by-vpaa", $this->scheduleReviewPayload($older->id, 'vpaa'))
            ->assertOk();
        $this->assertSame('faculty_assignment', $first->refresh()->status);
        $this->assertSame('approved', $older->refresh()->status);
        $this->assertSame('submitted', $second->refresh()->status);
    }

    public function test_online_classes_remain_visible_and_eligible_for_regular_dean_and_vpaa_approval(): void
    {
        [$department, $semester, $room, $course, $section] = $this->fixture();
        $dean = User::factory()->create(['role' => 'dean', 'department_id' => $department->id]);
        $vpaa = User::factory()->create(['role' => 'vpaa', 'department_id' => null]);
        $online = $this->schedule($department, $semester, $room, $course, $section, ['mode' => 'online', 'room_id' => null, 'status' => 'submitted']);
        $submission = $this->submission($department, $semester, [$section], 'pending_dean');
        foreach ([[$dean, 'dean', 'approved_by_dean'], [$vpaa, 'vpaa', 'faculty_assignment']] as [$reviewer, $stage, $status]) {
            $response = $this->actingAs($reviewer)->getJson('/api/initial-data?approval_queue=1')->assertOk();
            $this->assertContains($online->id, array_column($response->json('schedules'), 'id'));
            $this->postJson("/api/departments/{$department->id}/approve-by-{$stage}", $this->scheduleReviewPayload($submission->id, $stage))->assertOk();
            $this->assertSame($status, $online->refresh()->status);
            $this->assertSame('online', $online->mode);
            $this->assertNull($online->room_id);
        }
        $this->assertSame('approved', $submission->refresh()->status);
    }

    public function test_the_sections_left_in_a_partially_recalled_submission_can_be_reviewed(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        $dean = User::factory()->create(['role' => 'dean', 'department_id' => $department->id]);
        $vpaa = User::factory()->create(['role' => 'vpaa', 'department_id' => null]);
        $recalled = $this->schedule($department, $semester, $room, $course, $firstSection, ['status' => 'revision']);
        $remaining = $this->schedule($department, $semester, $room, $course, $secondSection, [
            // Another day: two sections in one room at one time is a conflict,
            // and approval refuses a package that still has one.
            'day' => 'Tuesday', 'status' => 'submitted']);
        $submission = $this->submission($department, $semester, [$firstSection, $secondSection], 'partially_withdrawn');
        $submission->sections()->updateExistingPivot($firstSection->id, ['state' => 'withdrawn']);

        $this->actingAs($dean)
            ->postJson("/api/departments/{$department->id}/approve-by-dean", $this->scheduleReviewPayload($submission->id, 'dean'))
            ->assertOk()
            ->assertJsonPath('schedules_updated', 1);
        $this->assertSame('approved_by_dean', $remaining->refresh()->status);
        $this->assertSame('revision', $recalled->refresh()->status);
        // The recall stays on record; the stage of what remains is read from its meetings.
        $this->assertSame('partially_withdrawn', $submission->refresh()->status);
        $this->assertSame($dean->id, $submission->dean_reviewed_by);

        $this->actingAs($vpaa)
            ->postJson("/api/departments/{$department->id}/approve-by-vpaa", $this->scheduleReviewPayload($submission->id, 'vpaa'))
            ->assertOk();
        $this->assertSame('faculty_assignment', $remaining->refresh()->status);
        $this->assertSame('revision', $recalled->refresh()->status);
        $this->assertSame(1, ScheduleSubmission::query()->count());
    }

    public function test_a_submission_already_past_the_stage_cannot_be_reviewed_again(): void
    {
        [$department, $semester, $room, $course, $firstSection] = $this->fixture();
        $dean = User::factory()->create(['role' => 'dean', 'department_id' => $department->id]);
        $schedule = $this->schedule($department, $semester, $room, $course, $firstSection, ['status' => 'approved_by_dean']);
        $submission = $this->submission($department, $semester, [$firstSection], 'pending_vpaa');

        $this->actingAs($dean)
            ->postJson("/api/departments/{$department->id}/return-by-dean", [
                'schedule_submission_id' => $submission->id,
                'review_token' => str_repeat('a', 64),
                'rejection_reason' => 'Too late.',
            ])
            ->assertStatus(422);

        $this->assertSame('approved_by_dean', $schedule->refresh()->status);
        $this->assertSame('pending_vpaa', $submission->refresh()->status);
    }

    public function test_a_submission_of_another_department_cannot_be_named(): void
    {
        [$department, $semester, $room, $course, $firstSection] = $this->fixture();
        $other = Departments::create(['department_name' => 'Nursing', 'department_code' => 'CON']);
        $dean = User::factory()->create(['role' => 'dean', 'department_id' => $department->id]);
        $this->schedule($department, $semester, $room, $course, $firstSection, ['status' => 'submitted']);
        $foreign = ScheduleSubmission::create([
            'department_id' => $other->id,
            'semester_id' => $semester->id,
            'revision_number' => 1,
            'status' => 'pending_dean',
            'submitted_at' => now(),
        ]);

        $this->actingAs($dean)
            ->postJson("/api/departments/{$department->id}/approve-by-dean", [
                'schedule_submission_id' => $foreign->id,
                'review_token' => str_repeat('a', 64),
            ])
            ->assertStatus(422);
        $this->assertSame('pending_dean', $foreign->refresh()->status);
    }

    public function test_room_tba_cannot_be_approved_without_the_override(): void
    {
        [$department, $semester, $room, $course, $firstSection] = $this->fixture();
        $dean = User::factory()->create(['role' => 'dean', 'department_id' => $department->id]);
        $schedule = $this->schedule($department, $semester, $room, $course, $firstSection, [
            'status' => 'submitted',
            'room_id' => null,
        ]);
        $submission = $this->submission($department, $semester, [$firstSection], 'pending_dean');

        $this->actingAs($dean)
            ->postJson("/api/departments/{$department->id}/approve-by-dean", $this->scheduleReviewPayload($submission->id, 'dean'))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'room_tba_override_required');
        $this->assertSame('submitted', $schedule->refresh()->status);

        $this->actingAs($dean)
            ->postJson("/api/departments/{$department->id}/approve-by-dean", $this->scheduleReviewPayload($submission->id, 'dean') + [
                'override_room_tba' => true,
                'override_reason' => 'Lab room assigned next week.',
            ])
            ->assertOk();
        $this->assertSame('conditionally_approved', $schedule->refresh()->status);
        $this->assertTrue((bool) $submission->refresh()->approval_override);
    }

    public function test_the_override_is_not_recorded_when_no_room_is_tba(): void
    {
        [$department, $semester, $room, $course, $firstSection] = $this->fixture();
        $dean = User::factory()->create(['role' => 'dean', 'department_id' => $department->id]);
        $schedule = $this->schedule($department, $semester, $room, $course, $firstSection, ['status' => 'submitted']);
        $submission = $this->submission($department, $semester, [$firstSection], 'pending_dean');

        $this->actingAs($dean)
            ->postJson("/api/departments/{$department->id}/approve-by-dean", $this->scheduleReviewPayload($submission->id, 'dean') + [
                'override_room_tba' => true,
                'override_reason' => 'Stale page.',
            ])
            ->assertOk();

        $this->assertSame('approved_by_dean', $schedule->refresh()->status);
        $this->assertFalse((bool) $submission->refresh()->approval_override);
        $this->assertNull($submission->approval_override_reason);
    }

    public function test_approval_is_refused_while_the_package_has_an_open_conflict(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        $dean = User::factory()->create(['role' => 'dean', 'department_id' => $department->id]);
        // Both sections in the one room at the same time.
        $first = $this->schedule($department, $semester, $room, $course, $firstSection, ['status' => 'submitted']);
        $second = $this->schedule($department, $semester, $room, $course, $secondSection, ['status' => 'submitted']);
        $submission = $this->submission($department, $semester, [$firstSection, $secondSection], 'pending_dean');

        $this->actingAs($dean)
            ->postJson("/api/departments/{$department->id}/approve-by-dean", $this->scheduleReviewPayload($submission->id, 'dean'))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'open_conflicts')
            ->assertJsonPath('conflicts.0.id', "room_conflict:{$first->id}:{$second->id}");

        $this->assertSame('submitted', $first->refresh()->status);
        $this->assertSame('pending_dean', $submission->refresh()->status);
    }

    public function test_an_instructor_clash_blocks_approval(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        $dean = User::factory()->create(['role' => 'dean', 'department_id' => $department->id]);
        $otherRoom = Rooms::create([
            'room_code' => 'CIT 102',
            'room_type' => 'lecture',
            'status' => 'available',
            'department_id' => $department->id,
        ]);
        $faculty = Faculty::create([
            'first_name' => 'Shared',
            'last_name' => 'Instructor',
            'employment_type' => 'full-time',
            'department_id' => $department->id,
            'status' => 'active',
        ]);
        $first = $this->schedule($department, $semester, $room, $course, $firstSection, [
            'status' => 'submitted',
            'faculty_id' => $faculty->id,
        ]);
        $second = $this->schedule($department, $semester, $otherRoom, $course, $secondSection, [
            'status' => 'submitted',
            'faculty_id' => $faculty->id,
        ]);
        $submission = $this->submission($department, $semester, [$firstSection, $secondSection], 'pending_dean');

        $this->actingAs($dean)
            ->postJson("/api/departments/{$department->id}/approve-by-dean", $this->scheduleReviewPayload($submission->id, 'dean'))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'open_conflicts')
            ->assertJsonPath('conflicts.0.id', "faculty_conflict:{$first->id}:{$second->id}");

        $this->assertSame('pending_dean', $submission->refresh()->status);
    }

    private function fixture(): array
    {
        $department = Departments::create([
            'department_name' => 'Information Technology',
            'department_code' => 'CIT',
        ]);
        $program = Program::create([
            'department_id' => $department->id,
            'code' => 'BSIT',
            'name' => 'Information Technology',
        ]);
        $semester = Semester::create([
            'academic_year' => '2026-2027',
            'semester' => '1st',
            'is_active' => true,
            'is_enabled' => true,
        ]);
        $room = Rooms::create([
            'room_code' => 'CIT 101',
            'room_type' => 'lecture',
            'status' => 'available',
            'department_id' => $department->id,
        ]);
        $course = Course::create([
            'course_code' => 'IT 101',
            'course_name' => 'Programming',
            'lecture_hours' => 1,
            'lab_hours' => 0,
            'units' => 1,
            'course_category' => 'major',
            'room_type_required' => 'lecture',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $department->id,
            'status' => 'active',
        ]);
        $sections = collect(['BSIT 1A', 'BSIT 1B'])->map(fn (string $name): Sections => Sections::create([
            'section_name' => $name,
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $department->id,
            'program_id' => $program->id,
            'semester_id' => $semester->id,
            'status' => 'active',
        ]));

        return [$department, $semester, $room, $course, $sections[0], $sections[1]];
    }

    private function schedule(Departments $department, Semester $semester, Rooms $room, Course $course, Sections $section, array $overrides = []): Schedule
    {
        return Schedule::create(array_merge([
            'semester_id' => $semester->id,
            'section_id' => $section->id,
            'course_id' => $course->id,
            'room_id' => $room->id,
            'department_id' => $department->id,
            'day' => 'Monday',
            'start_time' => '08:00',
            'end_time' => '09:00',
            'mode' => 'on-site',
            'status' => 'completed',
        ], $overrides));
    }

    private function submission(Departments $department, Semester $semester, array $sections, string $status): ScheduleSubmission
    {
        $submission = ScheduleSubmission::create([
            'department_id' => $department->id,
            'semester_id' => $semester->id,
            'revision_number' => ((int) ScheduleSubmission::query()
                ->where('department_id', $department->id)
                ->where('semester_id', $semester->id)
                ->max('revision_number')) + 1,
            'status' => $status,
            'submitted_at' => now(),
        ]);
        $submission->sections()->attach(
            collect($sections)->map(static fn (Sections $section): int => $section->id)->all(),
            ['state' => 'included'],
        );

        return $submission->load('sections');
    }
}
