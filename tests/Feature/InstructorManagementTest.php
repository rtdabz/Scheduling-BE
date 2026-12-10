<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Departments;
use App\Models\Faculty;
use App\Models\Program;
use App\Models\Rooms;
use App\Models\Schedule;
use App\Models\Sections;
use App\Models\Semester;
use App\Models\User;
use App\Services\UserFacultyProfileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Instructor Management: the roster CRUD, the load allowances the secretary
 * maintains, and the availability windows the scheduler validates against.
 */
class InstructorManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_update_response_keeps_the_live_teaching_load(): void
    {
        $f = $this->fixture();
        $this->schedule($f, ['status' => 'faculty_assignment']);

        // Renaming an instructor must not make the page believe the load is zero:
        // the UI writes this reply straight into its cache.
        $this->actingAs($f['vpaa'])
            ->putJson("/api/faculties/{$f['faculty']->id}", ['first_name' => 'Renamed'])
            ->assertOk()
            ->assertJsonPath('first_name', 'Renamed')
            ->assertJsonPath('assigned_units', 3)
            ->assertJsonCount(1, 'assigned_subjects')
            ->assertJsonCount(1, 'assigned_classes');
    }

    public function test_store_response_carries_the_load_fields(): void
    {
        $f = $this->fixture();

        $this->actingAs($f['vpaa'])
            ->postJson('/api/faculties', $this->payload($f))
            ->assertCreated()
            ->assertJsonPath('assigned_units', 0)
            ->assertJsonPath('max_units', 18)
            ->assertJsonPath('required_units', 18)
            ->assertJsonPath('unit_ceiling', 18);
    }

    public function test_store_falls_back_to_the_default_basic_load(): void
    {
        $f = $this->fixture();
        $payload = $this->payload($f);
        unset($payload['max_units']);

        $this->actingAs($f['vpaa'])
            ->postJson('/api/faculties', $payload)
            ->assertCreated()
            ->assertJsonPath('max_units', 21);
    }

    public function test_a_name_suffix_is_stored_and_limited_to_the_offered_list(): void
    {
        $f = $this->fixture();

        $id = $this->actingAs($f['vpaa'])
            ->postJson('/api/faculties', $this->payload($f) + ['suffix' => 'Jr.'])
            ->assertCreated()
            ->assertJsonPath('suffix', 'Jr.')
            ->json('id');

        $this->actingAs($f['vpaa'])
            ->putJson("/api/faculties/{$id}", ['suffix' => null])
            ->assertOk()
            ->assertJsonPath('suffix', null);

        $this->actingAs($f['vpaa'])
            ->postJson('/api/faculties', $this->payload($f) + ['suffix' => 'Esq.'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('suffix');
    }

    public function test_a_basic_load_of_zero_is_accepted_for_an_overload_only_instructor(): void
    {
        $f = $this->fixture();

        $this->actingAs($f['vpaa'])
            ->postJson('/api/faculties', ['max_units' => 0, 'overload_units' => 15] + $this->payload($f))
            ->assertCreated()
            ->assertJsonPath('max_units', 0)
            ->assertJsonPath('overload_units', 15);
    }

    public function test_vpaa_edits_maximum_and_overload_units(): void
    {
        $f = $this->fixture();

        $this->actingAs($f['vpaa'])
            ->patchJson("/api/faculties/{$f['faculty']->id}", ['max_units' => 30, 'overload_units' => 6])
            ->assertOk()
            ->assertJsonPath('max_units', 30)
            ->assertJsonPath('overload_units', 6)
            ->assertJsonPath('unit_ceiling', 36);

        $this->assertDatabaseHas('faculties', [
            'id' => $f['faculty']->id,
            'max_units' => 30,
            'overload_units' => 6,
        ]);
    }

    public function test_unvalidated_columns_cannot_be_mass_assigned(): void
    {
        $f = $this->fixture();
        $victim = User::factory()->create(['role' => 'dean', 'department_id' => $f['department']->id]);

        $res = $this->actingAs($f['vpaa'])
            ->postJson('/api/faculties', $this->payload($f) + [
                'administrative_role' => 'dean',
                'user_id' => $victim->id,
            ])
            ->assertCreated();

        $created = Faculty::findOrFail($res->json('id'));
        $this->assertNull($created->administrative_role, 'administrative_role must not be settable through the roster form.');
        $this->assertNull($created->user_id, 'user_id must not be settable through the roster form.');
    }

    public function test_already_linked_user_id_no_longer_crashes(): void
    {
        $f = $this->fixture();
        $linked = User::factory()->create(['role' => 'dean', 'department_id' => $f['department']->id]);
        app(UserFacultyProfileService::class)->createFor($linked);

        // Used to hit the unique index on faculties.user_id and return a 500.
        $this->actingAs($f['vpaa'])
            ->postJson('/api/faculties', $this->payload($f) + ['user_id' => $linked->id])
            ->assertCreated();
    }

    public function test_archive_reports_affected_schedules_and_preserves_assignments_for_restore(): void
    {
        $f = $this->fixture();
        $live = $this->schedule($f, ['status' => 'faculty_assignment']);

        $this->actingAs($f['vpaa'])
            ->deleteJson("/api/faculties/{$f['faculty']->id}")
            ->assertOk()
            ->assertJsonPath('released_schedule_count', 1)
            ->assertJsonPath('released_schedule_ids.0', $live->id);

        $this->assertSame($f['faculty']->id, (int) $live->refresh()->faculty_id);
        $this->assertSoftDeleted('faculties', ['id' => $f['faculty']->id]);
    }

    public function test_index_exposes_the_release_count_for_the_confirmation(): void
    {
        $f = $this->fixture();
        $this->schedule($f, ['status' => 'faculty_assignment']);

        $this->actingAs($f['vpaa'])
            ->getJson('/api/faculties')
            ->assertOk()
            ->assertJsonPath('0.live_schedule_count', 1);
    }

    public function test_only_vpaa_may_create_or_delete_an_instructor(): void
    {
        $f = $this->fixture();

        foreach (['secretary', 'program_head', 'dean'] as $role) {
            $user = User::factory()->create(['role' => $role, 'department_id' => $f['department']->id]);
            $this->actingAs($user)
                ->postJson('/api/faculties', $this->payload($f))
                ->assertForbidden();
            $this->actingAs($user)
                ->deleteJson("/api/faculties/{$f['faculty']->id}")
                ->assertForbidden();
        }

        $this->actingAs($f['vpaa'])->postJson('/api/faculties', $this->payload($f))->assertCreated();
    }

    public function test_assignment_access_does_not_grant_manual_deload_editing(): void
    {
        $f = $this->fixture();
        $secretary = $this->grantCapabilities(
            User::factory()->create(['role' => 'secretary', 'department_id' => $f['department']->id]),
            ['schedule.view', 'schedule.assign_instructor'],
        );

        $this->actingAs($secretary)
            ->patchJson("/api/faculties/{$f['faculty']->id}", ['deload_units' => 3])
            ->assertForbidden();

        $this->assertSame(0, (int) $f['faculty']->fresh()->deload_units);
    }

    public function test_an_account_without_the_assignment_capability_cannot_write(): void
    {
        $f = $this->fixture();
        $dean = User::factory()->create(['role' => 'dean', 'department_id' => $f['department']->id]);

        $this->actingAs($dean)
            ->patchJson("/api/faculties/{$f['faculty']->id}", ['max_units' => 30])
            ->assertForbidden();
    }

    public function test_availability_windows_can_be_read_and_replaced(): void
    {
        $f = $this->fixture();

        $this->actingAs($f['vpaa'])
            ->getJson("/api/faculties/{$f['faculty']->id}/availabilities")
            ->assertOk()
            ->assertJsonCount(0, 'availabilities');

        $this->actingAs($f['vpaa'])
            ->putJson("/api/faculties/{$f['faculty']->id}/availabilities", [
                'availabilities' => [
                    // Weekdays are already covered by the full-time default.
                    ['day_index' => 5, 'start_time' => '08:00', 'end_time' => '12:00'],
                    ['day_index' => 5, 'start_time' => '13:00', 'end_time' => '16:00'],
                    ['day_index' => 6, 'start_time' => '08:00', 'end_time' => '17:00'],
                ],
            ])
            ->assertOk()
            ->assertJsonCount(3, 'availabilities')
            ->assertJsonPath('availabilities.0.day_label', 'Saturday');

        // A replace is a whole-week replace, not an append.
        $this->actingAs($f['vpaa'])
            ->putJson("/api/faculties/{$f['faculty']->id}/availabilities", [
                'availabilities' => [['day_index' => 6, 'start_time' => '09:00', 'end_time' => '11:00']],
            ])
            ->assertOk()
            ->assertJsonCount(1, 'availabilities')
            ->assertJsonPath('availabilities.0.day_label', 'Sunday');

        $this->assertSame(1, $f['faculty']->availabilities()->count());
    }

    public function test_availability_rejects_overlaps_and_backwards_windows(): void
    {
        $f = $this->fixture();

        $this->actingAs($f['vpaa'])
            ->putJson("/api/faculties/{$f['faculty']->id}/availabilities", [
                'availabilities' => [
                    ['day_index' => 1, 'start_time' => '08:00', 'end_time' => '12:00'],
                    ['day_index' => 1, 'start_time' => '11:00', 'end_time' => '14:00'],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('availabilities.1.start_time');

        $this->actingAs($f['vpaa'])
            ->putJson("/api/faculties/{$f['faculty']->id}/availabilities", [
                'availabilities' => [['day_index' => 1, 'start_time' => '14:00', 'end_time' => '10:00']],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('availabilities.0.end_time');
    }

    /**
     * Availability follows the assignment capability, not the role name: a
     * secretary holds it by role, while a dean holds only `schedule.view`.
     */
    public function test_availability_is_writable_only_with_the_assignment_capability(): void
    {
        $f = $this->fixture();
        $window = ['availabilities' => [['day_index' => 5, 'start_time' => '08:00', 'end_time' => '10:00']]];

        $granted = User::factory()->create(['role' => 'secretary', 'department_id' => $f['department']->id]);
        $this->actingAs($granted)
            ->putJson("/api/faculties/{$f['faculty']->id}/availabilities", $window)
            ->assertOk();

        $viewerOnly = User::factory()->create(['role' => 'dean', 'department_id' => $f['department']->id]);
        $this->actingAs($viewerOnly)
            ->putJson("/api/faculties/{$f['faculty']->id}/availabilities", $window)
            ->assertForbidden();
    }

    public function test_part_time_availability_now_drives_the_rule_engine(): void
    {
        $f = $this->fixture();
        $f['faculty']->update(['employment_type' => 'part-time']);

        $f['faculty']->availabilities()->create([
            'day_index' => 0,
            'start_time' => '13:00:00',
            'end_time' => '17:00:00',
        ]);

        $violations = app(\App\Services\Scheduling\Engine\RuleEngine::class)->validate([
            'semester_id' => $f['semester']->id,
            'section_id' => $f['section']->id,
            'course_id' => $f['course']->id,
            'room_id' => $f['room']->id,
            'department_id' => $f['department']->id,
            'faculty_id' => $f['faculty']->id,
            'day' => 'Monday',
            'start_time' => '08:00',
            'end_time' => '09:30',
            'mode' => 'on-site',
        ]);

        $this->assertContains(
            'part_time_faculty_availability',
            array_column($violations, 'rule'),
            'A morning class must violate an afternoon-only availability window.'
        );
    }

    /** Without added windows a part-timer follows the default weekday-evening hours. */
    public function test_a_part_timer_without_windows_follows_the_default_hours(): void
    {
        $f = $this->fixture();
        $f['faculty']->update(['employment_type' => 'part-time']);

        $violations = app(\App\Services\Scheduling\Engine\RuleEngine::class)->validate([
            'semester_id' => $f['semester']->id,
            'section_id' => $f['section']->id,
            'course_id' => $f['course']->id,
            'room_id' => $f['room']->id,
            'department_id' => $f['department']->id,
            'faculty_id' => $f['faculty']->id,
            'day' => 'Monday',
            'start_time' => '13:00',
            'end_time' => '14:30',
            'mode' => 'on-site',
        ]);

        $this->assertContains('part_time_faculty_availability', array_column($violations, 'rule'));
    }

    public function test_a_class_inside_a_window_clears_the_availability_rule(): void
    {
        $f = $this->fixture();
        $f['faculty']->update(['employment_type' => 'part-time']);
        $f['faculty']->availabilities()->create([
            'day_index' => 0,
            'start_time' => '13:00:00',
            'end_time' => '17:00:00',
        ]);

        $violations = app(\App\Services\Scheduling\Engine\RuleEngine::class)->validate([
            'semester_id' => $f['semester']->id,
            'section_id' => $f['section']->id,
            'course_id' => $f['course']->id,
            'room_id' => $f['room']->id,
            'department_id' => $f['department']->id,
            'faculty_id' => $f['faculty']->id,
            'day' => 'Monday',
            'start_time' => '13:00',
            'end_time' => '14:30',
            'mode' => 'on-site',
        ]);

        $this->assertNotContains('part_time_faculty_availability', array_column($violations, 'rule'));
    }

    public function test_program_must_belong_to_the_instructors_department(): void
    {
        $f = $this->fixture();
        $otherDept = Departments::create(['department_name' => 'Other', 'department_code' => 'OTH']);
        $foreign = Program::create([
            'code' => 'BSOTH',
            'name' => 'Other Program',
            'department_id' => $otherDept->id,
        ]);

        $this->actingAs($f['vpaa'])
            ->postJson('/api/faculties', $this->payload($f) + ['program_id' => $foreign->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('program_id');
    }

    public function test_an_instructor_may_have_no_specific_program_when_the_department_has_several(): void
    {
        $f = $this->fixture();
        Program::create(['department_id' => $f['department']->id, 'code' => 'BSA', 'name' => 'Accountancy']);
        $bsba = Program::create(['department_id' => $f['department']->id, 'code' => 'BSBA', 'name' => 'Business Admin']);

        $id = $this->actingAs($f['vpaa'])
            ->postJson('/api/faculties', $this->payload($f) + ['program_id' => null])
            ->assertCreated()
            ->assertJsonPath('program_id', null)
            ->json('id');

        $this->actingAs($f['vpaa'])
            ->putJson("/api/faculties/{$id}", ['program_id' => $bsba->id])
            ->assertOk()
            ->assertJsonPath('program_id', $bsba->id);

        $this->actingAs($f['vpaa'])
            ->putJson("/api/faculties/{$id}", ['program_id' => null])
            ->assertOk()
            ->assertJsonPath('program_id', null);
    }

    public function test_department_stays_required_when_the_program_is_left_empty(): void
    {
        $f = $this->fixture();
        $payload = $this->payload($f);
        unset($payload['department_id']);

        $this->actingAs($f['vpaa'])
            ->postJson('/api/faculties', $payload + ['program_id' => null])
            ->assertStatus(422)
            ->assertJsonValidationErrors('department_id');

        $this->actingAs($f['vpaa'])
            ->putJson("/api/faculties/{$f['faculty']->id}", ['department_id' => null, 'program_id' => null])
            ->assertStatus(422)
            ->assertJsonValidationErrors('department_id');

        $this->assertSame($f['department']->id, (int) $f['faculty']->fresh()->department_id);
    }

    public function test_the_only_program_of_a_department_is_selected_automatically(): void
    {
        $f = $this->fixture();
        $sole = Program::create(['department_id' => $f['department']->id, 'code' => 'BSBA', 'name' => 'Business Admin']);

        $this->actingAs($f['vpaa'])
            ->postJson('/api/faculties', $this->payload($f) + ['program_id' => null])
            ->assertCreated()
            ->assertJsonPath('program_id', $sole->id);
    }

    public function test_moving_an_instructor_to_another_department_drops_the_old_program(): void
    {
        $f = $this->fixture();
        $own = Program::create(['department_id' => $f['department']->id, 'code' => 'BSBA', 'name' => 'Business Admin']);
        Program::create(['department_id' => $f['department']->id, 'code' => 'BSA', 'name' => 'Accountancy']);
        $f['faculty']->update(['program_id' => $own->id]);
        $target = Departments::create(['department_name' => 'Education', 'department_code' => 'CED']);
        Program::create(['department_id' => $target->id, 'code' => 'BEED', 'name' => 'Elementary']);
        Program::create(['department_id' => $target->id, 'code' => 'BSED', 'name' => 'Secondary']);

        $this->actingAs($f['vpaa'])
            ->putJson("/api/faculties/{$f['faculty']->id}", ['department_id' => $target->id])
            ->assertOk()
            ->assertJsonPath('department_id', $target->id)
            ->assertJsonPath('program_id', null);
    }

    public function test_account_sync_keeps_the_instructor_program_of_a_non_program_head(): void
    {
        $f = $this->fixture();
        $bsba = Program::create(['department_id' => $f['department']->id, 'code' => 'BSBA', 'name' => 'Business Admin']);
        Program::create(['department_id' => $f['department']->id, 'code' => 'BSA', 'name' => 'Accountancy']);
        $dean = User::factory()->create(['role' => 'dean', 'department_id' => $f['department']->id, 'program_id' => null]);
        $f['faculty']->update(['user_id' => $dean->id, 'program_id' => $bsba->id]);

        app(UserFacultyProfileService::class)->sync($dean->fresh());

        $this->assertSame($bsba->id, (int) $f['faculty']->fresh()->program_id);
    }

    public function test_account_sync_applies_a_program_heads_program(): void
    {
        $f = $this->fixture();
        Program::create(['department_id' => $f['department']->id, 'code' => 'BSBA', 'name' => 'Business Admin']);
        $bsa = Program::create(['department_id' => $f['department']->id, 'code' => 'BSA', 'name' => 'Accountancy']);
        $head = User::factory()->create(['role' => 'program_head', 'department_id' => $f['department']->id, 'program_id' => $bsa->id]);
        $f['faculty']->update(['user_id' => $head->id, 'program_id' => null]);

        app(UserFacultyProfileService::class)->sync($head->fresh());

        $this->assertSame($bsa->id, (int) $f['faculty']->fresh()->program_id);
    }

    public function test_program_head_faculty_index_is_scoped_to_the_assigned_program(): void
    {
        $department = Departments::create(['department_name' => 'Education', 'department_code' => 'CED']);
        $bped = Program::create(['department_id' => $department->id, 'code' => 'BPED', 'name' => 'Physical Education']);
        $beed = Program::create(['department_id' => $department->id, 'code' => 'BEED', 'name' => 'Elementary Education']);
        $head = $this->grantCapabilities(User::factory()->create([
            'role' => 'program_head',
            'department_id' => $department->id,
            'program_id' => $bped->id,
        ]), ['schedule.view']);
        $bpedFaculty = Faculty::create([
            'first_name' => 'BPED', 'last_name' => 'Instructor', 'employment_type' => 'full-time',
            'max_units' => 21, 'department_id' => $department->id, 'program_id' => $bped->id, 'status' => 'active',
        ]);
        Faculty::create([
            'first_name' => 'BEED', 'last_name' => 'Instructor', 'employment_type' => 'full-time',
            'max_units' => 21, 'department_id' => $department->id, 'program_id' => $beed->id, 'status' => 'active',
        ]);

        $this->actingAs($head)->getJson('/api/faculties')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $bpedFaculty->id)
            ->assertJsonPath('0.program_id', $bped->id);
    }

    /** @return array<string, mixed> */
    public function test_the_same_instructor_cannot_be_added_twice_in_a_department(): void
    {
        $f = $this->fixture();
        $payload = $this->payload($f) + ['middle_name' => 'Reyes'];

        $this->actingAs($f['vpaa'])->postJson('/api/faculties', $payload)->assertCreated();

        // Case and spacing do not make a different person.
        $this->actingAs($f['vpaa'])
            ->postJson('/api/faculties', [
                ...$payload,
                'first_name' => '  '.strtoupper($payload['first_name']).' ',
                'last_name' => strtolower($payload['last_name']),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('first_name');

        // A different middle name or suffix is a different person.
        $this->actingAs($f['vpaa'])->postJson('/api/faculties', [...$payload, 'middle_name' => 'Santos'])->assertCreated();
        $this->actingAs($f['vpaa'])->postJson('/api/faculties', [...$payload, 'suffix' => 'Jr.'])->assertCreated();

        $this->assertSame(3, Faculty::query()->where('first_name', $payload['first_name'])->where('last_name', $payload['last_name'])->count());
    }

    public function test_renaming_onto_another_instructor_or_an_archived_one_is_refused(): void
    {
        $f = $this->fixture();
        $payload = $this->payload($f);
        $first = $this->actingAs($f['vpaa'])->postJson('/api/faculties', $payload)->assertCreated()->json('id');
        $second = $this->actingAs($f['vpaa'])
            ->postJson('/api/faculties', [...$payload, 'first_name' => 'Other'])
            ->assertCreated()
            ->json('id');

        $this->actingAs($f['vpaa'])
            ->putJson("/api/faculties/{$second}", ['first_name' => $payload['first_name']])
            ->assertUnprocessable();

        // Saving an instructor under their own name is not a duplicate.
        $this->actingAs($f['vpaa'])
            ->putJson("/api/faculties/{$first}", ['first_name' => $payload['first_name']])
            ->assertOk();

        Faculty::query()->findOrFail($first)->delete();
        $this->actingAs($f['vpaa'])
            ->postJson('/api/faculties', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'An archived instructor already has this name in this department. Restore them from Archives instead of adding them again.');
    }

    public function test_deactivation_requires_releasing_active_semester_assignments(): void
    {
        $f = $this->fixture();
        $schedule = $this->schedule($f, ['status' => 'faculty_assignment']);
        $url = "/api/faculties/{$f['faculty']->id}";

        $this->actingAs($f['vpaa'])->putJson($url, ['status' => 'inactive'])->assertConflict();
        $this->assertSame('active', $f['faculty']->refresh()->status);
        $this->assertSame($f['faculty']->id, $schedule->refresh()->faculty_id);

        $schedule->update(['faculty_id' => null]);
        $this->putJson($url, ['status' => 'inactive'])->assertOk()->assertJsonPath('status', 'inactive');
    }

    private function payload(array $f): array
    {
        return [
            'first_name' => 'New',
            'last_name' => 'Instructor',
            'employment_type' => 'full-time',
            'max_units' => 18,
            'department_id' => $f['department']->id,
            'status' => 'active',
        ];
    }

    /** @return array<string, mixed> */
    private function fixture(): array
    {
        $department = Departments::create(['department_name' => 'Mgmt Dept', 'department_code' => 'MGT']);
        $semester = Semester::create([
            'academic_year' => '2026-2027',
            'semester' => '1st',
            'is_active' => true,
            'is_enabled' => true,
        ]);

        return [
            'department' => $department,
            'semester' => $semester,
            'room' => Rooms::create([
                'room_code' => 'MGT101',
                'room_type' => 'lecture',
                'status' => 'available',
                'department_id' => $department->id,
            ]),
            'course' => Course::create([
                'course_code' => 'MGT101',
                'course_name' => 'Mgmt Course',
                'lecture_hours' => 3,
                'lab_hours' => 0,
                'units' => 3,
                'course_category' => 'major',
                'room_type_required' => 'lecture',
                'year_level' => '1',
                'semester' => '1st',
                'department_id' => $department->id,
                'status' => 'active',
            ]),
            'section' => Sections::create([
                'section_name' => 'MGT-1A',
                'year_level' => '1',
                'semester' => '1st',
                'department_id' => $department->id,
                'semester_id' => $semester->id,
                'status' => 'active',
            ]),
            'faculty' => Faculty::create([
                'first_name' => 'Load',
                'last_name' => 'Instructor',
                'employment_type' => 'full-time',
                'max_units' => 18,
                'deload_units' => 0,
                'overload_units' => 0,
                'department_id' => $department->id,
                'status' => 'active',
            ]),
            'vpaa' => User::factory()->create(['role' => 'vpaa', 'department_id' => $department->id]),
        ];
    }

    /** @param array<string, mixed> $fixture */
    private function schedule(array $fixture, array $overrides = []): Schedule
    {
        return Schedule::create(array_merge([
            'semester_id' => $fixture['semester']->id,
            'section_id' => $fixture['section']->id,
            'course_id' => $fixture['course']->id,
            'room_id' => $fixture['room']->id,
            'department_id' => $fixture['department']->id,
            'faculty_id' => $fixture['faculty']->id,
            'day' => 'Monday',
            'start_time' => '08:00',
            'end_time' => '09:30',
            'mode' => 'on-site',
        ], $overrides));
    }
}
