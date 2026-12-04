<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Departments;
use App\Models\Program;
use App\Models\Curriculum;
use App\Models\Semester;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CurriculumIndependenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_departments_can_create_independent_courses_with_same_code()
    {
        $dept1 = Departments::create(['department_name' => 'Dept 1', 'department_code' => 'D1']);
        $dept2 = Departments::create(['department_name' => 'Dept 2', 'department_code' => 'D2']);

        // Try creating course with same code in Dept 1
        $response1 = $this->actingAs($this->courseAuthor($dept1))->postJson('/api/courses', [
            'course_code' => 'IT101',
            'course_name' => 'Intro to IT',
            'lecture_hours' => 3,
            'lab_hours' => 0,
            'units' => 3,
            'course_category' => 'major',
            'room_type_required' => 'lecture',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $dept1->id,
        ]);
        $response1->assertStatus(201);

        // Try creating course with same code in Dept 2
        $response2 = $this->actingAs($this->courseAuthor($dept2))->postJson('/api/courses', [
            'course_code' => 'IT101',
            'course_name' => 'IT for Business',
            'lecture_hours' => 3,
            'lab_hours' => 0,
            'units' => 3,
            'course_category' => 'major',
            'room_type_required' => 'lecture',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $dept2->id,
        ]);
        $response2->assertStatus(201);

        // Assert that both exist independently in the database
        $this->assertEquals(2, Course::where('course_code', 'IT101')->count());
    }

    public function test_attaching_course_to_curriculum_does_not_modify_course_globally()
    {
        $user = User::create([
            'name' => 'Secretary User',
            'username' => 'sec_user',
            'email' => 'sec@example.com',
            'password' => bcrypt('password'),
            'role' => 'secretary',
        ]);
        $this->grantCapabilities($user, ['schedule.view', 'curriculum.manage']);
        $this->actingAs($user);

        $dept = Departments::create(['department_name' => 'Dept', 'department_code' => 'D']);
        $user->update(['department_id' => $dept->id]);
        $this->withProgram($dept);
        $this->grantCapabilities($user, ['schedule.view', 'curriculum.manage']);
        $this->actingAs($user);
        $curr = Curriculum::create([
            'name' => 'Curriculum 1',
            'code' => 'CURR1',
            'department_id' => $dept->id,
            'effective_school_year' => '2026-2027',
            'status' => 'deactivated',
        ]);

        $course = Course::create([
            'course_code' => 'MATH101',
            'course_name' => 'College Algebra',
            'lecture_hours' => 3,
            'lab_hours' => 0,
            'units' => 3,
            'course_category' => 'minor',
            'room_type_required' => 'lecture',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $dept->id,
            'status' => 'active',
        ]);

        // Attach course to curriculum in year 2 semester 2
        $response = $this->postJson("/api/curriculum/{$curr->id}/courses", [
            'course_id' => $course->id,
            'year_level' => 2,
            'semester' => 2,
        ]);
        $response->assertStatus(200);

        // Fetch course from DB and check that its global year_level and semester remained unchanged
        $courseFresh = $course->fresh();
        $this->assertEquals('1', $courseFresh->year_level);
        $this->assertEquals('1st', $courseFresh->semester);

        // But checking the pivot table, it must have the correct curriculum-specific mapping
        $pivot = \DB::table('curriculum_course')
            ->where('curriculum_id', $curr->id)
            ->where('course_id', $course->id)
            ->first();

        $this->assertEquals(2, $pivot->year_level);
        $this->assertEquals(2, $pivot->semester);
    }

    public function test_updating_course_does_not_modify_another_department_course_with_same_code()
    {
        $dept1 = Departments::create(['department_name' => 'IT Dept', 'department_code' => 'IT']);
        $dept2 = Departments::create(['department_name' => 'BA Dept', 'department_code' => 'BA']);
        $this->actingAs($this->courseAuthor($dept1));

        $course1 = Course::create([
            'course_code' => 'IT104',
            'course_name' => 'Information Technology Fundamentals',
            'lecture_hours' => 3,
            'lab_hours' => 0,
            'units' => 3,
            'course_category' => 'major',
            'room_type_required' => 'lecture',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $dept1->id,
            'status' => 'active',
        ]);

        $course2 = Course::create([
            'course_code' => 'IT104',
            'course_name' => 'Integrative Application Software',
            'lecture_hours' => 3,
            'lab_hours' => 0,
            'units' => 3,
            'course_category' => 'major',
            'room_type_required' => 'lecture',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $dept2->id,
            'status' => 'active',
        ]);

        // Update Course 1 via API
        $response = $this->putJson("/api/courses/{$course1->id}", [
            'course_code' => 'IT104',
            'course_name' => 'Intro to IT Fundas Updated',
            'lecture_hours' => 3,
            'lab_hours' => 1,
            'units' => 4,
            'course_category' => 'major',
            'room_type_required' => 'laboratory',
        ]);
        $response->assertStatus(200);

        // Verify Course 1 was updated
        $this->assertEquals('Intro to IT Fundas Updated', $course1->fresh()->course_name);
        $this->assertEquals(1, $course1->fresh()->lab_hours);

        // Verify Course 2 remains completely unmodified
        $course2Fresh = $course2->fresh();
        $this->assertEquals('Integrative Application Software', $course2Fresh->course_name);
        $this->assertEquals(0, $course2Fresh->lab_hours);
        $this->assertEquals(3, $course2Fresh->units);
    }

    public function test_curriculum_cannot_attach_major_course_from_another_department_with_same_code()
    {
        $user = User::create([
            'name' => 'Secretary User',
            'username' => 'sec_admin4',
            'email' => 'sec4@example.com',
            'password' => bcrypt('password'),
            'role' => 'secretary',
        ]);
        $this->grantCapabilities($user, ['schedule.view', 'curriculum.manage']);
        $this->actingAs($user);

        $itDept = Departments::create(['department_name' => 'IT Dept', 'department_code' => 'IT']);
        $baDept = Departments::create(['department_name' => 'BA Dept', 'department_code' => 'BA']);

        $user->update(['department_id' => $itDept->id]);
        $this->withProgram($itDept);
        $this->grantCapabilities($user, ['schedule.view', 'curriculum.manage']);
        $this->actingAs($user);
        $itCurriculum = Curriculum::create([
            'name' => 'IT Curriculum',
            'code' => 'IT-CURR',
            'department_id' => $itDept->id,
            'effective_school_year' => '2026-2027',
            'status' => 'deactivated',
        ]);

        $baCourse = Course::create([
            'course_code' => 'IT104',
            'course_name' => 'Integrative Application Software',
            'lecture_hours' => 3,
            'lab_hours' => 0,
            'units' => 3,
            'course_category' => 'major',
            'room_type_required' => 'lecture',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $baDept->id,
            'status' => 'active',
        ]);

        $response = $this->postJson("/api/curriculum/{$itCurriculum->id}/courses", [
            'course_id' => $baCourse->id,
            'year_level' => 1,
            'semester' => 1,
        ]);

        $response->assertStatus(422);
        $this->assertDatabaseMissing('curriculum_course', [
            'curriculum_id' => $itCurriculum->id,
            'course_id' => $baCourse->id,
        ]);
    }

    public function test_curriculum_cannot_attach_department_owned_minor_course_from_another_department()
    {
        $user = User::create([
            'name' => 'Secretary User',
            'username' => 'sec_cross_minor',
            'email' => 'sec-cross-minor@example.com',
            'password' => bcrypt('password'),
            'role' => 'secretary',
        ]);
        $this->grantCapabilities($user, ['schedule.view', 'curriculum.manage']);
        $this->actingAs($user);

        $hmDept = Departments::create(['department_name' => 'Hospitality Management', 'department_code' => 'HM']);
        $itDept = Departments::create(['department_name' => 'Information Technology', 'department_code' => 'IT']);

        $hmCurriculum = Curriculum::create([
            'name' => 'HM Curriculum',
            'code' => 'HM-CURR-MINOR',
            'department_id' => $hmDept->id,
            'effective_school_year' => '2026-2027',
            'status' => 'deactivated',
        ]);
        $user->update(['department_id' => $hmDept->id]);
        $this->withProgram($hmDept);
        $this->grantCapabilities($user, ['schedule.view', 'curriculum.manage']);
        $this->actingAs($user);

        $itOwnedMinor = Course::create([
            'course_code' => 'GEE 4',
            'course_name' => 'Living in IT Era',
            'lecture_hours' => 3,
            'lab_hours' => 0,
            'units' => 3,
            'course_category' => 'minor',
            'room_type_required' => 'lecture',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $itDept->id,
            'status' => 'active',
        ]);

        $response = $this->postJson("/api/curriculum/{$hmCurriculum->id}/courses", [
            'course_id' => $itOwnedMinor->id,
            'year_level' => 1,
            'semester' => 1,
        ]);

        $response->assertStatus(422);
        $this->assertDatabaseMissing('curriculum_course', [
            'curriculum_id' => $hmCurriculum->id,
            'course_id' => $itOwnedMinor->id,
        ]);
    }

    public function test_curriculum_detail_hides_cross_department_major_courses()
    {
        $user = User::create([
            'name' => 'Secretary User',
            'username' => 'hm_sec',
            'email' => 'hm@example.com',
            'password' => bcrypt('password'),
            'role' => 'vpaa',
        ]);
        $this->grantCapabilities($user, ['schedule.view']);
        $this->actingAs($user);

        $hmDept = Departments::create(['department_name' => 'Hospitality Management', 'department_code' => 'HM']);
        $itDept = Departments::create(['department_name' => 'Information Technology', 'department_code' => 'IT']);

        $hmCurriculum = Curriculum::create([
            'name' => 'HM Curriculum',
            'code' => 'HM-CURR',
            'department_id' => $hmDept->id,
            'effective_school_year' => '2026-2027',
            'status' => 'active',
        ]);

        $hmCourse = Course::create([
            'course_code' => 'HM 101',
            'course_name' => 'Hospitality Operations',
            'lecture_hours' => 3,
            'lab_hours' => 0,
            'units' => 3,
            'course_category' => 'major',
            'room_type_required' => 'lecture',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $hmDept->id,
            'status' => 'active',
        ]);

        $itCourse = Course::create([
            'course_code' => 'IT 101',
            'course_name' => 'Introduction To Computing',
            'lecture_hours' => 2,
            'lab_hours' => 1,
            'units' => 3,
            'course_category' => 'major',
            'room_type_required' => 'laboratory',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $itDept->id,
            'status' => 'active',
        ]);

        $minorCourse = Course::create([
            'course_code' => 'GEC 1',
            'course_name' => 'Understanding the Self',
            'lecture_hours' => 3,
            'lab_hours' => 0,
            'units' => 3,
            'course_category' => 'minor',
            'room_type_required' => 'lecture',
            'year_level' => '1',
            'semester' => '1st',
            // Minors are department-owned too: HM's GEC 1 is HM's own record.
            'department_id' => $hmDept->id,
            'status' => 'active',
        ]);

        $hmCurriculum->courses()->attach([
            $hmCourse->id => ['year_level' => 1, 'semester' => 1],
            $itCourse->id => ['year_level' => 1, 'semester' => 1],
            $minorCourse->id => ['year_level' => 1, 'semester' => 1],
        ]);

        $response = $this->getJson("/api/curriculum/{$hmCurriculum->id}/full");

        $response->assertOk();
        $courseCodes = collect($response->json('semesters.0.courses'))->pluck('code')->all();
        $this->assertContains('HM 101', $courseCodes);
        $this->assertContains('GEC 1', $courseCodes);
        $this->assertNotContains('IT 101', $courseCodes);
    }

    public function test_department_course_index_hides_cross_department_major_courses_from_active_curriculum()
    {
        $user = User::create([
            'name' => 'Secretary User',
            'username' => 'hm_sec_index',
            'email' => 'hm-index@example.com',
            'password' => bcrypt('password'),
            'role' => 'secretary',
        ]);
        $this->grantCapabilities($user, ['schedule.view']);
        $this->actingAs($user);

        $hmDept = Departments::create(['department_name' => 'Hospitality Management', 'department_code' => 'HM']);
        $midwiferyDept = Departments::create(['department_name' => 'Midwifery', 'department_code' => 'MID']);

        $hmCurriculum = Curriculum::create([
            'name' => 'HM Curriculum',
            'code' => 'HM-CURR-INDEX',
            'department_id' => $hmDept->id,
            'effective_school_year' => '2026-2027',
            'status' => 'active',
        ]);

        $hmCourse = Course::create([
            'course_code' => 'HM 102',
            'course_name' => 'Housekeeping Operations',
            'lecture_hours' => 3,
            'lab_hours' => 0,
            'units' => 3,
            'course_category' => 'major',
            'room_type_required' => 'lecture',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $hmDept->id,
            'status' => 'active',
        ]);

        $midwiferyCourse = Course::create([
            'course_code' => 'MID 101',
            'course_name' => 'Fundamentals of Midwifery',
            'lecture_hours' => 3,
            'lab_hours' => 0,
            'units' => 3,
            'course_category' => 'major',
            'room_type_required' => 'lecture',
            'year_level' => '1',
            'semester' => '1st',
            'department_id' => $midwiferyDept->id,
            'status' => 'active',
        ]);

        $hmCurriculum->courses()->attach([
            $hmCourse->id => ['year_level' => 1, 'semester' => 1],
            $midwiferyCourse->id => ['year_level' => 1, 'semester' => 1],
        ]);

        $response = $this->getJson("/api/courses?department_id={$hmDept->id}");

        $response->assertOk();
        $courseCodes = collect($response->json())->pluck('course_code')->all();
        $this->assertContains('HM 102', $courseCodes);
        $this->assertNotContains('MID 101', $courseCodes);
    }

    public function test_batch_add_reuses_matching_credits_without_changing_other_curricula(): void
    {
        $department = Departments::create(['department_name' => 'IT Dept', 'department_code' => 'IT']);
        $program = Program::create(['department_id' => $department->id, 'code' => 'BSIT']);
        $this->actingAs(User::factory()->create(['role' => 'secretary', 'department_id' => $department->id]));

        $curriculum = fn (string $code): Curriculum => Curriculum::create([
            'name' => $code,
            'code' => $code,
            'department_id' => $department->id,
            'program_id' => $program->id,
            'effective_school_year' => '2026-2027',
            'status' => 'deactivated',
        ]);
        $original = $curriculum('IT-ORIGINAL');
        $target = $curriculum('IT-NEXT');
        $course = Course::create([
            'course_code' => 'IT 117',
            'course_name' => 'Advanced Database System',
            'lecture_hours' => 3,
            'lab_hours' => 0,
            'units' => 3,
            'course_category' => 'major',
            'room_type_required' => 'lecture',
            'year_level' => '2',
            'semester' => '2nd',
            'department_id' => $department->id,
            'program_id' => $program->id,
            'status' => 'active',
        ]);
        $original->courses()->attach($course->id, [
            'year_level' => 2,
            'semester' => 2,
            'lecture_units' => 3,
            'lab_units' => 0,
            'lecture_minutes' => 90,
            'laboratory_minutes' => 0,
            'conversion_snapshot' => json_encode(['lecture_minutes_per_unit' => 30, 'laboratory_minutes_per_unit' => 180]),
        ]);

        $url = "/api/curriculum/{$target->id}/courses/batch-create";
        $row = [
            'row_id' => 'row-1',
            'course_code' => 'IT 117',
            'course_name' => 'Different title',
            'course_category' => 'major',
            'lecture_hours' => 4,
            'lab_hours' => 0,
            'units' => 4,
            'year_level' => 3,
            'semester' => 1,
        ];
        $this->postJson($url, ['courses' => [$row]])->assertOk()
            ->assertJsonPath('results.0.status', 'error');
        $this->assertDatabaseMissing('curriculum_course', ['curriculum_id' => $target->id, 'course_id' => $course->id]);

        $matching = [...$row, 'lecture_hours' => '3', 'units' => '3'];
        $this->postJson($url, ['courses' => [$matching]])->assertOk()
            ->assertJsonPath('results.0.status', 'success')
            ->assertJsonPath('results.0.course.id', $course->id)
            ->assertJsonPath('results.0.course.course_name', 'Advanced Database System');
        $this->postJson($url, ['courses' => [$matching]])->assertOk()
            ->assertJsonPath('results.0.status', 'success');
        $this->assertDatabaseCount('courses', 1);
        $this->assertDatabaseCount('curriculum_course', 2);
        $this->getJson("/api/curriculum/{$original->id}/full")->assertOk()
            ->assertJsonPath('semesters.0.courses.0.lec_units', 3)
            ->assertJsonPath('semesters.0.courses.0.placement.lecture_units', 3)
            ->assertJsonPath('semesters.0.courses.0.placement.lecture_minutes', 90);

        $this->patchJson("/api/courses/{$course->id}", ['lecture_hours' => 4, 'units' => 4])->assertOk();
        $this->assertDatabaseHas('curriculum_course', [
            'curriculum_id' => $original->id,
            'course_id' => $course->id,
            'lecture_units' => 4,
            'lecture_minutes' => 120,
        ]);
    }

    /** Curriculum authoring (curriculum.manage) needs the department to own a program. */
    private function withProgram(Departments $department): void
    {
        Program::firstOrCreate(['department_id' => $department->id, 'code' => $department->department_code.'-P'], ['name' => $department->department_name.' Program']);
    }

    /** A secretary of the department, who manages its course records. */
    private function courseAuthor(Departments $department): User
    {
        // Course writes sit behind schedule.create, which needs a program.
        Program::firstOrCreate(['department_id' => $department->id, 'code' => $department->department_code.'-P'], ['name' => $department->department_name.' Program']);

        return $this->grantCapabilities(User::factory()->create([
            'role' => 'secretary',
            'department_id' => $department->id,
        ]), ['schedule.view', 'schedule.create']);
    }
}
