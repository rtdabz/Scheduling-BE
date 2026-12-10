# Dean approval for room transfers

The Secretary, Director, or Program Head submits proposed room transfers for submitted schedules. The department Dean reviews the request in **Schedule Approval** and applies it by approving.

## Behavior

- Preview is read-only and expires after 20 minutes. **Find suitable rooms** applies validated draft groups through a separate draft-only submission. Any remaining groups stay in a preview for review. The operator selects **Submit for approval** and confirms to send submitted schedules to the Dean.
- Classes in **Reassignment** can use Room Transfer for a physical room change at their original day and time. Dean approval keeps the assigned instructor and workflow stage and restores on-site delivery for meetings temporarily moved online. Linked meetings keep their existing times and meeting pattern.
- Confirmed submission sets `status=pending_dean` (**Pending Dean Approval**), stores the immutable selected group keys and submission time, and notifies the owning department's Dean. Schedules, timestamps, instructors, history and Sunday settings remain unchanged.
- Room transfers appear in the Dean's **Pending Approval** table. **Request Type** identifies them, and each request shows the original and proposed room, day, and time. Only the owning department's Dean with `schedule.approve_dean` may approve or reject a transfer. Approval applies the proposal, sets `status=approved`, and records the final reviewer and time.
- Pending review opens the weekly **Classroom Details** layout on the proposed room. The grid and list show existing bookings with the selected transfer overlaid and highlighted. The Dean can switch between proposed rooms in a batch. Bookings outside the Dean's scope appear as **Occupied**. **Print** opens the proposed section timetable, and **View Details** shows the changes for the whole request.
- Linked online sessions are listed in `changes` beside the meeting they belong to (room `Online`) and labelled **Linked online session** in the Changes Summary, View Details and the Secretary's table. Counts of affected schedules count physical meetings; linked sessions are counted separately.
- After approval, Schedule Approval opens the updated timetable for all affected sections and selects the **Schedule Approved** tab. Approval saves the full section timetables and returns them in `preview_schedules` for later viewing and printing. Earlier transfers without a saved timetable retain their recorded changes in **View Details**.
- Transfer details use `ScheduleApprovalPreviewModal` and the existing PDF builder with a compact Changes Summary. **View Details** opens `ScheduleChangesModal`, extracted from regular Schedule Approval's revision-diff modal, with the same columns, formatting, sorting and pagination. Closing details restores the preview and keyboard focus without regenerating its PDF.
- The read-only response includes the proposed schedules, course and section metadata, semester and department, and details for the preview's signatories. The Dean can review and decide requests without schedule authoring permission. Historical requests can be opened independently of the active-term queue.
- Final approval locks the semester, plan, department, rooms and schedules, then checks the source hash and revalidates the complete selected batch against a fresh scheduling snapshot (current bookings, room status and access, instructor availability and department rules). Unrelated activity elsewhere in the semester, such as another department's approval or another transfer being applied, does not invalidate a request. Schedule changes, any necessary Sunday setting, history, final decision metadata and requester notification commit together. A validation or persistence failure rolls back the entire decision.
- Submitted requests outlive the preview. If changed source meetings, bookings, room access, or scheduling rules invalidate the proposal, the request stays pending. The Dean can reject it so the requester can prepare a new proposal.
- Rejection requires a reason, records `rejected_by_dean` and the reviewer and time, and notifies the requester. The original schedule remains in effect. The requester can track decisions in the Room Transfer modal.
- Identical submission/decision retries do not duplicate writes or notifications. A pending request cannot change its group selection. Overlapping pending requests for the same meetings, or whose proposed placements conflict (same room, section or instructor time), are rejected under the scheduling lock. An approved request cannot be rejected, and a rejected request cannot be approved or resubmitted.
- Department users see their department's requests. A Program Head submits for the program they manage. Secretaries and Directors submit for programs without a Program Head. New submission notifications open the Dean's queue, and decision notifications open the requester's status view.

- When a request moves classes to Sunday for a department with Sunday classes off, `enables_sunday` lets the Dean see that approval enables Sunday classes.
- Transfers applied before the approval workflow (`status=applied`) remain listed as history.
- Unsubmitted previews are pruned one day after expiry by the daily `model:prune` schedule; submitted requests are kept.

## API

| Endpoint | Authorization / result |
| --- | --- |
| `GET /api/room-recovery/transfers` | `schedule.view`. Defaults to the active semester. An explicit `semester_id` selects history and `plan_id` resolves one record for a notification link. Department and program scope apply. VPAA can read approved, applied, and historically VPAA-rejected records. |
| `GET /api/room-recovery/plans/{plan}/rooms/{room}` | The owning department's Dean with `schedule.view` and `schedule.approve_dean` can view a proposed destination and its bookings for that pending request's semester. The response masks booking details outside the Dean's department. |
| `POST /api/room-recovery/plans/{plan}/submit` | Secretary, Director or Program Head with `schedule.update`, subject to plan and schedule ownership. Body `group_keys` selects whole groups. Optional `draft_only: true` applies only draft groups that still need a room and returns `remaining_plan_id` for any leftover groups. |
| `POST /api/room-recovery/plans/{plan}/apply` | Compatibility alias for submission. |
| `POST /api/room-recovery/plans/{plan}/approve` | The owning department's Dean with `schedule.approve_dean` validates and applies the stored selection. |
| `POST /api/room-recovery/plans/{plan}/reject` | The same Dean authorization. The body must include a nonblank `reason` of up to 1,000 characters. |

`GET /api/room-recovery` also returns requests for the selected semester and `pending_transfer_id` / `pending_transfer_status` for affected rows. `pending_count` includes unresolved room problems awaiting Dean approval.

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

Deploy the backend and frontend together. The existing transfer schema supports Dean-only approval. A stored `pending_vpaa` request appears as `pending_dean` in the API and requires the Dean to confirm or reject it. The original Dean action stays in its audit record. Completed historical decisions retain their recorded reviewers and signatories.

Relevant checks:

```powershell
php artisan test --compact tests/Feature/RoomRecoveryTest.php tests/Feature/RoomRequestTest.php tests/Feature/CrudIntegrityGuardsTest.php
```

From `C:/Users/toman/wicars-ui`:

```powershell
npm test -- src/components/rooms/RoomRecovery.test.tsx src/components/rooms/RoomTransferRequests.test.tsx src/pages/shared/ScheduleApprovalPage.test.tsx src/lib/notificationLink.test.ts src/pages/shared/Rooms.test.tsx
npm run build
```
