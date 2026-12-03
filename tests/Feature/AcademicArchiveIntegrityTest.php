<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Curriculum;
use App\Models\Departments;
use App\Models\Faculty;
use App\Models\Program;
use App\Models\Schedule;
use App\Models\ScheduleHistoryItem;
use App\Models\ScheduleHistoryVersion;
use App\Models\ScheduleSplit;
use App\Models\Sections;
use App\Models\Semester;
use App\Models\User;
use App\Services\ScheduleSemesterArchiver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AcademicArchiveIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public static function sectionArchiveDependencies(): array
    {
        return [[true], [false]];
    }

    #[DataProvider('sectionArchiveDependencies')]
    public function test_section_delete_preserves_archived_classes_and_splits(bool $archiveSchedule): void
    {
        $fixture = $this->fixture();
        $schedule = $this->schedule($fixture);
        $split = ScheduleSplit::create([
            'schedule_id' => $schedule->id, 'split_group_id' => 'legacy-test', 'meeting_type' => 'lecture', 'meeting_index' => 1,
        ]);
        $split->delete();
        if ($archiveSchedule) {
            $schedule->delete();
        }

        $this->actingAs($fixture['office'])->deleteJson("/api/sections/{$fixture['section']->id}")
            ->assertUnprocessable()->assertJsonPath('code', 'legacy_archive_dependency');

        $this->assertDatabaseHas('sections', ['id' => $fixture['section']->id]);
        $this->assertDatabaseHas('schedules', ['id' => $schedule->id, 'deleted_at' => $schedule->deleted_at]);
        $this->assertSoftDeleted('schedule_splits', ['id' => $split->id]);
    }

    public function test_course_archive_and_curriculum_activation_preserve_placements(): void
    {
        $fixture = $this->fixture();
        $curriculum = Curriculum::create([
            'name' => 'Computing 2026', 'code' => 'CMO-2026', 'effective_school_year' => '2026-2027',
            'status' => 'active', 'department_id' => $fixture['department']->id, 'program_id' => $fixture['program']->id,
        ]);
        $courseId = $fixture['course']->id;
        $curriculum->courses()->attach($courseId, ['year_level' => 2, 'semester' => 1]);

        $this->actingAs($fixture['office'])->deleteJson("/api/courses/{$courseId}")
            ->assertUnprocessable()->assertJsonPath('code', 'active_curriculum_dependency')
            ->assertJsonPath('curricula.0.name', 'Computing 2026');
        $this->assertNotSoftDeleted('courses', ['id' => $courseId]);

        $this->patchJson("/api/curriculum/{$curriculum->id}/status", ['status' => 'deactivated'])->assertOk();
        $this->deleteJson("/api/courses/{$courseId}")->assertOk();
        $this->assertSoftDeleted('courses', ['id' => $courseId]);
        $this->assertDatabaseHas('curriculum_course', ['curriculum_id' => $curriculum->id, 'course_id' => $courseId]);

        foreach (["/api/curriculum/{$curriculum->id}/status", "/api/curriculum/{$curriculum->id}"] as $url) {
            $this->patchJson($url, ['status' => 'active'])->assertUnprocessable()->assertJsonValidationErrors('status');
        }

        $this->actingAs($fixture['vpaa'])->getJson("/api/archives/courses/{$courseId}")
            ->assertOk()->assertJsonPath('data.curriculum_placements.0', [
                'curriculum_id' => $curriculum->id, 'code' => 'CMO-2026', 'name' => 'Computing 2026',
                'effective_school_year' => '2026-2027', 'status' => 'deactivated',
                'year_level' => '2', 'semester' => '1st',
            ]);
        $this->postJson("/api/archives/courses/{$courseId}/restore")->assertOk();
        $this->actingAs($fixture['office'])->patchJson("/api/curriculum/{$curriculum->id}/status", ['status' => 'active'])
            ->assertOk()->assertJsonPath('courses_count', 1);
    }

    public function test_archived_semester_remains_reportable_using_the_recorded_period(): void
    {
        $fixture = $this->fixture();
        $semester = $fixture['semester'];
        $schedule = $this->schedule($fixture, 'finalized');
        $snapshot = app(ScheduleSemesterArchiver::class)->archive(collect([$schedule]), $fixture['vpaa']->id, $semester->id)->sole();

        // Simulate a legacy semester whose master year changed after its snapshot.
        $semester->update(['academic_year' => '2027-2028', 'is_active' => false]);
        $this->actingAs($fixture['vpaa'])->deleteJson("/api/semesters/{$semester->id}")->assertOk();
        $this->getJson("/api/schedule-history/{$snapshot->id}")->assertOk()->assertJsonPath('data.academic_year', '2026-2027');
        $this->getJson("/api/schedule-history/{$snapshot->id}/export")->assertOk()
            ->assertJsonPath('academic_period.academic_year', '2026-2027');

        $this->actingAs($fixture['office'])->getJson("/api/reports?semester_id={$semester->id}")
            ->assertOk()->assertJsonPath('semester.academic_year', '2026-2027')
            ->assertJsonPath('terms.0.id', $semester->id)->assertJsonPath('terms.0.is_active', false);
        $this->getJson("/api/reports/departments/{$fixture['department']->id}?semester_id={$semester->id}")
            ->assertOk()->assertJsonPath('active_semester.academic_year', '2026-2027')
            ->assertJsonPath('schedules.0.academic_semester.academic_year', '2026-2027')
            ->assertJsonPath('sections.0.academic_semester.academic_year', '2026-2027');
        $this->getJson("/api/faculties/{$fixture['faculty']->id}/teaching-history")->assertOk()
            ->assertJsonPath('semesters.0.academic_year', '2026-2027')
            ->assertJsonPath('semesters.0.is_active', false);
        $this->postJson('/api/reports/log-download', [
            'report_type' => 'schedule', 'department_id' => $fixture['department']->id, 'semester_id' => $semester->id,
        ])->assertOk();

        // A snapshot for one class cannot set the period of other retained classes.
        $this->schedule($fixture, 'finalized');
        $this->getJson("/api/reports?semester_id={$semester->id}")->assertOk()
            ->assertJsonPath('semester.academic_year', '2027-2028');

        $this->assertDatabaseHas('semesters', ['id' => $semester->id, 'academic_year' => '2027-2028']);
        $this->assertSoftDeleted('semesters', ['id' => $semester->id]);
    }

    public function test_snapshot_only_teaching_history_survives_and_cannot_relabel_unrelated_classes(): void
    {
        $fixture = $this->fixture();
        $semester = $fixture['semester'];
        $schedule = $this->schedule($fixture, 'finalized');
        app(ScheduleSemesterArchiver::class)->archive(collect([$schedule]), $fixture['vpaa']->id, $semester->id);
        $schedule->deletePermanently();

        $semester->update(['academic_year' => '2027-2028', 'is_active' => false]);
        $this->actingAs($fixture['vpaa'])->deleteJson("/api/semesters/{$semester->id}")->assertOk();
        $this->getJson("/api/faculties/{$fixture['faculty']->id}/teaching-history")->assertOk()
            ->assertJsonPath('semesters.0.academic_year', '2026-2027');

        $newSchedule = $this->schedule($fixture, 'finalized');
        $legacyVersion = ScheduleHistoryVersion::create([
            'semester_id' => $semester->id, 'department_id' => $fixture['department']->id, 'actor_user_id' => $fixture['vpaa']->id,
            'action' => 'schedule_approved_by_vpaa', 'source' => 'department_workflow',
        ]);
        ScheduleHistoryItem::create([
            'history_version_id' => $legacyVersion->id, 'original_schedule_id' => $newSchedule->id, 'after_snapshot' => $newSchedule->getAttributes(),
        ]);
        $this->getJson("/api/schedule-history/{$legacyVersion->id}")->assertOk()->assertJsonPath('data.academic_year', '2027-2028');
        $this->actingAs($fixture['office'])->getJson("/api/reports?semester_id={$semester->id}")->assertOk()
            ->assertJsonPath('semester.academic_year', '2027-2028');
    }

    private function fixture(): array
    {
        $department = Departments::create(['department_name' => 'Computing', 'department_code' => 'CCS']);
        $program = Program::create(['department_id' => $department->id, 'code' => 'BSCS', 'name' => 'Computer Science']);
        $semester = Semester::create(['academic_year' => '2026-2027', 'semester' => '1st', 'is_active' => true, 'is_enabled' => true]);

        return [
            'department' => $department,
            'program' => $program,
            'semester' => $semester,
            'section' => Sections::create([
                'section_name' => 'BSCS 1A', 'year_level' => '1', 'semester' => '1st', 'department_id' => $department->id,
                'program_id' => $program->id, 'semester_id' => $semester->id, 'status' => 'active',
            ]),
            'course' => Course::create([
                'course_code' => 'CS101', 'course_name' => 'Computing', 'lecture_hours' => 3, 'lab_hours' => 0, 'units' => 3,
                'course_category' => 'major', 'room_type_required' => 'lecture', 'year_level' => '1', 'semester' => '1st',
                'department_id' => $department->id, 'program_id' => $program->id, 'status' => 'active',
            ]),
            'faculty' => Faculty::create([
                'first_name' => 'Test', 'last_name' => 'Instructor', 'employment_type' => 'full-time',
                'department_id' => $department->id, 'status' => 'active',
            ]),
            'vpaa' => $this->grantCapabilities(User::factory()->create(['role' => 'vpaa'])),
            'office' => $this->grantCapabilities(User::factory()->create(['role' => 'secretary', 'department_id' => $department->id])),
        ];
    }

    private function schedule(array $fixture, string $status = 'draft'): Schedule
    {
        return Schedule::create([
            'semester_id' => $fixture['semester']->id, 'section_id' => $fixture['section']->id,
            'course_id' => $fixture['course']->id, 'faculty_id' => $fixture['faculty']->id, 'department_id' => $fixture['department']->id,
            'day' => 'Monday', 'start_time' => '08:00', 'end_time' => '09:30', 'mode' => 'online', 'status' => $status,
        ]);
    }
}
