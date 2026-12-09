<?php

use App\Http\Controllers\Academic\CoursesController;
use App\Http\Controllers\Academic\CurriculumController;
use App\Http\Controllers\Academic\CurriculumImportController;
use App\Http\Controllers\Academic\DepartmentLogoController;
use App\Http\Controllers\Academic\DepartmentsController;
use App\Http\Controllers\Academic\DesignationController;
use App\Http\Controllers\Academic\ProgramController;
use App\Http\Controllers\Academic\SectionsController;
use App\Http\Controllers\Academic\SemesterController;
use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\ArchiveController;
use App\Http\Controllers\Admin\InstitutionSettingsController;
use App\Http\Controllers\Admin\LoginActivityController;
use App\Http\Controllers\Admin\RealtimeConfigController;
use App\Http\Controllers\Admin\SystemNotificationController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\ProfileController;
use App\Http\Controllers\Auth\VpaaAccountSecurityController;
use App\Http\Controllers\Faculty\CourseTeachingAssignmentController;
use App\Http\Controllers\Faculty\FacultyAvailabilityController;
use App\Http\Controllers\Faculty\FacultyController;
use App\Http\Controllers\Faculty\InstructorAssignmentController;
use App\Http\Controllers\Faculty\InstructorAssignmentDraftController;
use App\Http\Controllers\Reports\PdfPreviewController;
use App\Http\Controllers\Reports\ReportsController;
use App\Http\Controllers\Reports\VpaaDashboardController;
use App\Http\Controllers\Rooms\ProgramRoomController;
use App\Http\Controllers\Rooms\RoomRecoveryController;
use App\Http\Controllers\Rooms\RoomRequestController;
use App\Http\Controllers\Rooms\RoomsController;
use App\Http\Controllers\Scheduling\DepartmentScheduleController;
use App\Http\Controllers\Scheduling\InitialDataController;
use App\Http\Controllers\Scheduling\ScheduleAmendmentController;
use App\Http\Controllers\Scheduling\ScheduleModificationController;
use App\Http\Controllers\Scheduling\ScheduleConflictController;
use App\Http\Controllers\Scheduling\ScheduleController;
use App\Http\Controllers\Scheduling\ScheduleHistoryController;
use App\Http\Controllers\Scheduling\ScheduleGenerationDraftController;
use App\Http\Controllers\Scheduling\ScheduleRecommendationController;
use App\Http\Controllers\Scheduling\ScheduleResetController;
use App\Http\Controllers\Scheduling\ScheduleSplitController;
use App\Http\Controllers\Scheduling\SchedulingSettingsController;
use App\Http\Controllers\Scheduling\TimeslotController;
use App\Http\Controllers\SystemReleaseController;
use App\Http\Middleware\ResolvePdfPreview;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1');
Route::get('/auth/google/redirect', [AuthController::class, 'googleRedirect'])->middleware('throttle:20,1');
Route::get('/auth/google/callback', [AuthController::class, 'googleCallback'])->middleware('throttle:20,1');
Route::post('/auth/google/exchange', [AuthController::class, 'googleExchange'])->middleware('throttle:20,1');

// Public: <img> tags cannot send the bearer token. See DepartmentLogoController.
Route::get('/departments/{id}/logo', DepartmentLogoController::class)
    ->whereNumber('id')
    ->name('departments.logo')
    ->middleware('throttle:600,1');

Route::get('/pdf-previews/{preview}/{filename}', [PdfPreviewController::class, 'show'])
    ->whereUuid('preview')
    ->name('pdf-previews.show')
    ->middleware([ResolvePdfPreview::class, 'auth:sanctum', 'active', 'capability:schedule.view', 'throttle:60,1']);

Route::middleware(['auth:sanctum', 'active'])->group(function () {

    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::get('/profile', [ProfileController::class, 'show']);
    Route::patch('/profile', [ProfileController::class, 'update'])->middleware('throttle:20,1');
    Route::get('/name-options', [ProfileController::class, 'nameOptions']);
    Route::get('/initial-data', InitialDataController::class);
    Route::get('/institution-settings', [InstitutionSettingsController::class, 'show']);
    Route::get('/notifications', [SystemNotificationController::class, 'index']);
    Route::patch('/notifications/read-all', [SystemNotificationController::class, 'markAllAsRead']);
    Route::patch('/notifications/{notification}/read', [SystemNotificationController::class, 'markAsRead']);
    Route::get('/realtime-config', RealtimeConfigController::class);

    Route::get('/system-releases/pending', [SystemReleaseController::class, 'pending']);
    Route::put('/system-releases/{release}/acknowledgment', [SystemReleaseController::class, 'acknowledge'])->whereNumber('release');

    Route::middleware('role:vpaa')->group(function () {
        // Self-service security for the seeded VPAA account (recovery Gmail + password change).
        Route::post('/account/recovery-email', [VpaaAccountSecurityController::class, 'requestEmailVerification'])->middleware('throttle:5,1');
        Route::post('/account/recovery-email/verify', [VpaaAccountSecurityController::class, 'confirmEmailVerification'])->middleware('throttle:10,1');
        Route::put('/account/password', [VpaaAccountSecurityController::class, 'changePassword'])->middleware('throttle:5,1');

        Route::get('/activity-log', [ActivityLogController::class, 'index']);
        Route::get('/activity-log/login-locations', [LoginActivityController::class, 'locations'])->middleware('throttle:60,1');
        Route::get('/activity-log/login-history', [LoginActivityController::class, 'history'])->middleware('throttle:60,1');
        Route::get('/activity-log/logins/{id}', [LoginActivityController::class, 'show'])->whereNumber('id')->middleware('throttle:60,1');
        Route::get('/vpaa/dashboard-insights', VpaaDashboardController::class);
        Route::get('/user', [UserController::class, 'index']);
        Route::get('/user/linkable-faculty', [UserController::class, 'linkableFaculty']);
        Route::get('/user/instructor-defaults', [UserController::class, 'instructorDefaults']);
        Route::post('/user', [UserController::class, 'store']);
        Route::put('/user/{user}', [UserController::class, 'update']);
        Route::patch('/user/{user}/status', [UserController::class, 'status']);
        Route::put('/user/{user}/password', [UserController::class, 'changePassword'])->middleware('throttle:20,1');
        Route::delete('/user/{user}', [UserController::class, 'destroy']);
        Route::delete('/user/{user}/google-link', [UserController::class, 'unlinkGoogle']);
        Route::post('/user/{user}/invitation', [UserController::class, 'resendInvitation']);

        Route::get('/archives', [ArchiveController::class, 'index']);
        Route::get('/archives/{type}/{id}', [ArchiveController::class, 'show'])
            ->whereNumber('id');
        Route::post('/archives/{type}/{id}/restore', [ArchiveController::class, 'restore'])
            ->whereNumber('id');

        Route::apiResource('departments', DepartmentsController::class)->except(['index', 'show']);
        Route::apiResource('semesters', SemesterController::class)->except(['index', 'show']);
        Route::patch('/institution-settings', [InstitutionSettingsController::class, 'update']);
        Route::patch('semesters/{id}/activate', [SemesterController::class, 'activate']);
        Route::get('semesters/{id}/activation-preview', [SemesterController::class, 'activationPreview'])->whereNumber('id');
        Route::get('semesters/activation-history', [SemesterController::class, 'activationHistory']);
        Route::apiResource('programs', ProgramController::class)->only(['store', 'update', 'destroy']);
    });

    Route::middleware('capability:schedule.view')->get('/schedule-history', [ScheduleHistoryController::class, 'index']);
    Route::middleware('capability:schedule.view')->get('/schedule-history/{version}', [ScheduleHistoryController::class, 'show'])->whereNumber('version');
    Route::middleware(['capability:schedule.view', 'throttle:30,1'])->get('/schedule-history/{version}/export', [ScheduleHistoryController::class, 'export'])->whereNumber('version');
    Route::middleware(['capability:schedule.create', 'throttle:10,1'])->post('/schedule-history/{version}/reuse', [ScheduleHistoryController::class, 'reuse'])->whereNumber('version');
    Route::middleware(['capability:schedule.create', 'throttle:30,1'])->post('/schedule-history/{version}/reuse/preview', [ScheduleHistoryController::class, 'previewReuse'])->whereNumber('version');
    Route::middleware('capability:schedule.view')->get('room-recovery', [RoomRecoveryController::class, 'index']);
    Route::middleware('capability:schedule.view')->get('room-recovery/transfers', [RoomRecoveryController::class, 'transfers']);
    Route::middleware(['capability:schedule.view', 'capability:schedule.update'])
        ->get('room-recovery/rooms/{room}/occupancy', [RoomRecoveryController::class, 'occupancy'])->whereNumber('room');
    Route::middleware(['capability:schedule.update', 'throttle:10,1'])->group(function () {
        Route::post('room-recovery/preview', [RoomRecoveryController::class, 'preview']);
        // Program Heads reassign their own program's rooms; the office the programs without one
        // (RoomRecoveryService::authorizeRows resolves persisted program ownership for every row).
        Route::post('room-recovery/plans/{plan}/apply', [RoomRecoveryController::class, 'submit'])->middleware('role:secretary,director,program_head');
        Route::post('room-recovery/plans/{plan}/submit', [RoomRecoveryController::class, 'submit'])->middleware('role:secretary,director,program_head');
    });
    Route::middleware(['role:dean', 'capability:schedule.approve_dean'])->group(function () {
        Route::get('room-recovery/plans/{plan}/rooms/{room}', [RoomRecoveryController::class, 'transferRoom'])
            ->middleware('capability:schedule.view')->whereNumber('room');
        Route::post('room-recovery/plans/{plan}/approve', [RoomRecoveryController::class, 'approve']);
        Route::post('room-recovery/plans/{plan}/reject', [RoomRecoveryController::class, 'reject']);
    });
    Route::middleware(['capability:schedule.view', 'role:vpaa'])->post('rooms/{room}/close', [RoomRecoveryController::class, 'close'])->whereNumber('room');

    Route::middleware('capability:schedule.view')->group(function () {
        Route::post('/pdf-previews', [PdfPreviewController::class, 'store'])->middleware('throttle:10,1');
        Route::delete('/pdf-previews/{preview}', [PdfPreviewController::class, 'destroy'])->whereUuid('preview');
        Route::get('/reports', [ReportsController::class, 'index']);
        Route::get('/reports/departments/{department}', [ReportsController::class, 'show'])
            ->whereNumber('department');
        Route::post('/reports/log-download', [ReportsController::class, 'logDownload']);
        Route::post('/reports/log-activity', [ReportsController::class, 'logActivity']);
    });

    Route::middleware('capability:schedule.view')->group(function () {
        Route::get('departments', [DepartmentsController::class, 'index']);

        Route::get('departments/schedule-overview', [DepartmentScheduleController::class, 'scheduleOverview']);

        Route::get('departments/{department}', [DepartmentsController::class, 'show']);

        Route::get('programs', [ProgramController::class, 'index']);

        Route::get('departments/{id}/schedule-status', [DepartmentScheduleController::class, 'scheduleStatus']);

        Route::get('schedule-submissions/{submission}/snapshot', [DepartmentScheduleController::class, 'submissionSnapshot'])
            ->whereNumber('submission');
        Route::get('schedule-submissions/{submission}/review-package', [DepartmentScheduleController::class, 'submissionReviewPackage'])
            ->middleware('capability:schedule.approve_dean,schedule.approve_vpaa')->whereNumber('submission');
        Route::get('schedule-amendments/{amendment}/review-package', [ScheduleAmendmentController::class, 'reviewPackage'])
            ->middleware('capability:schedule.approve_dean,schedule.approve_vpaa')->whereNumber('amendment');
        Route::get('schedule-submissions/{submission}/changes', [DepartmentScheduleController::class, 'submissionChanges'])
            ->whereNumber('submission');
        Route::get('schedule-submissions/{submission}/revision-diff', [DepartmentScheduleController::class, 'submissionRevisionDiff'])
            ->whereNumber('submission');

        Route::get('rooms', [RoomsController::class, 'index']);
        Route::get('rooms/{room}', [RoomsController::class, 'show']);

        Route::get('/curriculum', [CurriculumController::class, 'index']);
        Route::get('/curriculum/{curriculum}', [CurriculumController::class, 'show']);
        Route::get('/curriculum/{curriculum}/full', [CurriculumController::class, 'showWithCourses']);

        Route::middleware('role:vpaa')->group(function () {
            Route::post('rooms', [RoomsController::class, 'store']);
            Route::match(['put', 'patch'], 'rooms/{room}', [RoomsController::class, 'update']);
            Route::delete('rooms/{room}', [RoomsController::class, 'destroy']);
            Route::patch('rooms/{room}/assign', [RoomsController::class, 'assign']);
            Route::put('buildings', [RoomsController::class, 'renameBuilding']);
            Route::post('buildings/archive', [RoomsController::class, 'archiveBuilding']);
        });

        Route::get('semesters', [SemesterController::class, 'index']);
        Route::get('semesters/active', [SemesterController::class, 'active']);
        Route::get('semesters/{semester}', [SemesterController::class, 'show']);

        Route::get('courses', [CoursesController::class, 'index']);
        Route::get('courses/{course}', [CoursesController::class, 'show']);

        Route::get('sections', [SectionsController::class, 'index']);
        Route::get('sections/semester/{semesterId}', [SectionsController::class, 'bySemester']);
        Route::get('sections/department/{departmentId}', [SectionsController::class, 'byDepartment']);
        Route::get('sections/{section}', [SectionsController::class, 'show']);

        Route::get('schedules/pending-department-count', [ScheduleController::class, 'pendingDepartmentCount']);
        Route::get('schedules/semester/{semesterId}', [ScheduleController::class, 'bySemester']);
        Route::get('schedules/section/{sectionId}', [ScheduleController::class, 'bySection']);
        Route::apiResource('schedules', ScheduleController::class)->only(['index', 'show']);
        Route::apiResource('schedule-splits', ScheduleSplitController::class)->only(['index', 'show']);

        Route::get('designations', [DesignationController::class, 'index']);
        Route::get('designations/{designation}', [DesignationController::class, 'show']);

        Route::get('faculties', [FacultyController::class, 'index']);
        Route::get('faculties/{faculty}', [FacultyController::class, 'show']);
        Route::get('faculties/{faculty}/availabilities', [FacultyAvailabilityController::class, 'index']);
        Route::get('faculties/{faculty}/teaching-history', [FacultyController::class, 'teachingHistory']);
    });

    Route::middleware('capability:schedule.create')->group(function () {
        Route::post('schedules/batch/validate-splits', [ScheduleController::class, 'validateSplits']);
        Route::post('schedules/batch', [ScheduleController::class, 'batch']);
        Route::post('schedules', [ScheduleController::class, 'store']);
        Route::post('schedule-splits', [ScheduleSplitController::class, 'store']);
    });

    Route::middleware('capability:schedule.update')->group(function () {
        Route::patch('schedules/batch-status', [ScheduleController::class, 'batchStatus'])
            ->middleware(\App\Http\Middleware\AssignmentSemester::class.':completion');
        Route::match(['put', 'patch'], 'schedules/{schedule}', [ScheduleController::class, 'update'])
            ->whereNumber('schedule')
            ->middleware(\App\Http\Middleware\AssignmentSemester::class.':schedule');
        Route::match(['put', 'patch'], 'schedule-splits/{scheduleSplit}', [ScheduleSplitController::class, 'update']);
    });

    Route::middleware('capability:schedule.delete')->group(function () {
        Route::delete('schedules/{schedule}', [ScheduleController::class, 'destroy']);
        Route::delete('schedule-splits/{scheduleSplit}', [ScheduleSplitController::class, 'destroy']);
        // Permanent Reset of editable sections: separate from batch replacement and from Delete/Archive.
        Route::post('schedules/reset/preview', [ScheduleResetController::class, 'preview']);
        Route::post('schedules/reset', [ScheduleResetController::class, 'reset']);
    });

    Route::middleware('capability:schedule.submit')->post(
        'departments/{id}/submit-schedules',
        [DepartmentScheduleController::class, 'submitSchedules']
    );

    Route::middleware(['capability:schedule.submit', 'capability:schedule.create'])->group(function () {
        Route::get('sections/{section}/schedule-amendments', [ScheduleAmendmentController::class, 'forSection'])->whereNumber('section');
        Route::get('sections/{section}/schedule-amendments/recommendations', [ScheduleAmendmentController::class, 'recommendations'])
            ->middleware('throttle:20,1')->whereNumber('section');
        Route::post('sections/{section}/schedule-amendments', [ScheduleAmendmentController::class, 'store'])->whereNumber('section');
    });

    Route::middleware('capability:schedule.withdraw')->post(
        'departments/{id}/withdraw-submission',
        [DepartmentScheduleController::class, 'withdrawSubmission']
    );

    Route::middleware(['capability:schedule.assign_instructor', \App\Http\Middleware\AssignmentSemester::class.':instructor'])->group(function () {
        Route::patch('schedules/batch-faculty', [ScheduleController::class, 'batchFaculty']);
        Route::patch('schedules/batch-faculty-done', [ScheduleController::class, 'batchFacultyDone']);
    });

    Route::middleware('capability:schedule.approve_dean')->group(function () {
        Route::get('schedule-amendments/dean', [ScheduleAmendmentController::class, 'deanQueue']);
        Route::post('schedule-amendments/{amendment}/dean', [ScheduleAmendmentController::class, 'deanReview'])->whereNumber('amendment');
        Route::post('departments/{id}/approve-by-dean', [DepartmentScheduleController::class, 'approveByDean']);
        Route::post('departments/{id}/return-by-dean', [DepartmentScheduleController::class, 'returnByDean']);
    });

    Route::middleware('capability:schedule.approve_vpaa')->group(function () {
        Route::middleware('role:vpaa')->prefix('schedule-submissions/{submission}/modification')->where(['submission' => '[0-9]+'])->group(function () {
            Route::post('/', [ScheduleModificationController::class, 'start']);
            Route::patch('{draft}', [ScheduleModificationController::class, 'move'])->whereUuid('draft');
            Route::post('{draft}/confirm', [ScheduleModificationController::class, 'confirm'])->whereUuid('draft');
            Route::delete('{draft}', [ScheduleModificationController::class, 'discard'])->whereUuid('draft');
        });
        Route::get('schedule-amendments/vpaa', [ScheduleAmendmentController::class, 'vpaaQueue']);
        Route::post('schedule-amendments/{amendment}/vpaa', [ScheduleAmendmentController::class, 'vpaaReview'])->whereNumber('amendment');
        Route::post('departments/{id}/approve-by-vpaa', [DepartmentScheduleController::class, 'approveByVpaa']);
        Route::post('departments/{id}/return-by-vpaa', [DepartmentScheduleController::class, 'returnByVpaa']);
    });

    Route::middleware('capability:room.request,room.review_requests')->group(function () {
        Route::get('room-requests', [RoomRequestController::class, 'index']);
        Route::get('room-requests/periods', [RoomRequestController::class, 'periods']);
    });
    Route::get('room-requests/rooms/{room}/occupancy', [RoomRequestController::class, 'occupancy'])
        ->middleware('capability:room.request,room.review_requests,schedule.create')
        ->whereNumber('room');
    Route::middleware('capability:room.request')->group(function () {
        Route::post('room-requests', [RoomRequestController::class, 'store']);
        Route::post('room-requests/{roomRequest}/cancel', [RoomRequestController::class, 'cancel'])->whereNumber('roomRequest');
    });
    Route::middleware('capability:room.review_requests')->group(function () {
        Route::post('room-requests/{roomRequest}/approve', [RoomRequestController::class, 'approve'])->whereNumber('roomRequest');
        Route::post('room-requests/{roomRequest}/reject', [RoomRequestController::class, 'reject'])->whereNumber('roomRequest');
        Route::post('room-requests/{roomRequest}/revoke', [RoomRequestController::class, 'revoke'])->whereNumber('roomRequest');
    });

    Route::middleware('capability:schedule.view')->get('program-rooms', [ProgramRoomController::class, 'show']);
    Route::middleware('capability:room.assign_program')->put('program-rooms', [ProgramRoomController::class, 'update']);

    Route::middleware('capability:schedule.view')->group(function () {
        Route::get('conflicts', [ScheduleConflictController::class, 'index']);
        Route::post('conflicts/{conflict}/review', [ScheduleConflictController::class, 'review']);
        Route::get('conflicts/resolved', [ScheduleConflictController::class, 'resolved']);
        Route::get('conflicts/rule-issues', [ScheduleConflictController::class, 'ruleIssues']);
        Route::get('conflicts/{conflict}/recommendations', [ScheduleConflictController::class, 'recommendations']);
        Route::post('conflicts/{conflict}/resolve', [ScheduleConflictController::class, 'resolve']);
    });

    Route::middleware('capability:schedule.view')->group(function () {
        Route::get('timeslots', [TimeslotController::class, 'index']);
        Route::post('timeslots/generate', [TimeslotController::class, 'generateSlots']);
        Route::get('timeslots/available/{duration}', [TimeslotController::class, 'getAvailableSlots'])
            ->whereNumber('duration');
    });

    Route::middleware('role:vpaa')->group(function () {
        Route::patch('timeslots/settings', [TimeslotController::class, 'updateSettings']);
    });

    Route::middleware('capability:faculty.manage_designations')->group(function () {
        Route::get('designations/{designation}/holders', [DesignationController::class, 'holders']);
        Route::post('designations', [DesignationController::class, 'store']);
        Route::match(['put', 'patch'], 'designations/{designation}', [DesignationController::class, 'update']);
        Route::delete('designations/{designation}', [DesignationController::class, 'destroy']);
    });

    Route::middleware('role:vpaa')->group(function () {
        Route::post('faculties', [FacultyController::class, 'store']);
        Route::match(['put', 'patch'], 'faculties/{faculty}', [FacultyController::class, 'update']);
        Route::delete('faculties/{faculty}', [FacultyController::class, 'destroy']);
    });

    Route::middleware('capability:schedule.assign_instructor')->group(function () {
        Route::put('faculties/{faculty}/availabilities', [FacultyAvailabilityController::class, 'replace']);
    });

    Route::middleware('capability:schedule.assign_instructor')->group(function () {
        Route::get('instructor-assignments', [InstructorAssignmentController::class, 'index']);
        Route::middleware(\App\Http\Middleware\AssignmentSemester::class.':instructor')->group(function () {
            Route::delete('instructor-assignments/sections/{section}', [InstructorAssignmentController::class, 'clearSection']);
            Route::post('instructor-assignments/clear', [InstructorAssignmentController::class, 'clearSections']);
            Route::post('instructor-assignments/return-sections', [InstructorAssignmentController::class, 'returnSections']);
            Route::patch('instructor-assignments/{schedule}', [InstructorAssignmentController::class, 'update']);
        });
        Route::get('instructor-assignments/{schedule}/recommendations', [InstructorAssignmentController::class, 'recommendations']);
        Route::get('instructor-assignment-draft', [InstructorAssignmentDraftController::class, 'show']);
        Route::put('instructor-assignment-draft', [InstructorAssignmentDraftController::class, 'update']);
        Route::delete('instructor-assignment-draft', [InstructorAssignmentDraftController::class, 'destroy']);

    });

    Route::middleware(['capability:schedule.assign_instructor_cross_department', \App\Http\Middleware\AssignmentSemester::class])->group(function () {
        Route::get('course-teaching-assignments', [CourseTeachingAssignmentController::class, 'index']);
        Route::post('course-teaching-assignments/batch', [CourseTeachingAssignmentController::class, 'batch']);
        Route::post('course-teaching-assignments/batch-remove', [CourseTeachingAssignmentController::class, 'batchDestroy']);
        Route::post('course-teaching-assignments/sections', [CourseTeachingAssignmentController::class, 'assignSections']);
        Route::post('course-teaching-assignments/sections/remove', [CourseTeachingAssignmentController::class, 'removeSections']);
        Route::match(['put', 'patch'], 'course-teaching-assignments/{course}', [CourseTeachingAssignmentController::class, 'update']);
        Route::delete('course-teaching-assignments/{course}', [CourseTeachingAssignmentController::class, 'destroy']);
    });

    Route::middleware('capability:schedule.generate')->group(function () {
        Route::get('schedule-generation-draft', [ScheduleGenerationDraftController::class, 'show']);
        Route::put('schedule-generation-draft', [ScheduleGenerationDraftController::class, 'update']);
        Route::delete('schedule-generation-draft', [ScheduleGenerationDraftController::class, 'destroy']);
        Route::post('schedule-recommendations/available-slots', [ScheduleRecommendationController::class, 'availableSlots']);
        Route::post('schedule-recommendations/draft-review', [ScheduleRecommendationController::class, 'reviewDraft'])->middleware('throttle:30,1');
        Route::post('schedule-recommendations/year-level-preview', [ScheduleRecommendationController::class, 'yearLevelPreview'])->middleware('throttle:5,1');
        Route::post('schedule-recommendations/year-level-preview/scope', [ScheduleRecommendationController::class, 'yearLevelScope']);
        Route::post('schedule-recommendations/year-level-preview/queue', [ScheduleRecommendationController::class, 'queueYearLevelPreview'])->middleware('throttle:5,1');
        Route::get('schedule-recommendations/active-generation-run', [ScheduleRecommendationController::class, 'activeGenerationRun']);
        Route::get('schedule-recommendations/generation-runs/{runId}', [ScheduleRecommendationController::class, 'generationRun']);
        Route::post('schedule-recommendations/generation-runs/{runId}/cancel', [ScheduleRecommendationController::class, 'cancelGenerationRun']);
        Route::get('scheduling-settings', [SchedulingSettingsController::class, 'show']);
        Route::patch('scheduling-settings', [SchedulingSettingsController::class, 'update']);
    });

    Route::middleware('capability:schedule.create')->group(function () {
        Route::post('courses', [CoursesController::class, 'store']);
        Route::match(['put', 'patch'], 'courses/{course}', [CoursesController::class, 'update']);
        Route::delete('courses/{course}', [CoursesController::class, 'destroy']);

        Route::post('sections', [SectionsController::class, 'store']);
        Route::post('sections/batch', [SectionsController::class, 'batchStore']);
        Route::post('sections/assign-curriculum', [SectionsController::class, 'assignCurriculumToYearLevel']);
        Route::match(['put', 'patch'], 'sections/{section}', [SectionsController::class, 'update']);
        Route::delete('sections/{section}', [SectionsController::class, 'destroy']);

    });

    Route::middleware('capability:curriculum.manage')->group(function () {
        Route::post('curriculum/{curriculum}/courses', [CurriculumController::class, 'attachCourse']);
        Route::post('curriculum/{curriculum}/courses/batch', [CurriculumController::class, 'attachCoursesBatch']);
        Route::post('curriculum/{curriculum}/courses/batch-create', [CurriculumController::class, 'batchCreateAndAttachCourses']);
        Route::delete('curriculum/{curriculum}/courses/{course}', [CurriculumController::class, 'detachCourse']);
        Route::put('curriculum/{curriculum}/courses/{course}/hours', [CurriculumController::class, 'updateCourseHours'])->middleware('throttle:60,1');
        Route::post('/curriculum', [CurriculumController::class, 'store']);
        Route::match(['put', 'patch'], '/curriculum/{curriculum}', [CurriculumController::class, 'update']);
        Route::delete('/curriculum/{curriculum}', [CurriculumController::class, 'destroy']);
        Route::post('/curriculum/{curriculum}/duplicate', [CurriculumController::class, 'duplicate']);
        Route::patch('/curriculum/{curriculum}/status', [CurriculumController::class, 'updateStatus']);

        Route::get('curriculum-import-template', [CurriculumImportController::class, 'template'])->middleware('throttle:30,1');
        Route::get('curriculum-import-settings', [CurriculumImportController::class, 'showSettings']);
        Route::put('curriculum-import-settings', [CurriculumImportController::class, 'updateSettings'])->middleware('throttle:20,1');
        Route::post('curriculum-imports/validate', [CurriculumImportController::class, 'validateDraft'])->middleware('throttle:30,1');
        Route::post('curriculum-imports', [CurriculumImportController::class, 'store'])->middleware('throttle:10,1');
    });
});
