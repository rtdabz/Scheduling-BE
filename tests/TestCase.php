<?php

namespace Tests;

use App\Models\Course;
use App\Models\Program;
use App\Models\Schedule;
use App\Models\Sections;
use App\Models\Semester;
use Database\Seeders\RoleSeeder;
use App\Services\Scheduling\Support\SchedulingPolicy;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    protected function scheduleReviewPayload(int $submissionId, string $stage): array
    {
        $package = $this->getJson("/api/schedule-submissions/{$submissionId}/review-package?stage={$stage}")
            ->assertOk()->json('data');

        return [
            'schedule_submission_id' => $submissionId,
            'expected_active_semester_id' => $package['semester_id'],
            'review_token' => $package['review_token'],
        ];
    }

    protected function createApprovedTimetable(Semester $semester, Program $program): void
    {
        $section = Sections::create([
            'section_name' => $program->code.' Approved', 'year_level' => '1', 'semester' => $semester->semester,
            'semester_id' => $semester->id, 'department_id' => $program->department_id, 'program_id' => $program->id, 'status' => 'active',
        ]);
        $course = Course::create([
            'course_code' => "APPROVED-{$program->id}-{$semester->id}", 'course_name' => 'Approved Course', 'lecture_hours' => 3, 'lab_hours' => 0,
            'units' => 3, 'course_category' => 'minor', 'room_type_required' => 'lecture', 'year_level' => '1',
            'semester' => $semester->semester, 'department_id' => $program->department_id, 'status' => 'active',
        ]);
        Schedule::create([
            'semester_id' => $semester->id, 'section_id' => $section->id, 'course_id' => $course->id,
            'department_id' => $program->department_id, 'program_id' => $program->id, 'day' => 'Friday',
            'start_time' => '16:00', 'end_time' => '17:00', 'mode' => 'online', 'status' => 'faculty_assignment',
        ]);
    }

    /**
     * SchedulingPolicy memoizes field course codes and the operating-hours
     * window in static properties. Those survive between tests in the same
     * PHPUnit process, so a course id reused by a later test inherited the
     * earlier test's configuration and the suite became order-dependent.
     * Individual tests used to clear these by hand; clearing them here makes
     * every test independent by default.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Feature tests exercise capability middleware directly. Keep the
        // permission catalog available without reintroducing production user
        // fixtures removed from UserSeeder.
        // Unit tests that do not boot the database have no permissions table;
        // only seed when the test schema is available.
        if (Schema::hasTable('permissions')) {
            $this->seed(RoleSeeder::class);
        }

        SchedulingPolicy::clearFieldCourseCache();
        SchedulingPolicy::clearTimeCache();

        // The generation endpoints raise PHP's time limit for their own
        // request. In one PHPUnit process that limit outlives the test and
        // caps the wall time of every test after it.
        set_time_limit(0);
    }

    /**
     * Every capability a scheduling account can hold without being a dean or
     * the VPAA.
     *
     * Secretaries and program heads inherit these from their role, but a
     * factory user whose role is not synced (or a dean) holds none and is
     * denied by CapabilityMiddleware before any controller runs. Tests whose
     * subject is something else -- generation, conflicts, teaching load -- use
     * this to make the account's workspace access explicit.
     *
     * The two approval capabilities are excluded on purpose: config restricts
     * them to dean and vpaa, so granting them here would let a secretary hold a
     * capability the application would never assign. Tests that need approval
     * pass the capability explicitly instead.
     *
     * @var list<string>
     */
    protected const SCHEDULE_WORKSPACE_CAPABILITIES = [
        'schedule.view',
        'schedule.create',
        'schedule.update',
        'schedule.delete',
        'schedule.generate',
        'schedule.assign_instructor',
        'schedule.assign_instructor_cross_department',
        'schedule.submit',
        'schedule.withdraw',
    ];

    /**
     * Grants a user scheduling capabilities directly, on top of its role.
     *
     * Pass an explicit list when the test's subject is the capability check
     * itself -- granting everything would hide the denial it means to assert.
     *
     * @param  list<string>|null  $capabilities
     */
    protected function grantCapabilities(\App\Models\User $user, ?array $capabilities = null): \App\Models\User
    {
        $user->syncPermissions($capabilities ?? self::SCHEDULE_WORKSPACE_CAPABILITIES);

        return $user->fresh();
    }
}
