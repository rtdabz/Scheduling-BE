# Course teaching assignments by academic semester

Course delegations belong to an academic semester (`semesters.id`), including its
academic year. A new academic semester starts without delegations from other terms.
Returning to a previously selected academic year and semester restores its saved
course and section-level assignments, including any intentional removals. Selecting
the currently active semester leaves all assignments unchanged. Activation does not clear
schedule rows, instructor assignments, section returns, submissions, or history.

Course Assignment requires final VPAA approval of the active term's timetable in
the sender's scope. A term with no active sections, or with an active section
that has no meetings or still awaits approval, keeps the module locked. Returning
to a fully approved term restores access.

## Curriculum scope in Course Assignment

The original listing queried every active curriculum in the department, then filtered
`curriculum_course` by term and kept one placement per course ID. OLD and NEW can both
be active, and an imported course can have a different ID in each version even when
the course codes match. The listing therefore mixed versions and could show the wrong
year for a shared course. The write endpoints checked course IDs and teaching targets
without checking that the courses belonged to the same scheduling context.

Academic Scheduling assigns a curriculum to each section (`sections.curriculum_id`)
and records it on generated or manually plotted meetings (`schedules.curriculum_id`).
The section belongs to a program through `sections.program_id`. A curriculum belongs
to a program through `curriculum.program_id` or can be shared across the department.
Course Assignment resolves the curriculum links in the active semester and offering
program. A recorded meeting curriculum takes precedence, and legacy
meetings can use the section's link. For a legacy scope with neither link, use a
curriculum only when the term and program scope identify a single version. When
different cohorts use different curricula, the page offers a curriculum switcher and
lists one curriculum at a time, starting with the newest applicable version. Course
IDs and year levels come from that curriculum's
`curriculum_course` rows for the term. Incoming handoffs follow their offering context.

Teaching delegations retain their course-and-semester identity. The implementation
uses the existing schema.

- `CourseAssignmentCurricula.php` uses `forDepartments()` to resolve applicable
  curricula and `placements()` to read their courses by ID and term.
- `CourseTeachingAssignmentController.php` uses that scope in `index()` and
  `sectionAssignments()`. `validateCurriculum()` checks single, bulk, and returned
  section mutations before saving.
- `CourseTeachingAssignments.tsx` reloads the list when the curriculum or semester
  changes, clears the old selection, and sends the displayed curriculum ID with writes.

A read-only check against the configured XAMPP MariaDB database verified the CBA
lists for the active second semester of AY 2025–2026. Curriculum IDs `4` and `18`
each returned their 27 term courses with unique course IDs. The previous query
returned 30 courses because the active flag on curriculum `37` added three courses
outside the two curricula in use.

## Persistence and compatibility

`course_teaching_assignments` stores one row per `(course_id, semester_id)` and
the receiving department, receiving program, and source program. A missing row or
a null receiving department means no course-level delegation for that semester.
The existing three `courses.teaching_*` columns remain the active semester's
projection for current-workspace SQL and the existing API contract.

`Course::save` synchronizes explicit changes to those fields and the active
semester's row in one transaction. Do not update teaching fields through query
builder/bulk updates. Activation alone uses a bulk update to load the incoming
semester's projection, including archived courses, without rewriting mappings.
Delegation writes and activation take the same ordered semester locks. Assignment
requests from the UI include `expected_active_semester_id`; stale requests fail
with 409. No active semester means assignment mutations fail with 422.

Schedules resolve their course delegation using their own `semester_id`, both in
SQL scopes and serialized course relations. Historical semester-specific course
copies cannot be saved; saving an active view rechecks its semester under the same
lock as activation. Returned sections continue to use their own `section_teaching_*`
fields instead of the course-level assignment. Scheduling snapshots also read the
requested semester's assignment. Never resolve retained schedules against the
active projection.

Course Assignment blocks a change to the effective teaching college or program
when a class that follows the course-level assignment has a non-archived
instructor in the active semester. The same check applies when removing a
delegation. Saving the same target again is allowed. Returned sections follow
their own staffing and delegation rules.

Instructor assignment, clearing, returns, conflict reassignment, and completion
or reopening are scoped to the active semester. The scheduling and assignment
workspaces send the semester currently displayed. If activation changed it, the
write returns 409 and the workspace refreshes. Clients that omit the semester
still have every target checked against the active semester. Workload checks use
the same semester as the validated target.

New instructor selections require VPAA approval. A completed class must be
reopened before replacing its instructor. Completing or reopening a class
checks every linked meeting. Each meeting must have an active instructor before the
class can be marked done. Finalized classes must go through schedule
Reassignment before staffing can change. Clearing one existing assignment
releases its completion flag. Local timetable editors may clear a retained
instructor before approval. Cross-Department staffing requires the assignment
stage, and section-wide clear skips completed classes.

Reassign or clear the instructor's active-semester classes before deactivating
their instructor profile. If a linked user account becomes inactive, staffing
views flag its existing assignments for replacement. Account access can still
be revoked immediately.

Single and bulk instructor changes, section clear, completion and conflict
resolution use the same meeting groups. A saved split group takes precedence.
Older records group by semester, offering department, section and course, then
by saved pattern for regular meetings or by the legacy hybrid flag. Bulk changes
authorize and validate every linked meeting before committing.

Staffing writes share the schedule write lock. They take it before the semester
lock and keep it through commit. Authorization, completion, teaching load, and
occupancy checks read the current state while that lock is held. A section
return locks the affected rows before checking that they are unstaffed.

The instructor worklist exposes `instructor_assignment_returnable` for each
class. An explicit delegation to the receiving college or to another program in
the same college can be returned when every meeting is in the assignment stage
and nobody is assigned. Implicit cross-program teaching stays available for
staffing. A return rechecks the complete class before applying the change.

When the receiver chooses **Done Assigning**, the offering Program Head and
department office get a completion notice once every editable meeting in the
class is marked done. The notice uses the offering section's program and the
class's effective teaching assignment in that semester. This covers
same-college handoffs, shared courses and returned sections handed to a new
receiver. Staffing saves send progress updates. A repeated Done request for
completed work is quiet. Reopening allows a new notice on the next completion.

Archiving an instructor keeps the stored assignment references. In the active
workspace, a class with an archived instructor needs staffing. An editable
completed class reopens for replacement, and a delegated class can be returned
when none of its meetings has a non-archived instructor. Completion and
finalization require non-archived instructors for all affected meetings.
Restoring the profile reconnects only assignments that still reference it.
Historical schedule rows and saved history snapshots keep their recorded
instructor references. A replacement or return prevents the restore from
reattaching the old instructor to the current class.

Returned-section labels include the returning program from the latest recorded
`cross_department_sections_returned` event: the actor's event-time program, or
the section's explicit receiving program before a department-office return.
They do not use the section's home program, the actor's current program, or a
later course assignment. If that history identifies no program, the label keeps
the returning department only. This is a read-only API projection; no migration
or assignment-rule change is required.

When the receiving college/program returns the last section still covered by a
course-level delegation, the return transaction clears that semester's saved
teaching department, teaching program and source program. Course Assignment then
shows Unassigned. Partial returns, courses without scheduled sections, intentional
assignments saved after an earlier return, other semesters, and independent
section-level handoffs remain unchanged. A returned section stays detached and
uses Returned Sections for individual reassignment.
Migration `2026_11_26_140000_clear_fully_returned_course_teaching_assignments`
repairs already exhausted active-semester delegations with the same checks. Run
`php artisan migrate --force` when deploying this change.

Assignment notifications now carry the academic semester ID. Assigning the same
target in a different semester is a new assignment; repeating an unchanged
assignment within one semester remains quiet.

## Migration and rollout

Run `php artisan migrate --force` with the backend deployment before accepting
requests using this code. Pause assignment and activation writes while deploying
the migration and backend together. The migration preserves the active workspace's current
delegations. For inactive semesters with recorded activation/end/archive evidence
and existing non-detached classes, it freezes the effective pre-upgrade delegation
as `is_legacy_snapshot = true`. Future draft classes alone are not evidence of a
previously active semester and do not inherit delegations.

These snapshots preserve the available pre-upgrade interpretation; they cannot
reconstruct the original historical decisions. Existing carryover already present
in the active semester cannot be distinguished reliably from an intentional
assignment and remains available for normal removal/reassignment. The migration
does not create copies for every empty saved semester or invent assignments for
historical periods without reliable activation evidence.

## Verification

`CourseTeachingSemesterTest` covers fresh semesters, separate academic years,
restored assignments and removals, unchanged repeat activation, first/second/Summer
and new-year transitions, semester-specific notifications, stale/no-active writes,
transaction rollback, historical JSON and scheduling snapshots, section override
precedence, and migration behavior for future drafts versus used periods.

Validated on 2026-11-23: 347 focused backend tests (2,756 assertions), 51 frontend
tests, TypeScript, production build, scoped frontend lint, and formatting of new
PHP files passed. The focused backend run excludes the existing user-payload and
live-notification signal assertions that also fail with the original implementations.
The unrelated SessionInterpretation assertion likewise fails with the original
implementation. A full-suite attempt reached the CSP solver's 512 MB memory limit;
the entire backend suite is therefore not reported as passing. Migration and
regression tests used isolated SQLite; no production migration was executed.
