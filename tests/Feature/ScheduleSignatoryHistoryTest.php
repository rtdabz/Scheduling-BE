<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Departments;
use App\Models\Faculty;
use App\Models\InstitutionSetting;
use App\Models\Program;
use App\Models\Rooms;
use App\Models\Schedule;
use App\Models\ScheduleHistoryItem;
use App\Models\ScheduleHistoryVersion;
use App\Models\ScheduleSubmission;
use App\Models\Sections;
use App\Models\Semester;
use App\Models\User;
use App\Services\Scheduling\ScheduleSignatories;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * The signature block of a submitted schedule names the officials who prepared, reviewed, recommended,
 * and approved it. Replacing an official or editing their account must not rewrite past schedules.
 */
class ScheduleSignatoryHistoryTest extends TestCase
{
    use RefreshDatabase;

    private Departments $department;

    private Semester $semester;

    private Sections $section;

    private User $programHead;

    private User $dean;

    private User $vpaa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->department = Departments::create(['department_name' => 'Information Technology', 'department_code' => 'CIT']);
        $program = Program::create(['department_id' => $this->department->id, 'code' => 'BSIT', 'name' => 'Information Technology']);
        $this->semester = Semester::create(['academic_year' => '2026-2027', 'semester' => '1st', 'is_active' => true, 'is_enabled' => true]);
        $room = Rooms::create(['room_code' => 'CIT 101', 'room_type' => 'lecture', 'status' => 'available', 'department_id' => $this->department->id]);
        $course = Course::create([
            'course_code' => 'IT 101', 'course_name' => 'Programming', 'lecture_hours' => 1, 'lab_hours' => 0, 'units' => 1,
            'course_category' => 'major', 'room_type_required' => 'lecture', 'year_level' => '1', 'semester' => '1st',
            'department_id' => $this->department->id, 'status' => 'active',
        ]);
        $this->section = Sections::create([
            'section_name' => 'BSIT 1A', 'year_level' => '1', 'semester' => '1st', 'department_id' => $this->department->id,
            'program_id' => $program->id, 'semester_id' => $this->semester->id, 'status' => 'active',
        ]);
        $this->programHead = $this->grantCapabilities(User::factory()->create([
            'role' => 'program_head', 'name' => 'Paula Head', 'department_id' => $this->department->id, 'program_id' => $program->id,
        ]));
        $this->dean = User::factory()->create(['role' => 'dean', 'name' => 'Diego Dean', 'department_id' => $this->department->id]);
        $this->vpaa = User::factory()->create(['role' => 'vpaa', 'name' => 'Vera Vpaa', 'department_id' => null]);
        InstitutionSetting::current()->update(['president_name' => 'Olivia President', 'president_title' => 'OIC-College President']);

        $this->actingAs($this->programHead);
        Schedule::create([
            'semester_id' => $this->semester->id, 'section_id' => $this->section->id, 'course_id' => $course->id, 'room_id' => $room->id,
            'department_id' => $this->department->id, 'day' => 'Monday', 'start_time' => '08:00', 'end_time' => '09:00',
            'mode' => 'on-site', 'status' => 'completed',
        ]);
    }

    public function test_an_approved_schedule_keeps_its_officials_after_they_are_replaced_or_renamed(): void
    {
        $submissionId = $this->submit();
        $this->actingAs($this->dean)->postJson($this->url('approve-by-dean'), $this->scheduleReviewPayload($submissionId, 'dean'))->assertOk();
        $this->actingAs($this->vpaa)->postJson($this->url('approve-by-vpaa'), $this->scheduleReviewPayload($submissionId, 'vpaa'))->assertOk();

        $this->replaceAllOfficials();

        $expected = ['Paula Head', 'Diego Dean', 'Vera Vpaa', 'Olivia President'];
        $this->assertSame($expected, $this->names(ScheduleSubmission::find($submissionId)->signatories));
        $this->assertSame('OIC-College President', ScheduleSubmission::find($submissionId)->signatories['approved']['title']);

        $payload = $this->actingAs($this->newVpaa())->getJson('/api/initial-data?approval_queue=1')->assertOk();
        $this->assertSame($expected, $this->names($payload->json("schedule_signatories.{$submissionId}")));
        $schedule = collect($payload->json('schedules'))->firstWhere('section_id', $this->section->id);
        $this->assertSame($submissionId, $schedule['signatories_submission_id']);

        $history = collect($this->getJson('/api/schedule-history?type=approved')->assertOk()->json('data'));
        // Schedule History lists only the final (VPAA) approval; the Dean's review is recorded on it.
        $this->assertCount(1, $history);
        $vpaaStep = $history->firstWhere('action', 'schedule_approved_by_vpaa');
        $this->assertSame($expected, $this->names($vpaaStep['signatories']));
        $this->assertSame('Diego Dean', $vpaaStep['signatories']['reviewed']['name']);
    }

    public function test_reports_and_load_sheets_print_the_recorded_officials_after_they_change(): void
    {
        $submissionId = $this->submit();
        $this->actingAs($this->dean)->postJson($this->url('approve-by-dean'), $this->scheduleReviewPayload($submissionId, 'dean'))->assertOk();
        $this->actingAs($this->vpaa)->postJson($this->url('approve-by-vpaa'), $this->scheduleReviewPayload($submissionId, 'vpaa'))->assertOk();
        $faculty = Faculty::create(['first_name' => 'Assigned', 'last_name' => 'Instructor', 'department_id' => $this->department->id,
            'employment_type' => 'full-time', 'status' => 'active']);
        Schedule::query()->update(['faculty_id' => $faculty->id, 'faculty_assignment_done' => true, 'status' => 'finalized']);

        $this->replaceAllOfficials();
        $expected = ['Paula Head', 'Diego Dean', 'Vera Vpaa', 'Olivia President'];

        $report = $this->actingAs($this->newVpaa())->getJson("/api/reports/departments/{$this->department->id}")->assertOk();
        $this->assertSame($submissionId, $report->json('schedules.0.signatories_submission_id'));
        $this->assertSame($expected, $this->names($report->json("schedule_signatories.{$submissionId}")));

        $rows = $this->getJson("/api/schedules?faculty_id={$faculty->id}&semester_id=active&with_signatories=1")->assertOk();
        $this->assertSame($expected, $this->names($rows->json('0.signatories')));
        $this->assertArrayNotHasKey('signatories', $this->getJson("/api/schedules?faculty_id={$faculty->id}")->json('0'));
        $this->assertSame($expected, $this->names(ScheduleSubmission::find($submissionId)->signatories));
    }

    public function test_reports_leave_unsubmitted_rows_unsigned(): void
    {
        $report = $this->actingAs($this->vpaa)->getJson("/api/reports/departments/{$this->department->id}")->assertOk();
        $this->assertNull(collect($report->json('schedules'))->firstWhere('signatories_submission_id', '!=', null));
        $this->assertSame([], (array) $report->json('schedule_signatories'));
    }

    public function test_a_returned_schedule_keeps_the_dean_who_returned_it(): void
    {
        $submissionId = $this->submit();
        $this->actingAs($this->dean)->postJson($this->url('return-by-dean'), $this->scheduleReviewPayload($submissionId, 'dean') + [
            'rejection_reason' => 'Fix Monday.',
        ])->assertOk();

        $this->replaceAllOfficials();

        $this->assertSame(['Paula Head', 'Diego Dean', 'Vera Vpaa', 'Olivia President'], $this->names(ScheduleSubmission::find($submissionId)->signatories));
        $version = ScheduleHistoryVersion::query()->where('action', 'schedule_returned_by_dean')->sole();
        $this->assertSame('Diego Dean', $version->signatories['reviewed']['name']);
        $payload = $this->actingAs($this->programHead)->getJson('/api/initial-data')->assertOk();
        $schedule = collect($payload->json('schedules'))->firstWhere('section_id', $this->section->id);
        $this->assertSame($submissionId, $schedule['signatories_submission_id']);
        $this->assertSame('Diego Dean', $payload->json("schedule_signatories.{$submissionId}.reviewed.name"));
    }

    public function test_a_finalized_semester_snapshot_preserves_the_original_signatories_after_officials_change(): void
    {
        $submissionId = $this->submit();
        $this->actingAs($this->dean)->postJson($this->url('approve-by-dean'), $this->scheduleReviewPayload($submissionId, 'dean'))->assertOk();
        $this->actingAs($this->vpaa)->postJson($this->url('approve-by-vpaa'), $this->scheduleReviewPayload($submissionId, 'vpaa'))->assertOk();
        $recorded = ScheduleSubmission::findOrFail($submissionId)->signatories;
        $faculty = Faculty::create(['first_name' => 'Assigned', 'last_name' => 'Instructor', 'department_id' => $this->department->id,
            'employment_type' => 'full-time', 'status' => 'active']);
        Schedule::query()->update(['faculty_id' => $faculty->id, 'faculty_assignment_done' => true, 'status' => 'finalized']);
        $this->replaceAllOfficials();
        $next = Semester::create(['academic_year' => '2026-2027', 'semester' => '2nd', 'is_active' => false, 'is_enabled' => true]);

        $this->actingAs($this->newVpaa())->patchJson('/api/semesters/'.$next->id.'/activate')->assertOk();

        $listed = $this->getJson('/api/schedule-history?type=archived&semester_id='.$this->semester->id)->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.signatories', null);
        $response = $this->getJson('/api/schedule-history/'.$listed->json('data.0.id'))->assertOk()
            ->assertJsonPath('data.signatories', null)
            ->assertJsonPath('data.snapshots.0.snapshot.faculty_id', $faculty->id)
            ->assertJsonPath('data.snapshots.0.snapshot.status', 'finalized');
        $this->assertSame($recorded, $response->json('data.snapshots.0.snapshot.signatories'));
        $this->assertSame(['Paula Head', 'Diego Dean', 'Vera Vpaa', 'Olivia President'], $this->names($response->json('data.snapshots.0.snapshot.signatories')));
        $this->assertSame($recorded, ScheduleSubmission::findOrFail($submissionId)->signatories);
    }

    public function test_semester_snapshots_keep_each_sections_latest_included_signatories_without_guessing_missing_names(): void
    {
        $second = $this->section->replicate()->fill(['section_name' => 'BSIT 1B']);
        $second->save();
        $legacy = $this->section->replicate()->fill(['section_name' => 'BSIT 1C']);
        $legacy->save();
        $original = Schedule::query()->sole();
        foreach ([$second, $legacy] as $section) {
            $original->replicate()->fill(['section_id' => $section->id])->save();
        }
        Schedule::query()->update(['status' => 'approved']);
        $old = ['prepared' => [], 'reviewed' => ['name' => 'Original Dean', 'title' => 'Dean'],
            'recommended' => null, 'approved' => null, 'frozen' => true];
        $new = [...$old, 'reviewed' => ['name' => 'Successor Dean', 'title' => 'Dean']];
        $firstSubmission = ScheduleSubmission::create(['department_id' => $this->department->id, 'semester_id' => $this->semester->id,
            'revision_number' => 1, 'status' => 'partially_withdrawn', 'signatories' => $old]);
        $firstSubmission->sections()->attach([$this->section->id => ['state' => 'included'], $second->id => ['state' => 'withdrawn'], $legacy->id => ['state' => 'included']]);
        $secondSubmission = ScheduleSubmission::create(['department_id' => $this->department->id, 'semester_id' => $this->semester->id,
            'revision_number' => 2, 'status' => 'approved', 'signatories' => $new]);
        $secondSubmission->sections()->attach([$second->id => ['state' => 'included'], $this->section->id => ['state' => 'withdrawn']]);
        $legacySubmission = ScheduleSubmission::create(['department_id' => $this->department->id, 'semester_id' => $this->semester->id,
            'revision_number' => 3, 'status' => 'approved', 'signatories' => null]);
        $legacySubmission->sections()->attach($legacy->id, ['state' => 'included']);
        $next = Semester::create(['academic_year' => '2026-2027', 'semester' => '2nd', 'is_active' => false, 'is_enabled' => true]);

        $this->actingAs($this->vpaa)->patchJson('/api/semesters/'.$next->id.'/activate')->assertOk();

        $archivedId = $this->getJson('/api/schedule-history?type=archived')->assertOk()->json('data.0.id');
        $snapshots = collect($this->getJson('/api/schedule-history/'.$archivedId)->assertOk()->json('data.snapshots'))->keyBy('section_id');
        $this->assertSame($old, $snapshots[$this->section->id]['snapshot']['signatories']);
        $this->assertSame($new, $snapshots[$second->id]['snapshot']['signatories']);
        $this->assertNull($snapshots[$legacy->id]['snapshot']['signatories']);
    }

    public function test_legacy_snapshot_recovers_only_verifiable_approval_signatories(): void
    {
        $section = $this->section;
        $course = Schedule::query()->sole()->course_id;
        $signature = ['reviewed' => ['name' => 'Recorded Dean', 'acted_at' => now()->subMinute()->toIso8601String()], 'frozen' => true];
        $attributes = [
            'semester_id' => $this->semester->id, 'department_id' => $this->department->id,
            'academic_year' => $this->semester->academic_year, 'semester' => $this->semester->semester,
        ];
        $class = ['section_id' => $section->id, 'course_id' => $course];
        $approval = ScheduleHistoryVersion::create($attributes + [
            'source' => 'department_workflow', 'action' => 'schedule_approved_by_vpaa', 'signatories' => $signature,
        ]);
        foreach ([100, 101, 102, 103] as $id) {
            ScheduleHistoryItem::create([
                'history_version_id' => $approval->id, 'original_schedule_id' => $id, 'after_snapshot' => $class,
            ]);
        }
        $unsignedApproval = ScheduleHistoryVersion::create($attributes + [
            'source' => 'department_workflow', 'action' => 'schedule_approved_by_vpaa',
        ]);
        ScheduleHistoryItem::create([
            'history_version_id' => $unsignedApproval->id, 'original_schedule_id' => 103, 'after_snapshot' => $class,
        ]);
        $archive = ScheduleHistoryVersion::create($attributes + ['source' => 'semester_change', 'action' => 'schedule_semester_archived']);
        $items = [
            100 => $class,
            101 => array_replace($class, ['course_id' => $course + 999]),
            102 => $class + ['signatories' => null],
            103 => $class,
        ];
        foreach ($items as $id => $snapshot) {
            ScheduleHistoryItem::create([
                'history_version_id' => $archive->id, 'original_schedule_id' => $id, 'after_snapshot' => $snapshot,
            ]);
        }

        $url = "/api/schedule-history/{$archive->id}";
        $this->actingAs($this->vpaa)->getJson($url)->assertOk()
            ->assertJsonPath('data.snapshots.0.snapshot.signatories', $signature)
            ->assertJsonPath('data.snapshots.0.signatories_provenance.source_history_version_id', $approval->id)
            ->assertJsonPath('data.snapshots.1.signatories_provenance.status', 'unavailable')
            ->assertJsonPath('data.snapshots.2.signatories_provenance.status', 'unavailable')
            ->assertJsonPath('data.snapshots.3.signatories_provenance.status', 'unavailable');
        $this->getJson($url.'/export')->assertOk()
            ->assertJsonPath('approval.section_signatories.0.signatories', $signature)
            ->assertJsonPath('approval.section_signatories.0.status', 'recovered_from_approval')
            ->assertJsonPath('approval.section_signatories.1.status', 'unavailable');
        $this->assertSame($items, $archive->items()->orderBy('id')->get()->pluck('after_snapshot', 'original_schedule_id')->all());
    }

    public function test_an_official_replaced_before_acting_is_succeeded_by_the_new_one(): void
    {
        $submissionId = $this->submit();
        $this->dean->update(['is_active' => false]);
        $newDean = User::factory()->create(['role' => 'dean', 'name' => 'Nadia Dean', 'department_id' => $this->department->id]);

        $payload = $this->actingAs($newDean)->getJson('/api/initial-data?approval_queue=1')->assertOk();
        $this->assertSame('Nadia Dean', $payload->json("schedule_signatories.{$submissionId}.reviewed.name"));

        $this->postJson($this->url('approve-by-dean'), $this->scheduleReviewPayload($submissionId, 'dean'))->assertOk();
        $newDean->update(['name' => 'Nadia Renamed']);

        $this->assertSame('Nadia Dean', ScheduleSubmission::find($submissionId)->signatories['reviewed']['name']);
    }

    public function test_a_recalled_and_resubmitted_schedule_records_each_revision_separately(): void
    {
        $firstId = $this->submit();
        $this->actingAs($this->dean)->postJson($this->url('approve-by-dean'), $this->scheduleReviewPayload($firstId, 'dean'))->assertOk();
        $this->actingAs($this->grantCapabilities($this->programHead))
            ->postJson($this->url('withdraw-submission'), ['section_ids' => [$this->section->id]])->assertOk();

        $this->replaceAllOfficials();
        $this->programHead->update(['name' => 'Paula Married']);
        $secondId = $this->submit();

        $first = ScheduleSubmission::find($firstId);
        $this->assertSame('withdrawn', $first->status);
        $this->assertSame(['Paula Head', 'Diego Dean', 'Vera Vpaa', 'Olivia President'], $this->names($first->signatories));
        $recall = ScheduleHistoryVersion::query()->where('action', 'schedule_withdrawn')->sole();
        $this->assertSame('Diego Dean', $recall->signatories['reviewed']['name']);

        $this->assertNotSame($firstId, $secondId);
        $this->assertSame(['Paula Married', 'Nadia Dean', 'Nico Vpaa', 'Omar President'], $this->names(ScheduleSubmission::find($secondId)->signatories));
    }

    public function test_closed_legacy_submissions_never_guess_missing_historical_signatories(): void
    {
        $submission = ScheduleSubmission::findOrFail($this->submit());
        $service = app(ScheduleSignatories::class);
        $template = $submission;
        foreach (['approved', 'rejected_by_dean', 'rejected_by_vpaa', 'withdrawn', 'partially_withdrawn'] as $index => $status) {
            $submission = $template->replicate()->forceFill(['revision_number' => 100 + $index, 'status' => $status, 'vpaa_reviewed_at' => $status === 'partially_withdrawn' ? now() : null, 'signatories' => null]);
            $submission->save();
            $before = $service->resolve($submission->fresh());
            $this->assertSame(['', null, null, null], $this->names($before));
            $this->assertTrue($before['frozen']);

            InstitutionSetting::current()->update(['president_name' => 'New President', 'president_title' => 'New Designation']);
            $this->assertSame($before, $service->resolve($submission->fresh()));
            $this->assertNull($submission->fresh()->signatories);
        }
    }

    public function test_pending_documents_follow_the_current_president_without_rewriting_history(): void
    {
        $submission = ScheduleSubmission::findOrFail($this->submit());
        $stored = $submission->signatories;
        InstitutionSetting::current()->update(['president_name' => 'New President', 'president_title' => 'New Designation']);

        $resolved = app(ScheduleSignatories::class)->resolve($submission);
        $this->assertSame('New President', $resolved['approved']['name']);
        $this->assertSame('New Designation', $resolved['approved']['title']);
        $this->assertSame($stored, $submission->fresh()->signatories);

        $submission = $submission->replicate()->forceFill(['revision_number' => 100, 'signatories' => null]);
        $submission->save();
        $this->assertSame('New President', app(ScheduleSignatories::class)->resolve($submission->fresh())['approved']['name']);

        $submission->update(['status' => 'partially_withdrawn']);
        $this->assertSame('New President', app(ScheduleSignatories::class)->resolve($submission->fresh())['approved']['name']);
    }

    public function test_delegated_review_of_a_vacant_dean_slot_never_stamps_the_inactive_predecessor(): void
    {
        $submissionId = $this->submit();
        $this->dean->update(['is_active' => false]);
        $this->actingAs($this->vpaa)->postJson($this->url('approve-by-dean'), $this->scheduleReviewPayload($submissionId, 'dean'))->assertOk();
        $recorded = ScheduleSubmission::findOrFail($submissionId)->signatories;
        $this->assertSame('Not recorded', $recorded['reviewed']['name']);
        $this->assertNull($recorded['reviewed']['user_id']);
        $this->assertSame($this->vpaa->id, $recorded['reviewed']['action_actor']['id']);
        User::factory()->create(['role' => 'dean', 'name' => 'Replacement Dean', 'department_id' => $this->department->id]);
        $this->assertSame($recorded['reviewed'], app(ScheduleSignatories::class)->stored(ScheduleSubmission::findOrFail($submissionId))['reviewed']);
    }

    public function test_completed_dean_slot_cannot_be_changed_while_awaiting_vpaa(): void
    {
        $id = $this->submit();
        $this->actingAs($this->dean)->postJson($this->url('approve-by-dean'), $this->scheduleReviewPayload($id, 'dean'))->assertOk();
        $recorded = ScheduleSubmission::findOrFail($id)->signatories;
        $this->assertFalse($recorded['frozen']);
        $altered = $recorded;
        $altered['reviewed']['name'] = 'Replacement Actor';
        try {
            DB::table('schedule_submissions')->where('id', $id)->update(['signatories' => json_encode($altered)]);
            $this->fail('An already completed approval slot was replaced.');
        } catch (QueryException) {
            $this->assertSame($recorded, ScheduleSubmission::findOrFail($id)->signatories);
        }
    }

    public function test_course_hours_are_locked_during_both_approval_stages(): void
    {
        $course = Course::firstOrFail();
        $office = $this->grantCapabilities(User::factory()->create(['role' => 'secretary', 'department_id' => $this->department->id]));
        $submissionId = $this->submit();

        $this->actingAs($office)->putJson("/api/courses/{$course->id}", ['lecture_hours' => 2])
            ->assertConflict()->assertJsonPath('affected_sections.0.approval_status', 'pending review');
        $this->actingAs($this->dean)->postJson($this->url('approve-by-dean'), $this->scheduleReviewPayload($submissionId, 'dean'))->assertOk();
        $this->actingAs($office)->putJson("/api/courses/{$course->id}", ['lecture_hours' => 2])->assertConflict();
        $this->assertSame(1, (int) $course->refresh()->lecture_hours);

        $this->actingAs($this->vpaa)->postJson($this->url('return-by-vpaa'),
            $this->scheduleReviewPayload($submissionId, 'vpaa') + ['rejection_reason' => 'Review the number of lecture hours.'])->assertOk();
        $this->actingAs($office)->putJson("/api/courses/{$course->id}", ['lecture_hours' => 2])->assertOk();
        $this->assertSame(2, (int) $course->refresh()->lecture_hours);
    }

    #[TestWith(['dean'])]
    #[TestWith(['vpaa'])]
    public function test_approval_refuses_course_hour_changes_since_the_submitted_snapshot(string $stage): void
    {
        $submissionId = $this->submit();
        if ($stage === 'vpaa') {
            $this->actingAs($this->dean)->postJson($this->url('approve-by-dean'), $this->scheduleReviewPayload($submissionId, 'dean'))->assertOk();
        }

        Course::query()->update(['lecture_hours' => 2]);
        $this->actingAs($stage === 'dean' ? $this->dean : $this->vpaa)
            ->postJson($this->url("approve-by-{$stage}"), $this->scheduleReviewPayload($submissionId, $stage))
            ->assertUnprocessable()->assertJsonPath('error_code', 'course_hours_changed');
        $this->assertSame("pending_{$stage}", ScheduleSubmission::findOrFail($submissionId)->status);
    }

    private function submit(): int
    {
        return (int) $this->actingAs($this->programHead)
            ->postJson($this->url('submit-schedules'))
            ->assertOk()
            ->json('schedule_submission_id');
    }

    private function url(string $action): string
    {
        return "/api/departments/{$this->department->id}/{$action}";
    }

    /** Rename the preparer, replace the Dean and VPAA, and change the President setting. */
    private function replaceAllOfficials(): void
    {
        $this->programHead->update(['name' => 'Paula Renamed']);
        $this->dean->update(['name' => 'Diego Renamed', 'is_active' => false]);
        User::factory()->create(['role' => 'dean', 'name' => 'Nadia Dean', 'department_id' => $this->department->id]);
        $this->vpaa->update(['name' => 'Vera Renamed', 'is_active' => false]);
        $this->newVpaa();
        InstitutionSetting::current()->update(['president_name' => 'Omar President', 'president_title' => 'College President']);
    }

    private function newVpaa(): User
    {
        return User::query()->where('name', 'Nico Vpaa')->first()
            ?? User::factory()->create(['role' => 'vpaa', 'name' => 'Nico Vpaa', 'department_id' => null]);
    }

    private function names(?array $signatories): array
    {
        return [
            collect($signatories['prepared'] ?? [])->pluck('name')->implode(' / '),
            $signatories['reviewed']['name'] ?? null,
            $signatories['recommended']['name'] ?? null,
            $signatories['approved']['name'] ?? null,
        ];
    }
}
