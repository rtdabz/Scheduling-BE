<?php

namespace App\Http\Controllers\Scheduling;

use App\Exceptions\ScheduleConflictException;
use App\Http\Controllers\Controller;
use App\Models\Schedule;
use App\Models\ScheduleAmendment;
use App\Models\Sections;
use App\Models\Semester;
use App\Services\Scheduling\Schedule\AmendmentPlacementRecommendations;
use App\Services\Scheduling\Schedule\ScheduleAmendments;
use App\Services\Scheduling\Schedule\ScheduleAuthorizationService;
use App\Services\Scheduling\Schedule\SchedulePlottingSemester;
use App\Services\Scheduling\Support\SchedulingPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class ScheduleAmendmentController extends Controller
{
    public function __construct(
        private readonly ScheduleAmendments $amendments,
        private readonly ScheduleAuthorizationService $authorization,
    ) {}

    public function forSection(Request $request, Sections $section): JsonResponse
    {
        abort_unless($this->authorization->payloadBelongsToDepartment($request, (int) $section->department_id)
            && $this->authorization->programIsWritable($request, $section->program_id), 403);
        SchedulePlottingSemester::ensureTarget((int) $section->semester_id, (int) Semester::current()?->id);
        $available = $section->status === 'active' && $this->amendments->approvedSubmission($section) !== null;
        $proposals = ScheduleAmendment::query()->includingSections($this->amendments->cohortQuery($section)->pluck('id')->all())
            ->where('semester_id', $section->semester_id)->latest('id')->get();
        $awaitingReview = $proposals->whereIn('status', ScheduleAmendment::PENDING)->pluck('course_id');
        $hasApprovedMeetings = $available || Schedule::query()->where('section_id', $section->id)
            ->where('semester_id', $section->semester_id)->whereIn('status', SchedulingPolicy::VPAA_VISIBLE_STATUSES)->exists();
        $courses = $hasApprovedMeetings && $section->status === 'active'
            ? $this->amendments->cohortCourses($section)->orderBy('course_code')->get()
                ->map(function ($course) use ($section, $awaitingReview): array {
                    $configuration = $this->amendments->courseConfiguration($section, $course);
                    $deliveryModes = [];
                    foreach ($configuration['meeting_formats'] as $format => $plan) {
                        $deliveryModes[$format] = array_keys($this->amendments->deliveryPlans($format, $plan));
                    }

                    return [
                        'id' => $course->id,
                        'course_code' => $course->course_code,
                        'course_name' => $course->course_name,
                        'pending' => $awaitingReview->contains($course->id),
                        ...$configuration,
                        'delivery_modes' => $deliveryModes,
                    ];
                }) : [];

        return response()->json([
            'available' => $available,
            'blocked_reason' => $hasApprovedMeetings && ! $available ? 'This section needs a recorded VPAA approval before you can submit a Schedule Addition.' : null,
            'unscheduled_courses' => $courses,
            'amendments' => $proposals,
        ]);
    }

    public function store(Request $request, Sections $section): JsonResponse
    {
        $rules = [
            'course_id' => 'required|integer|exists:courses,id',
            'reason' => 'required|string|max:2000',
            'section_placements' => 'required_without:meetings|prohibits:meetings,meeting_format|array|list|min:1',
            'section_placements.*' => 'required|array:section_id,meeting_format,meetings',
            'section_placements.*.section_id' => 'required|integer|distinct|exists:sections,id',
            'meetings' => 'required_without:section_placements|array|list|min:1|max:14',
            'section_placements.*.meetings' => 'required|array|list|min:1|max:14',
        ];
        foreach (['', 'section_placements.*.'] as $prefix) {
            $meeting = $prefix.'meetings.*';
            $rules += [
                $prefix.'meeting_format' => $prefix === ''
                    ? ['sometimes', 'required', Rule::in(ScheduleAmendments::MEETING_FORMATS)]
                    : ['required', Rule::in(ScheduleAmendments::MEETING_FORMATS)],
                $meeting => 'required|array:day,start_time,end_time,mode,room_id,meeting_type',
                $meeting.'.day' => SchedulingPolicy::allowedDaysRule('required'),
                $meeting.'.start_time' => 'required|date_format:H:i',
                $meeting.'.end_time' => 'required|date_format:H:i|after:'.$meeting.'.start_time',
                $meeting.'.mode' => SchedulingPolicy::allowedDeliveryModesRule('required'),
                $meeting.'.room_id' => 'nullable|integer|exists:rooms,id',
                $meeting.'.meeting_type' => 'nullable|in:lecture,laboratory',
            ];
        }
        $input = $request->validate($rules);

        try {
            return response()->json($this->amendments->submit($request, $section, $input), 201);
        } catch (ScheduleConflictException $conflict) {
            return response()->json($conflict->payload(), 422);
        }
    }

    public function recommendations(Request $request, Sections $section, AmendmentPlacementRecommendations $placements): JsonResponse
    {
        abort_unless($this->authorization->payloadBelongsToDepartment($request, (int) $section->department_id)
            && $this->authorization->programIsWritable($request, $section->program_id), 403);
        $input = $request->validate([
            'course_id' => 'required|integer',
            'meeting_format' => ['sometimes', 'required', Rule::in(ScheduleAmendments::MEETING_FORMATS)],
            'delivery_mode' => 'sometimes|required|in:on-site,online,hybrid,field',
            'expected_active_semester_id' => 'sometimes|required|integer|min:1',
        ]);
        $active = (int) Semester::current()?->id;
        SchedulePlottingSemester::ensureTarget((int) $section->semester_id, $active);
        SchedulePlottingSemester::ensureTarget((int) ($input['expected_active_semester_id'] ?? $active), $active);
        abort_unless($section->status === 'active' && $this->amendments->approvedSubmission($section) !== null,
            409, 'This section needs a recorded VPAA approval before you can submit a Schedule Addition.');
        abort_unless($section->curriculum?->status === 'active', 422, 'The section needs an active curriculum.');
        $courses = $request->boolean('cohort') ? $this->amendments->cohortCourses($section) : $this->amendments->eligibleCourses($section);
        $course = $courses->find($input['course_id']);
        abort_if($course === null, 409, 'The course must be an unscheduled, active course in this section’s curriculum and term.');
        $affected = $this->amendments->affectedSections($section, (int) $course->id);
        abort_if($this->amendments->hasPendingAddition($affected, (int) $course->id), 409, 'An affected section already has this Course Addition awaiting review.');
        $format = $input['meeting_format'] ?? null;
        $delivery = $input['delivery_mode'] ?? null;
        $options = $request->boolean('cohort') || $affected->count() > 1
            ? $placements->recommendCohort($affected, $course, $format, $delivery)
            : $placements->recommend($section, $course, $format, $delivery);

        return response()->json($options)
            ->header('Cache-Control', 'no-store, private');
    }

    public function deanQueue(Request $request): JsonResponse
    {
        return $this->queue($request, 'dean');
    }

    public function vpaaQueue(Request $request): JsonResponse
    {
        return $this->queue($request, 'vpaa');
    }

    private function queue(Request $request, string $stage): JsonResponse
    {
        abort_unless($request->user()->role === $stage, 403);
        $pending = ScheduleAmendment::query()->with(['section:id,section_name,program_id', 'department:id,department_name'])
            ->forReviewer($request->user(), (int) Semester::current()?->id)
            ->where('status', 'pending_'.$stage)
            ->orderBy('submitted_at')->orderBy('id')->get();

        return response()->json(['data' => $pending]);
    }

    public function reviewPackage(Request $request, ScheduleAmendment $amendment): JsonResponse
    {
        $reviewer = $request->user();
        $stage = $reviewer->role;
        abort_unless(in_array($stage, ['dean', 'vpaa'], true) && $reviewer->hasCapability('schedule.approve_'.$stage)
            && ($stage === 'vpaa' || (int) $reviewer->department_id === (int) $amendment->department_id), 403);
        SchedulePlottingSemester::ensureTarget((int) $amendment->semester_id, (int) Semester::current()?->id);
        $canReview = $amendment->status === 'pending_'.$stage;
        $amendment->load(['section.program:id,code,name,major', 'sectionProposals.section.program:id,code,name,major']);
        $proposals = $amendment->proposals();
        $violations = [];
        if ($canReview) {
            try {
                $this->amendments->validateReviewedAddition($amendment);
            } catch (ScheduleConflictException $error) {
                $violations = array_column($error->violations(), 'message');
            } catch (HttpExceptionInterface $error) {
                if (! in_array($error->getStatusCode(), [409, 422], true)) {
                    throw $error;
                }
                $violations = [$error->getMessage()];
            }
        }
        $status = match ($amendment->status) {
            'pending_dean' => 'submitted',
            'pending_vpaa' => 'approved_by_dean',
            'rejected_by_dean' => 'rejected_by_dean',
            default => 'rejected',
        };
        $index = 0;
        $meetings = [];
        foreach ($amendment->status === 'approved' ? [] : $proposals as $proposal) {
            $course = Arr::only($proposal->course_snapshot, ['course_code', 'course_name', 'course_category', 'lecture_hours', 'lab_hours', 'units']);
            foreach ($proposal->meetings as $meeting) {
                $meetings[] = [
                    ...Arr::except($meeting, ['room_name', 'meeting_format']),
                    // Preview identity only. Pending meetings have no live schedule ID.
                    'id' => 'addition-'.$amendment->id.'-'.(++$index),
                    'semester_id' => $amendment->semester_id,
                    'department_id' => $amendment->department_id,
                    'section_id' => $proposal->section_id,
                    'course_id' => $amendment->course_id,
                    'course' => $course,
                    'section' => $proposal->section,
                    'room' => isset($meeting['room_name']) ? ['room_code' => $meeting['room_name']] : null,
                    'status' => $status,
                ];
            }
        }

        return response()->json(['data' => [
            'submission_id' => $amendment->id,
            'semester_id' => $amendment->semester_id,
            'section_ids' => $proposals->pluck('section_id')->all(),
            'sections' => $proposals->pluck('section')->all(),
            'original_approvals' => $proposals->map->only(['section_id', 'original_submission_id'])->all(),
            'schedules' => $amendment->status === 'approved'
                ? Schedule::query()->where('schedule_amendment_id', $amendment->id)
                    ->whereIn('status', SchedulingPolicy::VPAA_VISIBLE_STATUSES)->orderBy('id')->get()
                    ->load(Schedule::RESPONSE_RELATIONS)->makeHidden(['split', 'creator_identity', 'created_at', 'updated_at', 'deleted_at'])
                : $meetings,
            'review_token' => $canReview ? $this->amendments->reviewToken($amendment) : null,
            'signatories' => $amendment->signatories,
            'violations' => array_values(array_unique($violations)),
            'reason' => $amendment->reason,
            'decision_notes' => $amendment->decision_notes,
        ]])->header('Cache-Control', 'no-store, private');
    }

    public function deanReview(Request $request, ScheduleAmendment $amendment): JsonResponse
    {
        return $this->review($request, $amendment, 'dean');
    }

    public function vpaaReview(Request $request, ScheduleAmendment $amendment): JsonResponse
    {
        return $this->review($request, $amendment, 'vpaa');
    }

    private function review(Request $request, ScheduleAmendment $amendment, string $stage): JsonResponse
    {
        $input = $request->validate([
            'decision' => 'required|in:approve,reject',
            'notes' => 'nullable|required_if:decision,reject|string|max:2000',
            'review_token' => 'sometimes|required|string|size:64',
        ]);

        try {
            return response()->json($this->amendments->review($request, $amendment, $stage, $input));
        } catch (ScheduleConflictException $conflict) {
            return response()->json($conflict->payload(), 422);
        }
    }
}
