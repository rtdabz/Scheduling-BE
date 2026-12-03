<?php

namespace Tests\Feature;

use App\Http\Controllers\Scheduling\DepartmentScheduleController;
use App\Models\Course;
use App\Models\Curriculum;
use App\Models\Departments;
use App\Models\Faculty;
use App\Models\Program;
use App\Models\Rooms;
use App\Models\Schedule;
use App\Models\ScheduleHistoryItem;
use App\Models\ScheduleHistoryVersion;
use App\Models\ScheduleSplit;
use App\Models\ScheduleSubmission;
use App\Models\SchedulingAuditLog;
use App\Models\Sections;
use App\Models\Semester;
use App\Models\User;
use App\Services\FacultyLoadService;
use App\Services\Scheduling\Submission\RevisionChangeRecorder;
use App\Services\Scheduling\Submission\SubmissionStatusResolver;
use App\Support\ApiCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DepartmentScheduleWithdrawalTest extends TestCase
{
    use RefreshDatabase;

    /** The department office role under test; the tests/Feature/DirectorParity subclasses override it. */
    protected string $officeRole = 'secretary';

    public static function returnStages(): array
    {
        return ['Dean manual correction' => [false, false], 'VPAA manual correction' => [true, false],
            'Dean regeneration' => [false, true], 'VPAA regeneration' => [true, true]];
    }

    public function test_a_legacy_return_without_a_snapshot_pointer_can_be_corrected_and_resubmitted(): void
    {
        [$department, , , , $section, $secretary, $schedule, $submission] = $this->returnedVersion();
        // Older returns still have the immutable workflow history even without this newer pointer.
        $submission->update(['snapshot_version_id' => null]);
        $this->editedDirectly();
        $this->assertSectionStatus($secretary, $section, 'rejected', 'initial');
        $url = "/api/departments/{$department->id}/submit-schedules";
        $this->actingAs($secretary)->postJson($url, ['section_ids' => [$section->id]])
            ->assertStatus(422)->assertJsonPath('error_code', 'schedule_corrections_required');
        $this->actingAs($secretary)->patchJson("/api/schedules/{$schedule->id}", ['day' => 'Thursday'])->assertOk();
        $this->assertSectionStatus($secretary, $section, 'rejected', 'modified');
        $this->actingAs($secretary)->postJson($url, ['section_ids' => [$section->id]])->assertOk();
        $this->assertNull($submission->refresh()->snapshot_version_id, 'Reading a legacy baseline must not rewrite its submission.');
    }

    #[DataProvider('returnStages')]
    public function test_returned_schedules_require_saved_corrections_before_reapproval(bool $byVpaa, bool $regenerate): void
    {
        [$department, $semester, $room, $course, $section, $otherSection] = $this->fixture();
        $otherSection->delete();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $dean = $this->grantCapabilities(User::factory()->create(['role' => 'dean', 'department_id' => $department->id]));
        $vpaa = $this->grantCapabilities(User::factory()->create(['role' => 'vpaa', 'department_id' => null]));
        $schedule = $this->schedule($department, $semester, $room, $course, $section);
        $submitUrl = "/api/departments/{$department->id}/submit-schedules";
        $selection = ['section_ids' => [$section->id]];
        $this->actingAs($secretary)->postJson($submitUrl, $selection)->assertOk();
        if ($byVpaa) {
            $this->actingAs($dean)->postJson("/api/departments/{$department->id}/approve-by-dean", $this->scheduleReviewPayload(ScheduleSubmission::query()->latest('id')->firstOrFail()->id, 'dean'))->assertOk();
        }
        $this->actingAs($byVpaa ? $vpaa : $dean)
            ->postJson("/api/departments/{$department->id}/return-by-".($byVpaa ? 'vpaa' : 'dean'), $this->scheduleReviewPayload(ScheduleSubmission::query()->latest('id')->firstOrFail()->id, $byVpaa ? 'vpaa' : 'dean') + ['rejection_reason' => 'Correct the timetable.'])
            ->assertOk();
        $returnedSubmission = ScheduleSubmission::query()->latest('id')->firstOrFail();
        $this->assertSectionStatus($secretary, $section, 'rejected', 'initial');
        $this->actingAs($secretary)->postJson($submitUrl, $selection)
            ->assertStatus(422)->assertJsonPath('error_code', 'schedule_corrections_required');
        $this->assertDatabaseCount('schedule_submissions', 1);

        if ($regenerate) {
            // A generated replacement with the same content is still unchanged, even with new IDs.
            $replacement = $schedule->only(['semester_id', 'section_id', 'course_id', 'room_id', 'department_id', 'day', 'start_time', 'end_time', 'mode']);
            $batch = ['operations' => [$replacement], 'replace_section_ids' => [$section->id], 'replace_semester_id' => $semester->id];
            $this->actingAs($secretary)->postJson('/api/schedules/batch', $batch)->assertOk();
            $this->actingAs($secretary)->postJson($submitUrl, $selection)
                ->assertStatus(422)->assertJsonPath('error_code', 'schedule_corrections_required');
            $batch['operations'][0]['day'] = 'Thursday';
            $this->actingAs($secretary)->postJson('/api/schedules/batch', $batch)->assertOk();
        } else {
            // No reopening/status action is needed to correct a returned meeting.
            $this->actingAs($secretary)->patchJson("/api/schedules/{$schedule->id}", ['day' => 'Thursday'])->assertOk();
            $this->assertSectionStatus($secretary, $section, 'rejected', 'modified');
            // Reverting the correction disables resubmission again.
            $this->actingAs($secretary)->patchJson("/api/schedules/{$schedule->id}", ['day' => 'Monday'])->assertOk();
            $this->actingAs($secretary)->patchJson('/api/schedules/batch-status', ['ids' => [$schedule->id], 'status' => 'revision'])->assertOk();
            $this->actingAs($secretary)->postJson($submitUrl, $selection)
                ->assertStatus(422)->assertJsonPath('error_code', 'schedule_corrections_required');
            $this->actingAs($secretary)->patchJson("/api/schedules/{$schedule->id}", ['day' => 'Thursday'])->assertOk();
        }

        $this->assertSectionStatus($secretary, $section, 'rejected', 'modified');
        $this->actingAs($secretary)->postJson($submitUrl, $selection)->assertOk();
        $revised = ScheduleSubmission::query()->latest('id')->firstOrFail();
        $this->assertSame($returnedSubmission->id, $revised->parent_submission_id);
        $this->assertSame('pending_dean', $revised->status);
        $this->assertSame($byVpaa ? 'rejected_by_vpaa' : 'rejected_by_dean', $returnedSubmission->refresh()->status);
        $this->actingAs($dean)->postJson("/api/departments/{$department->id}/approve-by-dean", $this->scheduleReviewPayload(ScheduleSubmission::query()->latest('id')->firstOrFail()->id, 'dean'))->assertOk();
        $this->actingAs($vpaa)->postJson("/api/departments/{$department->id}/approve-by-vpaa", $this->scheduleReviewPayload(ScheduleSubmission::query()->latest('id')->firstOrFail()->id, 'vpaa'))->assertOk();
        $approved = Schedule::query()->where('section_id', $section->id)->firstOrFail();
        $this->assertSame('faculty_assignment', $approved->status);
        $this->actingAs($secretary)->patchJson("/api/schedules/{$approved->id}", ['day' => 'Friday'])->assertStatus(422);
    }

    #[DataProvider('returnStages')]
    public function test_a_partially_revised_return_resubmits_unchanged_sections_without_replotting(bool $byVpaa, bool $regenerate): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $dean = $this->grantCapabilities(User::factory()->create(['role' => 'dean', 'department_id' => $department->id]));
        $vpaa = $this->grantCapabilities(User::factory()->create(['role' => 'vpaa', 'department_id' => null]));
        $first = $this->schedule($department, $semester, $room, $course, $firstSection);
        $second = $this->schedule($department, $semester, $room, $course, $secondSection, ['day' => 'Tuesday']);
        $unchanged = $second->refresh()->only(['id', 'section_id', 'course_id', 'faculty_id', 'room_id', 'day', 'start_time', 'end_time', 'mode', 'is_hybrid', 'preferred_pattern']);
        $submitUrl = "/api/departments/{$department->id}/submit-schedules";
        $selection = ['section_ids' => [$firstSection->id, $secondSection->id]];
        $this->actingAs($secretary)->postJson($submitUrl, $selection)->assertOk();
        if ($byVpaa) {
            $this->actingAs($dean)->postJson("/api/departments/{$department->id}/approve-by-dean", $this->scheduleReviewPayload(ScheduleSubmission::query()->latest('id')->firstOrFail()->id, 'dean'))->assertOk();
        }
        $this->actingAs($byVpaa ? $vpaa : $dean)
            ->postJson("/api/departments/{$department->id}/return-by-".($byVpaa ? 'vpaa' : 'dean'), $this->scheduleReviewPayload(ScheduleSubmission::query()->latest('id')->firstOrFail()->id, $byVpaa ? 'vpaa' : 'dean') + [
                'rejection_reason' => 'Move only BSIT 1A to Thursday; BSIT 1B can keep its timetable.',
            ])->assertOk();
        $returned = ScheduleSubmission::query()->latest('id')->firstOrFail();
        $this->actingAs($secretary)->postJson($submitUrl, $selection)
            ->assertStatus(422)->assertJsonPath('error_code', 'schedule_corrections_required');

        $this->actingAs($secretary)->patchJson("/api/schedules/{$first->id}", ['day' => 'Tuesday'])->assertStatus(422);
        $this->assertSame('Monday', $first->refresh()->day);

        if ($regenerate) {
            $replacement = $first->only(['semester_id', 'section_id', 'course_id', 'room_id', 'department_id', 'day', 'start_time', 'end_time', 'mode']);
            $replacement['day'] = 'Thursday';
            $this->actingAs($secretary)->postJson('/api/schedules/batch', [
                'operations' => [$replacement], 'replace_section_ids' => [$firstSection->id], 'replace_semester_id' => $semester->id,
            ])->assertOk();
        } else {
            $this->actingAs($secretary)->patchJson("/api/schedules/{$first->id}", ['day' => 'Thursday'])->assertOk();
        }
        $this->assertSectionStatus($secretary, $firstSection, 'rejected', 'modified');
        $this->assertSectionStatus($secretary, $secondSection, 'rejected', 'initial');
        $this->actingAs($secretary)->postJson($submitUrl, ['section_ids' => [$firstSection->id]])
            ->assertStatus(422)->assertJsonPath('ready_section_ids', $selection['section_ids']);
        $this->actingAs($secretary)->postJson($submitUrl, $selection)->assertOk()->assertJsonPath('schedules_updated', 2);
        $revised = ScheduleSubmission::query()->latest('id')->firstOrFail();
        $this->assertSame($returned->id, $revised->parent_submission_id);
        $this->assertSame('pending_dean', $revised->status);
        $this->assertSame(2, $revised->section_count);
        $this->assertEqualsCanonicalizing($selection['section_ids'], $revised->sections()->pluck('sections.id')->all());
        $this->assertSame($unchanged, $second->refresh()->only(array_keys($unchanged)));
        $this->assertSame('submitted', $second->status);
        $this->assertSame($byVpaa ? 'rejected_by_vpaa' : 'rejected_by_dean', $returned->refresh()->status);
        $this->actingAs($secretary)->getJson("/api/schedule-submissions/{$returned->id}/snapshot")
            ->assertOk()->assertJsonPath('data.schedules.0.day', 'Monday');

        // Both sections go through the complete approval chain again, including the retained timetable.
        $this->actingAs($vpaa)->getJson('/api/schedule-submissions/'.ScheduleSubmission::query()->latest('id')->firstOrFail()->id.'/review-package?stage=vpaa')->assertConflict();
        $this->actingAs($dean)->postJson("/api/departments/{$department->id}/approve-by-dean", $this->scheduleReviewPayload(ScheduleSubmission::query()->latest('id')->firstOrFail()->id, 'dean'))->assertOk();
        $this->actingAs($vpaa)->postJson("/api/departments/{$department->id}/approve-by-vpaa", $this->scheduleReviewPayload(ScheduleSubmission::query()->latest('id')->firstOrFail()->id, 'vpaa'))->assertOk();
        $this->assertSame('faculty_assignment', $second->refresh()->status);
        $this->assertSame($unchanged, $second->only(array_keys($unchanged)));
    }

    public function test_an_unrelated_draft_does_not_count_as_a_correction_to_a_returned_schedule(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secretary] = $this->returnedVersion();
        $newSection = Sections::create([
            'section_name' => 'BSIT 1C', 'year_level' => 1, 'semester' => '1st',
            'department_id' => $department->id, 'program_id' => $firstSection->program_id,
            'semester_id' => $semester->id, 'status' => 'active',
        ]);
        $draft = $this->schedule($department, $semester, $room, $course, $newSection, ['status' => 'draft', 'day' => 'Wednesday']);
        $this->actingAs($secretary)->postJson("/api/departments/{$department->id}/submit-schedules", [
            'section_ids' => [$firstSection->id, $newSection->id],
        ])->assertStatus(422)->assertJsonPath('error_code', 'schedule_corrections_required');
        $this->assertSame('draft', $draft->refresh()->status);
        $this->assertDatabaseCount('schedule_submissions', 1);
    }

    public function test_submission_requires_every_course_from_each_sections_curriculum_period(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        User::factory()->create(['role' => 'dean', 'department_id' => $department->id]);
        $secondCourse = $course->replicate();
        $secondCourse->fill(['course_code' => 'IT 102', 'year_level' => '2', 'semester' => '2nd'])->save();
        $curriculum = Curriculum::create([
            'department_id' => $department->id, 'program_id' => $firstSection->program_id,
            'name' => 'IT Curriculum', 'code' => 'IT-2026', 'effective_school_year' => '2026-2027', 'status' => 'active',
        ]);
        $curriculum->courses()->attach([$course->id, $secondCourse->id], ['year_level' => 1, 'semester' => 1]);
        $firstSection->update(['curriculum_id' => $curriculum->id]);
        $secondSection->update(['curriculum_id' => $curriculum->id]);
        $first = $this->schedule($department, $semester, $room, $course, $firstSection);
        $this->schedule($department, $semester, $room, $course, $secondSection, ['day' => 'Tuesday']);
        $this->schedule($department, $semester, $room, $secondCourse, $secondSection, ['day' => 'Thursday']);
        $selection = ['section_ids' => [$firstSection->id, $secondSection->id]];
        $url = "/api/departments/{$department->id}/submit-schedules";
        $this->actingAs($secretary)->postJson($url, $selection)->assertStatus(422)
            ->assertJsonPath('error_code', 'schedule_incomplete')->assertJsonPath('section_ids', [$firstSection->id]);
        $this->assertSame('completed', $first->refresh()->status);
        $this->assertDatabaseCount('schedule_submissions', 0);
        $this->assertDatabaseMissing('scheduling_audit_logs', ['action' => 'schedule_submitted']);

        $this->schedule($department, $semester, $room, $secondCourse, $firstSection, ['day' => 'Wednesday']);
        $this->actingAs($secretary)->postJson($url, $selection)->assertOk()->assertJsonPath('schedules_updated', 4);
    }

    public function test_an_approved_section_does_not_allow_another_empty_section_to_be_submitted(): void
    {
        [$department, $semester, $room, $course, $emptySection, $approvedSection] = $this->fixture();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        User::factory()->create(['role' => 'dean', 'department_id' => $department->id]);
        $approved = $this->schedule($department, $semester, $room, $course, $approvedSection, ['status' => 'faculty_assignment']);
        $url = "/api/departments/{$department->id}/submit-schedules";
        $this->actingAs($secretary)->postJson($url)->assertStatus(422)
            ->assertJsonPath('error_code', 'schedule_incomplete')->assertJsonPath('section_ids', [$emptySection->id]);
        $this->assertSame('faculty_assignment', $approved->refresh()->status);
        $this->assertDatabaseCount('schedule_submissions', 0);
        $this->schedule($department, $semester, $room, $course, $emptySection, ['day' => 'Wednesday']);
        $this->actingAs($secretary)->postJson($url, ['section_ids' => [$emptySection->id]])
            ->assertOk()->assertJsonPath('schedules_updated', 1);
        $this->assertSame('faculty_assignment', $approved->refresh()->status);
    }

    public function test_secretary_can_withdraw_selected_sections_awaiting_vpaa_approval(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        $dean = User::factory()->create(['role' => 'dean', 'department_id' => $department->id]);
        $vpaa = User::factory()->create(['role' => 'vpaa', 'department_id' => null]);
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));

        $first = $this->schedule($department, $semester, $room, $course, $firstSection, [
            'status' => 'approved_by_dean',
        ]);
        $second = $this->schedule($department, $semester, $room, $course, $secondSection, [
            // Another day: two sections in one room at one time is a conflict,
            // and approval refuses a package that still has one.
            'day' => 'Tuesday',
            'status' => 'approved_by_dean',
        ]);
        $submission = $this->submission($department, $semester, [$firstSection, $secondSection], 'pending_vpaa', [
            'dean_reviewed_by' => $dean->id,
            'dean_reviewed_at' => now(),
        ]);

        $response = $this->actingAs($secretary)->postJson("/api/departments/{$department->id}/withdraw-submission", [
            'section_ids' => [$firstSection->id],
        ]);

        $response->assertOk()
            ->assertJsonPath('withdrawal_stage', 'vpaa_review')
            ->assertJsonPath('sections_unlocked', 1);

        $this->assertSame('revision', $first->refresh()->status);
        $this->assertSame('approved_by_dean', $second->refresh()->status);
        $this->assertSame('partially_withdrawn', $submission->refresh()->status);
        $this->assertSame($dean->id, $submission->dean_reviewed_by);
        $this->assertDatabaseHas('schedule_submission_sections', [
            'schedule_submission_id' => $submission->id,
            'section_id' => $firstSection->id,
            'state' => 'withdrawn',
        ]);
        $this->assertDatabaseHas('schedule_submission_sections', [
            'schedule_submission_id' => $submission->id,
            'section_id' => $secondSection->id,
            'state' => 'included',
        ]);
        $this->assertDatabaseHas('system_notifications', [
            'user_id' => $vpaa->id,
            'type' => 'schedule_withdrawn',
        ]);
        $history = ScheduleHistoryVersion::query()->where('action', 'schedule_withdrawn')->get();
        $this->assertCount(1, $history);
        $this->assertSame($first->id, $history->first()->schedule_id);
        $this->assertSame([$firstSection->id], $history->first()->changes['selected_section_ids']);
    }

    public static function vpaaApprovedStatuses(): array
    {
        return [
            'approved' => ['approved'],
            'faculty assignment' => ['faculty_assignment'],
            'reassignment' => ['reassignment'],
            'finalized' => ['finalized'],
        ];
    }

    public function test_vpaa_section_read_resolves_legacy_and_partially_recalled_approvals(): void
    {
        [$department, $semester, $room, $course, $legacy, $included] = $this->fixture();
        $vpaa = $this->grantCapabilities(User::factory()->create(['role' => 'vpaa']));
        $recalled = $included->replicate();
        $recalled->section_name = 'RECALLED-ONLY';
        $recalled->save();
        $submission = $this->submission($department, $semester, [$included, $recalled], 'partially_withdrawn');
        $submission->sections()->updateExistingPivot($recalled->id, ['state' => 'withdrawn']);
        $this->schedule($department, $semester, $room, $course, $legacy, ['status' => 'finalized']);
        $this->schedule($department, $semester, $room, $course, $included, ['status' => 'faculty_assignment']);
        $this->schedule($department, $semester, $room, $course, $recalled, ['status' => 'revision']);

        $rows = collect($this->actingAs($vpaa)->getJson('/api/initial-data?include=sections&schedule_limit=1')
            ->assertOk()->json('sections'))->keyBy('id');
        $this->assertSame('vpaa_approved', $rows[$legacy->id]['submission_status']);
        $this->assertNull($rows[$legacy->id]['submission_revision_number']);
        $this->assertSame('vpaa_approved', $rows[$included->id]['submission_status']);
        $this->assertSame($submission->revision_number, $rows[$included->id]['submission_revision_number']);
        $this->assertSame('recalled', $rows[$recalled->id]['submission_status']);
    }

    /**
     * VPAA approval is final: the recall is refused and the schedule, its instructor, and the
     * submission's approval record and approvers stay exactly as they were.
     */
    #[DataProvider('vpaaApprovedStatuses')]
    public function test_a_vpaa_approved_schedule_cannot_be_recalled(string $status): void
    {
        [$department, $semester, $room, $course, $firstSection] = $this->fixture();
        $dean = User::factory()->create(['role' => 'dean', 'department_id' => $department->id]);
        $vpaa = User::factory()->create(['role' => 'vpaa', 'department_id' => null]);
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $instructor = $this->instructor($department);
        $schedule = $this->schedule($department, $semester, $room, $course, $firstSection, [
            'status' => $status,
            'faculty_id' => $instructor->id,
            'faculty_assignment_done' => true,
        ]);
        $submission = $this->submission($department, $semester, [$firstSection], 'approved', [
            'dean_reviewed_by' => $dean->id,
            'dean_reviewed_at' => now(),
            'vpaa_reviewed_by' => $vpaa->id,
            'vpaa_reviewed_at' => now(),
        ]);

        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/withdraw-submission", ['section_ids' => [$firstSection->id]])
            ->assertStatus(422)
            ->assertJsonPath('message', DepartmentScheduleController::VPAA_APPROVED_RECALL_MESSAGE);

        $schedule->refresh();
        $this->assertSame($status, $schedule->status);
        $this->assertSame($instructor->id, (int) $schedule->faculty_id);
        $this->assertTrue((bool) $schedule->faculty_assignment_done);
        $submission->refresh();
        $this->assertSame('approved', $submission->status);
        $this->assertSame($dean->id, $submission->dean_reviewed_by);
        $this->assertSame($vpaa->id, $submission->vpaa_reviewed_by);
        $this->assertNull($submission->withdrawn_at);
        $this->assertDatabaseHas('schedule_submission_sections', [
            'schedule_submission_id' => $submission->id,
            'section_id' => $firstSection->id,
            'state' => 'included',
        ]);
        $this->assertDatabaseMissing('scheduling_audit_logs', ['action' => 'schedule_withdrawn']);
        $this->assertDatabaseMissing('system_notifications', ['type' => 'schedule_withdrawn']);
    }

    /** One VPAA-approved section in the selection refuses the whole recall; nothing is half-applied. */
    public function test_a_selection_mixing_pending_and_vpaa_approved_sections_is_refused_whole(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $pending = $this->schedule($department, $semester, $room, $course, $firstSection, ['status' => 'submitted']);
        $approved = $this->schedule($department, $semester, $room, $course, $secondSection, [
            'day' => 'Tuesday',
            'status' => 'approved',
        ]);

        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/withdraw-submission", [
                'section_ids' => [$firstSection->id, $secondSection->id],
            ])
            ->assertStatus(422);

        $this->assertSame('submitted', $pending->refresh()->status);
        $this->assertSame('approved', $approved->refresh()->status);
    }

    public function test_withdrawal_ignores_finalized_schedules_in_unselected_sections(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $withdrawn = $this->schedule($department, $semester, $room, $course, $firstSection, [
            'status' => 'submitted',
        ]);
        $finalized = $this->schedule($department, $semester, $room, $course, $secondSection, [
            // Another day: two sections in one room at one time is a conflict,
            // and approval refuses a package that still has one.
            'day' => 'Tuesday',
            'status' => 'finalized',
        ]);

        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/withdraw-submission", [
                'section_ids' => [$firstSection->id],
            ])
            ->assertOk()
            ->assertJsonPath('sections_unlocked', 1);

        $this->assertSame('revision', $withdrawn->refresh()->status);
        $this->assertSame('finalized', $finalized->refresh()->status);
    }

    public function test_finalized_section_status_is_not_downgraded_by_legacy_draft_rows(): void
    {
        [$department, $semester, $room, $course, $firstSection] = $this->fixture();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $this->schedule($department, $semester, $room, $course, $firstSection, ['status' => 'draft']);
        $this->schedule($department, $semester, $room, $course, $firstSection, ['status' => 'finalized']);

        $response = $this->actingAs($secretary)
            ->getJson("/api/departments/{$department->id}/schedule-status")
            ->assertOk();

        $section = collect($response->json('sections'))->firstWhere('id', $firstSection->id);
        $this->assertSame('approved', $section['status']);
    }

    public function test_withdrawal_keeps_instructors_on_every_section(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $instructor = $this->instructor($department);

        $withdrawn = $this->schedule($department, $semester, $room, $course, $firstSection, [
            'status' => 'approved_by_dean',
            'faculty_id' => $instructor->id,
        ]);
        $untouched = $this->schedule($department, $semester, $room, $course, $secondSection, [
            // Another day: two sections in one room at one time is a conflict,
            // and approval refuses a package that still has one.
            'day' => 'Tuesday',
            'status' => 'approved_by_dean',
            'faculty_id' => $instructor->id,
        ]);

        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/withdraw-submission", [
                'section_ids' => [$firstSection->id],
            ])
            ->assertOk()
            ->assertJsonPath('instructors_released', 0);

        // The recalled section keeps its instructor; it is revalidated when
        // the schedule changes.
        $this->assertSame($instructor->id, $withdrawn->refresh()->faculty_id);
        $this->assertSame('revision', $withdrawn->status);

        // The unselected approval cohort remains completely intact.
        $this->assertSame($instructor->id, $untouched->refresh()->faculty_id);
        $this->assertSame('approved_by_dean', $untouched->status);
    }

    public function test_withdrawn_section_can_complete_the_full_reapproval_workflow(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $dean = User::factory()->create(['role' => 'dean', 'department_id' => $department->id]);
        $vpaa = User::factory()->create(['role' => 'vpaa', 'department_id' => null]);
        $schedule = $this->schedule($department, $semester, $room, $course, $firstSection, [
            'status' => 'submitted',
        ]);
        $withdrawnSubmission = $this->submission($department, $semester, [$firstSection], 'pending_dean');
        $secondSection->update(['section_name' => 'BSIT 4A', 'year_level' => '4']);
        $finalized = $this->schedule($department, $semester, $room, $course, $secondSection, [
            // Another day: two sections in one room at one time is a conflict,
            // and approval refuses a package that still has one.
            'day' => 'Tuesday',
            'status' => 'finalized',
        ]);
        $finalizedSubmission = $this->submission($department, $semester, [$secondSection], 'approved', [
            'dean_reviewed_by' => $dean->id,
            'dean_reviewed_at' => now(),
            'vpaa_reviewed_by' => $vpaa->id,
            'vpaa_reviewed_at' => now(),
        ]);
        $finalizedUpdatedAt = $finalized->updated_at->toDateTimeString();

        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/withdraw-submission", [
                'section_ids' => [$firstSection->id],
            ])
            ->assertOk();

        $this->actingAs($secretary)
            ->patchJson('/api/schedules/batch-status', [
                'ids' => [$schedule->id],
                'status' => 'completed',
            ])
            ->assertOk();

        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/submit-schedules", [
                'section_ids' => [$firstSection->id],
            ])
            ->assertOk()
            ->assertJsonPath('schedules_updated', 1);
        $this->assertSame('submitted', $schedule->refresh()->status);
        $this->assertSame('finalized', $finalized->refresh()->status);

        $this->actingAs($dean)
            ->postJson("/api/departments/{$department->id}/approve-by-dean", $this->scheduleReviewPayload(ScheduleSubmission::query()->latest('id')->firstOrFail()->id, 'dean'))
            ->assertOk();
        $this->assertSame('approved_by_dean', $schedule->refresh()->status);
        $this->assertSame('finalized', $finalized->refresh()->status);

        $this->actingAs($vpaa)
            ->postJson("/api/departments/{$department->id}/approve-by-vpaa", $this->scheduleReviewPayload(ScheduleSubmission::query()->latest('id')->firstOrFail()->id, 'vpaa'))
            ->assertOk();
        $this->assertSame('faculty_assignment', $schedule->refresh()->status);
        $this->assertSame('finalized', $finalized->refresh()->status);
        $this->assertSame($finalizedUpdatedAt, $finalized->updated_at->toDateTimeString());
        $this->assertSame('withdrawn', $withdrawnSubmission->refresh()->status);
        $this->assertSame('approved', $finalizedSubmission->refresh()->status);
        $this->assertSame($dean->id, $finalizedSubmission->dean_reviewed_by);
        $this->assertSame($vpaa->id, $finalizedSubmission->vpaa_reviewed_by);

        $revisedSubmission = ScheduleSubmission::query()
            ->where('parent_submission_id', $withdrawnSubmission->id)
            ->latest('revision_number')
            ->firstOrFail();
        $this->assertSame('approved', $revisedSubmission->status);
        $this->assertSame($secretary->id, $revisedSubmission->submitted_by);
        $this->assertSame($dean->id, $revisedSubmission->dean_reviewed_by);
        $this->assertSame($vpaa->id, $revisedSubmission->vpaa_reviewed_by);

        $submissionAudit = SchedulingAuditLog::query()
            ->where('action', 'schedule_submitted')
            ->latest('id')
            ->firstOrFail();
        $this->assertSame([$firstSection->id], $submissionAudit->metadata['selected_section_ids']);
        $this->assertSame(
            [$firstSection->id],
            SchedulingAuditLog::query()
                ->where('action', 'schedule_approved_by_dean')
                ->latest('id')
                ->firstOrFail()
                ->metadata['selected_section_ids'],
        );
        $this->assertSame(
            [$firstSection->id],
            SchedulingAuditLog::query()
                ->where('action', 'schedule_approved_by_vpaa')
                ->latest('id')
                ->firstOrFail()
                ->metadata['selected_section_ids'],
        );
    }

    public function test_initial_submission_cannot_skip_unfinished_year_levels(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $ready = $this->schedule($department, $semester, $room, $course, $firstSection, ['status' => 'completed']);
        $draft = $this->schedule($department, $semester, $room, $course, $secondSection, [
            // Another day: two sections in one room at one time is a conflict,
            // and approval refuses a package that still has one.
            'day' => 'Tuesday', 'status' => 'draft']);

        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/submit-schedules", [
                'section_ids' => [$firstSection->id],
            ])
            ->assertStatus(422);

        $this->assertSame('completed', $ready->refresh()->status);
        $this->assertSame('draft', $draft->refresh()->status);
        $this->assertDatabaseMissing('scheduling_audit_logs', ['action' => 'schedule_submitted']);
    }

    public function test_withdrawal_without_instructors_reports_none_released(): void
    {
        [$department, $semester, $room, $course, $firstSection] = $this->fixture();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $this->schedule($department, $semester, $room, $course, $firstSection, ['status' => 'submitted']);

        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/withdraw-submission", [
                'section_ids' => [$firstSection->id],
            ])
            ->assertOk()
            ->assertJsonPath('instructors_released', 0);

        $this->assertDatabaseHas('scheduling_audit_logs', [
            'action' => 'schedule_withdrawn',
            'department_id' => $department->id,
        ]);
        $this->assertDatabaseCount('scheduling_audit_logs', 1);
    }

    /**
     * A withdrawn class leaves the assignment screens and the instructor's load,
     * so it must not keep blocking that instructor from other classes at the same
     * time -- nobody can see it to clear it.
     */
    public function test_a_withdrawn_class_no_longer_blocks_its_instructor_elsewhere(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $instructor = $this->instructor($department);
        $otherRoom = Rooms::create(['room_code' => 'CIT 102', 'room_type' => 'lecture', 'status' => 'available', 'department_id' => $department->id]);

        $this->schedule($department, $semester, $room, $course, $firstSection, [
            'status' => 'approved_by_dean',
            'faculty_id' => $instructor->id,
        ]);
        $sameHour = $this->schedule($department, $semester, $otherRoom, $course, $secondSection, [
            // Another day: two sections in one room at one time is a conflict,
            // and approval refuses a package that still has one.
            'day' => 'Tuesday',
            'status' => 'faculty_assignment',
        ]);

        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/withdraw-submission", ['section_ids' => [$firstSection->id]])
            ->assertOk();

        $this->actingAs($secretary)
            ->patchJson("/api/instructor-assignments/{$sameHour->id}", ['faculty_id' => $instructor->id])
            ->assertOk();

        $this->assertSame($instructor->id, (int) $sameHour->refresh()->faculty_id);
    }

    public function test_a_recalled_class_still_counts_in_load_and_explains_why_it_blocks_its_instructor(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $instructor = $this->instructor($department);
        $otherRoom = Rooms::create(['room_code' => 'CIT 102', 'room_type' => 'lecture', 'status' => 'available', 'department_id' => $department->id]);

        $this->schedule($department, $semester, $room, $course, $firstSection, [
            'status' => 'approved_by_dean',
            'faculty_id' => $instructor->id,
        ]);
        $sameHour = $this->schedule($department, $semester, $otherRoom, $course, $secondSection, [
            'status' => 'faculty_assignment',
        ]);

        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/withdraw-submission", ['section_ids' => [$firstSection->id]])
            ->assertOk();

        $this->assertSame(1, app(FacultyLoadService::class)
            ->projectLoad($instructor->refresh(), $semester->id, [])['current_units']);

        $response = $this->actingAs($secretary)
            ->patchJson("/api/instructor-assignments/{$sameHour->id}", ['faculty_id' => $instructor->id])
            ->assertStatus(422);
        $this->assertStringContainsString('recalled or returned for revision', $response->getContent());
        $this->assertNull($sameHour->refresh()->faculty_id);
    }

    public function test_a_returned_version_survives_reset_and_resubmission_keeps_both_versions(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        // Submission refuses to skip a year-level section with nothing scheduled.
        $secondSection->delete();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $dean = $this->grantCapabilities(User::factory()->create(['role' => 'dean', 'department_id' => $department->id]));
        $original = $this->schedule($department, $semester, $room, $course, $firstSection, ['status' => 'completed']);

        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/submit-schedules", ['section_ids' => [$firstSection->id]])
            ->assertOk();
        $first = ScheduleSubmission::query()->latest('id')->firstOrFail();
        $this->assertNotNull($first->snapshot_version_id);

        $this->actingAs($dean)
            ->postJson("/api/departments/{$department->id}/return-by-dean", $this->scheduleReviewPayload(ScheduleSubmission::query()->latest('id')->firstOrFail()->id, 'dean') + ['rejection_reason' => 'Move it.'])
            ->assertOk();

        // Reset clears only the working copy.
        $this->actingAs($secretary)
            ->postJson('/api/schedules/batch', ['operations' => [], 'delete_ids' => [$original->id]])
            ->assertOk();
        $this->assertNull(Schedule::find($original->id));

        $this->actingAs($secretary)
            ->getJson("/api/schedule-submissions/{$first->id}/snapshot")
            ->assertOk()
            ->assertJsonPath('data.available', true)
            ->assertJsonPath('data.status', 'rejected_by_dean')
            ->assertJsonPath('data.rejection_reason', 'Move it.')
            ->assertJsonCount(1, 'data.schedules')
            ->assertJsonPath('data.schedules.0.id', $original->id)
            ->assertJsonPath('data.schedules.0.day', 'Monday')
            ->assertJsonPath('data.schedules.0.course.course_code', 'IT 101')
            ->assertJsonPath('data.schedules.0.room.room_code', 'CIT 101');

        $revised = $this->schedule($department, $semester, $room, $course, $firstSection, [
            'status' => 'completed',
            'day' => 'Wednesday',
        ]);
        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/submit-schedules", ['section_ids' => [$firstSection->id]])
            ->assertOk();
        $second = ScheduleSubmission::query()->latest('id')->firstOrFail();

        $this->assertSame($first->id, $second->parent_submission_id);
        $this->assertSame($first->revision_number + 1, $second->revision_number);
        $this->assertSame('rejected_by_dean', $first->refresh()->status);
        $this->assertNotSame($first->snapshot_version_id, $second->snapshot_version_id);

        $this->actingAs($secretary)
            ->getJson("/api/schedule-submissions/{$first->id}/snapshot")
            ->assertJsonCount(1, 'data.schedules')
            ->assertJsonPath('data.schedules.0.day', 'Monday');
        $this->actingAs($secretary)
            ->getJson("/api/schedule-submissions/{$second->id}/snapshot")
            ->assertJsonCount(1, 'data.schedules')
            ->assertJsonPath('data.schedules.0.id', $revised->id)
            ->assertJsonPath('data.schedules.0.day', 'Wednesday');
    }

    public function test_a_recalled_version_keeps_what_was_submitted_after_the_working_copy_is_edited(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        // Submission refuses to skip a year-level section with nothing scheduled.
        $secondSection->delete();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        User::factory()->create(['role' => 'dean', 'department_id' => $department->id]);
        $schedule = $this->schedule($department, $semester, $room, $course, $firstSection, ['status' => 'completed']);

        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/submit-schedules", ['section_ids' => [$firstSection->id]])
            ->assertOk();
        $submission = ScheduleSubmission::query()->latest('id')->firstOrFail();
        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/withdraw-submission", ['section_ids' => [$firstSection->id]])
            ->assertOk();
        $schedule->refresh()->update(['day' => 'Friday']);

        $this->actingAs($secretary)
            ->getJson("/api/schedule-submissions/{$submission->id}/snapshot")
            ->assertOk()
            ->assertJsonPath('data.status', 'withdrawn')
            ->assertJsonPath('data.schedules.0.day', 'Monday')
            ->assertJsonPath('data.schedules.0.status', 'submitted');
    }

    public function test_submission_and_revision_status_follow_a_section_through_return_reset_and_resubmit(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        $secondSection->delete();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $dean = $this->grantCapabilities(User::factory()->create(['role' => 'dean', 'department_id' => $department->id]));
        $original = $this->schedule($department, $semester, $room, $course, $firstSection, ['status' => 'completed']);

        $this->assertSectionStatus($secretary, $firstSection, 'draft', 'initial');

        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/submit-schedules", ['section_ids' => [$firstSection->id]])
            ->assertOk();
        $this->assertSectionStatus($secretary, $firstSection, 'submitted', 'initial');

        $this->actingAs($dean)
            ->postJson("/api/departments/{$department->id}/return-by-dean", $this->scheduleReviewPayload(ScheduleSubmission::query()->latest('id')->firstOrFail()->id, 'dean') + ['rejection_reason' => 'Move it.'])
            ->assertOk();
        $this->assertSectionStatus($secretary, $firstSection, 'rejected', 'initial');

        // Editing the working copy marks it modified; the submission stays rejected.
        $original->refresh()->update(['day' => 'Thursday']);
        $this->editedDirectly();
        $this->assertSectionStatus($secretary, $firstSection, 'rejected', 'modified');

        // A Reset that leaves nothing is shown as reset, not modified.
        $this->actingAs($secretary)
            ->postJson('/api/schedules/batch', ['operations' => [], 'delete_ids' => [$original->id]])
            ->assertOk();
        $this->assertSectionStatus($secretary, $firstSection, 'rejected', 'reset');

        $this->schedule($department, $semester, $room, $course, $firstSection, ['status' => 'completed', 'day' => 'Wednesday']);
        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/submit-schedules", ['section_ids' => [$firstSection->id]])
            ->assertOk();
        $this->assertSectionStatus($secretary, $firstSection, 'submitted', 'modified');

        $submissions = collect($this->actingAs($secretary)->getJson('/api/initial-data')->json('schedule_submissions'))
            ->keyBy('revision_number');
        $this->assertSame('rejected_by_dean', $submissions[1]['status']);
        $this->assertSame('initial', $submissions[1]['revision_status']);
        $this->assertSame('pending_dean', $submissions[2]['status']);
        $this->assertSame('modified', $submissions[2]['revision_status']);
    }

    public function test_a_returned_versions_fingerprints_are_cached_once_and_survive_later_edits(): void
    {
        [, , , , $section, $secretary, $schedule, $submission] = $this->returnedVersion();
        $submittedKey = SubmissionStatusResolver::meetingKey($schedule->getAttributes());
        $cacheKey = "submission.fingerprints.v1.{$submission->snapshot_version_id}";

        $this->assertSectionStatus($secretary, $section, 'rejected', 'initial');
        $this->assertSame([$section->id => $submittedKey], Cache::get($cacheKey));

        $schedule->update(['day' => 'Thursday']);
        $this->editedDirectly();
        $this->assertSectionStatus($secretary, $section, 'rejected', 'modified');
        // The entry is the submitted version, not the working copy.
        $this->assertSame([$section->id => $submittedKey], Cache::get($cacheKey));

        // A later read compares against the cached entry without decoding the snapshot again.
        DB::enableQueryLog();
        $statuses = app(SubmissionStatusResolver::class)->forSections([$section->id], $submission->semester_id);
        $this->assertSame('modified', $statuses[$section->id]['revision_status']);
        $this->assertFalse(collect(DB::getQueryLog())->contains(
            fn (array $query): bool => str_contains($query['query'], 'schedule_history_items'),
        ));
    }

    public function test_a_version_with_no_sections_left_is_skipped_without_reading_its_snapshot(): void
    {
        [, , , , , , , $submission] = $this->returnedVersion();
        $submission->sections()->detach();
        Cache::flush();

        $statuses = app(SubmissionStatusResolver::class)->forSubmissions(ScheduleSubmission::query()->with('sections')->get());

        $this->assertSame([$submission->id => 'initial'], $statuses);
        $this->assertFalse(Cache::has("submission.fingerprints.v1.{$submission->snapshot_version_id}"));
    }

    public function test_revision_diff_lists_moved_meetings_against_the_rejected_version_and_ignores_instructors(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        $secondSection->delete();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $dean = $this->grantCapabilities(User::factory()->create(['role' => 'dean', 'department_id' => $department->id]));
        $moved = $this->schedule($department, $semester, $room, $course, $firstSection);
        $kept = $this->schedule($department, $semester, $room, $course, $firstSection, ['day' => 'Tuesday']);

        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/submit-schedules", ['section_ids' => [$firstSection->id]])
            ->assertOk();
        $this->actingAs($dean)
            ->postJson("/api/departments/{$department->id}/return-by-dean", $this->scheduleReviewPayload(ScheduleSubmission::query()->latest('id')->firstOrFail()->id, 'dean') + ['rejection_reason' => 'Move Monday.'])
            ->assertOk();

        $moved->refresh()->update(['day' => 'Wednesday', 'status' => 'completed']);
        // Neither an instructor nor the pair-level hybrid flag is a change to this meeting.
        $kept->refresh()->update(['faculty_id' => $this->instructor($department)->id, 'is_hybrid' => ! $kept->is_hybrid, 'status' => 'completed']);
        $this->editedDirectly();
        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/submit-schedules", ['section_ids' => [$firstSection->id]])
            ->assertOk();
        $resubmitted = ScheduleSubmission::query()->latest('id')->firstOrFail();

        $sections = $this->actingAs($dean)
            ->getJson("/api/schedule-submissions/{$resubmitted->id}/revision-diff")
            ->assertOk()
            ->assertJsonPath('data.available', true)
            ->json('data.sections');

        $this->assertCount(1, $sections);
        $this->assertSame('Move Monday.', $sections[0]['previous_rejection_reason']);
        $this->assertCount(1, $sections[0]['changes']);
        $this->assertSame('changed', $sections[0]['changes'][0]['change']);
        $this->assertSame('Monday', $sections[0]['changes'][0]['before']['day']);
        $this->assertSame('Wednesday', $sections[0]['changes'][0]['after']['day']);
    }

    public function test_a_recalled_section_reads_recalled_and_initial_until_it_is_changed(): void
    {
        [$department, $semester, $room, $course, $firstSection, $secondSection] = $this->fixture();
        $secondSection->delete();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        User::factory()->create(['role' => 'dean', 'department_id' => $department->id]);
        $schedule = $this->schedule($department, $semester, $room, $course, $firstSection, ['status' => 'completed']);

        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/submit-schedules", ['section_ids' => [$firstSection->id]])
            ->assertOk();
        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/withdraw-submission", ['section_ids' => [$firstSection->id]])
            ->assertOk();
        $this->assertSectionStatus($secretary, $firstSection, 'recalled', 'initial');

        $schedule->refresh()->update(['start_time' => '10:00', 'end_time' => '11:00']);
        $this->editedDirectly();
        $this->assertSectionStatus($secretary, $firstSection, 'recalled', 'modified');
    }

    public function test_edits_removals_and_additions_to_a_returned_version_are_recorded_with_their_before_state(): void
    {
        [$department, $semester, $room, $course, $section, $secretary, $schedule, $submission] = $this->returnedVersion();

        // Edit reopens a returned section for revision first; a status change alone is not a revision.
        $this->actingAs($secretary)
            ->patchJson('/api/schedules/batch-status', ['ids' => [$schedule->id], 'status' => 'revision'])
            ->assertOk();
        $this->actingAs($secretary)
            ->patchJson("/api/schedules/{$schedule->id}", ['day' => 'Thursday'])
            ->assertOk();
        $secondCourse = $course->replicate()->fill(['course_code' => 'IT 102', 'course_name' => 'Databases']);
        $secondCourse->save();
        $added = $this->actingAs($secretary)
            ->postJson('/api/schedules/batch', ['operations' => [[
                'semester_id' => $semester->id,
                'section_id' => $section->id,
                'course_id' => $secondCourse->id,
                'room_id' => $room->id,
                'department_id' => $department->id,
                'day' => 'Friday',
                'start_time' => '13:00',
                'end_time' => '14:00',
                'mode' => 'on-site',
            ]]])
            ->assertOk()
            ->json('schedules.0.id');
        $this->actingAs($secretary)->deleteJson("/api/schedules/{$schedule->id}")->assertOk();

        $entries = $this->actingAs($secretary)
            ->getJson("/api/schedule-submissions/{$submission->id}/changes")
            ->assertOk()
            ->json('data');

        $this->assertCount(3, $entries);
        $this->assertSame(['update', 'batch', 'delete'], array_column($entries, 'operation'));
        $this->assertSame('updated', $entries[0]['changes'][0]['change']);
        $this->assertSame('Monday', $entries[0]['changes'][0]['before']['day']);
        $this->assertSame('Thursday', $entries[0]['changes'][0]['after']['day']);
        $this->assertSame('IT 101', $entries[0]['changes'][0]['before']['course']['course_code']);
        $this->assertSame('added', $entries[1]['changes'][0]['change']);
        $this->assertSame($added, $entries[1]['changes'][0]['schedule_id']);
        $this->assertSame('removed', $entries[2]['changes'][0]['change']);
        $this->assertSame('Thursday', $entries[2]['changes'][0]['before']['day']);
        $this->assertNull($entries[2]['changes'][0]['after']);
        $this->assertSame($secretary->id, $entries[0]['actor']['id']);
    }

    public function test_a_course_edit_is_recorded_and_the_submitted_version_keeps_its_old_details(): void
    {
        [, , , $course, , $secretary, , $submission] = $this->returnedVersion();

        $this->actingAs($secretary)
            ->patchJson("/api/courses/{$course->id}", ['course_name' => 'Advanced Programming', 'units' => 3, 'lecture_hours' => 3])
            ->assertOk();

        $this->actingAs($secretary)
            ->getJson("/api/schedule-submissions/{$submission->id}/snapshot")
            ->assertJsonPath('data.schedules.0.course.course_name', 'Programming')
            ->assertJsonPath('data.schedules.0.course.units', 1);

        $entry = $this->actingAs($secretary)
            ->getJson("/api/schedule-submissions/{$submission->id}/changes")
            ->assertJsonCount(1, 'data')
            ->json('data.0');
        $this->assertSame('revision_course_changed', $entry['action']);
        $this->assertEquals(['before' => 'Programming', 'after' => 'Advanced Programming'], $entry['course_changes']['course_name']);
        $this->assertEquals(['before' => 1, 'after' => 3], $entry['course_changes']['units']);
        $this->assertSame('Programming', $entry['changes'][0]['before']['course']['course_name']);
        $this->assertSame('Advanced Programming', $entry['changes'][0]['after']['course']['course_name']);
    }

    public function test_a_deleted_section_stays_in_the_submitted_version_and_its_history(): void
    {
        [, , , , $section, $secretary, $schedule, $submission] = $this->returnedVersion();

        $this->actingAs($secretary)->deleteJson("/api/sections/{$section->id}")->assertOk();
        $this->assertDatabaseMissing('sections', ['id' => $section->id]);

        $this->actingAs($secretary)
            ->getJson("/api/schedule-submissions/{$submission->id}/snapshot")
            ->assertJsonCount(1, 'data.schedules')
            ->assertJsonPath('data.schedules.0.id', $schedule->id)
            ->assertJsonPath('data.schedules.0.section.section_name', 'BSIT 1A');

        $entry = $this->actingAs($secretary)
            ->getJson("/api/schedule-submissions/{$submission->id}/changes")
            ->assertJsonCount(1, 'data')
            ->json('data.0');
        $this->assertSame('revision_section_deleted', $entry['action']);
        $this->assertSame('BSIT 1A', $entry['section']['section_name']);
        $this->assertSame('removed', $entry['changes'][0]['change']);
        $this->assertSame('BSIT 1A', $entry['changes'][0]['before']['section']['section_name']);
    }

    public function test_deleting_an_approved_section_removes_live_assignments_and_preserves_approval_history(): void
    {
        [$department, $semester, $room, $course, $section, $remaining] = $this->fixture();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $dean = $this->grantCapabilities(User::factory()->create(['role' => 'dean', 'department_id' => $department->id]));
        $vpaa = $this->grantCapabilities(User::factory()->create(['role' => 'vpaa']));
        $instructor = $this->instructor($department);
        $schedule = $this->schedule($department, $semester, $room, $course, $section, ['faculty_id' => $instructor->id]);
        $split = ScheduleSplit::create([
            'schedule_id' => $schedule->id, 'split_group_id' => 'approved-meeting', 'meeting_type' => 'lecture', 'meeting_index' => 1,
        ]);
        $ruleId = DB::table('department_course_rules')->insertGetId([
            'department_id' => $department->id, 'course_id' => $course->id, 'section_id' => $section->id,
        ]);
        $otherSchedule = $this->schedule($department, $semester, $room, $course, $remaining, ['day' => 'Tuesday']);
        $endpoint = "/api/departments/{$department->id}";
        $id = $this->actingAs($secretary)->postJson("{$endpoint}/submit-schedules", ['section_ids' => [$section->id, $remaining->id]])
            ->assertOk()->json('schedule_submission_id');
        $this->actingAs($dean)->postJson("{$endpoint}/approve-by-dean", $this->scheduleReviewPayload($id, 'dean'))->assertOk();
        $this->actingAs($vpaa)->postJson("{$endpoint}/approve-by-vpaa", $this->scheduleReviewPayload($id, 'vpaa'))->assertOk();
        $original = ScheduleSubmission::findOrFail($id)->getAttributes();
        $approval = SchedulingAuditLog::where('action', 'schedule_approved_by_vpaa')->sole();
        $retainedMeeting = $otherSchedule->refresh()->getAttributes();

        $initialData = '/api/initial-data?include=sections,schedules,schedule_submissions';
        $this->actingAs($secretary)->postJson('/api/sections', [
            'section_name' => 'BSIT 1C', 'year_level' => '1',
            'department_id' => $department->id, 'program_id' => $section->program_id,
        ])->assertCreated();
        $this->actingAs($secretary)->getJson($initialData)->assertOk()->assertJsonCount(2, 'schedules');
        $this->deleteJson("/api/sections/{$section->id}")->assertOk();
        $this->assertDatabaseMissing('sections', ['id' => $section->id]);
        $this->assertDatabaseMissing('schedules', ['id' => $schedule->id]);
        $this->assertDatabaseMissing('schedule_splits', ['id' => $split->id]);
        $this->assertDatabaseMissing('department_course_rules', ['id' => $ruleId]);
        $this->assertDatabaseHas('courses', ['id' => $course->id]);
        $this->assertDatabaseHas('faculties', ['id' => $instructor->id]);
        $this->assertDatabaseHas('rooms', ['id' => $room->id]);
        $this->assertSame($retainedMeeting, $otherSchedule->refresh()->getAttributes());
        $this->assertSame($original, ScheduleSubmission::findOrFail($id)->getAttributes());
        $this->assertDatabaseMissing('scheduling_audit_logs', ['action' => 'schedule_withdrawn']);
        $this->getJson($initialData)->assertOk()
            ->assertJsonCount(1, 'schedules')->assertJsonPath('schedules.0.id', $otherSchedule->id)
            ->assertJsonCount(1, 'schedule_submissions.0.sections')
            ->assertJsonPath('schedule_submissions.0.sections.0.id', $remaining->id);
        $this->getJson("/api/schedule-submissions/{$id}/snapshot")->assertOk()->assertJsonCount(2, 'data.schedules');
        $this->getJson("/api/schedule-submissions/{$id}/changes")->assertOk()
            ->assertJsonPath('data.0.changes.0.before.faculty_id', $instructor->id)
            ->assertJsonPath('data.0.changes.0.before.room_id', $room->id)
            ->assertJsonPath('data.0.changes.0.before.split_group_id', 'approved-meeting');

        $this->deleteJson("/api/sections/{$remaining->id}")->assertOk();
        $this->assertSame('approved', ScheduleSubmission::findOrFail($id)->status);
        $this->actingAs($vpaa)->getJson("/api/schedule-history/{$approval->history_version_id}")
            ->assertOk()->assertJsonPath('data.schedule_count', 2);
    }

    public function test_deleting_one_pending_section_clears_its_conflicts_and_allows_the_rest_to_be_approved(): void
    {
        [$department, $semester, $room, $course, $section, $remaining] = $this->fixture();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $dean = $this->grantCapabilities(User::factory()->create(['role' => 'dean', 'department_id' => $department->id]));
        $schedule = $this->schedule($department, $semester, $room, $course, $section);
        $other = $this->schedule($department, $semester, $room, $course, $remaining, ['day' => 'Tuesday']);
        $endpoint = "/api/departments/{$department->id}";
        $id = $this->actingAs($secretary)->postJson("{$endpoint}/submit-schedules", ['section_ids' => [$section->id, $remaining->id]])
            ->assertOk()->json('schedule_submission_id');

        $schedule->update(['day' => 'Tuesday']);
        $this->getJson('/api/conflicts')->assertOk()->assertJsonCount(1, 'conflicts');
        $this->deleteJson("/api/sections/{$section->id}")->assertOk();
        $this->getJson('/api/conflicts')->assertOk()->assertJsonCount(0, 'conflicts');
        $this->assertSame('pending_dean', ScheduleSubmission::findOrFail($id)->status);
        $this->assertSame('submitted', $other->refresh()->status);
        $this->actingAs($dean)->postJson("{$endpoint}/approve-by-dean", $this->scheduleReviewPayload($id, 'dean'))
            ->assertOk()->assertJsonPath('schedules_updated', 1);
        $this->assertSame('approved_by_dean', $other->refresh()->status);
    }

    public function test_deleting_the_last_section_pending_vpaa_review_closes_the_review_and_keeps_the_dean_decision(): void
    {
        [$department, $semester, $room, $course, $section, $unused] = $this->fixture();
        $unused->delete();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $dean = $this->grantCapabilities(User::factory()->create(['role' => 'dean', 'department_id' => $department->id]));
        $vpaa = $this->grantCapabilities(User::factory()->create(['role' => 'vpaa']));
        $this->schedule($department, $semester, $room, $course, $section);
        $endpoint = "/api/departments/{$department->id}";
        $id = $this->actingAs($secretary)->postJson("{$endpoint}/submit-schedules", ['section_ids' => [$section->id]])
            ->assertOk()->json('schedule_submission_id');
        $this->actingAs($dean)->postJson("{$endpoint}/approve-by-dean", $this->scheduleReviewPayload($id, 'dean'))->assertOk();
        $target = $this->actingAs($vpaa)->scheduleReviewPayload($id, 'vpaa');
        $before = ScheduleSubmission::findOrFail($id);

        $this->actingAs($secretary)->deleteJson("/api/sections/{$section->id}")->assertOk();
        $submission = $before->fresh();
        $this->assertSame('cancelled', $submission->status);
        $this->assertSame($before->only(['dean_reviewed_by', 'signatories', 'actor_snapshots']),
            $submission->only(['dean_reviewed_by', 'signatories', 'actor_snapshots']));
        $this->assertEquals($before->dean_reviewed_at, $submission->dean_reviewed_at);
        $this->assertNull($submission->withdrawn_at);
        $this->getJson("/api/schedule-submissions/{$id}/snapshot")->assertOk()->assertJsonCount(1, 'data.schedules');
        $this->actingAs($vpaa)->postJson("{$endpoint}/approve-by-vpaa", $target)->assertUnprocessable();
    }

    public function test_drafting_a_never_submitted_section_records_no_revision_history(): void
    {
        [$department, $semester, $room, $course, $section, $secondSection] = $this->fixture();
        $secondSection->delete();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $schedule = $this->schedule($department, $semester, $room, $course, $section, ['status' => 'draft']);

        $this->actingAs($secretary)->patchJson("/api/schedules/{$schedule->id}", ['day' => 'Thursday'])->assertOk();

        $this->assertDatabaseMissing('scheduling_audit_logs', ['action' => 'revision_schedules_changed']);
    }

    /** A section submitted and returned by the Dean, with one class. */
    private function returnedVersion(): array
    {
        [$department, $semester, $room, $course, $section, $secondSection] = $this->fixture();
        $secondSection->delete();
        $secretary = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $dean = $this->grantCapabilities(User::factory()->create(['role' => 'dean', 'department_id' => $department->id]));
        $schedule = $this->schedule($department, $semester, $room, $course, $section, ['status' => 'completed']);

        $this->actingAs($secretary)
            ->postJson("/api/departments/{$department->id}/submit-schedules", ['section_ids' => [$section->id]])
            ->assertOk();
        $this->actingAs($dean)
            ->postJson("/api/departments/{$department->id}/return-by-dean", $this->scheduleReviewPayload(ScheduleSubmission::query()->latest('id')->firstOrFail()->id, 'dean') + ['rejection_reason' => 'Move it.'])
            ->assertOk();

        return [$department, $semester, $room, $course, $section, $secretary, $schedule->refresh(), ScheduleSubmission::query()->latest('id')->firstOrFail()];
    }

    /** The schedule endpoints drop the cached /initial-data on every write; a direct model edit must too. */
    private function editedDirectly(): void
    {
        ApiCache::forgetGroups(['initial.data']);
    }

    private function assertSectionStatus(User $user, Sections $section, string $submission, string $revision): void
    {
        $row = collect($this->actingAs($user)->getJson('/api/initial-data')->assertOk()->json('sections'))
            ->firstWhere('id', $section->id);
        $this->assertNotNull($row);
        $this->assertSame(
            [$submission, $revision],
            [$row['submission_status'], $row['revision_status']],
        );
    }

    public function test_another_department_cannot_read_a_submission_snapshot(): void
    {
        [$department, $semester, , , $firstSection] = $this->fixture();
        $other = Departments::create(['department_name' => 'Nursing', 'department_code' => 'CON']);
        Program::create(['department_id' => $other->id, 'code' => 'BSN', 'name' => 'Nursing']);
        $outsider = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $other->id]));
        $submission = $this->submission($department, $semester, [$firstSection], 'withdrawn');

        $this->actingAs($outsider)
            ->getJson("/api/schedule-submissions/{$submission->id}/snapshot")
            ->assertForbidden();
    }

    public static function historicalInstructorNames(): array
    {
        return [
            'missing legacy descriptors' => [[], null],
            'recorded instructor only' => [['faculty_name' => 'Original Instructor'], 'Original Instructor'],
            'recorded descriptors' => [['course_code' => 'IT 101', 'faculty_name' => 'Original Instructor'], 'Original Instructor'],
        ];
    }

    #[DataProvider('historicalInstructorNames')]
    public function test_submission_history_never_reconstructs_an_instructor_identity_from_the_current_profile(array $metadata, ?string $expectedName): void
    {
        [$department, $semester, $room, $course, $section] = $this->fixture();
        $viewer = $this->grantCapabilities(User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]));
        $instructor = $this->instructor($department);
        $instructor->update(['first_name' => 'Original', 'last_name' => 'Instructor']);
        $schedule = $this->schedule($department, $semester, $room, $course, $section, ['faculty_id' => $instructor->id]);
        $version = ScheduleHistoryVersion::create([
            'department_id' => $department->id, 'semester_id' => $semester->id, 'actor_user_id' => $viewer->id,
            'action' => 'schedule_submitted', 'source' => 'department_workflow',
        ]);
        ScheduleHistoryItem::create([
            'history_version_id' => $version->id, 'original_schedule_id' => $schedule->id,
            'before_snapshot' => $schedule->getAttributes(), 'after_snapshot' => $schedule->getAttributes(),
            'snapshot_metadata' => $metadata,
        ]);
        $submission = $this->submission($department, $semester, [$section], 'rejected_by_dean', ['snapshot_version_id' => $version->id]);
        SchedulingAuditLog::create([
            'department_id' => $department->id, 'semester_id' => $semester->id, 'user_id' => $viewer->id,
            'history_version_id' => $version->id, 'schedule_submission_id' => $submission->id,
            'action' => RevisionChangeRecorder::SCHEDULES_CHANGED,
        ]);
        $assertIdentity = function () use ($viewer, $submission, $instructor, $expectedName): void {
            $snapshot = $this->actingAs($viewer)
                ->getJson("/api/schedule-submissions/{$submission->id}/snapshot")->assertOk();
            $snapshot->assertJsonPath('data.schedules.0.faculty_id', $instructor->id)
                ->assertJsonPath('data.schedules.0.faculty.first_name', $expectedName)
                ->assertJsonPath('data.schedules.0.faculty_identity_source', $expectedName === null ? 'unavailable' : 'recorded_snapshot');
            $changes = $this->getJson("/api/schedule-submissions/{$submission->id}/changes")->assertOk();
            foreach (['before', 'after'] as $side) {
                $changes->assertJsonPath("data.0.changes.0.{$side}.faculty.first_name", $expectedName);
            }
        };
        $assertIdentity();
        $instructor->update(['first_name' => 'Renamed']);
        $assertIdentity();
        $instructor->delete();
        $replacement = $this->instructor($department);
        $assertIdentity();
        $this->assertNotSame($instructor->id, $replacement->id);
    }

    private function instructor(Departments $department): Faculty
    {
        return Faculty::create([
            'first_name' => 'Withdraw',
            'last_name' => 'Instructor',
            'employment_type' => 'full-time',
            'max_units' => 18,
            'department_id' => $department->id,
            'status' => 'active',
        ]);
    }

    private function fixture(): array
    {
        $department = Departments::create([
            'department_name' => 'Information Technology',
            'department_code' => 'CIT',
        ]);
        // Schedule capabilities and section scheduling both require the
        // department to own a program.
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
        $firstSection = Sections::create([
            'section_name' => 'BSIT 1A',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $department->id,
            'program_id' => $program->id,
            'semester_id' => $semester->id,
            'status' => 'active',
        ]);
        $secondSection = Sections::create([
            'section_name' => 'BSIT 1B',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $department->id,
            'program_id' => $program->id,
            'semester_id' => $semester->id,
            'status' => 'active',
        ]);

        return [$department, $semester, $room, $course, $firstSection, $secondSection];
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

    private function submission(
        Departments $department,
        Semester $semester,
        array $sections,
        string $status,
        array $overrides = [],
    ): ScheduleSubmission {
        $submission = ScheduleSubmission::create(array_merge([
            'department_id' => $department->id,
            'semester_id' => $semester->id,
            'revision_number' => ((int) ScheduleSubmission::query()
                ->where('department_id', $department->id)
                ->where('semester_id', $semester->id)
                ->max('revision_number')) + 1,
            'status' => $status,
            'submitted_at' => now(),
        ], $overrides));
        $submission->sections()->attach(
            collect($sections)->map(static fn (Sections $section): int => $section->id)->all(),
            ['state' => 'included'],
        );

        return $submission->load('sections');
    }
}
