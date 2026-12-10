<?php

namespace App\Services\Scheduling\Schedule;

use App\Models\Course;
use App\Models\Schedule;
use App\Services\Scheduling\Support\SchedulingPolicy;
use Illuminate\Http\Exceptions\HttpResponseException;

final class ApprovedCourseProtection
{
    public const MESSAGE = 'Course is already scheduled and VPAA-approved. An authorized revision is required to change its academic or scheduling requirements.';

    public const ACADEMIC_FIELDS = [
        'course_code', 'course_name', 'lecture_hours', 'lab_hours', 'units', 'course_category',
        'room_type_required', 'year_level', 'semester', 'program_id', 'department_id', 'status',
    ];

    public function assertCanUpdate(Course $course, array $changes): void
    {
        if ((clone $course)->fill(array_intersect_key($changes, array_flip(self::ACADEMIC_FIELDS)))->isDirty(self::ACADEMIC_FIELDS)) {
            $this->assertCanChange((int) $course->id);
        }
    }

    public function assertCanChange(int $courseId, ?int $curriculumId = null, int $status = 409): void
    {
        $affected = Schedule::query()
            ->where('course_id', $courseId)
            ->whereIn('status', [...Schedule::UNDER_REVIEW_STATUSES, ...SchedulingPolicy::VPAA_VISIBLE_STATUSES])
            ->whereHas('academicSemester', fn ($semester) => $semester->where('is_active', true))
            ->whereHas('section', fn ($section) => $section->where('status', 'active'))
            ->when($curriculumId !== null, fn ($query) => $query->where(fn ($scope) => $scope
                ->where('curriculum_id', $curriculumId)
                ->orWhere(fn ($legacy) => $legacy->whereNull('curriculum_id')
                    ->whereHas('section', fn ($section) => $section->where('curriculum_id', $curriculumId)))))
            ->withOnly(['academicSemester:id,academic_year,semester', 'section:id,section_name'])
            ->get(['id', 'section_id', 'semester_id', 'status'])
            ->map(fn (Schedule $row): array => [
                'section_id' => (int) $row->section_id,
                'section_name' => $row->section->section_name,
                'academic_year' => $row->academicSemester->academic_year,
                'semester' => $row->academicSemester->semester,
                'approval_status' => in_array($row->status, Schedule::UNDER_REVIEW_STATUSES, true) ? 'pending review' : 'approved',
                'schedule_status' => $row->status,
            ])->unique('section_id')->values();

        if ($affected->isNotEmpty()) {
            $message = match (true) {
                $affected->every(fn (array $section): bool => $section['approval_status'] === 'approved') => self::MESSAGE,
                $affected->every(fn (array $section): bool => $section['approval_status'] === 'pending review') =>
                    'Recall or return the affected schedules for revision before changing this course.',
                default => 'Recall or return pending schedules for revision. VPAA-approved schedules require an authorized revision before this course can change.',
            };
            throw new HttpResponseException(response()->json([
                'message' => $message,
                'error_code' => 'approved_course_locked',
                'affected_sections' => $affected,
                'blocking_sections' => $affected->pluck('section_name'),
            ], $status));
        }
    }

    public function assertCanChangeMeeting(Schedule $row): void
    {
        if (in_array($row->status, SchedulingPolicy::VPAA_VISIBLE_STATUSES, true)) {
            $this->assertCanChange((int) $row->course_id, status: 422);
        }
    }
}
