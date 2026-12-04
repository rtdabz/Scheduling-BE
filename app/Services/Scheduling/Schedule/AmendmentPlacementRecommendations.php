<?php

namespace App\Services\Scheduling\Schedule;

use App\Exceptions\ScheduleConflictException;
use App\Models\Course;
use App\Models\Sections;
use App\Services\Scheduling\Domain\SchedulingSnapshot;
use App\Services\Scheduling\Recommendations\Providers\PlacementRecommendationProvider;
use App\Services\Scheduling\Support\SchedulingPolicy;
use App\Services\Scheduling\Support\SchedulingSnapshotRepository;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final readonly class AmendmentPlacementRecommendations
{
    private const MAX_OPTIONS = 5;

    private const BLOCKER_LABELS = [
        'section_conflict' => 'The section already has classes in the available time slots.',
        'room_conflict' => 'Compatible rooms are occupied.',
        'room_type_match' => 'No compatible room was available for this meeting type.',
        'room_department_alignment' => 'The section cannot use the room during the available times.',
        'faculty_conflict' => 'The instructor has an overlapping class.',
        'part_time_faculty_availability' => 'The instructor is unavailable during the available times.',
        'forced_course_day' => 'The course has a required meeting day.',
        'sunday_classes' => 'Sunday classes are disabled.',
        'field_evening_window' => 'Field meetings must finish within the field scheduling window.',
        'no_rooms' => 'No usable room is available for the selected delivery.',
        'no_times' => 'The required meeting length does not fit the configured scheduling grid.',
        'no_run_days' => 'The configured meeting days are outside the department’s teaching week.',
    ];

    public function __construct(
        private ScheduleAmendments $amendments,
        private PlacementRecommendationProvider $placement,
        private SchedulingSnapshotRepository $snapshots,
    ) {}

    public function recommendCohort(Collection $sections, Course $course, ?string $format, ?string $delivery): array
    {
        if ($sections->isEmpty()) {
            return ['recommendations' => [], 'blockers' => [['message' => 'No affected section still needs this course.']], 'affected_sections' => []];
        }
        $anchor = $sections->first();
        $snapshot = $this->snapshots->capture(
            semesterId: (int) $anchor->semester_id,
            departmentId: (int) $anchor->department_id,
            sectionIds: $sections->pluck('id')->all(),
            courseIds: [(int) $course->id],
            includeFaculties: false,
            replacedClasses: [],
        );
        $originals = $sections->mapWithKeys(fn (Sections $section): array => [
            $section->id => $this->amendments->approvedSubmission($section)?->id,
        ]);
        $plan = $this->planSections($sections, $course, $format, $delivery, $originals, $snapshot);
        $blockedIds = array_filter(array_column($plan['blockers'], 'section_id'), fn ($id) => $originals->get($id) !== null);
        if ($blockedIds !== [] && $plan['placements'] !== []) {
            $retry = $this->planSections($sections->sortByDesc(fn (Sections $section) => in_array($section->id, $blockedIds, true)),
                $course, $format, $delivery, $originals, $snapshot);
            if (count($retry['placements']) > count($plan['placements'])) {
                $plan = $retry;
            }
        }
        $first = $plan['placements'][0] ?? null;

        return [
            'recommendations' => $plan['blockers'] === [] && $first ? [[...$first, 'section_placements' => $plan['placements']]] : [],
            'blockers' => $plan['blockers'],
            'affected_sections' => $sections->map(fn (Sections $section): array => [
                'section_id' => $section->id,
                'section_name' => $section->section_name,
                'status' => in_array($section->id, array_column($plan['placements'], 'section_id'), true) ? 'recommended' : 'blocked',
            ])->values()->all(),
        ];
    }

    private function planSections(Collection $sections, Course $course, ?string $format, ?string $delivery, Collection $originals, SchedulingSnapshot $snapshot): array
    {
        $placements = $blockers = $tentative = [];
        foreach ($sections as $section) {
            $scope = ['section_id' => $section->id, 'section_name' => $section->section_name];
            $original = $originals->get($section->id);
            if ($original === null) {
                $blockers[] = [...$scope, 'message' => 'This section needs a recorded VPAA approval.'];

                continue;
            }
            try {
                // Consecutive Days is a saved section-level requirement, as it is in Manual Plotting.
                $sectionFormat = isset($snapshot->consecutiveDayRulesFor((int) $section->id)[$course->id])
                    ? 'consecutive'
                    : ($format === 'consecutive' ? null : $format);
                $result = $this->recommend($section, $course, $sectionFormat, $delivery, $tentative, $snapshot);
            } catch (HttpExceptionInterface $error) {
                if (! in_array($error->getStatusCode(), [409, 422], true)) {
                    throw $error;
                }
                $result = ['recommendations' => [], 'blockers' => [['message' => $error->getMessage()]]];
            }
            $recommendation = $result['recommendations'][0] ?? null;
            if ($recommendation === null) {
                $blockers[] = [...$scope, ...($result['blockers'][0] ?? ['message' => 'No valid placement found.'])];

                continue;
            }
            $placements[] = [...$scope, 'original_submission_id' => $original, ...$recommendation];
            foreach ($recommendation['meetings'] as $meeting) {
                $tentative[] = [
                    ...$meeting,
                    'department_id' => (int) $section->department_id,
                    'semester_id' => (int) $section->semester_id,
                    'section_id' => (int) $section->id,
                    'course_id' => (int) $course->id,
                    'status' => 'draft',
                ];
            }
        }

        return ['placements' => $placements, 'blockers' => $blockers];
    }

    public function recommend(Sections $section, Course $course, ?string $requestedFormat, ?string $requestedDelivery,
        array $tentative = [], ?SchedulingSnapshot $snapshot = null): array
    {
        $this->amendments->ensureCourseCanBePlotted($section, $course);
        $formats = $this->amendments->courseConfiguration($section, $course)['meeting_formats'];
        if ($requestedFormat !== null) {
            abort_unless(isset($formats[$requestedFormat]), 422, 'This meeting format is unavailable for the course.');
            $formats = [$requestedFormat => $formats[$requestedFormat]];
        }
        if ($formats === []) {
            return ['recommendations' => [], 'blockers' => [['message' => 'This course has no schedulable curriculum minutes.']]];
        }

        $plans = [];
        foreach ($formats as $format => $plan) {
            foreach ($this->amendments->deliveryPlans($format, $plan) as $delivery => $meetings) {
                if ($requestedDelivery === null || $requestedDelivery === $delivery) {
                    $plans[] = [$format, $delivery, $meetings];
                }
            }
        }
        abort_if($plans === [], 422, 'This delivery mode is unavailable for the selected course or meeting format.');

        $snapshot ??= $this->snapshots->capture(
            semesterId: (int) $section->semester_id,
            departmentId: (int) $section->department_id,
            sectionIds: [(int) $section->id],
            courseIds: [(int) $course->id],
            includeFaculties: false,
            replacedClasses: [],
        );
        $recommendations = [];
        $blockers = [];
        foreach ($plans as [$format, $delivery, $plan]) {
            $shape = match (true) {
                $format === 'hybrid_split' => 'online_split',
                $format === 'split' => 'split',
                $format === 'integrated' && $delivery === 'hybrid' => 'integrated_hybrid',
                default => null,
            };
            $sameTimePair = in_array($shape, ['split', 'online_split'], true);
            $result = $this->placement->newCourseOptions($snapshot, [
                'section_id' => (int) $section->id,
                'course_id' => (int) $course->id,
                'shape' => $shape,
                ...($sameTimePair ? ['allowed_pairs' => array_values(SchedulingPolicy::FIXED_MEETING_PATTERNS)] : []),
                ...($format === 'consecutive' ? ['consecutive_rule' => $snapshot->consecutiveDayRulesFor((int) $section->id)[$course->id] ?? null] : []),
                'meetings' => array_map(static fn (array $meeting): array => [
                    'duration_slots' => intdiv($meeting['minutes'], SchedulingPolicy::SLOT_MINUTES),
                    'meeting_type' => $meeting['meeting_type'],
                    'modes' => $meeting['modes'],
                ], $plan),
            ], $tentative);
            [$options, $validationMessages] = $this->validateOptions($section, $course, $snapshot, $format, $delivery, $result['options']);
            if ($options !== []) {
                $recommendations[] = $options;

                continue;
            }

            $meeting = $result['missing_meeting'] ?? null;
            $component = $meeting === null ? null : $plan[$meeting]['meeting_type'];
            $message = match (true) {
                $validationMessages !== [] => $validationMessages[0],
                $component !== null => sprintf('No %s meeting fits its %d-minute requirement.', $component, $plan[$meeting]['minutes']),
                $meeting !== null => sprintf('No slot fits the %d-minute meeting.', $plan[$meeting]['minutes']),
                $format === 'split' => 'No day pair has the same free time and delivery on both days.',
                $format === 'hybrid_split' => 'No allowed day pair has the same free time for an on-site and an online meeting.',
                $format === 'consecutive' => 'No common time and room fit every day in the configured run.',
                default => 'The meetings fit individually, but no complete group fits the section, room, and meeting-day rules together.',
            };
            $details = array_values(array_intersect_key(self::BLOCKER_LABELS, array_flip($result['blocking_rules'] ?? [])));
            $requiredDay = $snapshot->forcedDaysByCourseId[$course->id] ?? null;
            if ($requiredDay !== null) {
                $details[] = "This course is required to meet on {$requiredDay}.";
            }
            $blockers[] = ['meeting_format' => $format, 'delivery_mode' => $delivery, 'message' => $message,
                'details' => array_slice(array_unique($details), 0, 4)];
        }

        // Give each feasible format and delivery a place before adding more options.
        $limit = max(self::MAX_OPTIONS, count($recommendations));
        $options = [];
        for ($rank = 0; $rank < self::MAX_OPTIONS; $rank++) {
            foreach ($recommendations as $formatOptions) {
                if (isset($formatOptions[$rank])) {
                    $options[] = $formatOptions[$rank];
                }
            }
        }

        return ['recommendations' => array_slice($options, 0, $limit), 'blockers' => $blockers];
    }

    private function validateOptions(Sections $section, Course $course, SchedulingSnapshot $snapshot, string $format, string $delivery, array $candidates): array
    {
        $validated = [];
        $messages = [];
        // Surface each viable day distribution before repeating one at another time.
        $groups = collect($candidates)->groupBy(function (array $candidate): string {
            $days = array_column($candidate['rows'], 'day');
            sort($days);

            return implode(':', $days);
        })->map(fn ($options) => $options->values()->all())->values()->all();
        while ($groups !== [] && count($validated) < self::MAX_OPTIONS) {
            $next = [];
            foreach ($groups as $group) {
                $candidate = array_shift($group);
                if ($group !== []) {
                    $next[] = $group;
                }
                $meetings = array_map(static fn (array $row): array => [
                    ...Arr::only($row, ['day', 'mode', 'room_id', 'meeting_type']),
                    'start_time' => substr($row['start_time'], 0, 5),
                    'end_time' => substr($row['end_time'], 0, 5),
                ], $candidate['rows']);
                try {
                    $this->amendments->validateProposal($section, $course, $meetings, $format);
                } catch (ScheduleConflictException $exception) {
                    $messages[] = $exception->violations()[0]['message'];

                    continue;
                } catch (HttpExceptionInterface $exception) {
                    if ($exception->getStatusCode() !== 422) {
                        throw $exception;
                    }
                    $messages[] = $exception->getMessage();

                    continue;
                }
                $validated[] = [
                    'meeting_format' => $format,
                    'delivery_mode' => $delivery,
                    'meetings' => array_map(static fn (array $meeting): array => [
                        ...$meeting,
                        'room_name' => $snapshot->roomsById[$meeting['room_id'] ?? 0]['room_code'] ?? null,
                    ], $meetings),
                ];
                if (count($validated) >= self::MAX_OPTIONS) {
                    break;
                }
            }
            $groups = $next;
        }

        return [$validated, $messages];
    }
}
