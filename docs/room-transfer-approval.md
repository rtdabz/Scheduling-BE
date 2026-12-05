# Dean and VPAA room transfer approval

Room Transfer follows **Secretary or Director → Dean → VPAA → applied schedule changes** (a department has one Secretary or one Director; both submit the same way). It reuses `room_recovery_plans`, the existing `ConfirmModal`, scheduling locks and validators, schedule history, in-app notifications, and both roles' existing Schedule Approval pages.

## Behavior

- Preview is read-only and expires after 20 minutes. **Find suitable rooms** applies validated draft groups through a separate draft-only submission. Any remaining groups stay in a preview for review. The operator selects **Submit for approval** and confirms to send submitted schedules to the Dean.
- Classes in **Reassignment** can use Room Transfer for a physical room change at their original day and time. This route uses Dean and VPAA approval, keeps the assigned instructor and workflow stage, and restores on-site delivery for meetings temporarily moved online. Linked meetings keep their existing times and meeting pattern.
- Confirmed submission sets `status=pending_dean` (**Pending Dean Approval**), stores the immutable selected group keys and submission time, and notifies the owning department's Dean. Schedules, timestamps, instructors, history and Sunday settings remain unchanged.
- Dean and VPAA room transfers share the existing **Pending Approval** table with regular schedule submissions. **Request Type** identifies Room Transfers; the same status tabs, department/status filters, sorting, pagination, and confirmation modals remain in use. Viewing a transfer opens its original-at-submission and proposed room/day/time details. Only the owning department's Dean with `schedule.approve_dean` may decide the Dean stage. The Dean stage rechecks the proposal (see below) so a request that can no longer be applied is not forwarded. Approval records `dean_reviewed_by/at`, sets `status=pending_vpaa` (**Pending VPAA Approval**) and notifies the VPAA. It does not modify schedules or Sunday settings.
- Linked online sessions are listed in `changes` beside the meeting they belong to (room `Online`) and labelled **Linked online session** in the Changes Summary, View Details and the Secretary's table. Counts of affected schedules count physical meetings; linked sessions are counted separately.
- The transfer PDF uses the same builder and section selection as Schedule Approval. `preview_schedules` supplies every class of each affected section for the request's semester, with the proposed room/day/time applied and linked online sessions printed as `Online`. The PDF is identical in format to a Schedule Approval PDF, with no change highlighting; reviewers see the original and proposed placements in the Changes Summary and View Details.
- Transfer details use `ScheduleApprovalPreviewModal` and the existing PDF builder with a compact Changes Summary. **View Details** opens `ScheduleChangesModal`, extracted from regular Schedule Approval's revision-diff modal, with the same columns, formatting, sorting and pagination. Closing details restores the preview and keyboard focus without regenerating its PDF.
- Rejection uses `ScheduleRejectionModal`, extracted from the existing Schedule Approval return-for-revision form. Both paths retain the same form layout and controls, with request-specific copy and the existing decision endpoints. Transfer approval still uses the existing `ConfirmModal` and retains its Secretary → Dean → VPAA sequence.
- The read-only response supplies proposed schedule rows, course/section metadata, the request's semester/department, and `preview_users`: current active Secretary, Program Head and Dean records for the request's department, plus institution-wide VPAA records. Personnel entries retain their real IDs, names, roles, department IDs and program IDs; the common PDF builder always signs "Prepared by" as **Program Head**, naming the Program Head of each printed program (joined with " / " when several programs print, blank when none is assigned), even when the Secretary entered or submitted the schedule. The Secretary is never used as preparer. Historical requests render independently of the active-term queue. The PDF has no change highlighting, transfer banner or explanatory line; approval and rejection endpoints are unchanged.
- Only the VPAA with `schedule.approve_vpaa` may decide the final stage, after Dean approval has been recorded. VPAA's queue contains Dean-approved requests. Neither reviewer needs schedule authoring permission.
- Final approval locks the semester, plan, department, rooms and schedules, then checks the source hash and revalidates the complete selected batch against a fresh scheduling snapshot (current bookings, room status and access, instructor availability and department rules). Unrelated activity elsewhere in the semester, such as another department's approval or another transfer being applied, does not invalidate a request. Schedule changes, any necessary Sunday setting, history, final decision metadata and requester notification commit together. A validation or persistence failure rolls back the entire decision.
- Submitted requests do not expire with their preview. Changed source meetings, or occupancy, room access or rules that conflict with the proposed placements, block approval at either stage. Such a request remains pending and can be rejected so a new proposal can be prepared.
- Rejection at either stage requires a reason, records `rejected_by_dean` or `rejected_by_vpaa`, reviewer/time and reason, and notifies the requester; a VPAA decision also notifies the Dean who forwarded the request. It never writes schedules. Pending and reviewed requests are visible in the requester's Room Transfer modal, with pending meetings disabled for another submission.
- Identical submission/decision retries do not duplicate writes or notifications. A pending request cannot change its group selection. Overlapping pending requests for the same meetings, or whose proposed placements conflict (same room, section or instructor time), are rejected under the scheduling lock. An approved request cannot be rejected, and a rejected request cannot be approved or resubmitted.
- Department users see their department's requests. A Program Head submits for the program they manage. Secretaries and Directors submit for programs without a Program Head. Dean decisions are restricted to their own department. VPAA decisions are restricted to Dean-approved requests. Notification links open the next approver's queue or requester status, including verified historical semesters.

- When a request moves classes to Sunday for a department with Sunday classes off, `enables_sunday` is returned and both reviewers see that final approval enables Sunday classes.
- Transfers applied before the approval workflow (`status=applied`) remain listed as history.
- Unsubmitted previews are pruned one day after expiry by the daily `model:prune` schedule; submitted requests are kept.

## API

| Endpoint | Authorization / result |
| --- | --- |
| `GET /api/room-recovery/transfers` | `schedule.view`. Defaults to the active semester. An explicit `semester_id` selects history and `plan_id` resolves one record for a notification link. Existing department, program, and review-stage restrictions apply. |
| `POST /api/room-recovery/plans/{plan}/submit` | Secretary, Director or Program Head with `schedule.update`, subject to plan and schedule ownership. Body `group_keys` selects whole groups. Optional `draft_only: true` applies only draft groups that still need a room and returns `remaining_plan_id` for any leftover groups. |
| `POST /api/room-recovery/plans/{plan}/apply` | Compatibility alias for submission. |
| `POST /api/room-recovery/plans/{plan}/approve` | Department Dean plus `schedule.approve_dean` forwards to VPAA; VPAA plus `schedule.approve_vpaa` applies the stored selection after Dean approval |
| `POST /api/room-recovery/plans/{plan}/reject` | Role, department and stage checks as above; body `reason` (nonblank, maximum 1,000 characters) |

`GET /api/room-recovery` additionally returns requests for its selected semester and `pending_transfer_id` / `pending_transfer_status` on pending schedule rows. `pending_count` continues to count unresolved room problems, including those awaiting either approval.

Inactive transfers remain available in **Room reassignment history** with their original period and decision details. Actions on an outgoing period return a refresh-required conflict. Reactivating that period brings its pending work back into the live queue, where the existing checks revalidate it before a decision.

## Find suitable rooms review

The preview reads the room inventory, room grants, and occupancy directly from the database for the requested semester and department. Each active-semester search uses the current room records after a VPAA addition, rename, type change, or closure. The `new_rooms` field powers the 14-day facilities notice. Recommendation eligibility is based on room availability, access, type, and scheduling rules.

| Priority | Finding | Fix |
| --- | --- | --- |
| P1 | The fixed-time search stopped after the first ten valid placements in room-ID order. It could leave a class unresolved even with an eleventh suitable room. | Search the current room pool within the time budget. Check placements across the room pool early for linked classes. Keep the batch conflict checks and report when the search hits a limit. |
| P1 | A pending transfer could claim the first suggested room. Preview ignored that claim, and submission could then fail even though another room was suitable. | Check pending room, section, and instructor claims during preview. Recheck them under the scheduling lock during submission. |
| P2 | The browser showed only the rooms selected for the batch. An inventory update could also discard a preview in progress, or the browser's previous inventory could supply an older label. | Return verified alternatives keyed by room ID and use current preview labels. Apply live inventory updates after an in-flight preview, then reconcile labels and availability. |

`room_matches` contains each room once when it fits at least one selected class in the search. The proposed batch still selects a conflict-free set of placements. The candidate and time limits can make results partial for complex linked batches. The next **Find suitable rooms** action always re-evaluates the latest inventory and bookings.

The fixed-time search prefers department-owned rooms and checks recently added or updated rooms first. The Transfer picker refreshes the department inventory when opened. The manual preview checks the selected room ID against a fresh scheduling snapshot and returns the destination code used in the proposal and timetable.

During the follow-up, the local API returned the VPAA-assigned **NB 1** for CIT. With room-only transfers enabled for **Reassignment**, the automatic search and explicit destination preview both proposed **NB 1** for all seven affected classes at their original times. Verification used rolled-back previews.

The public frontend still referenced `index-Zbl3tGoD.js`, whose transfer module predates the room alternatives list. The updated frontend must be published for that site to show the revised search and Transfer behavior.

## Deployment and verification

Run the additive migration before deploying the matching frontend:

```powershell
php artisan migrate --path=database/migrations/2026_10_23_130000_add_room_transfer_approval_to_recovery_plans.php
php artisan migrate --path=database/migrations/2026_10_23_140000_add_dean_review_to_room_transfers.php
```

The first migration labels previously applied plans with the historical `applied` status. The Dean migration returns existing unreviewed `pending_approval` requests to `pending_dean` and notifies their department's Dean. Existing VPAA rejections become `rejected_by_vpaa`; already applied/approved schedules are unchanged. No retroactive Dean approval is implied.

Relevant checks:

```powershell
php artisan test --compact tests/Feature/RoomRecoveryTest.php tests/Feature/RoomRequestTest.php tests/Feature/CrudIntegrityGuardsTest.php
```

From `C:/Users/toman/wicars-ui`:

```powershell
npm test -- src/components/rooms/RoomRecovery.test.tsx src/components/rooms/RoomTransferRequests.test.tsx src/pages/shared/ScheduleApprovalPage.test.tsx src/lib/notificationLink.test.ts src/pages/shared/Rooms.test.tsx
npm run build
```
