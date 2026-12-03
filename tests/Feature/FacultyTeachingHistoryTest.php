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
use App\Services\ScheduleSemesterArchiver;
use App\Services\TeachingHistoryArchive;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An instructor's teaching history lists every semester they taught, newest
 * first, counted the way the live load is: approved assignments only, and a
 * class met across several meetings counts its units once.
 */
class FacultyTeachingHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_history_groups_approved_classes_by_semester_newest_first(): void
    {
        $fixture = $this->fixture();
        $past = Semester::create(['academic_year' => '2025-2026', 'semester' => '2nd', 'is_active' => false, 'is_enabled' => true]);

        // Two meetings of one class count its units once.
        $this->schedule($fixture, ['status' => 'finalized']);
        $this->schedule($fixture, ['status' => 'finalized', 'day' => 'Wednesday']);
        $this->schedule($fixture, ['semester_id' => $past->id, 'status' => 'finalized']);
        // Not an assignment yet, so not history.
        $this->schedule($fixture, ['status' => 'revision', 'section_id' => $this->section($fixture, 'HIS-1B')->id]);

        $this->actingAs($fixture['user'])
            ->getJson("/api/faculties/{$fixture['faculty']->id}/teaching-history")
            ->assertOk()
            ->assertJsonCount(2, 'semesters')
            ->assertJsonPath('semesters.0.semester_id', $fixture['semester']->id)
            ->assertJsonPath('semesters.0.is_active', true)
            ->assertJsonPath('semesters.0.total_units', 3)
            ->assertJsonPath('semesters.0.section_count', 1)
            ->assertJsonPath('semesters.0.courses.0.course_code', 'HIS101')
            ->assertJsonPath('semesters.0.courses.0.sections', ['HIS-1A'])
            ->assertJsonPath('semesters.1.semester_id', $past->id)
            ->assertJsonPath('semesters.1.is_active', false);
    }

    public function test_history_survives_a_semester_change_with_the_details_it_was_taught_with(): void
    {
        $fixture = $this->fixture();
        $this->schedule($fixture, ['status' => 'finalized']);
        $this->schedule($fixture, ['status' => 'finalized', 'day' => 'Wednesday']);
        $next = Semester::create(['academic_year' => '2026-2027', 'semester' => '2nd', 'is_active' => false, 'is_enabled' => true]);
        $vpaa = $this->grantCapabilities(User::factory()->create(['role' => 'vpaa']));

        $this->actingAs($vpaa)->patchJson("/api/semesters/{$next->id}/activate")->assertOk();
        $this->assertSame(2, Schedule::withTrashed()->count());

        $this->actingAs($fixture['user'])
            ->getJson("/api/faculties/{$fixture['faculty']->id}/teaching-history")
            ->assertOk()
            ->assertJsonCount(1, 'semesters')
            ->assertJsonPath('semesters.0.semester_id', $fixture['semester']->id)
            ->assertJsonPath('semesters.0.is_active', false)
            ->assertJsonPath('semesters.0.total_units', 3)
            ->assertJsonPath('semesters.0.section_count', 1)
            ->assertJsonPath('semesters.0.courses.0.course_code', 'HIS101')
            ->assertJsonPath('semesters.0.courses.0.sections', ['HIS-1A']);

        $nextSection = Sections::create([
            'section_name' => 'HIS-1A',
            'year_level' => '1',
            'semester' => '2nd',
            'department_id' => $fixture['department']->id,
            'program_id' => $fixture['program']->id,
            'semester_id' => $next->id,
            'status' => 'active',
        ]);
        $meeting = $this->schedule($fixture, [
            'semester_id' => $next->id,
            'section_id' => $nextSection->id,
            'faculty_id' => null,
            'status' => 'faculty_assignment',
        ]);
        $this->actingAs($fixture['user'])
            ->patchJson("/api/instructor-assignments/{$meeting->id}", ['faculty_id' => $fixture['faculty']->id])
            ->assertOk();
        $this->getJson("/api/faculties/{$fixture['faculty']->id}/teaching-history")
            ->assertOk()
            ->assertJsonPath('semesters.0.semester_id', $next->id)
            ->assertJsonPath('semesters.1.semester_id', $fixture['semester']->id)
            ->assertJsonPath('semesters.1.courses.0.course_code', 'HIS101');
    }

    public function test_latest_semester_snapshot_is_selected_before_filtering_for_an_instructor(): void
    {
        $f = $this->fixture();
        $replacement = Faculty::create([
            'first_name' => 'Replacement', 'last_name' => 'Instructor', 'employment_type' => 'full-time',
            'max_units' => 18, 'department_id' => $f['department']->id, 'status' => 'active',
        ]);
        $schedule = $this->schedule($f, ['status' => 'finalized']);
        $archive = function () use ($f, $schedule): void {
            app(ScheduleSemesterArchiver::class)->archive(
                collect([$schedule->fresh()->load(['academicSemester', 'section', 'course', 'faculty', 'room', 'department', 'split'])]),
                $f['user']->id, $f['semester']->id,
            );
        };
        $archive();
        $this->assertCount(1, app(TeachingHistoryArchive::class)->rows([$f['faculty']->id]));
        $schedule->update(['faculty_id' => $replacement->id]);
        $archive();
        $schedule->delete();

        $this->assertCount(0, app(TeachingHistoryArchive::class)->rows([$f['faculty']->id]));
        $this->assertCount(0, app(TeachingHistoryArchive::class)->rows([$f['faculty']->id], $f['course']->id));
        $this->actingAs($f['user'])
            ->getJson("/api/faculties/{$f['faculty']->id}/teaching-history")
            ->assertOk()->assertJsonCount(0, 'semesters');
        $this->getJson("/api/faculties/{$replacement->id}/teaching-history")
            ->assertOk()->assertJsonCount(1, 'semesters')
            ->assertJsonPath('semesters.0.total_units', 3)
            ->assertJsonPath('semesters.0.courses.0.course_code', 'HIS101');
    }

    public function test_history_combines_retained_and_snapshot_only_classes_without_reviving_reassigned_classes(): void
    {
        $f = $this->fixture();
        $archived = $this->section($f, 'HIS-1B');
        $reassigned = $this->section($f, 'HIS-1C');
        $this->schedule($f, ['status' => 'finalized']);
        $archivedMeetings = collect([
            $this->schedule($f, ['status' => 'finalized', 'section_id' => $archived->id]),
            $this->schedule($f, ['status' => 'finalized', 'section_id' => $archived->id, 'day' => 'Wednesday']),
        ]);
        $previousAssignment = $this->schedule($f, ['status' => 'finalized', 'section_id' => $reassigned->id]);

        $next = Semester::create(['academic_year' => '2026-2027', 'semester' => '2nd']);
        $vpaa = $this->grantCapabilities(User::factory()->create(['role' => 'vpaa']));
        $this->actingAs($vpaa)->patchJson("/api/semesters/{$next->id}/activate", [
            'expected_active_semester_id' => $f['semester']->id,
            'expected_academic_year' => $next->academic_year,
        ])->assertOk();

        $archivedMeetings->each->deletePermanently();
        $archived->update(['section_name' => 'Renamed after teaching']);
        $previousAssignment->deletePermanently();
        $this->schedule($f, ['status' => 'finalized', 'section_id' => $reassigned->id, 'faculty_id' => null]);

        $this->actingAs($f['user'])->getJson("/api/faculties/{$f['faculty']->id}/teaching-history")
            ->assertOk()
            ->assertJsonCount(1, 'semesters')
            ->assertJsonPath('semesters.0.semester_id', $f['semester']->id)
            ->assertJsonPath('semesters.0.is_active', false)
            ->assertJsonPath('semesters.0.total_units', 6)
            ->assertJsonPath('semesters.0.section_count', 2)
            ->assertJsonPath('semesters.0.courses.0.sections', ['HIS-1A', 'HIS-1B']);
    }

    public function test_reused_legacy_semester_id_keeps_the_two_recorded_academic_years_separate(): void
    {
        $f = $this->fixture();
        $archiver = app(ScheduleSemesterArchiver::class);
        $prior = $this->schedule($f, ['status' => 'finalized']);
        $archiver->archive(collect([$prior]), $f['user']->id, $f['semester']->id);
        $prior->deletePermanently();

        $f['semester']->update(['academic_year' => '2027-2028']);
        $this->schedule($f, ['status' => 'finalized', 'faculty_id' => null]);
        $recent = $this->schedule($f, ['status' => 'finalized', 'section_id' => $this->section($f, 'HIS-2A')->id]);
        $archiver->archive(collect([$recent]), $f['user']->id, $f['semester']->id);
        $recent->deletePermanently();

        $this->actingAs($f['user'])->getJson("/api/faculties/{$f['faculty']->id}/teaching-history")
            ->assertOk()->assertJsonCount(2, 'semesters')
            ->assertJsonPath('semesters.0.academic_year', '2027-2028')
            ->assertJsonPath('semesters.0.courses.0.sections', ['HIS-2A'])
            ->assertJsonPath('semesters.1.academic_year', '2026-2027')
            ->assertJsonPath('semesters.1.is_active', false)
            ->assertJsonPath('semesters.1.courses.0.sections', ['HIS-1A']);
    }

    public function test_a_reused_semester_id_keeps_its_recorded_teaching_year_separate(): void
    {
        $f = $this->fixture();
        $first = $this->schedule($f, ['status' => 'finalized']);
        app(ScheduleSemesterArchiver::class)->archive(
            collect([$first->load(['academicSemester', 'section', 'course', 'faculty', 'room', 'department', 'split'])]),
            $f['user']->id,
            $f['semester']->id,
        );
        $first->deletePermanently();
        $f['semester']->update(['academic_year' => '2027-2028']);
        $this->schedule($f, ['status' => 'finalized']);

        $this->actingAs($f['user'])->getJson("/api/faculties/{$f['faculty']->id}/teaching-history")
            ->assertOk()->assertJsonCount(2, 'semesters')
            ->assertJsonPath('semesters.0.academic_year', '2027-2028')
            ->assertJsonPath('semesters.0.is_active', true)
            ->assertJsonPath('semesters.0.total_units', 3)
            ->assertJsonPath('semesters.1.academic_year', '2026-2027')
            ->assertJsonPath('semesters.1.is_active', false)
            ->assertJsonPath('semesters.1.total_units', 3);
    }

    public function test_history_is_hidden_from_other_departments(): void
    {
        $fixture = $this->fixture();
        $other = Departments::create(['department_name' => 'Other Dept', 'department_code' => 'OTH']);
        $outsider = $this->grantCapabilities(User::factory()->create(['role' => 'secretary', 'department_id' => $other->id]));

        $this->actingAs($outsider)
            ->getJson("/api/faculties/{$fixture['faculty']->id}/teaching-history")
            ->assertNotFound();
    }

    /** @return array<string, mixed> */
    private function fixture(): array
    {
        $department = Departments::create(['department_name' => 'History Dept', 'department_code' => 'HIS']);
        $program = Program::create(['department_id' => $department->id, 'code' => 'HISP', 'name' => 'History Program']);
        $semester = Semester::create([
            'academic_year' => '2026-2027',
            'semester' => '1st',
            'is_active' => true,
            'is_enabled' => true,
        ]);

        $fixture = [
            'department' => $department,
            'program' => $program,
            'semester' => $semester,
            'room' => Rooms::create([
                'room_code' => 'HIS101',
                'room_type' => 'lecture',
                'status' => 'available',
                'department_id' => $department->id,
            ]),
            'course' => Course::create([
                'course_code' => 'HIS101',
                'course_name' => 'History Course',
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
            'faculty' => Faculty::create([
                'first_name' => 'History',
                'last_name' => 'Instructor',
                'employment_type' => 'full-time',
                'max_units' => 18,
                'department_id' => $department->id,
                'status' => 'active',
            ]),
            'user' => $this->grantCapabilities(User::factory()->create(['role' => 'secretary', 'department_id' => $department->id])),
        ];
        $fixture['section'] = $this->section($fixture, 'HIS-1A');

        return $fixture;
    }

    /** @param array<string, mixed> $fixture */
    private function section(array $fixture, string $name): Sections
    {
        return Sections::create([
            'section_name' => $name,
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $fixture['department']->id,
            'program_id' => $fixture['program']->id,
            'semester_id' => $fixture['semester']->id,
            'status' => 'active',
        ]);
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
