# WICARS System Screenshot Documentation

Captured on 7 December 2026. This collection contains 118 screenshots of the running Web-Based Intelligent Conflict Detection and Recommendation System for Academic Scheduling (WICARS).

## Modules and roles

| Role | Module coverage | Screenshots |
| --- | --- | ---: |
| [Public access](#public-access) | Landing page, sign-in, and password reset request form | 3 |
| [VPAA](#vpaa) | Dashboard, user accounts, departments and programs, facilities, designations, instructors, curriculum, schedule approval, Master Calendar, reports, Activity Log, Schedule History, and Settings | 46 |
| [Dean](#dean) | Dashboard, department, facilities, instructors, academic records, schedule review, and reports | 17 |
| [Program Head](#program-head) | Dashboard, department and curriculum, courses, instructors, schedule builder, section timetables, room requests, cross-department worklists, reports, and Schedule History | 20 |
| [Secretary](#secretary) | Dashboard, office resources, Program Rooms, curriculum import, courses and sections, schedule generation setup, manual plotting, conflict detection and recommendations, submission readiness, room requests, cross-department worklists, and reports | 32 |

## Capture method

- Playwright used the installed Chrome browser at a consistent 1600 × 1000 desktop viewport. Each role used a separate authenticated browser session.
- The frontend and Laravel API ran locally against a disposable SQLite copy of an existing synthetic QA fixture. The isolated setup supplied a Program Head, representative curriculum and meetings, a room conflict, and review and room-request examples. The frontend build used the workspace landing-page setting enabled during the run.
- The screenshots show real application responses. Schedule, administrative, and generator draft writes were blocked during capture. Normal sign-in auditing and temporary PDF previews used the isolated environment. No application source or production records were changed by this work.
- Review and submission screens show existing synthetic workflow states. No schedule was approved, submitted, returned, recalled, finalized, or modified through the application.
- WICARS generated four printable documents. Their screenshots show the first page in Chrome. The Department Schedule, Room Utilization, and Master Calendar documents each contained three pages, and Teaching Load contained one.
- Verification checked each PNG's dimensions and index link, reviewed the screenshot collection visually, and rendered all ten pages of the four printable documents.

## Core workflows

- Review the Secretary's section timetable, Manual Plotting form, and department readiness checklist. [Manual Plotting](secretary/schedule-management/manual-plotting-session-form.png) · [Readiness checklist](secretary/schedule-management/department-submission-readiness.png)
- See the overlapping Informatics classes and three ranked move recommendations from the conflict engine. [Conflict and recommendations](secretary/schedule-management/conflict-detection-and-recommendations.png)
- Follow the generator from Configuration through Setup Courses and Review & Generate. Blocking draft autosave can appear as a save or connection indicator. [Configuration](secretary/schedule-management/generator-stage-1-configuration.png) · [Setup Courses](secretary/schedule-management/generator-stage-2-course-setup.png) · [Review & Generate](secretary/schedule-management/generator-stage-3-review.png)
- Trace the handoff from the Program Head's submission dialog to the Dean's approval confirmation and the VPAA's review. The VPAA table shows the unresolved room conflict that blocks approval. [Submission dialog](program-head/schedule-management/submission-confirmation.png) · [Dean confirmation](dean/approvals/approval-confirmation.png) · [VPAA review](vpaa/approvals/submission-course-table.png)
- Compare reports with the generated printable documents. [Department Schedule](vpaa/reports/department-schedule-printable-pdf.png) · [Teaching Load](vpaa/reports/teaching-load-full-page.png) · [Room Utilization](vpaa/reports/room-utilization-first-page.png) · [Master Calendar](vpaa/calendar/master-calendar-printable-pdf.png)

## Inaccessible or untested functionality

| Area | Gap and reason |
| --- | --- |
| Account workflows | Google sign-in, password reset email delivery, account invitations, and recovery credentials were outside the capture actions. The Director role exists in the application and was outside the four requested role sessions. |
| Curriculum and data administration | Forms and configuration screens were documented where available. File import validation and commit, account or catalog saves, archive restore, semester activation, and changes to the signatories or operating hours were not exercised. |
| Automatic schedule generation | The fourth stage and successful, partial, failed, retried, or cancelled generation results are missing. Starting a generation run would create a job and run record. |
| Scheduling and review decisions | No write was performed to demonstrate a saved timetable, applied conflict fix, completed instructor assignment, room transfer, submission, approval, return, recall, or finalization. |
| Cross-department assignments | Course Assignment was locked under the captured scheduling state. The instructor worklist had no actionable delegated classes in the fixture. |
| Room workflows | Existing requests and occupancy were viewable. Request approval, rejection, cancellation, and room-reassignment decisions were not exercised. |
| History and reports | Historical schedule reuse and export variants were not exercised. The Master Calendar printable class schedule is included. |

### Missing screenshots

- VPAA approval confirmation. An unresolved room conflict disabled approval on the available review package.
- Schedule Summary and generation outcomes. The capture ended at Review & Generate before a job could be queued.
- Course Assignment in its unlocked state and a populated Cross-Department assignment worklist. The fixture did not meet their workflow prerequisites.
- Room reassignment review with an actionable case. The captured room workflow shows inventory, occupancy, and a pending room loan.

## Screenshot index

Each link opens the original PNG.

### Public access

| Module | Screenshot | What it shows |
| --- | --- | --- |
| Access | [forgot-password-form.png](public/access/forgot-password-form.png) | Password reset request form opened without sending a reset email. |
| Access | [landing-page.png](public/access/landing-page.png) | Public WICARS overview and the sign-in entry point. |
| Access | [sign-in.png](public/access/sign-in.png) | Password and Google sign-in entry points, with blank fields. |

### VPAA

| Module | Screenshot | What it shows |
| --- | --- | --- |
| Activity Log | [login-history.png](vpaa/activity-log/login-history.png) | Authentication history with role and status filters. |
| Activity Log | [login-locations.png](vpaa/activity-log/login-locations.png) | Login map and location filters. |
| Activity Log | [system-events.png](vpaa/activity-log/system-events.png) | Scheduling and account audit activity with filters. |
| Approvals | [pending-approval-queue.png](vpaa/approvals/pending-approval-queue.png) | VPAA pending approval queue and review actions. |
| Approvals | [return-for-revision-form.png](vpaa/approvals/return-for-revision-form.png) | Return-for-revision form opened without entering or sending a decision. |
| Approvals | [submission-course-table.png](vpaa/approvals/submission-course-table.png) | Read-only review table showing courses, rooms, meeting times and the submitted scope. |
| Approvals | [submission-review-details.png](vpaa/approvals/submission-review-details.png) | Printable schedule package inside the VPAA review modal. Approve is disabled in this captured state. |
| Calendar | [master-calendar-printable-pdf.png](vpaa/calendar/master-calendar-printable-pdf.png) | Class schedule document generated from the published Master Calendar. |
| Calendar | [master-calendar.png](vpaa/calendar/master-calendar.png) | Institutional published timetable with term, department and row filters. |
| Curriculum | [archived-courses.png](vpaa/curriculum/archived-courses.png) | Courses archive and search controls. |
| Curriculum | [curriculum-directory.png](vpaa/curriculum/curriculum-directory.png) | Institution-wide curriculum catalog with lifecycle and archive controls. |
| Dashboard | [role-overview.png](vpaa/dashboard/role-overview.png) | Institutional dashboard with scheduling status and shortcuts. |
| Departments | [add-department-form.png](vpaa/departments/add-department-form.png) | Department creation form opened without saving. |
| Departments | [archived-departments.png](vpaa/departments/archived-departments.png) | Archive for department and program records. |
| Departments | [department-directory.png](vpaa/departments/department-directory.png) | Institutional department management and program overview. |
| Designations | [add-designation-form.png](vpaa/designations/add-designation-form.png) | Designation name and related settings before saving. |
| Designations | [archived-designations.png](vpaa/designations/archived-designations.png) | Archive for instructor designations. |
| Designations | [designation-directory.png](vpaa/designations/designation-directory.png) | Instructor designation management and archived access. |
| Facilities | [add-building-form.png](vpaa/facilities/add-building-form.png) | Building creation dialog. |
| Facilities | [add-room-form.png](vpaa/facilities/add-room-form.png) | Room creation form for an existing building. |
| Facilities | [archived-facilities.png](vpaa/facilities/archived-facilities.png) | Archive for buildings and rooms. |
| Facilities | [building-room-list.png](vpaa/facilities/building-room-list.png) | Rooms within Synthetic Hall. |
| Facilities | [buildings-and-rooms.png](vpaa/facilities/buildings-and-rooms.png) | Buildings and rooms management. |
| Instructors | [add-instructor-form.png](vpaa/instructors/add-instructor-form.png) | Instructor profile and employment form. |
| Instructors | [archived-instructors.png](vpaa/instructors/archived-instructors.png) | Archive for instructor profiles. |
| Instructors | [instructor-details.png](vpaa/instructors/instructor-details.png) | Instructor profile, availability and workload controls. |
| Instructors | [instructor-directory.png](vpaa/instructors/instructor-directory.png) | Institutional instructor roster and department or status filters. |
| Reports | [department-schedule-preview.png](vpaa/reports/department-schedule-preview.png) | Department Schedule report with scoped synthetic figures and export controls. |
| Reports | [department-schedule-printable-pdf.png](vpaa/reports/department-schedule-printable-pdf.png) | Department Schedule document generated by WICARS and opened in Chrome’s PDF viewer. |
| Reports | [report-directory.png](vpaa/reports/report-directory.png) | Institutional report directory with three report families. |
| Reports | [room-utilization-first-page.png](vpaa/reports/room-utilization-first-page.png) | Entire first page of the three-page app-generated room utilization report. |
| Reports | [room-utilization-preview.png](vpaa/reports/room-utilization-preview.png) | Room Utilization report with scoped synthetic figures and export controls. |
| Reports | [room-utilization-printable-pdf.png](vpaa/reports/room-utilization-printable-pdf.png) | Room Utilization document generated by WICARS and opened in Chrome’s PDF viewer. |
| Reports | [teaching-load-full-page.png](vpaa/reports/teaching-load-full-page.png) | Full-page view of the app-generated one-page faculty teaching load form. |
| Reports | [teaching-load-preview.png](vpaa/reports/teaching-load-preview.png) | Teaching Load report with scoped synthetic figures and export controls. |
| Reports | [teaching-load-printable-pdf.png](vpaa/reports/teaching-load-printable-pdf.png) | Teaching Load document generated by WICARS and opened in Chrome’s PDF viewer. |
| Schedule History | [final-approval-history.png](vpaa/schedule-history/final-approval-history.png) | Final approval history and recorded schedules. |
| Schedule History | [history-record-details.png](vpaa/schedule-history/history-record-details.png) | Recorded historical class schedule rendered in the Schedule History preview. |
| Schedule History | [semester-snapshots.png](vpaa/schedule-history/semester-snapshots.png) | Semester snapshots and historical period filters. |
| Settings | [academic-semesters.png](vpaa/settings/academic-semesters.png) | Academic semester settings and the active period. |
| Settings | [document-signatories.png](vpaa/settings/document-signatories.png) | Institutional President details and document signature preview. |
| Settings | [operating-hours.png](vpaa/settings/operating-hours.png) | Operating hours, field class limit, and daily scheduling window preview. |
| Settings | [semester-activation-history.png](vpaa/settings/semester-activation-history.png) | Semester activation history and date or activity filters where available. |
| Users | [account-directory.png](vpaa/users/account-directory.png) | Account roster with visible roles, activation states, and search. |
| Users | [add-user-form.png](vpaa/users/add-user-form.png) | Create-user form, including role and account identity fields. |
| Users | [archived-accounts.png](vpaa/users/archived-accounts.png) | Archive controls and archived account list. |

### Dean

| Module | Screenshot | What it shows |
| --- | --- | --- |
| Approvals | [approval-confirmation.png](dean/approvals/approval-confirmation.png) | Approval confirmation left unconfirmed. |
| Approvals | [approved-queue.png](dean/approvals/approved-queue.png) | Dean queue of existing approved packages. |
| Approvals | [pending-approval-queue.png](dean/approvals/pending-approval-queue.png) | Dean review queue with a prepared synthetic submission. |
| Approvals | [recalled-queue.png](dean/approvals/recalled-queue.png) | Dean queue of existing recalled packages. |
| Approvals | [rejected-queue.png](dean/approvals/rejected-queue.png) | Dean rejected queue with the selected filter. |
| Approvals | [submission-course-table.png](dean/approvals/submission-course-table.png) | Read-only review table showing courses, rooms, meeting times and the submitted scope. |
| Approvals | [submission-review-details.png](dean/approvals/submission-review-details.png) | Existing submitted schedule package with preview and available review controls. |
| Courses | [course-directory.png](dean/courses/course-directory.png) | Department courses and filters. |
| Curriculum | [curriculum-directory.png](dean/curriculum/curriculum-directory.png) | Department curriculum catalog. |
| Dashboard | [role-overview.png](dean/dashboard/role-overview.png) | Department dashboard with submission and scheduling progress. |
| Department | [department-overview.png](dean/department/department-overview.png) | Department and program access from the Dean role. |
| Facilities | [room-directory.png](dean/facilities/room-directory.png) | Department buildings and room inventory. |
| Instructors | [instructor-directory.png](dean/instructors/instructor-directory.png) | Department instructor directory. |
| Reports | [report-directory.png](dean/reports/report-directory.png) | Department-scoped report directory. |
| Schedule History | [final-approval-history.png](dean/schedule-history/final-approval-history.png) | Department’s existing final approvals and read-only action links. |
| Schedules | [department-schedules.png](dean/schedules/department-schedules.png) | Weekly timetable and list or Gantt controls. |
| Sections | [section-directory.png](dean/sections/section-directory.png) | Department sections and year-level filters. |

### Program Head

| Module | Screenshot | What it shows |
| --- | --- | --- |
| Courses | [course-directory.png](program-head/courses/course-directory.png) | Program course catalog. |
| Cross Department | [course-assignment-access.png](program-head/cross-department/course-assignment-access.png) | Course Assignment entry and current workflow access state. |
| Cross Department | [instructor-assignments.png](program-head/cross-department/instructor-assignments.png) | Cross-department instructor assignment worklist. |
| Curriculum | [curriculum-directory.png](program-head/curriculum/curriculum-directory.png) | Program curriculum catalog. |
| Curriculum | [curriculum-import.png](program-head/curriculum/curriculum-import.png) | Curriculum import entry and classification settings, when available to the program. |
| Curriculum | [science-curriculum-detail.png](program-head/curriculum/science-curriculum-detail.png) | Program curriculum course placement by term. |
| Dashboard | [role-overview.png](program-head/dashboard/role-overview.png) | Program Head dashboard scoped to Synthetic Science. |
| Department | [department-overview.png](program-head/department/department-overview.png) | Department view in the Program Head role. |
| Facilities | [room-directory.png](program-head/facilities/room-directory.png) | Department facilities available to the Program Head. |
| Instructors | [instructor-directory.png](program-head/instructors/instructor-directory.png) | Instructor directory in the Program Head role. |
| Reports | [report-directory.png](program-head/reports/report-directory.png) | Report directory as a Program Head. |
| Room Requests | [room-request-directory.png](program-head/room-requests/room-request-directory.png) | Room request and room browsing views in the Program Head role. |
| Schedule History | [final-approval-history.png](program-head/schedule-history/final-approval-history.png) | Program schedule approval history. |
| Schedule Management | [assign-instructors-form.png](program-head/schedule-management/assign-instructors-form.png) | Instructor assignment worklist opened for a section already in the assignment stage. |
| Schedule Management | [owned-program-timetable.png](program-head/schedule-management/owned-program-timetable.png) | Editable timetable for the Program Head’s own program. |
| Schedule Management | [schedule-builder.png](program-head/schedule-management/schedule-builder.png) | Program-scoped schedule management and manual plotting workspace. |
| Schedule Management | [submission-confirmation.png](program-head/schedule-management/submission-confirmation.png) | Submit to Dean confirmation before sending any schedule. |
| Schedules | [program-schedules.png](program-head/schedules/program-schedules.png) | Program schedule tracking and submission status. |
| Schedules | [section-timetables.png](program-head/schedules/section-timetables.png) | Program section timetables. |
| Sections | [section-directory.png](program-head/sections/section-directory.png) | Sections scoped to the Program Head’s Science program. |

### Secretary

| Module | Screenshot | What it shows |
| --- | --- | --- |
| Courses | [course-directory.png](secretary/courses/course-directory.png) | Department catalog with course details and management actions. |
| Cross Department | [course-assignment-access.png](secretary/cross-department/course-assignment-access.png) | Course Assignment entry and current workflow access state. |
| Cross Department | [instructor-assignments.png](secretary/cross-department/instructor-assignments.png) | Cross-department instructor assignment worklist. |
| Curriculum | [archived-curricula.png](secretary/curriculum/archived-curricula.png) | Curriculum archive available to the department office. |
| Curriculum | [curriculum-directory.png](secretary/curriculum/curriculum-directory.png) | Curriculum cards and management options. |
| Curriculum | [curriculum-import.png](secretary/curriculum/curriculum-import.png) | Classification rules and calculation settings at the start of curriculum import. |
| Curriculum | [informatics-curriculum-detail.png](secretary/curriculum/informatics-curriculum-detail.png) | Informatics course placement and units by year and term. |
| Dashboard | [role-overview.png](secretary/dashboard/role-overview.png) | Department office dashboard with schedule preparation and submission progress. |
| Department | [department-overview.png](secretary/department/department-overview.png) | Office view of the department and its programs. |
| Facilities | [program-room-assignment.png](secretary/facilities/program-room-assignment.png) | Program Rooms matrix for department rooms and program allocations. |
| Facilities | [room-directory.png](secretary/facilities/room-directory.png) | Room directory in the department office. |
| Instructors | [instructor-directory.png](secretary/instructors/instructor-directory.png) | Office instructor roster and available details. |
| Reports | [report-directory.png](secretary/reports/report-directory.png) | Department reports as a Secretary. |
| Room Requests | [lending-room-availability.png](secretary/room-requests/lending-room-availability.png) | Room borrowing calendar for a room in the synthetic lending department. |
| Room Requests | [pending-room-loan.png](secretary/room-requests/pending-room-loan.png) | Pending outgoing synthetic loan request in the Room Requests dialog. |
| Room Requests | [room-request-directory.png](secretary/room-requests/room-request-directory.png) | Department room request module with existing requests. |
| Schedule History | [final-approval-history.png](secretary/schedule-history/final-approval-history.png) | Department office history of approved schedules. |
| Schedule Management | [conflict-detection-and-recommendations.png](secretary/schedule-management/conflict-detection-and-recommendations.png) | Real room double-booking between INF 1A and INF 1B, with three ranked time-slot recommendations. |
| Schedule Management | [conflict-on-timetable.png](secretary/schedule-management/conflict-on-timetable.png) | Two scheduled lectures overlap in the same room. The selected class carries the conflict indicator. |
| Schedule Management | [department-submission-readiness.png](secretary/schedule-management/department-submission-readiness.png) | Department readiness checklist with plotted, incomplete and existing review states. |
| Schedule Management | [generator-stage-1-configuration.png](secretary/schedule-management/generator-stage-1-configuration.png) | Initial schedule generator configuration and selected-section scope. |
| Schedule Management | [generator-stage-2-course-setup.png](secretary/schedule-management/generator-stage-2-course-setup.png) | Course meeting configuration in the generation wizard. |
| Schedule Management | [generator-stage-3-review.png](secretary/schedule-management/generator-stage-3-review.png) | Review & Generate stage before queuing a run. |
| Schedule Management | [manual-placement-alternatives.png](secretary/schedule-management/manual-placement-alternatives.png) | Read-only check for alternative session patterns. The app returned no additional option for this meeting. |
| Schedule Management | [manual-plotting-session-form.png](secretary/schedule-management/manual-plotting-session-form.png) | Unsaved lecture placement form showing session, timing, delivery mode and room. |
| Schedule Management | [recall-confirmation.png](secretary/schedule-management/recall-confirmation.png) | Review the list of sections available for recall without recalling a submission. |
| Schedule Management | [schedule-builder.png](secretary/schedule-management/schedule-builder.png) | Department schedule builder and manual plotting. |
| Schedule Management | [selected-section-timetable.png](secretary/schedule-management/selected-section-timetable.png) | Selected Informatics section in the editing workspace, showing the timetable and course bank. |
| Schedules | [department-schedules.png](secretary/schedules/department-schedules.png) | Department timetable and schedule filters. |
| Schedules | [section-timetables.png](secretary/schedules/section-timetables.png) | Department section timetables. |
| Sections | [add-sections-form.png](secretary/sections/add-sections-form.png) | Section creation form with year, program, and curriculum fields. |
| Sections | [section-directory.png](secretary/sections/section-directory.png) | Department sections and academic filters. |
