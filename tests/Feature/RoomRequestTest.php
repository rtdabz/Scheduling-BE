<?php

namespace Tests\Feature;

use App\Http\Controllers\Rooms\RoomRequestController;
use App\Jobs\DeliverSystemNotifications;
use App\Models\Course;
use App\Models\Curriculum;
use App\Models\Departments;
use App\Models\Faculty;
use App\Models\Program;
use App\Models\RoomRecoveryCase;
use App\Models\RoomRequest;
use App\Models\Rooms;
use App\Models\Schedule;
use App\Models\ScheduleHistoryItem;
use App\Models\ScheduleHistoryVersion;
use App\Models\ScheduleSubmission;
use App\Models\SchedulingAuditLog;
use App\Models\Sections;
use App\Models\Semester;
use App\Models\SystemNotification;
use App\Models\User;
use App\Services\ScheduleHistoryRecorder;
use App\Services\Scheduling\Domain\GenerationConfiguration;
use App\Services\Scheduling\Domain\ScheduleRow;
use App\Services\Scheduling\Engine\Constraints\SchedulingConstraintKernel;
use App\Services\Scheduling\Engine\RuleEngine;
use App\Services\Scheduling\Generation\GenerateSchedulePlan;
use App\Services\Scheduling\Support\SchedulingSnapshotRepository;
use App\Services\SystemNotificationService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A secretary borrowing another department's vacant room. The owning
 * department's secretary decides; the VPAA is only notified.
 *
 * The workflow tests cover who may ask and decide and when a room counts as
 * vacant. The parity tests matter most: once a grant is approved, the
 * validator and the generator must agree on exactly which placements it opens.
 */
class RoomRequestTest extends TestCase
{
    use RefreshDatabase;

    /** The department office role under test; the tests/Feature/DirectorParity subclasses override it. */
    protected string $officeRole = 'secretary';

    /** Every secretary inherits `room.request`; a dean of the same department does not. */
    public function test_an_account_without_the_capability_cannot_request_a_room(): void
    {
        $f = $this->fixture();
        $dean = User::factory()->create(['role' => 'dean', 'department_id' => $f['secretary']->department_id]);

        $this->actingAs($dean)
            ->postJson('/api/room-requests', $this->payload($f))
            ->assertForbidden();
    }

    public function test_secretary_requests_another_departments_room_and_its_secretary_is_asked(): void
    {
        $f = $this->fixture();

        $this->actingAs($f['secretary'])
            ->postJson('/api/room-requests', $this->payload($f))
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.room.room_code', 'RM-1')
            ->assertJsonPath('data.requesting_department.code', 'CIT')
            ->assertJsonPath('data.owner_department.code', 'CAS')
            ->assertJsonPath('data.windows.0.start_time', '11:00');

        $this->assertTrue(SystemNotification::query()
            ->where('user_id', $f['ownerSecretary']->id)
            ->where('type', 'room_request_submitted')
            ->exists());
        $this->assertTrue(SystemNotification::query()
            ->where('user_id', $f['vpaa']->id)
            ->where('type', 'room_request_submitted')
            ->exists(), 'The VPAA was not told about the request.');
    }

    /** A Program Head requests rooms for their own program only; the owning department's office decides. */
    public function test_a_program_head_requests_rooms_for_their_own_program(): void
    {
        $f = $this->fixture();
        $bsit = Program::query()->where('code', 'BSIT')->firstOrFail();
        $bsba = Program::create(['department_id' => $f['requester']->id, 'code' => 'BSBA', 'name' => 'Business Administration']);
        $requesterHead = User::factory()->create(['role' => 'program_head', 'department_id' => $f['requester']->id, 'program_id' => $bsit->id]);
        $ownerHead = User::factory()->create(['role' => 'program_head', 'department_id' => $f['owner']->id]);

        $this->actingAs($requesterHead)
            ->postJson('/api/room-requests', [...$this->payload($f), 'program_id' => $bsba->id])
            ->assertForbidden();

        $id = $this->actingAs($requesterHead)->postJson('/api/room-requests', $this->payload($f))
            ->assertCreated()
            ->assertJsonPath('data.requesting_program.code', 'BSIT')
            ->json('data.id');
        $this->assertTrue(SystemNotification::query()->where('user_id', $f['ownerSecretary']->id)->where('type', 'room_request_submitted')->exists());
        $this->assertTrue(SystemNotification::query()->where('user_id', $f['vpaa']->id)->where('type', 'room_request_submitted')->exists());

        // The office sees the request but does not act for the Program Head's program.
        $this->actingAs($f['secretary'])->getJson('/api/room-requests')->assertOk()->assertJsonPath('0.can_cancel', false);
        $this->actingAs($f['secretary'])->postJson("/api/room-requests/{$id}/cancel")->assertForbidden();

        // Deciding stays with the owning department's office.
        $this->actingAs($ownerHead)->postJson("/api/room-requests/{$id}/approve")->assertForbidden();
        $this->actingAs($f['ownerSecretary'])->postJson("/api/room-requests/{$id}/approve")->assertOk();
        $this->assertTrue(SystemNotification::query()->where('user_id', $requesterHead->id)->where('type', 'room_request_approved')->exists());
        $this->assertFalse(SystemNotification::query()->where('user_id', $ownerHead->id)->where('type', 'like', 'room_request_%')->exists());

        $this->actingAs($requesterHead)->getJson('/api/room-requests')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.can_cancel', true);
        $this->actingAs($requesterHead)->postJson("/api/room-requests/{$id}/cancel")->assertOk();
    }

    /** The office requests rooms for programs without a Program Head, and takes a program over when its head leaves. */
    public function test_the_office_requests_rooms_only_for_programs_without_a_program_head(): void
    {
        $f = $this->fixture();
        $bsit = Program::query()->where('code', 'BSIT')->firstOrFail();
        $bsba = Program::create(['department_id' => $f['requester']->id, 'code' => 'BSBA', 'name' => 'Business Administration']);
        $head = User::factory()->create(['role' => 'program_head', 'department_id' => $f['requester']->id, 'program_id' => $bsit->id]);

        $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))
            ->assertStatus(422)
            ->assertJsonValidationErrors('program_id');
        $this->actingAs($f['secretary'])->postJson('/api/room-requests', [...$this->payload($f), 'program_id' => $bsit->id])
            ->assertForbidden();
        $this->actingAs($f['secretary'])->postJson('/api/room-requests', [...$this->payload($f), 'program_id' => $bsba->id])
            ->assertCreated()
            ->assertJsonPath('data.requesting_program.code', 'BSBA');

        $id = $this->actingAs($head)->postJson('/api/room-requests', $this->payload($f))->assertCreated()->json('data.id');

        $head->update(['is_active' => false]);
        $this->actingAs($f['secretary'])->postJson("/api/room-requests/{$id}/cancel")->assertOk();
    }

    public function test_own_and_shared_rooms_cannot_be_requested(): void
    {
        $f = $this->fixture();
        $own = $this->room('CIT-101', 'lecture', $f['requester']->id);
        $shared = $this->room('SHARED-1', 'lecture', null);

        foreach ([$own, $shared] as $room) {
            $this->actingAs($f['secretary'])
                ->postJson('/api/room-requests', [...$this->payload($f), 'room_id' => $room->id])
                ->assertStatus(422)
                ->assertJsonValidationErrors('room_id');
        }
    }

    /** Laboratories stay with their department; only lecture rooms are lent. */
    public function test_a_laboratory_cannot_be_requested(): void
    {
        $f = $this->fixture();
        $lab = $this->room('LAB-1', 'laboratory', $f['owner']->id);

        $this->actingAs($f['secretary'])
            ->postJson('/api/room-requests', [...$this->payload($f), 'room_id' => $lab->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('room_id');
    }

    public function test_a_window_overlapping_an_existing_class_is_refused(): void
    {
        $f = $this->fixture();
        $this->bookRoom($f, $f['owner'], 'Monday', '12:00:00', '14:00:00');

        $this->actingAs($f['secretary'])
            ->postJson('/api/room-requests', $this->payload($f))
            ->assertStatus(422)
            ->assertJsonValidationErrors('windows');
    }

    public function test_only_one_of_two_competing_requests_can_be_approved(): void
    {
        $f = $this->fixture();
        $third = Departments::create(['department_name' => 'College of Engineering', 'department_code' => 'COE']);
        Program::create(['department_id' => $third->id, 'code' => 'BSCE', 'name' => 'Civil Engineering']);
        $otherSecretary = $this->secretaryFor($third);

        $first = $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))->assertCreated()->json('data.id');
        $second = $this->actingAs($otherSecretary)->postJson('/api/room-requests', $this->payload($f))->assertCreated()->json('data.id');

        $this->actingAs($f['ownerSecretary'])->postJson("/api/room-requests/{$first}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        $this->actingAs($f['ownerSecretary'])->postJson("/api/room-requests/{$second}/approve")->assertStatus(422);

        $this->assertSame('pending', RoomRequest::find($second)->status);
    }

    /** The requester, the owning dean and the VPAA are all refused; only the owning secretary decides. */
    public function test_only_the_owning_departments_secretary_can_review(): void
    {
        $f = $this->fixture();
        $id = $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))->json('data.id');
        $ownerDean = User::factory()->create(['role' => 'dean', 'department_id' => $f['owner']->id]);

        foreach ([$f['secretary'], $ownerDean, $f['vpaa']] as $user) {
            $this->actingAs($user)->postJson("/api/room-requests/{$id}/approve")->assertForbidden();
        }

        $this->assertSame('pending', RoomRequest::find($id)->status);
    }

    public function test_approval_notifies_the_vpaa_that_the_room_is_borrowed(): void
    {
        $f = $this->fixture();
        $this->approvedGrant($f);

        $notice = SystemNotification::query()
            ->where('user_id', $f['vpaa']->id)
            ->where('type', 'room_request_borrowed')
            ->first();
        $this->assertNotNull($notice, 'The VPAA was not told about the borrowing.');
        $this->assertStringContainsString('CIT is borrowing RM-1 from CAS', $notice->message);
    }

    /** The VPAA is only told about borrowing; it cannot take part in it. */
    public function test_the_vpaa_takes_no_part_in_room_requests(): void
    {
        $f = $this->fixture();
        $id = $this->approvedGrant($f);

        $this->actingAs($f['vpaa'])->getJson('/api/room-requests')->assertForbidden();
        $this->actingAs($f['vpaa'])->postJson('/api/room-requests', $this->payload($f))->assertForbidden();
        $this->actingAs($f['vpaa'])->postJson("/api/room-requests/{$id}/revoke", ['remarks' => 'x'])->assertForbidden();
    }

    public function test_rejection_requires_a_reason_and_notifies_the_requester(): void
    {
        $f = $this->fixture();
        $id = $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))->json('data.id');

        $this->actingAs($f['ownerSecretary'])->postJson("/api/room-requests/{$id}/reject")->assertStatus(422);
        $this->actingAs($f['ownerSecretary'])
            ->postJson("/api/room-requests/{$id}/reject", ['remarks' => 'The lab is under maintenance.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');

        $this->assertTrue(SystemNotification::query()
            ->where('user_id', $f['secretary']->id)
            ->where('type', 'room_request_rejected')
            ->exists());
    }

    /** The validator: nothing before approval, inside the window after it, never outside. */
    public function test_validator_honours_the_grant_window(): void
    {
        $f = $this->fixture();
        $attempt = fn (string $day, string $start, string $end): array => [
            'semester_id' => $f['semester']->id,
            'section_id' => $f['section']->id,
            'course_id' => $f['course']->id,
            'room_id' => $f['room']->id,
            'department_id' => $f['requester']->id,
            'day' => $day,
            'start_time' => $start,
            'end_time' => $end,
            'mode' => 'on-site',
        ];

        $this->assertTrue($this->violatesRoomOwnership($attempt('Monday', '11:00:00', '13:00:00')));

        $this->approvedGrant($f);

        $this->assertFalse($this->violatesRoomOwnership($attempt('Monday', '11:00:00', '13:00:00')));
        $this->assertTrue($this->violatesRoomOwnership($attempt('Monday', '10:00:00', '12:00:00')));
        $this->assertTrue($this->violatesRoomOwnership($attempt('Tuesday', '11:00:00', '13:00:00')));
    }

    /** Once lent, the window belongs to the borrower: the owner may not book its own room inside it. */
    public function test_owner_cannot_book_its_room_inside_a_lent_window(): void
    {
        $f = $this->fixture();
        $section = Sections::create([
            'section_name' => 'CAS 1A',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $f['owner']->id,
            'semester_id' => $f['semester']->id,
            'status' => 'active',
        ]);
        $course = Course::create([
            'course_code' => 'CAS 101',
            'course_name' => 'Owner Lecture',
            'lecture_hours' => 2,
            'lab_hours' => 0,
            'units' => 1,
            'course_category' => 'major',
            'room_type_required' => 'lecture',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $f['owner']->id,
            'status' => 'active',
        ]);
        $attempt = fn (string $day, string $start, string $end): array => [
            'semester_id' => $f['semester']->id,
            'section_id' => $section->id,
            'course_id' => $course->id,
            'room_id' => $f['room']->id,
            'department_id' => $f['owner']->id,
            'day' => $day,
            'start_time' => $start,
            'end_time' => $end,
            'mode' => 'on-site',
        ];
        $kernelRefuses = function (array $attempt): bool {
            $snapshot = app(SchedulingSnapshotRepository::class)->capture(
                semesterId: (int) $attempt['semester_id'],
                departmentId: (int) $attempt['department_id'],
                sectionIds: [(int) $attempt['section_id']],
                courseIds: [(int) $attempt['course_id']],
            );

            return collect((new SchedulingConstraintKernel)->evaluateRow(ScheduleRow::fromArray($attempt), $snapshot))
                ->contains(fn ($violation): bool => $violation->ruleId === 'room_department_alignment');
        };

        $this->assertFalse($this->violatesRoomOwnership($attempt('Monday', '12:00:00', '14:00:00')));

        // The owner's timetable is VPAA-approved, so its free time can be lent.
        $this->bookRoom($f, $f['owner'], 'Saturday', '07:00:00', '09:00:00', $section, $course);
        $this->approvedGrant($f);

        foreach ([['Monday', '12:00:00', '14:00:00'], ['Monday', '10:00:00', '11:30:00']] as [$day, $start, $end]) {
            $this->assertTrue($this->violatesRoomOwnership($attempt($day, $start, $end)), "Validator let the owner into {$day} {$start}.");
            $this->assertTrue($kernelRefuses($attempt($day, $start, $end)), "Kernel let the owner into {$day} {$start}.");
        }
        $this->assertFalse($this->violatesRoomOwnership($attempt('Monday', '13:00:00', '15:00:00')));
        $this->assertFalse($this->violatesRoomOwnership($attempt('Tuesday', '11:00:00', '13:00:00')));
        $this->assertFalse($kernelRefuses($attempt('Monday', '13:00:00', '15:00:00')));
    }

    /** The generator: a granted room is offered, and only inside its window. */
    public function test_generator_places_a_lecture_in_the_granted_window(): void
    {
        $f = $this->fixture();
        $this->approvedGrant($f);

        $plan = $this->generate($f);

        $this->assertCount(1, $plan->rows);
        $row = $plan->rows[0];
        $this->assertSame((int) $f['room']->id, $row->roomId, 'The granted lecture room was not used.');
        $this->assertSame('Monday', $row->day);
        $this->assertSame('11:00:00', $row->startTime);
        $this->assertSame('13:00:00', $row->endTime);
    }

    public function test_generator_ignores_another_departments_room_without_a_grant(): void
    {
        $f = $this->fixture();

        $plan = $this->generate($f);

        foreach ($plan->rows as $row) {
            $this->assertNotSame((int) $f['room']->id, $row->roomId);
        }
    }

    /** Revoked classes meet online while retaining the information needed for reviewed reassignment. */
    public function test_revoking_a_grant_moves_the_borrowers_classes_online(): void
    {
        $f = $this->fixture();
        $id = $this->approvedGrant($f);
        $class = $this->bookRoom($f, $f['requester'], 'Monday', '11:00:00', '13:00:00', $f['section'], $f['course']);
        $faculty = Faculty::create(['first_name' => 'Assigned', 'last_name' => 'Instructor', 'employment_type' => 'full-time',
            'max_units' => 18, 'department_id' => $f['requester']->id, 'status' => 'active']);
        $class->update(['faculty_id' => $faculty->id, 'faculty_assignment_done' => true,
            'split_group_id' => 'revoked-room-pair', 'meeting_type' => 'lecture', 'meeting_index' => 1]);
        $unchanged = $class->fresh()->only(['day', 'start_time', 'end_time', 'status', 'faculty_id',
            'faculty_assignment_done', 'split_group_id', 'meeting_type', 'meeting_index']);

        $response = $this->actingAs($f['ownerSecretary'])
            ->postJson("/api/room-requests/{$id}/revoke", ['remarks' => 'CAS needs it back.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'revoked')
            ->assertJsonPath('released_schedule_count', 1)
            ->assertJsonPath('released_schedule_ids', [$class->id]);

        $class = $class->fresh();
        $this->assertNull($class->room_id, 'The class kept a room its department can no longer use.');
        $this->assertSame('online', $class->mode);
        $this->assertEquals($f['room']->id, $class->displaced_room_id);
        $this->assertNotNull($class->displaced_at);
        $this->assertSame($unchanged, $class->only(array_keys($unchanged)));
        $this->assertTrue($class->isTemporarilyOnline());
        $this->assertStringContainsString('Online', $response->json('message'));
        $this->assertStringNotContainsString('Room TBA', $response->json('message'));
        $this->assertDatabaseHas('room_recovery_cases', ['room_id' => $f['room']->id, 'trigger' => 'grant_ended']);
        $original = RoomRecoveryCase::firstOrFail()->original_rows;
        $this->assertEquals($class->id, $original[0]['id']);
        $this->assertEquals($f['room']->id, $original[0]['room_id'], 'Recovery preserves the original room assignment.');
        $this->assertSame('on-site', $original[0]['mode']);
        $this->actingAs($f['secretary'])->getJson('/api/room-recovery?include_schedules=1')
            ->assertOk()->assertJsonPath('pending_count', 1)
            ->assertJsonPath('cases.0.schedule_ids', [$class->id])
            ->assertJsonPath('schedules.0.id', $class->id)
            ->assertJsonPath('schedules.0.mode', 'online')
            ->assertJsonPath('schedules.0.temporarily_online', true)
            ->assertJsonPath('schedules.0.needs_attention', true)
            ->assertJsonPath('schedules.0.original_room', 'RM-1');
        $this->assertTrue(SystemNotification::query()
            ->where('user_id', $f['vpaa']->id)
            ->where('type', 'room_request_returned')
            ->exists());
        $this->assertStringContainsString('Online', (string) SystemNotification::query()
            ->where('user_id', $f['secretary']->id)
            ->where('type', 'room_request_revoked')
            ->value('message'));
    }

    public function test_revoking_switches_only_the_borrowers_overlapping_classes_in_that_room_and_semester_online(): void
    {
        $f = $this->fixture();
        $id = $this->approvedGrant($f);
        $book = fn (string $day, string $start, string $end): Schedule => $this->bookRoom(
            $f, $f['requester'], $day, $start, $end, $f['section'], $f['course'],
        );
        $overlapping = [$book('Monday', '10:30:00', '11:30:00'), $book('Monday', '12:30:00', '13:30:00')];
        $otherSemester = $book('Monday', '11:00:00', '13:00:00');
        $otherSemester->update(['semester_id' => Semester::create([
            'academic_year' => '2026-2027', 'semester' => '2nd', 'is_active' => false, 'is_enabled' => true,
        ])->id]);
        $otherRoom = $book('Monday', '11:00:00', '13:00:00');
        $otherRoom->update(['room_id' => $this->room('CIT-101', 'lecture', $f['requester']->id)->id]);
        $unaffected = collect([
            $book('Monday', '09:00:00', '11:00:00'), $book('Monday', '13:00:00', '15:00:00'),
            $book('Tuesday', '11:00:00', '13:00:00'), $otherSemester, $otherRoom,
            $this->bookRoom($f, $f['owner'], 'Monday', '11:00:00', '13:00:00'),
        ])->mapWithKeys(fn (Schedule $row): array => [$row->id => $row->fresh()->getAttributes()]);

        $this->actingAs($f['ownerSecretary'])
            ->postJson("/api/room-requests/{$id}/revoke", ['remarks' => 'CAS needs it back.'])
            ->assertOk()->assertJsonPath('released_schedule_count', 2)
            ->assertJsonPath('released_schedule_ids', array_column($overlapping, 'id'));

        foreach ($overlapping as $row) {
            $this->assertSame('online', $row->fresh()->mode);
            $this->assertNull($row->fresh()->room_id);
            $this->assertEquals($f['room']->id, $row->fresh()->displaced_room_id);
        }
        foreach ($unaffected as $scheduleId => $before) {
            $this->assertSame($before, Schedule::findOrFail($scheduleId)->getAttributes());
        }
    }

    /** The borrower can give the room back at any time; only classes under this grant are released. */
    public function test_giving_back_a_room_releases_only_classes_under_that_grant(): void
    {
        $f = $this->fixture();
        $id = $this->approvedGrant($f);
        $inside = $this->bookRoom($f, $f['requester'], 'Monday', '11:00:00', '13:00:00', $f['section'], $f['course']);
        $owners = $this->bookRoom($f, $f['owner'], 'Tuesday', '07:00:00', '09:00:00');

        $this->actingAs($f['secretary'])
            ->postJson("/api/room-requests/{$id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('released_schedule_count', 1);

        $this->assertNull($inside->fresh()->room_id);
        $this->assertSame('on-site', $inside->fresh()->mode);
        $this->assertNull($inside->fresh()->displaced_room_id);
        $this->assertNull($inside->fresh()->displaced_at);
        $this->assertSame((int) $f['room']->id, (int) $owners->fresh()->room_id, "The owner's own class lost its room.");
    }

    public function test_requester_lists_its_own_while_the_owner_sees_both(): void
    {
        $f = $this->fixture();
        $third = Departments::create(['department_name' => 'College of Engineering', 'department_code' => 'COE']);
        Program::create(['department_id' => $third->id, 'code' => 'BSCE', 'name' => 'Civil Engineering']);

        $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))->assertCreated();
        $this->actingAs($this->secretaryFor($third))->postJson('/api/room-requests', $this->payload($f))->assertCreated();

        $this->actingAs($f['secretary'])->getJson('/api/room-requests')->assertOk()->assertJsonCount(1);
        $this->actingAs($f['ownerSecretary'])->getJson('/api/room-requests')->assertOk()->assertJsonCount(2);
    }

    /** The builder's room list carries the borrowed room, tagged with its windows. */
    public function test_initial_data_offers_the_granted_room_with_its_windows(): void
    {
        $f = $this->fixture();

        $roomIds = fn (): array => collect($this->actingAs($f['secretary'])->getJson('/api/initial-data?include=rooms')->assertOk()->json('rooms'))
            ->pluck('id')->all();
        $this->assertNotContains($f['room']->id, $roomIds());

        $this->approvedGrant($f);

        $room = collect($this->actingAs($f['secretary'])->getJson('/api/initial-data?include=rooms')->json('rooms'))
            ->firstWhere('id', $f['room']->id);
        $this->assertNotNull($room, 'The granted room is missing from initial-data.');
        $this->assertSame([['day' => 'Monday', 'start_time' => '11:00', 'end_time' => '13:00']], $room['grant_windows']);
    }

    /** The owner's scheduler learns which of its own times are lent, so a revision can avoid them before saving. */
    public function test_initial_data_marks_the_owners_lent_windows_and_refreshes_when_the_grant_ends(): void
    {
        $f = $this->fixture();
        $lentWindows = fn (): mixed => collect($this->actingAs($f['ownerSecretary'])->getJson('/api/initial-data?include=rooms')->assertOk()->json('rooms'))
            ->firstWhere('id', $f['room']->id)['lent_windows'] ?? null;
        $this->assertNull($lentWindows());

        $id = $this->approvedGrant($f);
        $this->assertSame([['day' => 'Monday', 'start_time' => '11:00', 'end_time' => '13:00', 'borrower' => 'CIT']], $lentWindows());

        $this->actingAs($f['secretary'])->postJson("/api/room-requests/{$id}/cancel")->assertOk();
        $this->assertNull($lentWindows());
    }

    /** Recall keeps the loan reserved: the owner's revision still cannot take the lent time, but can take free time. */
    public function test_a_recalled_owner_revises_around_the_approved_loan(): void
    {
        $f = $this->fixture();
        $owned = $this->bookRoom($f, $f['owner'], 'Saturday', '07:00:00', '08:30:00');
        $this->approvedGrant($f);
        $owned->update(['status' => 'revision']);

        $attempt = fn (string $start, string $end): array => [
            'semester_id' => $f['semester']->id,
            'section_id' => $owned->section_id,
            'course_id' => $owned->course_id,
            'room_id' => $f['room']->id,
            'department_id' => $f['owner']->id,
            'day' => 'Monday',
            'start_time' => $start,
            'end_time' => $end,
            'mode' => 'on-site',
            'ignore_schedule_id' => $owned->id,
        ];

        $refusal = collect(app(RuleEngine::class)->validate($attempt('12:00:00', '13:30:00')))
            ->firstWhere('rule', 'room_department_alignment');
        $this->assertSame('Room RM-1 is lent to CIT on Mon 11:00 AM - 1:00 PM. Choose another time or room.', $refusal['message'] ?? null);
        $this->assertFalse($this->violatesRoomOwnership($attempt('13:00:00', '14:30:00')), 'Adjacent free time must stay usable.');

        $this->assertSame(RoomRequest::STATUS_APPROVED, RoomRequest::query()->value('status'));
        $this->assertSame(1, RoomRequest::count());
    }

    public function test_occupancy_lists_classes_in_the_room(): void
    {
        $f = $this->fixture();
        $this->bookRoom($f, $f['owner'], 'Tuesday', '07:00:00', '09:00:00');

        $this->actingAs($f['secretary'])
            ->getJson("/api/room-requests/rooms/{$f['room']->id}/occupancy")
            ->assertOk()
            ->assertJsonPath('occupied.0.day', 'Tuesday')
            ->assertJsonPath('occupied.0.kind', 'class')
            ->assertJsonCount(1, 'schedules')
            ->assertJsonPath('schedules.0.room_id', $f['room']->id)
            ->assertJsonPath('schedules.0.department_id', $f['owner']->id);
    }

    /** Classes still in draft or under review are not published to the room timetable. */
    public function test_occupancy_hides_classes_not_yet_vpaa_approved(): void
    {
        $f = $this->fixture();
        $approved = $this->bookRoom($f, $f['owner'], 'Tuesday', '07:00:00', '09:00:00');
        foreach (['draft', 'completed', 'approved_by_dean', 'revision'] as $i => $status) {
            $approved->replicate()->forceFill([
                'day' => 'Wednesday',
                'start_time' => sprintf('%02d:00:00', 7 + $i * 2),
                'end_time' => sprintf('%02d:00:00', 8 + $i * 2),
                'status' => $status,
            ])->save();
        }

        foreach (['secretary', 'ownerSecretary'] as $viewer) {
            $this->actingAs($f[$viewer])
                ->getJson("/api/room-requests/rooms/{$f['room']->id}/occupancy")
                ->assertOk()
                ->assertJsonCount(1, 'occupied')
                ->assertJsonPath('occupied.0.day', 'Tuesday')
                ->assertJsonCount(1, 'schedules')
                ->assertJsonPath('schedules.0.day', 'Tuesday');
        }
    }

    /** A requesting department sees only that time is taken, never another department's class details. */
    public function test_occupancy_masks_other_departments_class_details_from_the_requester(): void
    {
        $f = $this->fixture();
        $this->bookRoom($f, $f['owner'], 'Tuesday', '07:00:00', '09:00:00');

        $this->actingAs($f['secretary'])
            ->getJson("/api/room-requests/rooms/{$f['room']->id}/occupancy")
            ->assertOk()
            ->assertJsonPath('occupied.0.label', 'Occupied')
            ->assertJsonPath('occupied.0.department_code', null)
            ->assertJsonPath('schedules.0.is_masked', true)
            ->assertJsonPath('schedules.0.course', null)
            ->assertJsonPath('schedules.0.section', null)
            ->assertJsonPath('schedules.0.faculty', null)
            ->assertJsonPath('schedules.0.faculty_id', null)
            ->assertJsonPath('schedules.0.start_time', '07:00:00');

        $this->actingAs($f['ownerSecretary'])
            ->getJson("/api/room-requests/rooms/{$f['room']->id}/occupancy")
            ->assertOk()
            ->assertJsonPath('occupied.0.label', 'CAS 199 CAS 1Z')
            ->assertJsonPath('schedules.0.is_masked', false)
            ->assertJsonPath('schedules.0.course.course_code', 'CAS 199');
    }

    /** The borrower keeps full detail of its own classes held under its grant. */
    public function test_occupancy_shows_the_borrower_its_own_classes_under_a_grant(): void
    {
        $f = $this->fixture();
        $this->approvedGrant($f);
        $this->bookRoom($f, $f['requester'], 'Monday', '11:00:00', '12:30:00', $f['section'], $f['course']);

        $this->actingAs($f['secretary'])
            ->getJson("/api/room-requests/rooms/{$f['room']->id}/occupancy")
            ->assertOk()
            ->assertJsonPath('schedules.0.is_masked', false)
            ->assertJsonPath('schedules.0.course.course_code', 'IT 101')
            ->assertJsonFragment(['kind' => 'grant', 'department_code' => 'CIT']);
    }

    // RR-07: a room opens for borrowing only once its owner's whole timetable has final VPAA approval.

    /** @return iterable<string, array{string, string}> */
    public static function unapprovedOwnerStatuses(): iterable
    {
        yield 'pending dean' => ['submitted', RoomRequestController::BORROWING_CLOSED_MESSAGE];
        yield 'pending VPAA' => ['approved_by_dean', RoomRequestController::BORROWING_CLOSED_MESSAGE];
        yield 'still a draft' => ['draft', RoomRequestController::BORROWING_CLOSED_MESSAGE];
        yield 'returned or recalled for revision' => ['revision', RoomRequestController::BORROWING_SUSPENDED_MESSAGE];
    }

    #[DataProvider('unapprovedOwnerStatuses')]
    public function test_a_room_cannot_be_requested_until_its_owner_is_vpaa_approved(string $status, string $message): void
    {
        $f = $this->fixture(ownerApproved: false);
        $this->bookRoom($f, $f['owner'], 'Saturday', '07:00:00', '08:30:00')->update(['status' => $status]);

        $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))
            ->assertStatus(422)
            ->assertJsonPath('errors.room_id.0', $message);
        $this->assertSame(0, RoomRequest::count());

        $this->actingAs($f['secretary'])
            ->getJson("/api/room-requests/rooms/{$f['room']->id}/occupancy")
            ->assertOk()
            ->assertJsonPath('borrowing.open', false)
            ->assertJsonPath('borrowing.message', $message);
    }

    public function test_a_new_term_keeps_borrowing_closed_until_the_owner_has_an_approved_timetable(): void
    {
        $f = $this->fixture();
        $next = Semester::create(['academic_year' => '2027-2028', 'semester' => '1st', 'is_active' => false, 'is_enabled' => true]);
        $occupancyUrl = "/api/room-requests/rooms/{$f['room']->id}/occupancy";

        $this->actingAs($f['secretary'])->getJson($occupancyUrl)
            ->assertOk()->assertJsonPath('borrowing.open', true);
        $this->actingAs($f['vpaa'])->patchJson("/api/semesters/{$next->id}/activate")->assertOk();

        $payload = ['semester_id' => $next->id] + $this->payload($f);
        $this->actingAs($f['secretary'])->getJson($occupancyUrl)
            ->assertOk()->assertJsonPath('semester.id', $next->id)
            ->assertJsonPath('borrowing.open', false)
            ->assertJsonPath('borrowing.message', RoomRequestController::BORROWING_CLOSED_MESSAGE);
        $this->postJson('/api/room-requests', $payload)
            ->assertUnprocessable()->assertJsonPath('errors.room_id.0', RoomRequestController::BORROWING_CLOSED_MESSAGE);
        $this->assertDatabaseMissing('room_requests', ['semester_id' => $next->id]);

        $this->createApprovedTimetable($next, $f['ownerProgram']);
        $this->getJson($occupancyUrl)->assertOk()->assertJsonPath('borrowing.open', true);
        $id = $this->postJson('/api/room-requests', $payload)->assertCreated()->json('data.id');

        Schedule::query()->where('semester_id', $next->id)->delete();
        $this->actingAs($f['ownerSecretary'])->postJson("/api/room-requests/{$id}/approve")
            ->assertUnprocessable()->assertJsonPath('errors.room_id.0', RoomRequestController::BORROWING_CLOSED_MESSAGE);
        $this->postJson("/api/room-requests/{$id}/reject", ['remarks' => 'The timetable is being prepared.'])->assertOk();
    }

    /** A resubmitted revision awaiting VPAA again is still "updating", not a first-time approval. */
    public function test_a_resubmitted_revision_keeps_the_updating_message(): void
    {
        $f = $this->fixture(ownerApproved: false);
        [$first] = $this->approvedOwnerTimetable($f);
        $first->update(['status' => 'approved_by_dean']);

        $this->actingAs($f['secretary'])
            ->getJson("/api/room-requests/rooms/{$f['room']->id}/occupancy")
            ->assertJsonPath('borrowing.reason', 'owner_updating')
            ->assertJsonPath('borrowing.message', RoomRequestController::BORROWING_SUSPENDED_MESSAGE);
    }

    /** Every section counts: one approved section does not open the room while another is pending. */
    public function test_one_approved_section_does_not_open_the_room(): void
    {
        $f = $this->fixture(ownerApproved: false);
        $approved = $this->bookRoom($f, $f['owner'], 'Saturday', '07:00:00', '08:30:00'); // finalized
        $pending = Sections::create([
            'section_name' => 'CAS 1Y', 'year_level' => '1', 'semester' => '1st',
            'department_id' => $f['owner']->id, 'semester_id' => $f['semester']->id, 'status' => 'active',
        ]);
        $this->bookRoom($f, $f['owner'], 'Saturday', '09:00:00', '10:30:00', $pending, Course::findOrFail($approved->course_id))
            ->update(['status' => 'submitted']);

        $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))
            ->assertStatus(422)->assertJsonValidationErrors('room_id');
    }

    public function test_the_room_opens_once_the_owner_is_vpaa_approved(): void
    {
        $f = $this->fixture(ownerApproved: false);
        $schedule = $this->bookRoom($f, $f['owner'], 'Saturday', '07:00:00', '08:30:00');
        $schedule->update(['status' => 'approved_by_dean']);
        $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))->assertStatus(422);

        $schedule->update(['status' => 'faculty_assignment']); // what VPAA approval sets

        $this->actingAs($f['secretary'])
            ->getJson("/api/room-requests/rooms/{$f['room']->id}/occupancy")
            ->assertJsonPath('borrowing.open', true)
            ->assertJsonPath('borrowing.message', null);
        $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))->assertCreated();
    }

    /** A request sent while open cannot be approved after the owner recalls its timetable; it can still be rejected. */
    public function test_approval_rechecks_the_owners_vpaa_approval(): void
    {
        $f = $this->fixture();
        $schedule = $this->bookRoom($f, $f['owner'], 'Saturday', '07:00:00', '08:30:00');
        $id = $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))->assertCreated()->json('data.id');

        $schedule->update(['status' => 'revision']);

        $this->actingAs($f['ownerSecretary'])->postJson("/api/room-requests/{$id}/approve")
            ->assertStatus(422)->assertJsonPath('errors.room_id.0', RoomRequestController::BORROWING_SUSPENDED_MESSAGE);
        $this->actingAs($f['ownerSecretary'])->postJson("/api/room-requests/{$id}/reject", ['remarks' => 'Re-planning'])
            ->assertOk();
    }

    /** A grant approved earlier stays in force when the owner later recalls its timetable. */
    public function test_an_existing_grant_survives_the_owner_reopening_its_timetable(): void
    {
        $f = $this->fixture();
        $schedule = $this->bookRoom($f, $f['owner'], 'Saturday', '07:00:00', '08:30:00');
        $id = $this->approvedGrant($f);

        $schedule->update(['status' => 'revision']);

        $this->assertSame(RoomRequest::STATUS_APPROVED, RoomRequest::findOrFail($id)->status);
        $this->actingAs($f['secretary'])
            ->getJson("/api/room-requests/rooms/{$f['room']->id}/occupancy")
            ->assertJsonPath('borrowing.open', false)
            ->assertJsonFragment(['kind' => 'grant', 'department_code' => 'CIT']);
    }

    // RR-08: VPAA approval is final, so the owner cannot recall an approved timetable and
    // borrowing of its free time stays open.

    /** @return iterable<string, array{bool}> */
    public static function recallScopes(): iterable
    {
        yield 'one section recalled' => [false];
        yield 'every section recalled' => [true];
    }

    #[DataProvider('recallScopes')]
    public function test_a_refused_recall_of_an_approved_owner_keeps_borrowing_open(bool $recallAll): void
    {
        $f = $this->fixture(ownerApproved: false);
        [$first, $second] = $this->approvedOwnerTimetable($f);
        $grantId = $this->approvedGrant($f);

        $recaller = $f['ownerSecretary'];
        $recaller->givePermissionTo('schedule.withdraw');
        $sections = $recallAll ? [$first->section_id, $second->section_id] : [$first->section_id];
        $this->actingAs($recaller->fresh())
            ->postJson("/api/departments/{$f['owner']->id}/withdraw-submission", ['section_ids' => $sections])
            ->assertUnprocessable();
        $this->assertSame('faculty_assignment', $first->refresh()->status);

        $this->assertSame(RoomRequest::STATUS_APPROVED, RoomRequest::findOrFail($grantId)->status);
        $this->actingAs($f['secretary'])
            ->getJson("/api/room-requests/rooms/{$f['room']->id}/occupancy")
            ->assertJsonPath('borrowing.open', true)
            ->assertJsonPath('borrowing.reason', null);
        $this->actingAs($f['secretary'])->postJson('/api/room-requests', [
            'windows' => [['day' => 'Tuesday', 'start_time' => '13:00', 'end_time' => '14:30']],
        ] + $this->payload($f))->assertCreated();
    }

    /** A pending request can still be approved after the owner's recall attempt is refused. */
    public function test_a_pending_request_can_still_be_approved_after_a_refused_recall(): void
    {
        $f = $this->fixture(ownerApproved: false);
        [$first] = $this->approvedOwnerTimetable($f);
        $id = $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))->assertCreated()->json('data.id');

        $recaller = $f['ownerSecretary'];
        $recaller->givePermissionTo('schedule.withdraw');
        $this->actingAs($recaller->fresh())
            ->postJson("/api/departments/{$f['owner']->id}/withdraw-submission", ['section_ids' => [$first->section_id]])
            ->assertUnprocessable();

        $this->actingAs($f['ownerSecretary'])->postJson("/api/room-requests/{$id}/approve")->assertOk();
        $this->assertSame(RoomRequest::STATUS_APPROVED, RoomRequest::findOrFail($id)->status);
    }

    /** Two VPAA-approved owner sections, each with a class in the room. */
    private function approvedOwnerTimetable(array $f): array
    {
        $first = $this->bookRoom($f, $f['owner'], 'Saturday', '07:00:00', '08:30:00');
        $second = Sections::create([
            'section_name' => 'CAS 1Y', 'year_level' => '1', 'semester' => '1st',
            'department_id' => $f['owner']->id, 'semester_id' => $f['semester']->id, 'status' => 'active',
        ]);
        $other = $this->bookRoom($f, $f['owner'], 'Saturday', '09:00:00', '10:30:00', $second, Course::findOrFail($first->course_id));
        Schedule::query()->whereKey([$first->id, $other->id])->update(['status' => 'faculty_assignment']);
        $submission = ScheduleSubmission::create([
            'department_id' => $f['owner']->id,
            'semester_id' => $f['semester']->id,
            'revision_number' => 1,
            'status' => 'approved',
            'submitted_at' => now(),
            'vpaa_reviewed_at' => now(),
        ]);
        $submission->sections()->attach([$first->section_id, $second->id], ['state' => 'included']);

        return [$first->refresh(), $other->refresh()];
    }

    // RR-01: approval must come from the room's current owner.

    /** A legacy request whose room was reassigned after submission cannot be approved by anyone. */
    public function test_a_stale_owner_cannot_approve_after_the_room_is_reassigned(): void
    {
        $f = $this->fixture();
        $third = Departments::create(['department_name' => 'College of Engineering', 'department_code' => 'COE']);
        $thirdProgram = Program::create(['department_id' => $third->id, 'code' => 'BSCE', 'name' => 'Civil Engineering']);
        $this->createApprovedTimetable($f['semester'], $thirdProgram);
        $id = $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))->assertCreated()->json('data.id');
        // Simulates data saved before the reassignment guard existed.
        Rooms::whereKey($f['room']->id)->update(['department_id' => $third->id]);

        $this->actingAs($f['ownerSecretary'])->getJson('/api/room-requests')->assertOk()->assertJsonPath('0.owner_changed', true);
        $this->actingAs($f['ownerSecretary'])
            ->postJson("/api/room-requests/{$id}/approve")
            ->assertStatus(422)
            ->assertJsonValidationErrors('room_request');
        $this->actingAs($this->secretaryFor($third))->postJson("/api/room-requests/{$id}/approve")->assertForbidden();
        $this->assertSame('pending', RoomRequest::findOrFail($id)->status);

        // The requester can withdraw the stale request and ask the current owner instead.
        $this->actingAs($f['secretary'])->postJson("/api/room-requests/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->actingAs($f['secretary'])
            ->postJson('/api/room-requests', $this->payload($f))
            ->assertCreated()
            ->assertJsonPath('data.owner_department.code', 'COE')
            ->assertJsonPath('data.owner_changed', false);
    }

    /** The reproduced sequence: a future-term request now blocks reassigning its room. */
    public function test_an_open_future_term_request_blocks_reassigning_the_room(): void
    {
        $f = $this->fixture();
        $future = Semester::create(['academic_year' => '2026-2027', 'semester' => '2nd', 'is_active' => false, 'is_enabled' => true]);
        $this->createApprovedTimetable($future, $f['ownerProgram']);
        $third = Departments::create(['department_name' => 'College of Engineering', 'department_code' => 'COE']);
        $this->actingAs($f['secretary'])
            ->postJson('/api/room-requests', ['semester_id' => $future->id] + $this->payload($f))
            ->assertCreated()
            ->assertJsonPath('data.academic_semester.semester', '2nd');

        $this->actingAs($f['vpaa'])
            ->patchJson("/api/rooms/{$f['room']->id}/assign", ['department_id' => $third->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('department_id');
        $this->assertSame((int) $f['owner']->id, (int) $f['room']->fresh()->department_id);
    }

    /** Closed requests, and open ones in disabled terms, are history and do not block reassignment. */
    public function test_historical_requests_do_not_block_reassigning_the_room(): void
    {
        $f = $this->fixture();
        $third = Departments::create(['department_name' => 'College of Engineering', 'department_code' => 'COE']);
        $old = Semester::create(['academic_year' => '2025-2026', 'semester' => '2nd', 'is_active' => false, 'is_enabled' => false]);
        $id = $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))->assertCreated()->json('data.id');
        $this->actingAs($f['ownerSecretary'])->postJson("/api/room-requests/{$id}/reject", ['remarks' => 'Fully booked.'])->assertOk();
        RoomRequest::create([
            'room_id' => $f['room']->id, 'semester_id' => $old->id, 'requesting_department_id' => $f['requester']->id,
            'owner_department_id' => $f['owner']->id, 'status' => RoomRequest::STATUS_APPROVED, 'purpose' => 'Old term',
        ]);

        $this->actingAs($f['vpaa'])
            ->patchJson("/api/rooms/{$f['room']->id}/assign", ['department_id' => $third->id])
            ->assertOk();
        $this->assertSame('CAS', RoomRequest::findOrFail($id)->ownerDepartment->department_code, 'Historical ownership was rewritten.');
    }

    // RR-02: grant-ending displacement is part of the timetable record.

    public function test_revoking_records_the_online_change_in_history_and_audit(): void
    {
        $f = $this->fixture();
        $id = $this->approvedGrant($f);
        $class = $this->bookRoom($f, $f['requester'], 'Monday', '11:00:00', '13:00:00', $f['section'], $f['course']);
        $owners = $this->bookRoom($f, $f['owner'], 'Tuesday', '07:00:00', '09:00:00');

        $this->actingAs($f['ownerSecretary'])
            ->postJson("/api/room-requests/{$id}/revoke", ['remarks' => 'CAS needs it back.'])
            ->assertOk()
            ->assertJsonPath('released_schedule_ids', [$class->id]);

        $version = ScheduleHistoryVersion::where('action', 'room_grant_ended')->sole();
        $this->assertSame((int) $f['ownerSecretary']->id, (int) $version->actor_user_id);
        $this->assertSame('CAS needs it back.', $version->reason);
        $this->assertSame('owner_revoked', $version->change_summary['ended_by']);
        $this->assertSame((int) $id, $version->change_summary['room_request_id']);
        $item = ScheduleHistoryItem::where('history_version_id', $version->id)->sole();
        $this->assertSame((int) $class->id, (int) $item->original_schedule_id);
        $this->assertEquals($f['room']->id, $item->before_snapshot['room_id']);
        $this->assertSame('on-site', $item->before_snapshot['mode']);
        $this->assertNull($item->after_snapshot['room_id']);
        $this->assertSame('online', $item->after_snapshot['mode']);
        $this->assertEquals($f['room']->id, $item->after_snapshot['displaced_room_id']);
        $this->assertNotNull($item->after_snapshot['displaced_at']);

        $audit = SchedulingAuditLog::where('action', 'room_grant_ended')->sole();
        $this->assertSame((int) $version->id, (int) $audit->history_version_id);
        $this->assertSame([$class->id], $audit->metadata['released_schedule_ids']);
        $this->assertSame('finalized', $class->fresh()->status, 'Releasing a grant must not change schedule status.');
        $this->assertSame((int) $f['room']->id, (int) $owners->fresh()->room_id);
    }

    public function test_giving_back_records_history_and_audit_for_the_borrower(): void
    {
        $f = $this->fixture();
        $id = $this->approvedGrant($f);
        $this->bookRoom($f, $f['requester'], 'Monday', '11:00:00', '13:00:00', $f['section'], $f['course']);

        $this->actingAs($f['secretary'])->postJson("/api/room-requests/{$id}/cancel")->assertOk();

        $version = ScheduleHistoryVersion::where('action', 'room_grant_ended')->sole();
        $this->assertSame((int) $f['secretary']->id, (int) $version->actor_user_id);
        $this->assertSame('borrower_returned', $version->change_summary['ended_by']);
        $this->assertTrue(SchedulingAuditLog::where('action', 'room_grant_ended')->where('user_id', $f['secretary']->id)->exists());
    }

    /** If the history write fails, the grant, recovery case, and online change all roll back. */
    public function test_a_history_failure_rolls_back_the_whole_grant_release(): void
    {
        $f = $this->fixture();
        $id = $this->approvedGrant($f);
        $class = $this->bookRoom($f, $f['requester'], 'Monday', '11:00:00', '13:00:00', $f['section'], $f['course']);
        $this->mock(ScheduleHistoryRecorder::class)
            ->shouldReceive('record')->andThrow(new \RuntimeException('history store unavailable'));

        $this->actingAs($f['ownerSecretary'])
            ->postJson("/api/room-requests/{$id}/revoke", ['remarks' => 'CAS needs it back.'])
            ->assertServerError();

        $this->assertSame('approved', RoomRequest::findOrFail($id)->status);
        $this->assertSame((int) $f['room']->id, (int) $class->fresh()->room_id);
        $this->assertSame('on-site', $class->fresh()->mode);
        $this->assertNull($class->fresh()->displaced_room_id);
        $this->assertNull($class->fresh()->displaced_at);
        $this->assertDatabaseCount('room_recovery_cases', 0);
        $this->assertDatabaseMissing('scheduling_audit_logs', ['action' => 'room_grant_ended']);
    }

    // RR-03: a committed action reports success even when notifications fail.

    public function test_notification_failures_do_not_misreport_committed_actions(): void
    {
        $f = $this->fixture();
        $this->mock(SystemNotificationService::class)
            ->shouldReceive('createForUsers')->andThrow(new \RuntimeException('notifications unavailable'));

        $id = $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))
            ->assertCreated()->json('data.id');
        $this->actingAs($f['ownerSecretary'])->postJson("/api/room-requests/{$id}/approve")
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->actingAs($f['secretary'])->postJson("/api/room-requests/{$id}/cancel")
            ->assertOk()->assertJsonPath('data.status', 'cancelled');

        $second = $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))
            ->assertCreated()->json('data.id');
        $this->actingAs($f['ownerSecretary'])->postJson("/api/room-requests/{$second}/reject", ['remarks' => 'Booked.'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');

        $this->assertSame(2, RoomRequest::count(), 'A failed notification duplicated or lost a request.');
    }

    /** Delivery is queued with retries; a failed attempt writes nothing, so a retry cannot duplicate. */
    public function test_notifications_are_queued_and_a_retry_delivers_them_once(): void
    {
        $f = $this->fixture();
        Queue::fake();

        $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))->assertCreated();

        $job = null;
        Queue::assertPushed(DeliverSystemNotifications::class, function (DeliverSystemNotifications $pushed) use (&$job): bool {
            $job = $pushed;

            return true;
        });
        $this->assertGreaterThan(1, $job->tries);
        $recipients = collect($job->deliveries)->pluck('user_ids')->flatten()->all();
        $this->assertContains((int) $f['ownerSecretary']->id, $recipients);
        $this->assertContains((int) $f['vpaa']->id, $recipients);

        $real = app(SystemNotificationService::class);
        $calls = 0;
        $flaky = \Mockery::mock(SystemNotificationService::class);
        $flaky->shouldReceive('createForUsers')->andReturnUsing(function (...$args) use ($real, &$calls): void {
            if (++$calls === 2) {
                throw new \RuntimeException('second delivery failed');
            }
            $real->createForUsers(...$args);
        });
        try {
            $job->handle($flaky);
            $this->fail('The flaky delivery did not fail.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('second delivery failed', $exception->getMessage());
        }
        $this->assertDatabaseCount('system_notifications', 0);

        $job->handle($real);
        $this->assertSame(1, SystemNotification::where('user_id', $f['ownerSecretary']->id)->where('type', 'room_request_submitted')->count());
        $this->assertSame(1, SystemNotification::where('user_id', $f['vpaa']->id)->where('type', 'room_request_submitted')->count());
    }

    // RR-06: an explicit semester scopes lists and occupancy.

    public function test_requests_are_listed_and_checked_for_an_explicit_semester(): void
    {
        $f = $this->fixture();
        $future = Semester::create(['academic_year' => '2026-2027', 'semester' => '2nd', 'is_active' => false, 'is_enabled' => true]);
        $this->createApprovedTimetable($future, $f['ownerProgram']);
        $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))->assertCreated();
        $this->actingAs($f['secretary'])->postJson('/api/room-requests', ['semester_id' => $future->id] + $this->payload($f))->assertCreated();

        $this->actingAs($f['ownerSecretary'])
            ->getJson("/api/room-requests?semester_id={$f['semester']->id}")
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.academic_semester.id', $f['semester']->id);
        $this->actingAs($f['secretary'])
            ->getJson("/api/room-requests/rooms/{$f['room']->id}/occupancy?semester_id={$future->id}")
            ->assertOk()
            ->assertJsonPath('semester.id', $future->id);
    }

    public function test_room_requests_switch_period_while_history_and_windows_remain_available(): void
    {
        $f = $this->fixture();
        $old = $f['semester'];
        $requestId = $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))
            ->assertCreated()->json('data.id');
        $next = Semester::create(['academic_year' => '2027-2028', 'semester' => '1st', 'is_enabled' => true]);
        $this->actingAs($f['vpaa'])->patchJson("/api/semesters/{$next->id}/activate")->assertOk();

        $this->actingAs($f['ownerSecretary'])->getJson('/api/room-requests?status=pending')->assertExactJson([]);
        $this->getJson("/api/room-requests?expected_active_semester_id={$old->id}")->assertConflict();
        $this->postJson("/api/room-requests/{$requestId}/reject", ['remarks' => 'Old queue'])
            ->assertConflict();
        $this->assertFalse(RoomRequest::whereKey($requestId)->unresolvedOperational()->exists());
        $this->actingAs($f['secretary'])->postJson('/api/room-requests', [
            'semester_id' => $old->id, 'expected_active_semester_id' => $old->id,
        ] + $this->payload($f))->assertConflict();

        $old->delete();
        $this->getJson('/api/room-requests/periods')->assertOk()
            ->assertJsonCount(1)->assertJsonPath('0.id', $old->id);
        $this->getJson("/api/room-requests?semester_id={$old->id}")->assertOk()
            ->assertJsonPath('0.id', $requestId)->assertJsonPath('0.status', 'pending')
            ->assertJsonPath('0.academic_semester.id', $old->id)->assertJsonPath('0.can_cancel', false)
            ->assertJsonCount(count($this->payload($f)['windows']), '0.windows');
        $next->update(['is_active' => false]);
        $this->getJson('/api/room-requests')->assertExactJson([]);
    }

    public function test_explicit_room_requests_reject_ended_and_disabled_semesters(): void
    {
        $f = $this->fixture();
        $earlier = Semester::create(['academic_year' => '2020-2021', 'semester' => '1st', 'is_enabled' => true]);
        $disabled = Semester::create(['academic_year' => '2030-2031', 'semester' => 'summer', 'is_enabled' => false]);
        $this->createApprovedTimetable($disabled, $f['ownerProgram']);
        $this->actingAs($f['vpaa'])->patchJson("/api/semesters/{$earlier->id}/activate")->assertOk();

        foreach ([$f['semester']->id, $disabled->id] as $id) {
            $this->actingAs($f['secretary'])->postJson('/api/room-requests', ['semester_id' => $id] + $this->payload($f))
                ->assertUnprocessable()
                ->assertJsonPath('message', 'Choose the active semester or an enabled upcoming semester for this room request.');
        }
        $this->assertDatabaseCount('room_requests', 0);
    }

    // RR-08: rooms with open requests or grants cannot be archived.

    public function test_a_pending_request_blocks_archiving_its_room(): void
    {
        $f = $this->fixture();
        $id = $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))->assertCreated()->json('data.id');

        $this->actingAs($f['vpaa'])->deleteJson("/api/rooms/{$f['room']->id}")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'This room cannot be archived while it has pending room requests or approved room grants. Reject, cancel, or revoke them first.']);
        $this->assertNotSoftDeleted('rooms', ['id' => $f['room']->id]);

        $this->actingAs($f['ownerSecretary'])->postJson("/api/room-requests/{$id}/reject", ['remarks' => 'Closing the room.'])->assertOk();
        $this->actingAs($f['vpaa'])->deleteJson("/api/rooms/{$f['room']->id}")->assertOk();

        $this->actingAs($f['secretary'])->getJson('/api/room-requests')
            ->assertOk()
            ->assertJsonPath('0.room.room_code', 'RM-1')
            ->assertJsonPath('0.room.is_archived', true)
            ->assertJsonPath('0.status', 'rejected');
    }

    public function test_an_approved_grant_blocks_archiving_its_building(): void
    {
        $f = $this->fixture();
        $id = $this->approvedGrant($f);

        $this->actingAs($f['vpaa'])->postJson('/api/buildings/archive', ['building' => 'Main'])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'This building cannot be archived while its rooms have pending room requests or approved room grants: RM-1. Reject, cancel, or revoke them first.']);
        $this->assertNotSoftDeleted('rooms', ['id' => $f['room']->id]);

        $this->actingAs($f['ownerSecretary'])->postJson("/api/room-requests/{$id}/revoke", ['remarks' => 'Building closing.'])->assertOk();
        $this->actingAs($f['vpaa'])->postJson('/api/buildings/archive', ['building' => 'Main'])->assertOk();
        $this->assertSoftDeleted('rooms', ['id' => $f['room']->id]);
    }

    /** A request whose room was archived before this guard existed is refused clearly, and can still be closed. */
    public function test_a_request_for_an_already_archived_room_cannot_be_approved_but_can_be_rejected(): void
    {
        $f = $this->fixture();
        $id = $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))->assertCreated()->json('data.id');
        $f['room']->delete();

        $this->actingAs($f['ownerSecretary'])->postJson("/api/room-requests/{$id}/approve")
            ->assertStatus(422)
            ->assertJsonValidationErrors('room_request');
        $this->actingAs($f['ownerSecretary'])->postJson("/api/room-requests/{$id}/reject", ['remarks' => 'Room archived.'])->assertOk();
    }

    // RR-09: the backend compares exact minutes, so off-grid boundaries are honoured.

    public function test_off_grid_occupancy_is_compared_by_exact_minutes(): void
    {
        $f = $this->fixture();
        $this->bookRoom($f, $f['owner'], 'Monday', '07:00:00', '08:40:00');
        $window = fn (string $start, string $end): array => ['windows' => [['day' => 'Monday', 'start_time' => $start, 'end_time' => $end]]] + $this->payload($f);

        $this->actingAs($f['secretary'])->postJson('/api/room-requests', $window('08:30', '10:00'))
            ->assertStatus(422)->assertJsonValidationErrors('windows');
        $this->actingAs($f['secretary'])->postJson('/api/room-requests', $window('08:40', '10:40'))
            ->assertCreated()->assertJsonPath('data.windows.0.end_time', '10:40');
    }

    private function violatesRoomOwnership(array $attempt): bool
    {
        return collect(app(RuleEngine::class)->validate($attempt))
            ->contains(fn (array $violation): bool => $violation['rule'] === 'room_department_alignment');
    }

    private function approvedGrant(array $f): int
    {
        $id = $this->actingAs($f['secretary'])->postJson('/api/room-requests', $this->payload($f))->assertCreated()->json('data.id');
        $this->actingAs($f['ownerSecretary'])->postJson("/api/room-requests/{$id}/approve")->assertOk();

        return (int) $id;
    }

    private function payload(array $f): array
    {
        return [
            'room_id' => $f['room']->id,
            'semester_id' => $f['semester']->id,
            'purpose' => 'IT lecture classes',
            'windows' => [['day' => 'Monday', 'start_time' => '11:00', 'end_time' => '13:00']],
        ];
    }

    private function generate(array $f)
    {
        $plans = app(GenerateSchedulePlan::class)->generate(
            semesterId: (int) $f['semester']->id,
            departmentId: (int) $f['requester']->id,
            configuration: new GenerationConfiguration(
                sectionId: (int) $f['section']->id,
                courseIds: [(int) $f['course']->id],
                maxSolutions: 1,
                seed: 1234,
            ),
            configurationWarningsConfirmed: true,
        );

        $this->assertNotSame([], $plans, 'Generation returned no plan at all.');

        return $plans[0];
    }

    private function room(string $code, string $type, ?int $departmentId): Rooms
    {
        return Rooms::create([
            'room_code' => $code,
            'building' => 'Main',
            'room_type' => $type,
            'status' => 'available',
            'department_id' => $departmentId,
            'max_concurrent_classes' => 1,
        ]);
    }

    private function bookRoom(array $f, Departments $department, string $day, string $start, string $end, ?Sections $section = null, ?Course $course = null): Schedule
    {
        $section ??= Sections::create([
            'section_name' => $department->department_code.' 1Z',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $department->id,
            'semester_id' => $f['semester']->id,
            'status' => 'active',
        ]);
        $course ??= Course::create([
            'course_code' => $department->department_code.' 199',
            'course_name' => 'Occupying Course',
            'lecture_hours' => 2,
            'lab_hours' => 0,
            'units' => 1,
            'course_category' => 'major',
            'room_type_required' => 'lecture',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $department->id,
            'status' => 'active',
        ]);

        return Schedule::create([
            'semester_id' => $f['semester']->id,
            'section_id' => $section->id,
            'course_id' => $course->id,
            'room_id' => $f['room']->id,
            'department_id' => $department->id,
            'day' => $day,
            'start_time' => $start,
            'end_time' => $end,
            'mode' => 'on-site',
            'status' => 'finalized',
        ]);
    }

    private function secretaryFor(Departments $department): User
    {
        $secretary = User::factory()->create(['role' => $this->officeRole, 'department_id' => $department->id]);
        $secretary->givePermissionTo(['schedule.view', 'room.request']);

        return $secretary->fresh();
    }

    public function test_replacement_official_revocation_preserves_the_original_approval_and_appends_a_decision(): void
    {
        $f = $this->fixture();
        $id = $this->approvedGrant($f);
        $original = RoomRequest::findOrFail($id);
        $reviewer = $original->actor_snapshots['reviewed_by'];
        $reviewedAt = $original->reviewed_at;
        $f['ownerSecretary']->update(['name' => 'Renamed Retired Official', 'is_active' => false]);
        $f['ownerSecretary']->delete();
        $replacement = $this->secretaryFor($f['owner']);
        $this->actingAs($replacement)->postJson("/api/room-requests/{$id}/revoke", ['remarks' => 'Room needed.'])->assertOk();
        $original->refresh();
        $this->assertSame($reviewer, $original->actor_snapshots['reviewed_by']);
        $this->assertSame($f['ownerSecretary']->id, $original->reviewed_by);
        $this->assertTrue($reviewedAt->equalTo($original->reviewed_at));
        $this->assertSame(['room_request_submitted', 'room_request_approved', 'room_request_revoked'], array_column($original->actor_snapshots['decisions'], 'event'));
        $this->assertSame($replacement->id, $original->actor_snapshots['decisions'][2]['actor']['id']);
        try {
            DB::table('room_requests')->where('id', $id)->update(['actor_snapshots' => json_encode(['decisions' => []])]);
            $this->fail('The database allowed approval decisions to be erased.');
        } catch (QueryException) {
            $this->assertCount(3, $original->fresh()->actor_snapshots['decisions']);
        }
    }

    private function fixture(bool $ownerApproved = true): array
    {
        $semester = Semester::create([
            'academic_year' => '2026-2027',
            'semester' => '1st',
            'is_active' => true,
            'is_enabled' => true,
        ]);

        $requester = Departments::create([
            'department_name' => 'College of Information Technology',
            'department_code' => 'CIT',
        ]);
        $owner = Departments::create([
            'department_name' => 'College of Arts and Sciences',
            'department_code' => 'CAS',
        ]);
        Program::create(['department_id' => $requester->id, 'code' => 'BSIT', 'name' => 'Information Technology']);
        $ownerProgram = Program::create(['department_id' => $owner->id, 'code' => 'BSPSY', 'name' => 'Psychology']);
        if ($ownerApproved) {
            $this->createApprovedTimetable($semester, $ownerProgram);
        }

        $section = Sections::create([
            'section_name' => 'IT 1A',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $requester->id,
            'semester_id' => $semester->id,
            'status' => 'active',
        ]);

        $curriculum = Curriculum::create([
            'name' => 'IT Curriculum',
            'department_id' => $requester->id,
            'code' => 'IT-2026',
            'effective_school_year' => '2026-2027',
            'status' => 'active',
        ]);

        $course = Course::create([
            'course_code' => 'IT 101',
            'course_name' => 'Lecture Course IT 101',
            'lecture_hours' => 2,
            'lab_hours' => 0,
            'units' => 2,
            'course_category' => 'major',
            'room_type_required' => 'lecture',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $requester->id,
            'status' => 'active',
        ]);
        $curriculum->courses()->attach($course->id, ['year_level' => 1, 'semester' => 1]);

        return [
            'semester' => $semester,
            'requester' => $requester,
            'owner' => $owner,
            'ownerProgram' => $ownerProgram,
            'section' => $section,
            'course' => $course,
            'room' => $this->room('RM-1', 'lecture', $owner->id),
            'secretary' => $this->secretaryFor($requester),
            'ownerSecretary' => $this->secretaryFor($owner),
            'vpaa' => User::factory()->create(['role' => 'vpaa', 'department_id' => null]),
        ];
    }
}
