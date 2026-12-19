# Publishing Studio publishing workflow

This focused guide extends [Overview](overview.md) for the PublishingStudio package.

## Purpose

PublishingStudio controls Capell's editorial timeline for Draftable records: preview, compare, comment, assign reviewers, approve, validate, schedule, publish, restore, and rollback. It is the paid workflow layer for teams that want content history, readiness checks, and safe publishing without editing live records directly.

Release Workspaces are the campaign-shaped form of the same workflow: editors group coordinated changes, preview the workspace, compare it with live, collect approvals, schedule the release, and publish the workspace atomically.

## Workflow

1. Create a draft workspace or page draft.
2. Preview the draft through signed preview links, managed preview-link records, or the frontend preview banner.
3. Compare the draft against the live version and resolve field comments.
4. Assign reviewers, request review, and collect submit, approve, reject, or request-changes decisions.
5. Run dry-run validation and readiness checks for accessibility, links, alt text, SEO meta, stale workspace state, URL collisions, and release-window rules.
6. Publish immediately, schedule the release, set unpublish dates, add embargo windows, add review reminders, or request changes.
7. Watch stale drafts and activity history so unresolved work stays visible.
8. Use version history, entity restore, rollback, and rollback reporting when a published version needs to move back.

## Included Package Surfaces

- WorkspaceResource for draft publishing-studio, status, compare, approve, schedule, validate, preview, publish, and rollback actions.
- CompareVersionPage for field/media/URL/layout diff, comments, dry-run validation, and readiness context.
- PreviewLinkResource for preview link expiry, revocation, access counts, and issued-by context.
- ScheduledPublishingPage for scheduled releases, embargoes, unpublish dates, and review reminders.
- StaleDraftsPage for old draft cleanup and review nudges.
- ActivityTrailPage and widgets for audit-friendly workflow history.
- PageVersionHistoryPage for revisions, published versions, rollback lineage, and restore context.
- Migration Assistant owns the recovery-center page import workflow; Publishing Studio contributes workspace staging, context, and URL-collision adapters.

## Gates

- `submit_workspace`
- `approve_workspace`
- `publish_workspace`
- `rollback_workspace`
- `publish_outside_release_window`

## Page review

A single page can go through review on its own, without a workspace. The page edit screen shows Submit for review to anyone who can update the page. Approve and Request changes appear once the page is in review, and only to someone who may publish it. Each button calls Core's review actions, which check the permission and the page's state again, so a stale button cannot change a page.

The Page review queue lists the pages in review on the sites the signed-in user can reach, oldest first, with the same Approve and Request changes actions. It needs the `View:PageReviewQueuePage` permission.

Install creates two roles for this. `page_contributor` can open, edit and submit pages but not publish them. `page_reviewer` has the same access plus the page `Publish` permission and the queue. Permission names follow your Shield configuration.

### Changes to a page visitors see

Someone who can update a page but not publish it never changes a live, scheduled or expired page directly. Their buttons are Submit for review and Save draft. Both put the form's changes, translations and web addresses included, into a copy of the page in its own review workspace (one approval level) and open that copy; the page visitors see stays as it is. Save draft keeps the copy open for more editing; Submit for review sends it to review, after which it cannot change until a reviewer requests changes. Their direct writes to the page (Save changes, Delete, returning it to draft, cancelling its expiry, web addresses, version restore, the layout builder) are refused on the server, not only hidden.

The reviewer opens the copy from the queue, approves it there and publishes it, which replaces the page, its translations and its web addresses with exactly what was staged. Approve and Request changes are not offered on the live page while its copy is in review, because the live page does not show the changes. Anyone who can update the page may view and submit such a single-page workspace, and anyone who may publish the page may approve and publish it, without the workspace permissions.

## Draftable Contract

- Draft/publish models must implement the Capell Draftable contract.
- Models must be registered for workspace copy-on-write behaviour.
- Package integrations should use PublishingStudio actions instead of writing live rows directly.

## Annotated Workflow Screenshots

These screenshots are generated from the package's screenshot fixtures, and the
captioned 20-second workflow proof is composed from those same generated
screenshots.

<video controls preload="metadata" width="1280">
  <source src="https://docs.capell.app/packages/publishing-studio/videos/workflow/publishing-workflow.mp4" type="video/mp4" />
  <track kind="captions" src="https://docs.capell.app/packages/publishing-studio/videos/workflow/publishing-workflow.srt" srclang="en" label="English" default />
  <a href="https://docs.capell.app/packages/publishing-studio/videos/workflow/publishing-workflow.mp4">Watch the Publishing Studio workflow proof</a>.
</video>

Read the [captions](https://docs.capell.app/packages/publishing-studio/videos/workflow/publishing-workflow.srt)
without video, or inspect the [proof manifest](https://docs.capell.app/packages/publishing-studio/videos/workflow/manifest.json)
for capture source, duration, and redaction review. The evidence supports the
automated workflow tests; it does not replace them.

### 1. Workflow Dashboard

The publishing workflow page is the shared command centre for open drafts,
review pressure, scheduled releases, and stale work.

![Workflow dashboard](screenshots/editorial-timeline-dashboard.png)

The main dashboard also shows a "Waiting for your review" tile to people who can
approve workspaces. It counts the workspaces in review that still need your
sign-off and opens the workflow list filtered to that same queue, so the number
and the list always match. It is not labelled "In review" because that would
count every workspace in review, including ones you have already signed off,
and the list it opens would show a different number. The tile is hidden when
workspaces are turned off or you cannot approve them.

### 2. Editor Responsibility

Editors own draft changes and submit the workspace for approval. Draft content
stays isolated from the live page until a release action runs.

![Editor responsibility](screenshots/editor-responsibility.png)

### 3. Reviewer Responsibility

Reviewers approve, reject, or request changes. Approval unlocks release controls
but does not publish content by itself.

![Approval history for review decisions](screenshots/approval-history.png)

### 4. Preview Links

Signed preview links let stakeholders inspect draft content before it becomes
live. Expiry and revocation stay visible in the admin.

![Preview links](screenshots/preview-link-management.png)

### 5. Scheduled Publishing

Release managers can schedule, reschedule, or unschedule an approved workspace.
The scheduler publishes only when the release time has elapsed.

Cancelling a schedule retains its history. Choosing the same time again creates
a new event for that explicit scheduling decision; repeating a save does not
duplicate completed work. Routine reconciliation preserves retry deadlines,
failure diagnostics and exhausted attempts. Exhausted events require the
authorised **Retry** action in Scheduled Publishing.

![Scheduled publishing](screenshots/scheduled-publishing.png)

### 6. Stale Draft Cleanup

The stale-drafts view highlights unfinished work that needs review, cleanup, or
a fresh publishing decision.

![Stale draft cleanup](screenshots/stale-drafts.png)
