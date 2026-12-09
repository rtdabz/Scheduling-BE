# Schedule Quality Optimization

## Previous generation flow

1. `RuleEngine` and scheduling policy define hard constraints.
2. `CspSolver` searches for valid schedules and applies internal search heuristics.
3. Callers generally accepted the first ranked CSP result.
4. The selected result was validated again by `RuleEngine` before persistence.

## Current generation flow

1. `RuleEngine` and scheduling policy continue to define hard constraints.
2. `CspSolver` produces a pool of valid, diverse candidates.
3. `ScheduleQualityEvaluator` scores each complete candidate and ranks them by
   descending quality score. Callers invoke `ScheduleQualityEvaluator::rank`
   directly; the former `ScheduleCandidateOptimizer` wrapper was removed once
   generation stopped routing through it.
4. Only the highest-quality candidate is selected; final Rule Engine validation remains unchanged.

The evaluator does not generate meetings, assign rooms, or relax constraints. A candidate must first be valid according to the existing CSP and Rule Engine behavior.

## Existing plotted courses

Year-level generation fills gaps in the active academic year and semester. It resolves active courses from each selected section's curriculum, year level, and term. A persisted meeting for that course in the same section and curriculum excludes the course for that section. Older meetings without a curriculum ID count against their section's current curriculum. A single persisted meeting is enough to protect the course, including an incomplete split or integrated class.

The Review & Generate step shows sections evaluated, sections with plotted courses, eligible sections, excluded courses, and courses still needing a schedule. Course counts are per section. A partially plotted section can appear in both section counts. The **Already plotted courses** panel lists the plotted courses for each section that has them. Approval locks apply to their own sections, so other editable sections can proceed in the same run.

### Fix priorities

| Priority | Finding | Change |
| --- | --- | --- |
| P0 | The generator's replacement save could delete plotted meetings and release instructor assignments, including on partial results. | Use create-only saves and recheck plotted courses under the existing semester write lock. Reject stale drafts atomically. The previous wizard's explicit replacement payload returns HTTP 409. |
| P1 | A whole-year eligibility check treated every section as one unit, and replacement-oriented snapshots ignored some existing occupancy. | Resolve eligibility for each selected course and section before preflight. Recheck queued work before solving and keep existing meetings in feasibility, solver, draft review, and final conflict checks. |
| P2 | The review showed configuration without identifying the courses that would be skipped. | Fetch the scope before Generate and display it by section. Use the reviewed scope token to detect changes between review and queueing. |

### Regression scenarios

| Scenario | Expected result |
| --- | --- |
| All selected courses are plotted | Return an empty result without queueing a job. Existing draft and returned meetings are preserved. |
| Fully plotted, partially plotted, and empty sections in one year level | Generate only the missing courses in each eligible section. Keep existing room and section bookings in conflict checks. |
| A submitted section sits beside an unscheduled section | Respect the approval lock and generate the missing course for the editable section. |
| A course was plotted after review, queueing, or generation | A changed scope requires review, the worker skips newly plotted pairs, and a stale save receives HTTP 409 with no partial write. |
| The same course appears in another curriculum or academic year | Only the active term and matching curriculum count toward plotted-course exclusion. Meetings in the active term still occupy their scheduled resources. |

## Quality score

The final score is higher-is-better and is the sum of five component scores:

```
resource usage
+ weekday utilization
+ fair distribution
+ schedule compactness
+ configuration compliance
```

Each component begins at 250,000 points. Measured penalties are deducted from the relevant component. The API also returns `penalty_score`, `quality_breakdown`, and the individual penalty values in `score_breakdown` for diagnostics.

### Resource usage

- Penalizes unnecessary online conversion relative to department room-capacity targets.
- Penalizes eligible online meetings when physical rooms are unused.
- Prefers laboratory meetings in laboratory rooms.
- Rewards efficient distribution and consecutive use of physical rooms.

### Weekday utilization

- Prefers Monday-Friday candidates over otherwise equivalent Saturday candidates.
- Penalizes part-time subjects placed outside their configured evening or weekend windows when a friendlier valid candidate exists.
- Penalizes optional Saturday and Sunday meetings, but exempts forced-day and anchored placements.
- Penalizes late weekday starts when an earlier valid candidate exists.
- Penalizes migration to weekends or online delivery while capacity-based weekday physical targets remain unmet.

### Fair distribution

- Compares each section's physical-meeting rate instead of raw meeting counts.
- Penalizes F2F percentage spread and variance across all generated sections.
- Penalizes an early generated section when its F2F rate is materially higher than the average rate of later sections.
- Compares laboratory access rates separately.
- Penalizes deviations from capacity-based physical and online targets.
- Penalizes one section receiving a dominant share of physical meetings.
- Compares physical access rates between year levels when a candidate contains multiple year levels.

Capacity-based online targets are treated as an expected scarcity allocation. Online meetings are penalized as unnecessary only when a section exceeds its target, preventing an early section from taking every physical opportunity merely because all online meetings previously carried a penalty.

### Schedule compactness

- Groups meetings by section and day.
- Adds a penalty for every positive idle gap.
- Adds a larger penalty as the gap grows in 30-minute slots.
- Penalizes using more teaching days than the section needs under the existing daily class limit.

### Configuration compliance

- Checks lecture/laboratory split selections per section.
- Checks GEC split patterns per section.
- Checks course delivery-mode preferences.
- Checks anchored schedule preferences when present.

Instructor availability and faculty assignment are intentionally excluded from every quality component.
Part-time subject rules are generation-only soft preferences. Selected weekend days qualify at any time, selected weekdays qualify at or after the configured start time, and placements outside those windows remain valid. They do not alter or override the strict Force Course Day constraint.

## Candidate comparison

Before optimization, an internally first-ranked valid CSP candidate could be accepted even when another valid candidate used weekdays earlier, had fewer section gaps, or clustered the same meetings into fewer days.

After optimization, all returned valid candidates are compared. For equivalent valid schedules, the evaluator selects the candidate with fewer optional Saturday meetings, earlier weekday starts, fewer idle gaps, and less day spreading. When weekday or compact placement is impossible because of a hard constraint, the valid Saturday or gapped candidate remains eligible and can still be selected.

## Request-time bounds

- CSP keeps a bounded pool of valid alternatives for the evaluator instead of generating up to 100 raw schedules per section.
- Year-level generation compares at most two section-order candidates and uses a 52-second request budget, leaving headroom under PHP's 60-second execution limit.
- Compactness penalties are precomputed once per domain candidate before sorting; comparator calls no longer recalculate the same nested gap analysis.
- These bounds change exploration cost only. Room, laboratory, field, forced-day, conflict, split, and delivery-mode constraints remain unchanged.
