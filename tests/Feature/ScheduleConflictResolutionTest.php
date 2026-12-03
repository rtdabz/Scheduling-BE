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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Resolution is a transaction, not a button.
 *
 * The conflict inbox derives its entries from the persisted timetable, and a
 * resolution is accepted only when a fresh scan inside the same transaction no
 * longer produces the conflict's id. Anything that fails -- a move that leaves
 * the clash, a move that creates a new one, a class locked at an approval
 * stage -- rolls back whole, and nothing is ever written to `schedules.status`
 * to mark a conflict resolved.
 */
class ScheduleConflictResolutionTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_inbox_lists_a_section_conflict_with_its_resolution_options(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'course_id' => $fixture['otherCourse']->id,
            'room_id' => $fixture['otherRoom']->id,
        ]);

        $response = $this->actingAs($fixture['user'])
            ->getJson('/api/conflicts?semester_id='.$fixture['semester']->id)
            ->assertOk();

        $conflicts = collect($response->json('conflicts'))->keyBy('rule');
        $this->assertTrue($conflicts->has('section_conflict'), 'The two classes share a section and a time.');
        $this->assertSame(
            "section_conflict:{$left->id}:{$right->id}",
            $conflicts['section_conflict']['id'],
            'A conflict id is its rule and its pair, low id first.',
        );
        $this->assertContains('move_schedule', $conflicts['section_conflict']['resolution_options']);
        $this->assertNotContains('apply_recommendation', $conflicts['section_conflict']['resolution_options']);
    }

    public function test_an_archived_class_is_not_scanned_as_a_conflict(): void
    {
        $fixture = $this->fixture();
        $live = $this->schedule($fixture);
        $archived = $this->schedule($fixture, [
            'course_id' => $fixture['otherCourse']->id,
            'room_id' => $fixture['otherRoom']->id,
        ]);
        $archived->delete();

        $response = $this->actingAs($fixture['user'])
            ->getJson('/api/conflicts?semester_id='.$fixture['semester']->id)
            ->assertOk();

        $this->assertSame(
            [],
            $response->json('conflicts'),
            'A deleted meeting is off the timetable, so it cannot clash with one that is still on it.',
        );
        $this->assertNotNull($live->fresh(), 'Only the archived row was removed.');
    }

    public function test_a_conflict_move_cannot_update_the_outgoing_semester(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'course_id' => $fixture['otherCourse']->id,
            'room_id' => $fixture['otherRoom']->id,
        ]);
        $before = $right->refresh()->getAttributes();
        Semester::create(['academic_year' => '2027-2028', 'semester' => '1st', 'is_active' => true]);

        $this->actingAs($fixture['user'])->postJson("/api/conflicts/section_conflict:{$left->id}:{$right->id}/resolve", [
            'action' => 'move_schedule',
            'schedule_id' => $right->id,
            'day' => 'Monday',
            'start_time' => '10:00',
            'end_time' => '11:00',
        ])->assertConflict();

        $this->assertEquals($before, $right->refresh()->getAttributes());
    }

    public function test_moving_a_class_resolves_the_conflict_and_records_history_and_an_audit_entry(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'course_id' => $fixture['otherCourse']->id,
            'room_id' => $fixture['otherRoom']->id,
        ]);
        $conflictId = "section_conflict:{$left->id}:{$right->id}";

        $response = $this->actingAs($fixture['user'])
            ->postJson("/api/conflicts/{$conflictId}/resolve", [
                'action' => 'move_schedule',
                'schedule_id' => $right->id,
                'day' => 'Monday',
                'start_time' => '10:00',
                'end_time' => '11:00',
                'reason' => 'Moved to a free slot.',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'resolved')
            ->assertJsonPath('conflict_id', $conflictId);

        $this->assertSame([], $response->json('remaining_conflicts'));
        $this->assertDatabaseHas('schedules', [
            'id' => $right->id,
            'start_time' => '10:00',
            'status' => 'draft',
        ]);
        $this->assertDatabaseHas('scheduling_audit_logs', ['action' => 'conflict_resolved']);
        $this->assertDatabaseHas('schedule_history_versions', [
            'action' => 'conflict_resolved',
            'reason' => 'Moved to a free slot.',
        ]);
        $this->assertDatabaseHas('schedule_history_items', ['original_schedule_id' => $right->id]);
    }

    public function test_a_move_that_leaves_the_conflict_in_place_is_rejected_whole(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'course_id' => $fixture['otherCourse']->id,
            'room_id' => $fixture['otherRoom']->id,
        ]);
        $conflictId = "section_conflict:{$left->id}:{$right->id}";

        // Still inside the window it clashes over, so the section conflict stands.
        $this->actingAs($fixture['user'])
            ->postJson("/api/conflicts/{$conflictId}/resolve", [
                'action' => 'move_schedule',
                'schedule_id' => $right->id,
                'day' => 'Monday',
                'start_time' => '08:00',
                'end_time' => '09:00',
            ])
            ->assertStatus(422);

        $this->assertDatabaseHas('schedules', ['id' => $right->id, 'start_time' => '08:00']);
        $this->assertDatabaseMissing('scheduling_audit_logs', ['action' => 'conflict_resolved']);
        $this->assertDatabaseMissing('schedule_history_versions', ['action' => 'conflict_resolved']);
    }

    public function test_a_move_into_another_clash_is_refused_and_rolled_back(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'course_id' => $fixture['otherCourse']->id,
            'room_id' => $fixture['otherRoom']->id,
        ]);
        // A third class already holds 10:00 in the same section.
        $this->schedule($fixture, [
            'course_id' => $fixture['thirdCourse']->id,
            'room_id' => $fixture['thirdRoom']->id,
            'start_time' => '10:00',
            'end_time' => '11:00',
        ]);
        $conflictId = "section_conflict:{$left->id}:{$right->id}";

        $this->actingAs($fixture['user'])
            ->postJson("/api/conflicts/{$conflictId}/resolve", [
                'action' => 'move_schedule',
                'schedule_id' => $right->id,
                'day' => 'Monday',
                'start_time' => '10:00',
                'end_time' => '11:00',
            ])
            ->assertStatus(422);

        $this->assertDatabaseHas('schedules', ['id' => $right->id, 'start_time' => '08:00']);
        $this->assertDatabaseMissing('scheduling_audit_logs', ['action' => 'conflict_resolved']);
    }

    public function test_a_room_conflict_is_resolved_by_moving_the_class_to_another_room(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'section_id' => $fixture['otherSection']->id,
            'course_id' => $fixture['otherCourse']->id,
        ]);
        $conflictId = "room_conflict:{$left->id}:{$right->id}";

        $this->actingAs($fixture['user'])
            ->postJson("/api/conflicts/{$conflictId}/resolve", [
                'action' => 'change_room',
                'schedule_id' => $right->id,
                'room_id' => $fixture['otherRoom']->id,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'resolved');

        $this->assertDatabaseHas('schedules', ['id' => $right->id, 'room_id' => $fixture['otherRoom']->id]);
    }

    public function test_a_faculty_conflict_is_resolved_by_reassigning_the_instructor(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture, ['faculty_id' => $fixture['faculty']->id, 'status' => 'approved']);
        $right = $this->schedule($fixture, [
            'section_id' => $fixture['otherSection']->id,
            'course_id' => $fixture['otherCourse']->id,
            'room_id' => $fixture['otherRoom']->id,
            'faculty_id' => $fixture['faculty']->id,
            'status' => 'approved',
        ]);
        $conflictId = "faculty_conflict:{$left->id}:{$right->id}";

        $this->actingAs($fixture['user'])
            ->postJson("/api/conflicts/{$conflictId}/resolve", [
                'action' => 'reassign_instructor',
                'schedule_id' => $right->id,
                'faculty_id' => $fixture['otherFaculty']->id,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'resolved');

        $this->assertDatabaseHas('schedules', [
            'id' => $right->id,
            'faculty_id' => $fixture['otherFaculty']->id,
        ]);
    }

    public function test_an_instructor_conflict_cannot_be_allowed_to_stand(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture, ['faculty_id' => $fixture['faculty']->id]);
        $right = $this->schedule($fixture, [
            'section_id' => $fixture['otherSection']->id,
            'course_id' => $fixture['otherCourse']->id,
            'room_id' => $fixture['otherRoom']->id,
            'faculty_id' => $fixture['faculty']->id,
        ]);

        $this->actingAs($fixture['user'])
            ->postJson("/api/conflicts/faculty_conflict:{$left->id}:{$right->id}/override", [
                'confirm' => true,
                'reason' => 'Department head approved the double booking.',
            ])
            ->assertNotFound();

        $this->assertDatabaseMissing('scheduling_audit_logs', ['action' => 'conflict_overridden']);
    }

    public function test_a_conflict_that_is_already_gone_answers_409_with_the_open_list(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'course_id' => $fixture['otherCourse']->id,
            'room_id' => $fixture['otherRoom']->id,
            'start_time' => '10:00',
            'end_time' => '11:00',
        ]);

        $this->actingAs($fixture['user'])
            ->postJson("/api/conflicts/section_conflict:{$left->id}:{$right->id}/resolve", [
                'action' => 'move_schedule',
                'schedule_id' => $right->id,
                'day' => 'Tuesday',
                'start_time' => '10:00',
                'end_time' => '11:00',
            ])
            ->assertStatus(409)
            ->assertJsonStructure(['message', 'conflicts']);
    }

    public function test_a_class_named_in_the_request_must_belong_to_the_conflict(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'course_id' => $fixture['otherCourse']->id,
            'room_id' => $fixture['otherRoom']->id,
        ]);
        $unrelated = $this->schedule($fixture, [
            'course_id' => $fixture['thirdCourse']->id,
            'room_id' => $fixture['thirdRoom']->id,
            'day' => 'Friday',
        ]);

        $this->actingAs($fixture['user'])
            ->postJson("/api/conflicts/section_conflict:{$left->id}:{$right->id}/resolve", [
                'action' => 'move_schedule',
                'schedule_id' => $unrelated->id,
                'day' => 'Friday',
                'start_time' => '10:00',
                'end_time' => '11:00',
            ])
            ->assertStatus(422);

        $this->assertDatabaseHas('schedules', ['id' => $unrelated->id, 'start_time' => '08:00']);
    }

    public function test_a_class_locked_at_an_approval_stage_cannot_be_replotted_here(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'course_id' => $fixture['otherCourse']->id,
            'room_id' => $fixture['otherRoom']->id,
            'status' => 'approved',
        ]);

        $this->actingAs($fixture['user'])
            ->postJson("/api/conflicts/section_conflict:{$left->id}:{$right->id}/resolve", [
                'action' => 'move_schedule',
                'schedule_id' => $right->id,
                'day' => 'Monday',
                'start_time' => '10:00',
                'end_time' => '11:00',
            ])
            ->assertStatus(422);

        $this->assertDatabaseHas('schedules', ['id' => $right->id, 'start_time' => '08:00']);
    }

    public function test_another_departments_class_cannot_be_resolved(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'course_id' => $fixture['otherCourse']->id,
            'room_id' => $fixture['otherRoom']->id,
        ]);

        $elsewhere = Departments::create(['department_name' => 'Elsewhere', 'department_code' => 'ELS']);
        Program::create(['department_id' => $elsewhere->id, 'code' => 'ELSP', 'name' => 'Elsewhere Program']);
        $outsider = $this->grantCapabilities(
            User::factory()->create(['role' => 'secretary', 'department_id' => $elsewhere->id]),
        );

        $this->actingAs($outsider)
            ->postJson("/api/conflicts/section_conflict:{$left->id}:{$right->id}/resolve", [
                'action' => 'move_schedule',
                'schedule_id' => $right->id,
                'day' => 'Monday',
                'start_time' => '10:00',
                'end_time' => '11:00',
            ])
            ->assertStatus(403);

        $this->assertDatabaseHas('schedules', ['id' => $right->id, 'start_time' => '08:00']);
    }

    public function test_resolving_without_the_update_capability_is_refused(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'course_id' => $fixture['otherCourse']->id,
            'room_id' => $fixture['otherRoom']->id,
        ]);

        $reader = $this->grantCapabilities(
            // A Dean holds schedule.view but not schedule.update, so the only
            // capability needed here is reading the inbox.
            User::factory()->create(['role' => 'dean', 'department_id' => $fixture['department']->id]),
            ['schedule.view'],
        );

        $this->actingAs($reader)
            ->postJson("/api/conflicts/section_conflict:{$left->id}:{$right->id}/resolve", [
                'action' => 'move_schedule',
                'schedule_id' => $right->id,
                'day' => 'Monday',
                'start_time' => '10:00',
                'end_time' => '11:00',
            ])
            ->assertStatus(403);
    }

    public function test_a_percent_encoded_conflict_id_reaches_the_same_conflict(): void
    {
        // The client encodes the id into the path, so the colons arrive as %3A.
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'course_id' => $fixture['otherCourse']->id,
            'room_id' => $fixture['otherRoom']->id,
        ]);
        $conflictId = rawurlencode("section_conflict:{$left->id}:{$right->id}");

        $this->actingAs($fixture['user'])
            ->postJson("/api/conflicts/{$conflictId}/resolve", [
                'action' => 'move_schedule',
                'schedule_id' => $right->id,
                'day' => 'Monday',
                'start_time' => '10:00',
                'end_time' => '11:00',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'resolved');
    }

    public function test_an_unknown_conflict_identifier_is_a_404(): void
    {
        $fixture = $this->fixture();

        $this->actingAs($fixture['user'])
            ->getJson('/api/conflicts/not-a-conflict/recommendations')
            ->assertStatus(404);
    }

    public function test_a_room_conflict_recommends_another_room_first_and_it_resolves(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'section_id' => $fixture['otherSection']->id,
            'course_id' => $fixture['otherCourse']->id,
        ]);
        $conflictId = "room_conflict:{$left->id}:{$right->id}";

        $response = $this->actingAs($fixture['user'])
            ->getJson("/api/conflicts/{$conflictId}/recommendations")
            ->assertOk()
            ->assertJsonPath('conflict.id', $conflictId);

        $options = $response->json('options');
        $this->assertGreaterThanOrEqual(3, count($options), 'A wide-open week offers several fixes.');
        $this->assertLessThanOrEqual(5, count($options));
        $this->assertSame('change_room', $options[0]['action'], 'Same time in another room disturbs the least.');
        $this->assertSame(1, $options[0]['rank']);
        $this->assertSame(['Same day and time', 'Only the room changes'], $options[0]['reasons']);
        foreach ($options as $option) {
            $this->assertNotEmpty($option['reasons'], 'Every option says why it ranks where it does.');
        }

        $this->actingAs($fixture['user'])
            ->postJson("/api/conflicts/{$conflictId}/resolve", $options[0]['payload'])
            ->assertOk()
            ->assertJsonPath('status', 'resolved');
    }

    public function test_every_recommended_fix_for_a_section_conflict_resolves_it(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture, ['faculty_id' => $fixture['faculty']->id]);
        $right = $this->schedule($fixture, [
            'course_id' => $fixture['otherCourse']->id,
            'room_id' => $fixture['otherRoom']->id,
        ]);
        // The instructor is busy at 09:00, so a move of the left class there
        // looks free to the room grid but is not.
        $this->schedule($fixture, [
            'section_id' => $fixture['otherSection']->id,
            'course_id' => $fixture['thirdCourse']->id,
            'room_id' => $fixture['thirdRoom']->id,
            'faculty_id' => $fixture['faculty']->id,
            'start_time' => '09:00',
            'end_time' => '10:00',
        ]);
        $conflictId = "section_conflict:{$left->id}:{$right->id}";

        $options = $this->actingAs($fixture['user'])
            ->getJson("/api/conflicts/{$conflictId}/recommendations")
            ->assertOk()
            ->json('options');

        $this->assertNotEmpty($options);
        foreach ($options as $option) {
            $this->assertNotContains($option['action'], ['change_room', 'reassign_instructor'], 'Neither clears a section clash.');
            $this->assertFalse(
                $option['schedule_id'] === $left->id && $option['day'] === 'Monday' && $option['start_time'] === '09:00',
                'The instructor already teaches at that hour.',
            );
        }

        foreach ($options as $option) {
            DB::beginTransaction();
            $this->actingAs($fixture['user'])
                ->postJson("/api/conflicts/{$conflictId}/resolve", $option['payload'])
                ->assertOk();
            DB::rollBack();
        }
    }

    public function test_a_faculty_conflict_recommends_placements_that_keep_the_instructor(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture, ['faculty_id' => $fixture['faculty']->id]);
        $right = $this->schedule($fixture, [
            'section_id' => $fixture['otherSection']->id,
            'course_id' => $fixture['otherCourse']->id,
            'room_id' => $fixture['otherRoom']->id,
            'faculty_id' => $fixture['faculty']->id,
        ]);
        $conflictId = "faculty_conflict:{$left->id}:{$right->id}";

        $options = collect($this->actingAs($fixture['user'])
            ->getJson("/api/conflicts/{$conflictId}/recommendations")
            ->assertOk()
            ->json('options'));

        $this->assertNotEmpty($options);
        $this->assertNotContains('reassign_instructor', $options->pluck('action')->all());
        foreach ($options as $option) {
            $this->assertSame($fixture['faculty']->id, $option['group_rows'][0]['faculty_id']);
            DB::beginTransaction();
            $this->postJson("/api/conflicts/{$conflictId}/resolve", $option['payload'])
                ->assertOk()->assertJsonPath('status', 'resolved');
            $this->assertSame($fixture['faculty']->id, Schedule::find($option['schedule_id'])->faculty_id);
            DB::rollBack();
        }
    }

    public function test_recommendations_for_a_resolved_or_unknown_conflict_are_a_404(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'course_id' => $fixture['otherCourse']->id,
            'room_id' => $fixture['otherRoom']->id,
            'start_time' => '10:00',
            'end_time' => '11:00',
        ]);

        $this->actingAs($fixture['user'])
            ->getJson("/api/conflicts/section_conflict:{$left->id}:{$right->id}/recommendations")
            ->assertNotFound();
        $this->actingAs($fixture['user'])
            ->getJson('/api/conflicts/not-a-conflict/recommendations')
            ->assertNotFound();
    }

    /** @return array<string, mixed> */
    public function test_the_resolved_list_names_a_recommended_fix_and_who_applied_it(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'section_id' => $fixture['otherSection']->id,
            'course_id' => $fixture['otherCourse']->id,
        ]);
        $conflictId = "room_conflict:{$left->id}:{$right->id}";

        $option = $this->actingAs($fixture['user'])
            ->getJson("/api/conflicts/{$conflictId}/recommendations")
            ->json('options.0');

        $this->actingAs($fixture['user'])
            ->postJson("/api/conflicts/{$conflictId}/resolve", [...$option['payload'], 'source' => 'recommendation'])
            ->assertOk();

        $this->actingAs($fixture['user'])
            ->getJson('/api/conflicts/resolved')
            ->assertOk()
            ->assertJsonCount(1, 'resolutions')
            ->assertJsonPath('resolutions.0.conflict_id', $conflictId)
            ->assertJsonPath('resolutions.0.rule', 'room_conflict')
            ->assertJsonPath('resolutions.0.method', 'recommended')
            ->assertJsonPath('resolutions.0.source', 'conflict_inbox')
            ->assertJsonPath('resolutions.0.status', 'resolved')
            ->assertJsonPath('resolutions.0.resolved_by', $fixture['user']->name)
            ->assertJsonPath('resolutions.0.day', 'Monday');

        $this->assertStringStartsWith('Moved ', (string) $this->getJson("/api/conflicts/resolved?semester_id={$fixture['semester']->id}")->json('resolutions.0.fix'));
    }

    public function test_a_manual_fix_that_is_undone_shows_as_reopened(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'section_id' => $fixture['otherSection']->id,
            'course_id' => $fixture['otherCourse']->id,
        ]);
        $conflictId = "room_conflict:{$left->id}:{$right->id}";

        $this->actingAs($fixture['user'])
            ->postJson("/api/conflicts/{$conflictId}/resolve", [
                'action' => 'change_room',
                'schedule_id' => $right->id,
                'room_id' => $fixture['otherRoom']->id,
                'reason' => 'Swapped rooms with the other section.',
            ])
            ->assertOk();

        $this->actingAs($fixture['user'])
            ->getJson('/api/conflicts/resolved')
            ->assertJsonPath('resolutions.0.method', 'manual')
            ->assertJsonPath('resolutions.0.status', 'resolved')
            ->assertJsonPath('resolutions.0.reason', 'Swapped rooms with the other section.');

        // A later edit puts the class straight back into the clash.
        $right->refresh()->update(['room_id' => $fixture['room']->id]);

        $this->actingAs($fixture['user'])
            ->getJson('/api/conflicts/resolved')
            ->assertJsonPath('resolutions.0.conflict_id', $conflictId)
            ->assertJsonPath('resolutions.0.status', 'reopened');
    }

    public function test_the_resolved_list_is_scoped_to_the_callers_department(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'section_id' => $fixture['otherSection']->id,
            'course_id' => $fixture['otherCourse']->id,
        ]);

        $this->actingAs($fixture['user'])
            ->postJson("/api/conflicts/room_conflict:{$left->id}:{$right->id}/resolve", [
                'action' => 'change_room',
                'schedule_id' => $right->id,
                'room_id' => $fixture['otherRoom']->id,
            ])
            ->assertOk();

        $elsewhere = Departments::create(['department_name' => 'Elsewhere', 'department_code' => 'ELS']);
        $outsider = $this->grantCapabilities(
            User::factory()->create(['role' => 'secretary', 'department_id' => $elsewhere->id]),
        );

        $this->actingAs($outsider)
            ->getJson('/api/conflicts/resolved')
            ->assertOk()
            ->assertJsonCount(0, 'resolutions');
    }

    public function test_moving_a_clashing_class_in_the_schedule_builder_records_the_resolution(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'section_id' => $fixture['otherSection']->id,
            'course_id' => $fixture['otherCourse']->id,
        ]);
        $conflictId = "room_conflict:{$left->id}:{$right->id}";

        $response = $this->actingAs($fixture['user'])
            ->postJson('/api/schedules/batch', [
                'operations' => [['id' => $right->id, 'room_id' => $fixture['otherRoom']->id]],
            ])
            ->assertOk();

        $this->assertSame([$conflictId], array_column($response->json('resolved_conflicts'), 'id'));
        $this->assertDatabaseHas('scheduling_audit_logs', ['action' => 'schedule_conflicts_cleared']);

        $this->actingAs($fixture['user'])
            ->getJson('/api/conflicts/resolved')
            ->assertJsonCount(1, 'resolutions')
            ->assertJsonPath('resolutions.0.conflict_id', $conflictId)
            ->assertJsonPath('resolutions.0.method', 'manual')
            ->assertJsonPath('resolutions.0.source', 'schedule_builder')
            ->assertJsonPath('resolutions.0.status', 'resolved')
            ->assertJsonPath('resolutions.0.affected_schedule_ids', [$right->id]);
    }

    public function test_dragging_a_clashing_class_elsewhere_records_the_resolution(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'section_id' => $fixture['otherSection']->id,
            'course_id' => $fixture['otherCourse']->id,
        ]);
        $conflictId = "room_conflict:{$left->id}:{$right->id}";

        // The payload the grid sends when a card is dropped on a new cell.
        $response = $this->actingAs($fixture['user'])
            ->putJson("/api/schedules/{$right->id}", [
                'day' => 'Tuesday',
                'start_time' => '08:00',
                'end_time' => '09:00',
            ])
            ->assertOk();

        $this->assertSame([$conflictId], array_column($response->json('resolved_conflicts'), 'id'));

        // What a page reload reads back for the green flag.
        $this->actingAs($fixture['user'])
            ->getJson('/api/conflicts/resolved')
            ->assertJsonPath('resolutions.0.conflict_id', $conflictId)
            ->assertJsonPath('resolutions.0.status', 'resolved')
            ->assertJsonPath('resolutions.0.affected_schedule_ids', [$right->id]);
    }

    public function test_reassigning_a_double_booked_instructor_records_the_resolution(): void
    {
        $fixture = $this->fixture();
        // Instructors are assigned after VPAA approval, not while plotting.
        $left = $this->schedule($fixture, ['faculty_id' => $fixture['faculty']->id, 'status' => 'approved']);
        $right = $this->schedule($fixture, [
            'section_id' => $fixture['otherSection']->id,
            'course_id' => $fixture['otherCourse']->id,
            'room_id' => $fixture['otherRoom']->id,
            'faculty_id' => $fixture['faculty']->id,
            'status' => 'approved',
        ]);

        $this->actingAs($fixture['user'])
            ->putJson("/api/schedules/{$right->id}", [
                'faculty_id' => $fixture['otherFaculty']->id,
            ])
            ->assertOk()
            ->assertJsonPath('resolved_conflicts.0.id', "faculty_conflict:{$left->id}:{$right->id}");
    }

    public function test_placing_a_new_class_records_no_resolution(): void
    {
        $fixture = $this->fixture();

        $response = $this->actingAs($fixture['user'])
            ->postJson('/api/schedules/batch', [
                'operations' => [[
                    'semester_id' => $fixture['semester']->id,
                    'section_id' => $fixture['section']->id,
                    'course_id' => $fixture['course']->id,
                    'room_id' => $fixture['room']->id,
                    'department_id' => $fixture['department']->id,
                    'day' => 'Tuesday',
                    'start_time' => '08:00',
                    'end_time' => '09:00',
                    'mode' => 'on-site',
                ]],
            ])
            ->assertOk();

        $this->assertSame([], $response->json('resolved_conflicts'));
        $this->assertDatabaseMissing('scheduling_audit_logs', ['action' => 'schedule_conflicts_cleared']);
    }

    public function test_an_edit_that_leaves_a_conflict_in_place_records_nothing(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'section_id' => $fixture['otherSection']->id,
            'course_id' => $fixture['otherCourse']->id,
        ]);
        // A saved clash the batch cannot see as its own: it only touches a
        // third class in another room, so the room conflict stays open.
        $third = $this->schedule($fixture, [
            'course_id' => $fixture['thirdCourse']->id,
            'room_id' => $fixture['thirdRoom']->id,
            'day' => 'Tuesday',
        ]);

        $this->actingAs($fixture['user'])
            ->postJson('/api/schedules/batch', [
                'operations' => [['id' => $third->id, 'start_time' => '10:00', 'end_time' => '11:00']],
            ])
            ->assertOk()
            ->assertJsonPath('resolved_conflicts', []);

        $this->actingAs($fixture['user'])
            ->getJson('/api/conflicts')
            ->assertJsonFragment(['id' => "room_conflict:{$left->id}:{$right->id}"]);
    }

    public function test_a_room_taken_out_of_service_after_placement_is_a_rule_issue(): void
    {
        $fixture = $this->fixture();
        $class = $this->schedule($fixture);

        $this->actingAs($fixture['user'])
            ->getJson('/api/conflicts/rule-issues')
            ->assertOk()
            ->assertJsonCount(0, 'issues');

        // Nothing about the class changes; the room it sits in does.
        $fixture['room']->update(['status' => 'not available']);

        $this->actingAs($fixture['user'])
            ->getJson('/api/conflicts/rule-issues')
            ->assertOk()
            ->assertJsonCount(1, 'issues')
            ->assertJsonPath('issues.0.id', "rule_issue:room_availability:{$class->id}")
            ->assertJsonPath('issues.0.rule', 'room_availability')
            ->assertJsonPath('issues.0.schedule.id', $class->id)
            ->assertJsonPath('issues.0.schedule.course_code', 'CFL101')
            ->assertJsonPath('issues.0.schedule.room_code', 'CFL201');
    }

    public function test_an_instructor_deactivated_after_assignment_is_a_rule_issue(): void
    {
        $fixture = $this->fixture();
        $class = $this->schedule($fixture, ['faculty_id' => $fixture['faculty']->id]);

        $fixture['faculty']->update(['status' => 'inactive']);

        $this->actingAs($fixture['user'])
            ->getJson('/api/conflicts/rule-issues')
            ->assertOk()
            ->assertJsonFragment(['id' => "rule_issue:faculty_active:{$class->id}"]);
    }

    public function test_a_clash_between_two_classes_is_left_to_the_conflict_list(): void
    {
        $fixture = $this->fixture();
        $left = $this->schedule($fixture);
        $right = $this->schedule($fixture, [
            'section_id' => $fixture['otherSection']->id,
            'course_id' => $fixture['otherCourse']->id,
        ]);

        $this->actingAs($fixture['user'])
            ->getJson('/api/conflicts')
            ->assertJsonFragment(['id' => "room_conflict:{$left->id}:{$right->id}"]);

        $this->actingAs($fixture['user'])
            ->getJson('/api/conflicts/rule-issues')
            ->assertOk()
            ->assertJsonCount(0, 'issues');
    }

    public function test_rule_issues_are_scoped_to_the_callers_department(): void
    {
        $fixture = $this->fixture();
        $this->schedule($fixture);
        $fixture['room']->update(['status' => 'not available']);

        $elsewhere = Departments::create(['department_name' => 'Elsewhere', 'department_code' => 'ELS']);
        $outsider = $this->grantCapabilities(
            User::factory()->create(['role' => 'secretary', 'department_id' => $elsewhere->id]),
        );

        $this->actingAs($outsider)
            ->getJson('/api/conflicts/rule-issues')
            ->assertOk()
            ->assertJsonCount(0, 'issues');
    }

    public function test_linked_recommendations_check_every_meeting_and_save_the_projected_group(): void
    {
        [$fixture, $target, $partner, $blocker, $conflictId] = $this->linkedConflict();
        $beforeBooking = collect($this->actingAs($fixture['user'])
            ->getJson("/api/conflicts/{$conflictId}/recommendations?limit=10")
            ->assertOk()->json('options'))->where('schedule_id', $target->id);
        $this->assertTrue($beforeBooking->contains('start_time', '10:00'));
        // 10:00 is on the 90-minute candidate grid, but the partner's instructor becomes busy then.
        $this->schedule($fixture, [
            'section_id' => $fixture['otherSection']->id,
            'course_id' => $fixture['thirdCourse']->id,
            'room_id' => $fixture['thirdRoom']->id,
            'faculty_id' => $fixture['faculty']->id,
            'day' => 'Wednesday', 'start_time' => '09:30', 'end_time' => '10:30',
        ]);
        $historyCount = DB::table('schedule_history_versions')->count();
        $options = collect($this->actingAs($fixture['user'])
            ->getJson("/api/conflicts/{$conflictId}/recommendations?limit=10")
            ->assertOk()->json('options'))->where('schedule_id', $target->id);

        $this->assertNotEmpty($options);
        $this->assertSame($historyCount, DB::table('schedule_history_versions')->count());
        foreach ($options as $option) {
            $this->assertCount(2, $option['group_rows']);
            $this->assertEqualsCanonicalizing([$target->id, $partner->id], array_column($option['group_rows'], 'id'));
            $this->assertSame([$fixture['faculty']->id], array_values(array_unique(array_column($option['group_rows'], 'faculty_id'))));
            $this->assertNotSame('10:00', $option['start_time']);
            DB::beginTransaction();
            $response = $this->postJson("/api/conflicts/{$conflictId}/resolve", [...$option['payload'], 'source' => 'recommendation'])
                ->assertOk()->assertJsonPath('status', 'resolved');
            $this->assertEqualsCanonicalizing($option['affected_schedule_ids'], $response->json('affected_schedule_ids'));
            foreach ($option['group_rows'] as $row) {
                $saved = Schedule::find($row['id']);
                foreach (['day', 'mode', 'room_id', 'faculty_id'] as $field) {
                    $this->assertEquals($row[$field], $saved->$field);
                }
                $this->assertSame(substr($row['start_time'], 0, 5), substr($saved->start_time, 0, 5));
                $this->assertSame(substr($row['end_time'], 0, 5), substr($saved->end_time, 0, 5));
            }
            $this->assertDatabaseHas('scheduling_audit_logs', ['action' => 'conflict_resolved']);
            DB::rollBack();
        }
        $this->assertSame('08:00', substr($partner->refresh()->start_time, 0, 5));
        $this->assertSame('08:00', substr($blocker->refresh()->start_time, 0, 5));
    }

    public function test_locked_partners_are_not_offered_a_new_time(): void
    {
        [$fixture, $target, $partner, , $conflictId] = $this->linkedConflict(onGrid: true);
        $beforeLock = collect($this->actingAs($fixture['user'])
            ->getJson("/api/conflicts/{$conflictId}/recommendations?limit=10")
            ->assertOk()->json('options'))->where('schedule_id', $target->id);
        $this->assertTrue($beforeLock->contains(fn (array $option): bool => in_array($partner->id, $option['affected_schedule_ids'], true)));
        $partner->update(['status' => 'approved']);
        $options = collect($this->actingAs($fixture['user'])
            ->getJson("/api/conflicts/{$conflictId}/recommendations?limit=10")
            ->assertOk()->json('options'))->where('schedule_id', $target->id);

        $this->assertNotEmpty($options, 'Moving the target to another day at the same time must remain available.');
        foreach ($options as $option) {
            $this->assertSame([$target->id], $option['affected_schedule_ids']);
            $keptPartner = collect($option['group_rows'])->firstWhere('id', $partner->id);
            $this->assertSame($partner->day, $keptPartner['day']);
            $this->assertSame('07:00', substr($keptPartner['start_time'], 0, 5));
            $this->assertSame('08:30', substr($keptPartner['end_time'], 0, 5));
            DB::beginTransaction();
            $this->postJson("/api/conflicts/{$conflictId}/resolve", $option['payload'])->assertOk();
            DB::rollBack();
        }
    }

    public function test_a_kept_partner_is_validated_even_for_a_room_only_change(): void
    {
        [$fixture, $target, $partner, $blocker] = $this->linkedConflict(onGrid: true);
        $blocker->update(['section_id' => $fixture['otherSection']->id, 'room_id' => $target->room_id]);
        $conflictId = "room_conflict:{$target->id}:{$blocker->id}";
        $beforeClash = collect($this->actingAs($fixture['user'])
            ->getJson("/api/conflicts/{$conflictId}/recommendations?limit=10")
            ->assertOk()->json('options'))->where('schedule_id', $target->id);
        $this->assertTrue($beforeClash->contains('action', 'change_room'), 'The on-grid target must have a same-time room alternative before its partner is blocked.');
        $this->schedule($fixture, [
            'course_id' => $fixture['thirdCourse']->id, 'day' => $partner->day,
            'room_id' => $fixture['thirdRoom']->id,
            'start_time' => '07:00', 'end_time' => '08:00',
        ]);
        $options = $this->actingAs($fixture['user'])
            ->getJson("/api/conflicts/{$conflictId}/recommendations?limit=10")
            ->assertOk()->json('options');

        $this->assertNotEmpty($options);
        $this->assertFalse(collect($options)->contains(fn (array $option): bool => $option['schedule_id'] === $target->id && $option['action'] !== 'move_schedule'));
    }

    public function test_a_new_partner_booking_after_preview_is_refused_atomically_at_save(): void
    {
        [$fixture, $target, $partner, , $conflictId] = $this->linkedConflict();
        $option = collect($this->actingAs($fixture['user'])
            ->getJson("/api/conflicts/{$conflictId}/recommendations?limit=10")
            ->assertOk()->json('options'))
            ->first(fn (array $option): bool => $option['schedule_id'] === $target->id && count($option['affected_schedule_ids']) === 2);
        $this->assertNotNull($option);
        $projectedPartner = collect($option['group_rows'])->firstWhere('id', $partner->id);
        $this->schedule($fixture, [
            'course_id' => $fixture['thirdCourse']->id, 'room_id' => $fixture['thirdRoom']->id,
            'day' => $projectedPartner['day'],
            'start_time' => $projectedPartner['start_time'], 'end_time' => $projectedPartner['end_time'],
        ]);
        $historyCount = DB::table('schedule_history_versions')->count();
        $this->postJson("/api/conflicts/{$conflictId}/resolve", $option['payload'])->assertStatus(422);
        $this->assertSame('08:00', substr($target->refresh()->start_time, 0, 5));
        $this->assertSame('08:00', substr($partner->refresh()->start_time, 0, 5));
        $this->assertSame($historyCount, DB::table('schedule_history_versions')->count());
        $this->assertDatabaseMissing('scheduling_audit_logs', ['action' => 'conflict_resolved']);
    }

    public function test_view_permission_alone_returns_no_placement_candidates(): void
    {
        [$fixture, , , , $conflictId] = $this->linkedConflict();
        $viewer = $this->grantCapabilities(User::factory()->create([
            'role' => 'dean', 'department_id' => $fixture['department']->id,
        ]), ['schedule.view']);
        $this->actingAs($viewer)->getJson("/api/conflicts/{$conflictId}/recommendations")
            ->assertOk()->assertJsonPath('options', []);
    }

    public function test_conflict_review_requires_an_open_conflict_and_attributes_it_to_a_visible_meeting(): void
    {
        $f = $this->fixture();
        $peer = Departments::create(['department_name' => 'Peer department', 'department_code' => 'PEER']);
        $unrelated = Departments::create(['department_name' => 'Unrelated department', 'department_code' => 'OUT']);
        $left = $this->schedule($f);
        $right = $this->schedule($f, [
            'department_id' => $peer->id, 'course_id' => $f['otherCourse']->id,
        ]);
        $url = "/api/conflicts/room_conflict:{$left->id}:{$right->id}/review";
        $asDean = fn (Departments $department) => $this->actingAs($this->grantCapabilities(
            User::factory()->create(['role' => 'dean', 'department_id' => $department->id]), ['schedule.view'],
        ));

        $asDean($unrelated)->postJson($url)->assertForbidden();
        $asDean($peer)->postJson($url)->assertOk();
        $right->update(['day' => 'Friday']);
        $this->postJson($url)->assertNotFound();
        $right->delete();
        $this->postJson($url)->assertNotFound();

        $logs = DB::table('scheduling_audit_logs')->where('action', 'conflict_reviewed')->get();
        $this->assertCount(1, $logs);
        $this->assertSame($peer->id, (int) $logs[0]->department_id);
        $this->assertSame($f['semester']->id, (int) $logs[0]->semester_id);
        $this->assertSame([$left->id, $right->id], array_values(array_intersect_key(
            json_decode($logs[0]->metadata, true), array_flip(['schedule_id', 'other_schedule_id']),
        )));
    }

    /** @return array{array, Schedule, Schedule, Schedule, string} */
    private function linkedConflict(bool $onGrid = false): array
    {
        $fixture = $this->fixture();
        $fixture['course']->update(['units' => 3, 'lecture_hours' => 3, 'course_category' => 'minor']);
        $pair = [
            'start_time' => $onGrid ? '07:00' : '08:00',
            'end_time' => $onGrid ? '08:30' : '09:30', 'is_hybrid' => true,
            'split_group_id' => 'conflict-pair', 'meeting_type' => 'lecture',
            'faculty_id' => $fixture['faculty']->id,
        ];
        $target = $this->schedule($fixture, [...$pair, 'meeting_index' => 1]);
        $partner = $this->schedule($fixture, [...$pair, 'day' => 'Wednesday', 'mode' => 'online', 'room_id' => null, 'meeting_index' => 2]);
        $blocker = $this->schedule($fixture, [
            'course_id' => $fixture['otherCourse']->id, 'room_id' => $fixture['otherRoom']->id,
            'start_time' => $pair['start_time'], 'end_time' => $onGrid ? '08:00' : '09:00',
        ]);

        return [$fixture, $target, $partner, $blocker, "section_conflict:{$target->id}:{$blocker->id}"];
    }

    private function fixture(): array
    {
        $department = Departments::create(['department_name' => 'Conflict Dept', 'department_code' => 'CFL']);
        $program = Program::create(['department_id' => $department->id, 'code' => 'CFLP', 'name' => 'Conflict Program']);
        $semester = Semester::create([
            'academic_year' => '2026-2027',
            'semester' => '1st',
            'is_active' => true,
            'is_enabled' => true,
        ]);

        $course = fn (string $code): Course => Course::create([
            'course_code' => $code,
            'course_name' => "Course {$code}",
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
        $room = fn (string $code): Rooms => Rooms::create([
            'room_code' => $code,
            'room_type' => 'lecture',
            'status' => 'available',
            'department_id' => $department->id,
        ]);
        $section = fn (string $name): Sections => Sections::create([
            'section_name' => $name,
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $department->id,
            'program_id' => $program->id,
            'semester_id' => $semester->id,
            'status' => 'active',
        ]);
        $faculty = fn (string $first): Faculty => Faculty::create([
            'first_name' => $first,
            'last_name' => 'Instructor',
            'employment_type' => 'full-time',
            'department_id' => $department->id,
            'status' => 'active',
        ]);

        return [
            'department' => $department,
            'program' => $program,
            'semester' => $semester,
            'course' => $course('CFL101'),
            'otherCourse' => $course('CFL102'),
            'thirdCourse' => $course('CFL103'),
            'room' => $room('CFL201'),
            'otherRoom' => $room('CFL202'),
            'thirdRoom' => $room('CFL203'),
            'section' => $section('CFL-1A'),
            'otherSection' => $section('CFL-1B'),
            'faculty' => $faculty('First'),
            'otherFaculty' => $faculty('Second'),
            'user' => $this->grantCapabilities(
                User::factory()->create(['role' => 'secretary', 'department_id' => $department->id]),
            ),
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
            'status' => 'draft',
        ], $overrides));
    }
}
