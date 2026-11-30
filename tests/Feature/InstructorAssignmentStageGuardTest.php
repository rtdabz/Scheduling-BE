<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Departments;
use App\Models\Program;
use App\Models\Faculty;
use App\Models\Rooms;
use App\Models\Schedule;
use App\Models\Sections;
use App\Models\Semester;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `InstructorAssignmentController` has always refused to assign an instructor
 * before VPAA approval, but the schedule write endpoints accepted a faculty_id at
 * any status — so the rule only held because the client happened to hide the
 * controls. Withdrawal now releases assignments, which is pointless if the next
 * request can put one straight back on a `revision` row.
 */
class InstructorAssignmentStageGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_assignment_is_refused_before_vpaa_approval(): void
    {
        $fixture = $this->fixture();
        $schedule = $this->schedule($fixture, ['status' => 'revision']);

        $this->actingAs($fixture['user'])
            ->putJson("/api/schedules/{$schedule->id}", ['faculty_id' => $fixture['faculty']->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Instructor assignment is available only after VPAA approval.');

        $this->assertNull($schedule->refresh()->faculty_id);
    }

    public function test_assignment_is_allowed_once_the_schedule_is_approved(): void
    {
        $fixture = $this->fixture();
        $schedule = $this->schedule($fixture, ['status' => 'approved']);

        $this->actingAs($fixture['user'])
            ->putJson("/api/schedules/{$schedule->id}", ['faculty_id' => $fixture['faculty']->id])
            ->assertOk();

        $this->assertSame($fixture['faculty']->id, $schedule->refresh()->faculty_id);
    }

    public function test_a_finalized_schedule_cannot_be_reassigned(): void
    {
        $fixture = $this->fixture();
        $other = Faculty::create([
            'first_name' => 'Other',
            'last_name' => 'Instructor',
            'employment_type' => 'full-time',
            'max_units' => 18,
            'department_id' => $fixture['department']->id,
            'status' => 'active',
        ]);
        $schedule = $this->schedule($fixture, [
            'status' => 'finalized',
            'faculty_id' => $fixture['faculty']->id,
        ]);

        $this->actingAs($fixture['user'])
            ->putJson("/api/schedules/{$schedule->id}", ['faculty_id' => $other->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'A finalized schedule cannot be reassigned.');

        $this->assertSame($fixture['faculty']->id, $schedule->refresh()->faculty_id);
    }

    public function test_relocating_a_row_may_carry_its_existing_instructor(): void
    {
        $fixture = $this->fixture();
        $schedule = $this->schedule($fixture, [
            'status' => 'revision',
            'faculty_id' => $fixture['faculty']->id,
        ]);

        // Re-sending the value the row already holds is what the plotting save
        // does on every relocate, so it must not be treated as an assignment.
        $this->actingAs($fixture['user'])
            ->putJson("/api/schedules/{$schedule->id}", [
                'faculty_id' => $fixture['faculty']->id,
                'day' => 'Tuesday',
            ])
            ->assertOk();

        $this->assertSame('Tuesday', $schedule->refresh()->day);
    }

    public function test_a_local_timetable_editor_can_clear_a_retained_instructor_during_revision(): void
    {
        $fixture = $this->fixture();
        $schedule = $this->schedule($fixture, [
            'status' => 'revision',
            'faculty_id' => $fixture['faculty']->id,
        ]);

        $this->actingAs($fixture['user'])
            ->putJson("/api/schedules/{$schedule->id}", ['faculty_id' => null])
            ->assertOk();

        $this->assertNull($schedule->refresh()->faculty_id);
    }

    public function test_all_write_paths_require_reopening_completed_linked_meetings_before_replacement(): void
    {
        $fixture = $this->fixture();
        $current = ['status' => 'approved', 'faculty_id' => $fixture['faculty']->id];
        $first = $this->schedule($fixture, $current);
        $second = $this->schedule($fixture, $current + ['day' => 'Wednesday', 'faculty_assignment_done' => true]);
        $replacement = $fixture['faculty']->replicate();
        $replacement->first_name = 'Replacement';
        $replacement->save();

        $faculty = ['faculty_id' => $replacement->id];
        $locked = 'Instructor assignments are marked done. Choose Edit Assignments before changing them.';
        $this->actingAs($fixture['user'])->patchJson('/api/instructor-assignments/'.$first->id, $faculty)
            ->assertUnprocessable()->assertJsonPath('message', $locked);
        $this->putJson('/api/schedules/'.$first->id, $faculty)
            ->assertUnprocessable()->assertJsonPath('message', $locked);
        $this->patchJson('/api/schedules/batch-faculty', ['assignments' => [['schedule_ids' => [$first->id]] + $faculty]])
            ->assertUnprocessable()->assertJsonPath('violations.0.schedule_id', $second->id);
        $this->postJson('/api/schedules/batch', ['operations' => [['id' => $first->id] + $faculty]])
            ->assertUnprocessable()->assertJsonPath('message', $locked);
        $this->assertSame($fixture['faculty']->id, $first->refresh()->faculty_id);
        $this->assertSame($fixture['faculty']->id, $second->refresh()->faculty_id);

        $this->patchJson('/api/schedules/batch-faculty-done', ['ids' => [$first->id], 'done' => false])
            ->assertOk()->assertJsonCount(2, 'schedules');
        $this->assertFalse($second->refresh()->faculty_assignment_done);
        $this->patchJson('/api/instructor-assignments/'.$first->id, $faculty)->assertOk();
        $this->assertSame($replacement->id, $first->refresh()->faculty_id);
        $this->assertSame($replacement->id, $second->refresh()->faculty_id);
    }

    public function test_done_requires_an_approved_group_and_finalized_rows_cannot_be_cleared_or_reopened(): void
    {
        $fixture = $this->fixture();
        $first = $this->schedule($fixture, ['status' => 'approved', 'faculty_id' => $fixture['faculty']->id]);
        $second = $this->schedule($fixture, [
            'status' => 'revision', 'day' => 'Wednesday', 'faculty_id' => $fixture['faculty']->id,
        ]);
        $this->actingAs($fixture['user'])->patchJson('/api/schedules/batch-faculty-done', ['ids' => [$first->id], 'done' => true])
            ->assertUnprocessable()->assertJsonPath('message', 'Instructor assignment is available only after VPAA approval.');
        $this->assertFalse($first->refresh()->faculty_assignment_done);

        $second->update(['status' => 'finalized', 'faculty_assignment_done' => true]);
        $this->patchJson('/api/schedules/batch-faculty-done', ['ids' => [$first->id], 'done' => false])->assertUnprocessable();
        $this->patchJson('/api/instructor-assignments/'.$first->id, ['faculty_id' => null])->assertUnprocessable();
        $this->putJson('/api/schedules/'.$second->id, ['faculty_id' => null])->assertUnprocessable();
        $this->patchJson('/api/schedules/batch-faculty', ['assignments' => [['schedule_ids' => [$second->id], 'faculty_id' => null]]])
            ->assertUnprocessable();
        $this->assertTrue($second->refresh()->faculty_assignment_done);
        $this->assertSame($fixture['faculty']->id, $second->faculty_id);
    }

    public function test_a_legacy_archived_instructor_can_be_replaced_in_the_active_semester_only(): void
    {
        $fixture = $this->fixture();
        $current = $this->schedule($fixture, [
            'status' => 'approved', 'faculty_id' => $fixture['faculty']->id, 'faculty_assignment_done' => true,
        ]);
        $previous = Semester::create(['academic_year' => '2025-2026', 'semester' => '2nd', 'is_active' => false]);
        $previousSection = $fixture['section']->replicate();
        $previousSection->fill(['semester_id' => $previous->id, 'semester' => '2nd'])->save();
        $historical = $this->schedule($fixture, [
            'semester_id' => $previous->id, 'section_id' => $previousSection->id,
            'status' => 'finalized', 'faculty_id' => $fixture['faculty']->id, 'faculty_assignment_done' => true,
        ]);
        $replacement = $fixture['faculty']->replicate();
        $replacement->first_name = 'Replacement';
        $replacement->save();
        // A profile already archived before this workflow fix still has its historical id and done flag.
        $fixture['faculty']->delete();

        $this->actingAs($fixture['user'])->putJson('/api/schedules/'.$current->id, ['faculty_id' => $replacement->id])->assertOk();
        $this->assertSame($replacement->id, $current->refresh()->faculty_id);
        $this->assertFalse($current->faculty_assignment_done);
        $this->assertSame($fixture['faculty']->id, $historical->refresh()->faculty_id);
        $this->assertTrue($historical->faculty_assignment_done);
    }

    public function test_batch_faculty_refuses_a_row_outside_the_assignment_stage(): void
    {
        $fixture = $this->fixture();
        $assignable = $this->schedule($fixture, ['status' => 'faculty_assignment']);
        $notAssignable = $this->schedule($fixture, [
            'status' => 'revision',
            'day' => 'Wednesday',
        ]);

        $this->actingAs($fixture['user'])
            ->patchJson('/api/schedules/batch-faculty', [
                'assignments' => [[
                    'schedule_ids' => [$assignable->id, $notAssignable->id],
                    'faculty_id' => $fixture['faculty']->id,
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonPath('violations.0.rule', 'instructor_assignment_stage')
            ->assertJsonPath('violations.0.schedule_id', $notAssignable->id);

        // Nothing is written when any row in the set is refused.
        $this->assertNull($assignable->refresh()->faculty_id);
        $this->assertNull($notAssignable->refresh()->faculty_id);
    }

    public function test_historical_instructor_writes_are_refused_without_an_expected_semester(): void
    {
        $fixture = $this->fixture();
        $historical = $this->schedule($fixture, [
            'status' => 'approved', 'faculty_id' => $fixture['faculty']->id, 'faculty_assignment_done' => true,
        ]);
        $active = Semester::create(['academic_year' => '2026-2027', 'semester' => '2nd', 'is_active' => true]);
        $section = $fixture['section']->replicate();
        $section->fill(['semester_id' => $active->id, 'semester' => '2nd'])->save();
        $current = $this->schedule($fixture, ['semester_id' => $active->id, 'section_id' => $section->id, 'status' => 'approved']);

        $this->actingAs($fixture['user'])->putJson('/api/schedules/'.$historical->id, ['faculty_id' => null])->assertUnprocessable();
        $this->patchJson('/api/instructor-assignments/'.$historical->id, ['faculty_id' => null])->assertUnprocessable();
        $this->postJson('/api/schedules/batch', ['operations' => [['id' => $historical->id, 'faculty_id' => null]]])->assertUnprocessable();
        $this->patchJson('/api/schedules/batch-faculty', ['assignments' => [
            ['schedule_ids' => [$current->id], 'faculty_id' => $fixture['faculty']->id],
            ['schedule_ids' => [$historical->id], 'faculty_id' => null],
        ]])->assertUnprocessable();
        $this->patchJson('/api/schedules/batch-faculty-done', ['ids' => [$historical->id], 'done' => false])->assertUnprocessable();
        $this->patchJson('/api/schedules/batch-status', ['ids' => [$historical->id], 'status' => 'finalized'])->assertUnprocessable();
        $this->deleteJson('/api/instructor-assignments/sections/'.$fixture['section']->id)->assertUnprocessable();

        $this->assertTrue($historical->refresh()->faculty_assignment_done);
        $this->assertSame('approved', $historical->status);
        $this->assertSame($fixture['faculty']->id, $historical->faculty_id);
        $this->assertNull($current->refresh()->faculty_id);
    }

    public function test_an_explicit_stale_semester_rejects_instructor_writes_even_for_current_rows(): void
    {
        $fixture = $this->fixture();
        $inactive = Semester::create(['academic_year' => '2026-2027', 'semester' => '2nd', 'is_active' => false]);
        $current = $this->schedule($fixture, ['status' => 'approved', 'faculty_id' => $fixture['faculty']->id]);
        $stale = ['expected_active_semester_id' => $inactive->id];

        $this->actingAs($fixture['user'])->putJson('/api/schedules/'.$current->id, $stale + ['faculty_id' => null])->assertConflict();
        $this->patchJson('/api/instructor-assignments/'.$current->id, $stale + ['faculty_id' => null])->assertConflict();
        $this->patchJson('/api/schedules/batch-faculty', $stale + ['assignments' => [
            ['schedule_ids' => [$current->id], 'faculty_id' => null],
        ]])->assertConflict();
        $this->patchJson('/api/schedules/batch-faculty-done', $stale + ['ids' => [$current->id], 'done' => true])->assertConflict();
        $this->patchJson('/api/schedules/batch-status', $stale + ['ids' => [$current->id], 'status' => 'finalized'])->assertConflict();
        $this->postJson('/api/instructor-assignments/clear', $stale + ['section_ids' => [$fixture['section']->id]])->assertConflict();

        $this->assertFalse($current->refresh()->faculty_assignment_done);
        $this->assertSame($fixture['faculty']->id, $current->faculty_id);
    }

    /** @return array<string, mixed> */
    private function fixture(): array
    {
        $department = Departments::create(['department_name' => 'Stage Dept', 'department_code' => 'STG']);
        // Schedule capabilities and section scheduling both require the
        // department to own a program.
        $program = Program::create(['department_id' => $department->id, 'code' => 'STGP', 'name' => 'Stage Program']);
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
                'room_code' => 'STG101',
                'room_type' => 'lecture',
                'status' => 'available',
                'department_id' => $department->id,
            ]),
            'course' => Course::create([
                'course_code' => 'STG101',
                'course_name' => 'Stage Course',
                'lecture_hours' => 1,
                'lab_hours' => 0,
                'units' => 1,
                'course_category' => 'major',
                'room_type_required' => 'lecture',
                'year_level' => '1',
                'semester' => '1st',
                'department_id' => $department->id,
                'status' => 'active',
            ]),
            'section' => Sections::create([
                'section_name' => 'STG-1A',
                'year_level' => '1',
                'semester' => '1st',
                'department_id' => $department->id,
                'program_id' => $program->id,
                'semester_id' => $semester->id,
                'status' => 'active',
            ]),
            'faculty' => Faculty::create([
                'first_name' => 'Stage',
                'last_name' => 'Instructor',
                'employment_type' => 'full-time',
                'max_units' => 18,
                'department_id' => $department->id,
                'status' => 'active',
            ]),
            'user' => $this->grantCapabilities(User::factory()->create(['role' => 'secretary', 'department_id' => $department->id])),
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
            'faculty_id' => null,
            'day' => 'Monday',
            'start_time' => '08:00',
            'end_time' => '09:00',
            'mode' => 'on-site',
        ], $overrides));
    }
}
